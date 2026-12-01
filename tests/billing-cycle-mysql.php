<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
date_default_timezone_set('America/Sao_Paulo');
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');if(!$folder||!is_dir($folder))exit(1);
$helper=$folder.'/helpers';mkdir($helper);foreach(['ticket_finance.php','ticket_monthly_lock.php','ticket_status.php','contract_billing.php','billing_cycles.php'] as $file)copy(dirname(__DIR__).'/src/'.$file,$helper.'/'.$file);
$clock=file_get_contents($helper.'/ticket_monthly_lock.php');$clock=str_replace("return new DateTimeImmutable('today');","return new DateTimeImmutable('2026-11-23');",$clock,$count);if($count!==1)exit(1);file_put_contents($helper.'/ticket_monthly_lock.php',$clock);require $helper.'/ticket_finance.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=13308;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$database='material_cost_test';$checks=0;$failures=[];$http=null;
function cbCheck(bool $ok,string $label):void {global $checks,$failures;$checks++;if(!$ok)$failures[]=$label;}
function cbSnapshot():array{global $pdo;$out=[];foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)$out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1,2')->fetchAll()));return $out;}
function cbHttp(string $path,?array $post=null,string $role='admin'):array{
    global $port,$cookies;$headers='Cookie: '.$cookies[$role]."\r\n";if($post!==null)$headers.="Content-Type: application/x-www-form-urlencoded\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>$headers,'content'=>$post===null?null:http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]);
    $body=file_get_contents('http://127.0.0.1:'.$port.'/'.$path,false,$ctx);preg_match('/^HTTP\/\S+\s+(\d+)/',$http_response_header[0]??'',$m);return ['status'=>(int)($m[1]??0),'body'=>(string)$body];
}
function cbClient(int $id,array $changes=[],string $role='admin'):array{
    global $pdo;$row=$pdo->query('SELECT * FROM clients WHERE id='.$id)->fetch();
    $post=['csrf'=>'contract-test-csrf','id'=>(string)$id,'name'=>$row['name'],'address'=>$row['address'],'status'=>$row['status'],'standard_km'=>'12,5','monthly_fee'=>$row['monthly_fee'],'extra_visit_fee'=>$row['extra_visit_fee'],'due_day'=>(string)$row['due_day'],'contract_notes'=>'','notes'=>''];
    if($row['has_contract'])$post['has_contract']='1';$post=array_replace($post,$changes);if(($post['has_contract']??null)===null)unset($post['has_contract']);return cbHttp('clients.php',$post,$role);
}
function cbAccount(int $client,string $month):array{global $pdo;$s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence=?');$s->execute([$client,$month]);return $s->fetch()?:[];}
function cbRecalculate():void{foreach(['2026-11','2026-12','2027-01'] as $month){$r=cbHttp('receivables.php?year='.substr($month,0,4).'&month='.(int)substr($month,5,2));cbCheck($r['status']===200&&!str_contains($r['body'],'Fatal error')&&!str_contains($r['body'],'Não foi possível calcular'),'Recálculo real HTTP da competência '.$month.' sem falha');}}
try{
    $pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec(file_get_contents(__DIR__.'/fixtures/purchase-integration-base.sql'));
    foreach(['20261105_purchase_payables.sql','20261105_payable_payments.sql','20261109_material_invoices.sql','20261118_ticket_financial_locks.sql','20261118_material_cost_origins.sql','20261118_ticket_status_events.sql','20261119_contract_billing.sql'] as $file)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/'.$file));
    $s=$pdo->prepare('INSERT INTO users(id,name,email,password_hash,role) VALUES(?,?,?,?,?)');foreach(['admin','financeiro','tecnico'] as $i=>$role)$s->execute([$i+1,'Pessoa fictícia',$role.'@example.invalid',password_hash('Somente teste',PASSWORD_DEFAULT),$role]);
    $pdo->exec("INSERT INTO clients(id,name,address,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES
    (1,'Legado sem contrato fictício','Rua fictícia','ativo',0,20,0,0),
    (2,'Contrato dia 20 fictício','Rua fictícia','ativo',1,20,120,35),
    (3,'Contrato dia 10 fictício','Rua fictícia','ativo',1,10,120,35),
    (4,'Sem contrato novo fictício','Rua fictícia','ativo',0,20,0,0),
    (5,'Parcial sem contrato fictício','Rua fictícia','ativo',0,20,0,0),
    (6,'Contrato zero fictício','Rua fictícia','ativo',1,20,0,35);
    INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,services_amount,extra_visits_amount,total_amount,paid_amount,status) VALUES
    (1,1,'2026-12','2026-11-16','2026-12-15','2026-12-20',0,100,0,100,0,'pendente'),
    (7,1,'2027-01','2026-12-16','2027-01-15','2027-01-20',0,100,0,100,0,'pendente'),
    (2,2,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,0,35,155,155,'pago'),
    (8,2,'2026-12','2026-11-16','2026-12-15','2026-12-20',120,0,0,120,0,'pendente'),
    (3,3,'2026-11','2026-10-16','2026-11-15','2026-11-10',120,0,0,120,0,'pendente'),
    (5,5,'2026-11','2026-10-16','2026-11-15','2026-11-20',0,500,0,500,400,'parcial');
    INSERT INTO tickets(id,ticket_number,client_id,occurred_at,request_text,service_type,status,service_charged,service_amount) VALUES
    (1,'LEGADO-PARCELADO',1,'2026-11-20','Legado parcelado','remoto','fechado',1,200),
    (2,'LEGADO-VISITA-1',2,'2026-11-10','Visita isenta','presencial','fechado',0,0),
    (3,'LEGADO-VISITA-2',2,'2026-11-11','Visita cobrada','presencial','fechado',0,0),
    (4,'LEGADO-CORTE-10',3,'2026-11-09','Visita com competência preservada','presencial','fechado',0,0),
    (5,'PARCIAL-100',5,'2026-11-10','Parcial','remoto','fechado',1,100),
    (6,'PARCIAL-200-A',5,'2026-11-10','Parcial','remoto','fechado',1,200),
    (7,'PARCIAL-200-B',5,'2026-11-10','Parcial','remoto','fechado',1,200),
    (8,'EVENTO-ANTERIOR',1,'2026-11-20','Evento confirmado anterior','remoto','fechado',0,0);
    INSERT INTO ticket_billing_installments(ticket_id,charge_type,installment_number,installment_count,due_date,amount,receivable_id) VALUES
    (1,'servico',1,2,'2026-12-20',100,1),(1,'servico',2,2,'2027-01-20',100,7),
    (5,'servico',1,1,'2026-11-20',100,5),(6,'servico',1,1,'2026-11-20',200,5),(7,'servico',1,1,'2026-11-20',200,5);
    INSERT INTO ticket_status_legacy_reference(ticket_id,financial_reference_date,legacy_order_at,captured_at_utc) SELECT id,DATE(occurred_at),occurred_at,UTC_TIMESTAMP() FROM tickets WHERE id<>8;
    INSERT INTO ticket_status_events(id,ticket_id,status,effective_date,base_competence,first_billable_event_id,recorded_at_utc,recorded_by,recorded_by_name,event_type) VALUES(1,8,'fechado','2026-11-20','2026-12',NULL,UTC_TIMESTAMP(),1,'Pessoa fictícia','criacao');
    UPDATE ticket_status_events SET first_billable_event_id=1 WHERE id=1;
    INSERT INTO ticket_status_current(ticket_id,event_id) VALUES(8,1);
    INSERT INTO contract_billing_states(client_id,first_competence,last_competence,last_monthly_fee,observed_month,observed_at_utc) SELECT id,NULL,NULL,0,'2026-11',UTC_TIMESTAMP() FROM clients;
    INSERT INTO contract_billing_accounts(receivable_id,has_contract,monthly_fee,monthly_locked,extra_visit_fee,observed_at_utc) SELECT r.id,c.has_contract,r.monthly_fee,IF(r.id=2,1,0),c.extra_visit_fee,UTC_TIMESTAMP() FROM receivables r JOIN clients c ON c.id=r.client_id;
    INSERT INTO contract_billing_visit_prices(receivable_id,ticket_id,amount,observed_at_utc) VALUES(2,2,0,UTC_TIMESTAMP()),(2,3,35,UTC_TIMESTAMP());
    INSERT INTO ticket_financial_locks(ticket_id,receivable_id,total_at_lock,paid_at_lock,discount_at_lock) VALUES(2,2,155,155,0),(3,2,155,155,0)");
    $before=cbSnapshot();$activation=$folder.'/activation';mkdir($activation);$migration=dirname(__DIR__).'/tools/billing-cycle-migration.php';
    $run=static function(string $mode)use($migration,$activation){$p=proc_open([PHP_BINARY,$migration,$mode,$activation,'unused','--test'],[0=>['pipe','r'],1=>['file',$activation.'/'.$mode.'-out.log','a'],2=>['file',$activation.'/'.$mode.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true]);fclose($pipes[0]);return $p;};
    $p=$run('antes');if(proc_close($p)!==0)throw new RuntimeException('Baseline contratual falhou.');$p=$run('preparar');
    for($i=0;$i<100&&!file_exists($activation.'/activation-ready');$i++)usleep(100000);if(!file_exists($activation.'/activation-ready'))throw new RuntimeException('Ativação contratual não ficou pronta.');
    $probe=new PDO('mysql:host=127.0.0.1;port=13308;dbname='.$database,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$probe->exec('SET innodb_lock_wait_timeout=1');$probe->beginTransaction();$waited=false;try{$probe->query('SELECT id FROM clients WHERE id=1 FOR UPDATE');}catch(PDOException $e){$waited=($e->errorInfo[1]??null)===1205;}finally{$probe->rollBack();}cbCheck($waited,'Ativação bloqueia clientes até código pronto');
    $s=$probe->prepare('SELECT GET_LOCK(?,0)');$s->execute(['helpdesk_finance_'.sha1($database)]);cbCheck((int)$s->fetchColumn()===0,'Ativação coordena escritores financeiros');
    file_put_contents($activation.'/activate','ready');if(proc_close($p)!==0)throw new RuntimeException('Ativação falhou.');$p=$run('depois');if(proc_close($p)!==0)throw new RuntimeException('Conferência de preservação falhou.');
    $after=cbSnapshot();foreach($before as $table=>$hash)cbCheck($after[$table]===$hash,'Preservada tabela original '.$table);
    foreach(['source/src','source/public/assets/js','source/public/assets/css','source/config','sessions'] as $dir)mkdir($folder.'/'.$dir,0700,true);
    foreach(['src','public'] as $dir)foreach(glob(dirname(__DIR__).'/'.$dir.'/*.php') as $file)copy($file,$folder.'/source/'.$dir.'/'.basename($file));file_put_contents($folder.'/source/src/ticket_monthly_lock.php',$clock);
    foreach(['js','css'] as $dir)foreach(glob(dirname(__DIR__).'/public/assets/'.$dir.'/*') as $file)if(is_file($file))copy($file,$folder.'/source/public/assets/'.$dir.'/'.basename($file));
    file_put_contents($folder.'/source/config/config.php','<?php return '.var_export(['app_name'=>'Contratos fictícios','base_url'=>'','db'=>['host'=>'127.0.0.1','port'=>13308,'name'=>$database,'charset'=>'utf8mb4','user'=>'root','pass'=>'']],true).';');
    session_save_path($folder.'/sessions');$cookies=[];foreach(['admin','financeiro','tecnico'] as $i=>$role){$sid='contracttest'.bin2hex(random_bytes(10));session_id($sid);session_start();$_SESSION=['user'=>['id'=>$i+1,'name'=>'Pessoa fictícia','role'=>$role],'csrf'=>'contract-test-csrf'];session_write_close();$cookies[$role]='PHPSESSID='.$sid;}
    $sock=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr($address,':'),1);$env=getenv();$env['HELPDESK_FINANCIAL_SESSIONS']=$folder.'/sessions';
    $http=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$folder.'/source/public',__DIR__.'/purchase-payables-mysql-router.php'],[0=>['pipe','r'],1=>['file',$folder.'/http.log','a'],2=>['file',$folder.'/http.log','a']],$pipes,null,$env,['bypass_shell'=>true]);fclose($pipes[0]);usleep(400000);
    require __DIR__.'/billing-cycle-cases.php';
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)foreach($pdo->query('CHECK TABLE `'.$table.'`') as $row)cbCheck($row['Msg_type']!=='error','Integridade '.$table);
    $dump=$folder.'/synthetic.sql';$p=proc_open(['C:/xampp/mysql/bin/mysqldump.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--single-transaction','--hex-blob','--result-file='.$dump,$database],[0=>['pipe','r'],1=>['file',$folder.'/dump-out.log','a'],2=>['file',$folder.'/dump-err.log','a']],$pipes);fclose($pipes[0]);if(proc_close($p)!==0)throw new RuntimeException('Dump fictício falhou.');
    $restore=$database.'_restored';$pdo->exec('CREATE DATABASE '.$restore);$p=proc_open(['C:/xampp/mysql/bin/mysql.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--database='.$restore],[0=>['file',$dump,'r'],1=>['file',$folder.'/restore-out.log','a'],2=>['file',$folder.'/restore-err.log','a']],$pipes);if(proc_close($p)!==0)throw new RuntimeException('Restauração fictícia falhou.');$before=cbSnapshot();$pdo->exec('USE '.$restore);cbCheck(cbSnapshot()===$before,'Restauração conserva todas as linhas novas e antigas');$pdo->exec('USE '.$database);
    $report=['checks'=>$checks,'failures'=>$failures,'scope'=>'Ciclos por grupo e contratos/custos/status ativos, HTTP real, banco fictício 13308, preservação de 32 tabelas, rollback e restauração'];file_put_contents($folder.'/resultado-ciclos.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
    if(in_array('--serve',$argv,true)){echo json_encode(['preview_url'=>'http://127.0.0.1:'.$port.'/__test_login','stop_file'=>$folder.'/stop','scope'=>'Somente dados fictícios']).PHP_EOL;flush();$deadline=time()+180;while(!file_exists($folder.'/stop')&&time()<$deadline)usleep(100000);}
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($http)){proc_terminate($http);proc_close($http);}$pdo->exec('SHUTDOWN');}
exit($failures?1:0);
