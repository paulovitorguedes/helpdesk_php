<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
date_default_timezone_set('America/Sao_Paulo');
require dirname(__DIR__).'/src/material_cost.php';
require dirname(__DIR__).'/src/material_purchase_edit.php';
$financeFixture=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER').'/legacy-finance';mkdir($financeFixture);foreach(['ticket_finance.php','ticket_monthly_lock.php','ticket_status.php','contract_billing.php','billing_cycles.php'] as $file)copy(dirname(__DIR__).'/src/'.$file,$financeFixture.'/'.$file);
$cyclePath=$financeFixture.'/billing_cycles.php';$cycleSource=str_replace('function billing_cycles_active():bool { return true; }','function billing_cycles_active():bool { return false; }',file_get_contents($cyclePath),$cycleChanges);if($cycleChanges!==1)throw new RuntimeException('Adapter de ciclos nao isolado.');file_put_contents($cyclePath,$cycleSource);
$contractPath=$financeFixture.'/contract_billing.php';$contractSource=str_replace('function contract_billing_active():bool { return true; }','function contract_billing_active():bool { return false; }',file_get_contents($contractPath),$contractChanges);if($contractChanges!==1)throw new RuntimeException('Adapter contratual nao isolado.');file_put_contents($contractPath,$contractSource);
require $financeFixture.'/ticket_finance.php';
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');$database='material_cost_test';$checks=0;$failures=[];$http=null;$statusSuite=($argv[1]??'')==='--status';
$pdo=new PDO('mysql:host=127.0.0.1;port=13308;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function costCheck(bool $ok,string $label):void{global $checks,$failures;$checks++;if(!$ok)$failures[]=$label;}
function costSnapshot():array{global $pdo;$all=[];foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t)$all[$t]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$t.'` ORDER BY 1')->fetchAll()));return $all;}
function costHttp(string $path,?array $post=null,string $role='admin'):array{
    global $port,$cookies;$headers='Cookie: '.$cookies[$role]."\r\n";if($post!==null)$headers.="Content-Type: application/x-www-form-urlencoded\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>$headers,'content'=>$post===null?null:http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>10]]);
    $body=file_get_contents('http://127.0.0.1:'.$port.'/'.$path,false,$ctx);preg_match('/^HTTP\/\S+\s+(\d+)/',$http_response_header[0]??'',$m);return ['status'=>(int)($m[1]??0),'body'=>(string)$body];
}
function costNewMaterial(int $qty,string $total='100',string $date='2026-11-01'):int{
    global $pdo;static $n=0;$n++;$name='Material origem ficticio '.$n;
    $r=costHttp('materials.php',['csrf'=>'cost-test-csrf','description'=>$name,'minimum_stock'=>'0','quantity'=>(string)$qty,'total_cost'=>$total,'purchase_date'=>$date,'supplier'=>'Fornecedor ficticio']);
    $s=$pdo->prepare('SELECT id FROM materials WHERE description=?');$s->execute([$name]);$id=(int)$s->fetchColumn();costCheck($r['status']===302&&$id>0,'Cadastro real cria compra e estoque por origem '.$n);return $id;
}
function costBuy(int $material,int $qty,string $total,string $date='2026-11-01'):void{costHttp('materials.php',['csrf'=>'cost-test-csrf','action'=>'purchase','material_id'=>(string)$material,'purchase_date'=>$date,'quantity'=>(string)$qty,'total_cost'=>$total,'supplier'=>'Fornecedor ficticio']);}
function costTicket(int $material,int $qty,int $ticket=0,array $extra=[],string $role='tecnico'):int{
    global $pdo;$r=costHttp('tickets.php',array_replace(['csrf'=>'cost-test-csrf','id'=>(string)$ticket,'client_id'=>'1','occurred_at'=>'2026-11-10','complainant'=>'Pessoa ficticia','request_text'=>'Teste de origem','service_type'=>'remoto','status'=>'aberto','service_amount'=>'0','materials'=>[['material_id'=>(string)$material,'quantity'=>(string)$qty,'unit_price'=>'100']]],$extra),$role);
    costCheck($r['status']===302,'Formulario de chamado respondeu sem erro fatal');if($ticket)return $ticket;return (int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();
}
function costActive(int $ticket):array{global $pdo;return $pdo->query('SELECT a.quantity-a.returned_quantity quantity,a.unit_cost,l.purchase_id FROM material_cost_allocations a JOIN material_cost_lots l ON l.id=a.lot_id WHERE a.ticket_id='.$ticket.' AND a.quantity>a.returned_quantity ORDER BY a.id')->fetchAll();}
function costConfirm(int $ticket,int $material,array $origins,string $role='financeiro'):array{return costHttp('material-cost-origins.php',['csrf'=>'cost-test-csrf','material_id'=>(string)$material,'ticket_id'=>(string)$ticket,'origins'=>$origins],$role);}
try{
    $pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec(file_get_contents(__DIR__.'/fixtures/purchase-integration-base.sql'));
    foreach(['20261105_purchase_payables.sql','20261105_payable_payments.sql','20261109_material_invoices.sql','20261118_ticket_financial_locks.sql'] as $m)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/'.$m));
    $s=$pdo->prepare('INSERT INTO users(id,name,email,password_hash,role) VALUES(?,?,?,?,?)');foreach(['admin','financeiro','tecnico'] as $i=>$role)$s->execute([$i+1,'Pessoa ficticia',$role.'@example.invalid',password_hash('Somente teste',PASSWORD_DEFAULT),$role]);
    $pdo->exec("INSERT INTO clients(id,name,status,has_contract,due_day) VALUES(1,'Cliente ficticio','ativo',0,20);
    INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,materials_amount,total_amount) VALUES(1,1,'2026-11','2026-10-16','2026-11-15','2026-11-20',100,100);
    INSERT INTO materials(id,description) VALUES(1,'Bateria legada ficticia');
    INSERT INTO material_purchases(id,material_id,purchase_date,quantity,total_cost,unit_cost) VALUES(1,1,'2026-09-01',2,30,15);
    INSERT INTO tickets(id,ticket_number,client_id,occurred_at,request_text,service_type,status,materials_sold) VALUES(1,'LEGADO-TESTE',1,'2026-11-10','Legado ficticio','remoto','fechado',1);
    INSERT INTO ticket_materials(ticket_id,material_id,description,quantity,unit_price) VALUES(1,1,'Bateria legada ficticia',1,100);
    INSERT INTO stock_movements(material_id,movement_type,quantity,purchase_id,ticket_id,created_by) VALUES(1,'entrada',2,1,NULL,1),(1,'saida',1,NULL,1,1)");
    $before=costSnapshot();$activation=$folder.'/activation';mkdir($activation);$map=$activation.'/origins.json';file_put_contents($map,json_encode([1=>1]));$migration=dirname(__DIR__).'/tools/material-cost-migration.php';
    $runMigration=static function(string $mode)use($migration,$activation,$map){$p=proc_open([PHP_BINARY,$migration,$mode,$activation,$map,'unused-test-root','--test'],[0=>['pipe','r'],1=>['file',$activation.'/'.$mode.'-out.log','a'],2=>['file',$activation.'/'.$mode.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);return $p;};
    $p=$runMigration('antes');if(proc_close($p)!==0)throw new RuntimeException('Baseline de ativacao falhou.');$p=$runMigration('preparar');
    for($i=0;$i<100&&!file_exists($activation.'/activation-ready');$i++)usleep(100000);if(!file_exists($activation.'/activation-ready'))throw new RuntimeException('Ativacao nao ficou pronta.');
    $probe=new PDO('mysql:host=127.0.0.1;port=13308;dbname='.$database,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$probe->exec('SET innodb_lock_wait_timeout=1');$probe->beginTransaction();$waited=false;
    try{$probe->query('SELECT id FROM materials WHERE id=1 FOR UPDATE')->fetchColumn();}catch(PDOException $e){$waited=($e->errorInfo[1]??null)===1205;}finally{$probe->rollBack();}
    costCheck($waited,'Ativacao mantem materiais bloqueados ate o codigo sinalizar conclusao');
    $name='helpdesk_finance_'.sha1($database);$q=$probe->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);costCheck((int)$q->fetchColumn()===0,'Ativacao protege tambem operacoes financeiras concorrentes');
    costCheck((int)$pdo->query('SELECT COUNT(*) FROM material_cost_lots')->fetchColumn()===0,'Lotes nao ficam parcialmente visiveis antes da ativacao');
    file_put_contents($activation.'/activate','code-ready');if(proc_close($p)!==0)throw new RuntimeException('Ativacao controlada falhou.');$p=$runMigration('depois');if(proc_close($p)!==0)throw new RuntimeException('Preservacao pos-ativacao falhou.');
    $after=costSnapshot();foreach($before as $t=>$hash)costCheck($after[$t]===$hash,'Migracao preserva registros de '.$t);
    costCheck($pdo->query('SELECT unit_cost FROM material_cost_lots WHERE purchase_id=1')->fetchColumn()==='15.0000','Estoque inicial usa origem explicitamente confirmada');
    $before=costSnapshot();$failed=false;try{$pdo->beginTransaction();material_cost_seed($pdo,[1=>1]);$pdo->commit();}catch(Throwable){if($pdo->inTransaction())$pdo->rollBack();$failed=true;}costCheck($failed&&costSnapshot()===$before,'Inicializacao nao pode ser repetida');
    foreach(['source/src','source/public/assets/js','source/public/assets/css','source/config','sessions'] as $dir)mkdir($folder.'/'.$dir,0700,true);
    foreach(['src','public'] as $dir)foreach(glob(dirname(__DIR__).'/'.$dir.'/*.php') as $file)copy($file,$folder.'/source/'.$dir.'/'.basename($file));

$cyclePath=$folder.'/source/src'.'/billing_cycles.php';$cycleSource=str_replace('function billing_cycles_active():bool { return true; }','function billing_cycles_active():bool { return false; }',file_get_contents($cyclePath),$cycleChanges);if($cycleChanges!==1)throw new RuntimeException('Adapter de ciclos nao isolado.');file_put_contents($cyclePath,$cycleSource);
$contractPath=$folder.'/source/src'.'/contract_billing.php';$contractSource=str_replace('function contract_billing_active():bool { return true; }','function contract_billing_active():bool { return false; }',file_get_contents($contractPath),$contractChanges);if($contractChanges!==1)throw new RuntimeException('Adapter contratual nao isolado.');file_put_contents($contractPath,$contractSource);
    if($statusSuite){
        $pdo->exec("UPDATE tickets SET closed_at=occurred_at,status_changed_at=occurred_at WHERE id=1;
INSERT INTO clients(id,name,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES(5,'Cliente horario legado ficticio','ativo',1,20,120,35);
INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,extra_visits_amount,total_amount) VALUES(5,5,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,35,155);
INSERT INTO tickets(ticket_number,client_id,occurred_at,request_text,service_type,status) VALUES('LEGADO-HORA-TARDE',5,'2026-11-10 16:00:00','Legado tarde','presencial','fechado')");$legacyLater=(int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO tickets(ticket_number,client_id,occurred_at,request_text,service_type,status) VALUES('LEGADO-HORA-CEDO',5,'2026-11-10 09:00:00','Legado cedo','presencial','fechado')");$legacyEarlier=(int)$pdo->lastInsertId();$beforeStatus=costSnapshot();
        $statusActivation=$folder.'/status-activation';mkdir($statusActivation);$statusMigration=dirname(__DIR__).'/tools/ticket-status-migration.php';
        $runStatusMigration=static function(string $mode)use($statusMigration,$statusActivation){$child=proc_open([PHP_BINARY,$statusMigration,$mode,$statusActivation,'unused-test-root','--test'],[0=>['pipe','r'],1=>['file',$statusActivation.'/'.$mode.'-out.log','a'],2=>['file',$statusActivation.'/'.$mode.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);return $child;};
        $child=$runStatusMigration('antes');if(proc_close($child)!==0)throw new RuntimeException('Baseline de status falhou.');$child=$runStatusMigration('preparar');
        for($i=0;$i<100&&!file_exists($statusActivation.'/activation-ready');$i++)usleep(100000);if(!file_exists($statusActivation.'/activation-ready'))throw new RuntimeException('Migracao de status nao ficou pronta.');
        $probe->exec('SET innodb_lock_wait_timeout=1');$probe->beginTransaction();$waited=false;try{$probe->query('SELECT id FROM tickets WHERE id=1 FOR UPDATE')->fetchColumn();}catch(PDOException $e){$waited=($e->errorInfo[1]??null)===1205;}finally{$probe->rollBack();}
        costCheck($waited,'Ativacao de status bloqueia chamados ate o codigo ficar pronto');
        $q=$probe->prepare('SELECT GET_LOCK(?,0)');$q->execute(['helpdesk_finance_'.sha1($database)]);costCheck((int)$q->fetchColumn()===0,'Ativacao de status protege financeiro concorrente');
        file_put_contents($statusActivation.'/activate','code-ready');if(proc_close($child)!==0)throw new RuntimeException('Ativacao controlada de status falhou.');$child=$runStatusMigration('depois');if(proc_close($child)!==0)throw new RuntimeException('Preservacao de status falhou.');
        $afterStatus=costSnapshot();foreach($beforeStatus as $t=>$hash)costCheck($afterStatus[$t]===$hash,'Migracao de status preserva '.$t);
    }
    else{$statusPath=$folder.'/source/src/ticket_status.php';$statusSource=str_replace('function ticket_status_active():bool { return true; }','function ticket_status_active():bool { return false; }',file_get_contents($statusPath),$statusChanges);if($statusChanges!==1)throw new RuntimeException('Adapter legado de datas nao isolado.');file_put_contents($statusPath,$statusSource);}
    foreach(['js','css'] as $kind)foreach(glob(dirname(__DIR__).'/public/assets/'.$kind.'/*') as $file)if(is_file($file))copy($file,$folder.'/source/public/assets/'.$kind.'/'.basename($file));
    $guard=$folder.'/source/src/ticket_monthly_lock.php';$clock=str_replace("return new DateTimeImmutable('today');","return new DateTimeImmutable('2026-11-18');",file_get_contents($guard),$n);if($n!==1)throw new RuntimeException('Relogio nao isolado.');file_put_contents($guard,$clock);
    file_put_contents($folder.'/source/config/config.php','<?php return '.var_export(['app_name'=>'Teste de origens','base_url'=>'','db'=>['host'=>'127.0.0.1','port'=>13308,'name'=>$database,'charset'=>'utf8mb4','user'=>'root','pass'=>'']],true).';');
    session_save_path($folder.'/sessions');$cookies=[];foreach(['admin','financeiro','tecnico'] as $i=>$role){$sid='costtest'.bin2hex(random_bytes(10));session_id($sid);session_start();$_SESSION=['user'=>['id'=>$i+1,'name'=>'Pessoa ficticia','role'=>$role],'csrf'=>'cost-test-csrf'];session_write_close();$cookies[$role]='PHPSESSID='.$sid;}
    $sock=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr($address,':'),1);$env=getenv();$env['HELPDESK_FINANCIAL_SESSIONS']=$folder.'/sessions';
    $http=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$folder.'/source/public',__DIR__.'/purchase-payables-mysql-router.php'],[0=>['pipe','r'],1=>['file',$folder.'/http.log','a'],2=>['file',$folder.'/http.log','a']],$pipes,null,$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);usleep(500000);
    require __DIR__.($statusSuite?'/ticket-status-cases.php':'/material-costs-cases.php');
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t)foreach($pdo->query('CHECK TABLE `'.$t.'`') as $r)costCheck($r['Msg_type']!=='error','Integridade '.$t);
    $dump=$folder.'/costs-synthetic.sql';
    $process=proc_open(['C:/xampp/mysql/bin/mysqldump.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--single-transaction','--hex-blob','--result-file='.$dump,$database],[0=>['pipe','r'],1=>['file',$folder.'/dump-out.log','a'],2=>['file',$folder.'/dump-err.log','a']],$pipes);fclose($pipes[0]);if(proc_close($process)!==0)throw new RuntimeException('Dump de teste falhou.');
    $restore=$database.'_restored';$pdo->exec('CREATE DATABASE '.$restore);
    $process=proc_open(['C:/xampp/mysql/bin/mysql.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--database='.$restore],[0=>['file',$dump,'r'],1=>['file',$folder.'/restore-out.log','a'],2=>['file',$folder.'/restore-err.log','a']],$pipes);if(proc_close($process)!==0)throw new RuntimeException('Restauracao de teste falhou.');
    $before=costSnapshot();$pdo->exec('USE '.$restore);costCheck(costSnapshot()===$before,'Restauracao completa conserva todos os registros de custo, financeiro, documentos e estoque');$pdo->exec('USE '.$database);
    $report=['checks'=>$checks,'failures'=>$failures,'scope'=>$statusSuite?'HTTP real, datas de status e custos ativos, banco sintetico, rollback e restauracao':'Regressao de custos ativos, datas novas desativadas somente na copia das fixtures legadas'];file_put_contents($folder.($statusSuite?'/resultado-status.json':'/resultado-origens.json'),json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
    if($statusSuite&&in_array('--serve',$argv,true)){
        echo json_encode(['preview_url'=>'http://127.0.0.1:'.$port.'/__test_login','stop_file'=>$folder.'/stop','scope'=>'Somente dados ficticios']).PHP_EOL;flush();
        $deadline=time()+180;while(!file_exists($folder.'/stop')&&time()<$deadline)usleep(100000);
    }
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($http)){proc_terminate($http);proc_close($http);}$pdo->exec('SHUTDOWN');}
exit($failures?1:0);
