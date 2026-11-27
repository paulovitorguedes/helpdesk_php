<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
date_default_timezone_set('America/Sao_Paulo');
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');if(!$folder||!is_dir($folder))exit(1);
$helper=$folder.'/helpers';mkdir($helper);foreach(['ticket_finance.php','ticket_monthly_lock.php','ticket_status.php','contract_billing.php','billing_cycles.php'] as $file)copy(dirname(__DIR__).'/src/'.$file,$helper.'/'.$file);
$clock=file_get_contents($helper.'/ticket_monthly_lock.php');$clock=str_replace("return new DateTimeImmutable('today');","return new DateTimeImmutable('2026-11-19');",$clock,$count);if($count!==1)exit(1);file_put_contents($helper.'/ticket_monthly_lock.php',$clock);$cyclePath=$helper.'/billing_cycles.php';$cycleSource=str_replace('function billing_cycles_active():bool { return true; }','function billing_cycles_active():bool { return false; }',file_get_contents($cyclePath),$cycleChanges);if($cycleChanges!==1)throw new RuntimeException('Adapter de ciclos nao isolado.');file_put_contents($cyclePath,$cycleSource);
require $helper.'/ticket_finance.php';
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
function cbRecalculate():void{$r=cbHttp('receivables.php?date_start=2026-10-16&date_end=2026-12-15');cbCheck($r['status']===200&&!str_contains($r['body'],'Fatal error')&&!str_contains($r['body'],'Não foi possível recalcular'),'Recálculo real HTTP sem falha');}
try{
    $pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec(file_get_contents(__DIR__.'/fixtures/purchase-integration-base.sql'));
    foreach(['20261105_purchase_payables.sql','20261105_payable_payments.sql','20261109_material_invoices.sql','20261118_ticket_financial_locks.sql','20261118_material_cost_origins.sql','20261118_ticket_status_events.sql'] as $file)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/'.$file));
    $s=$pdo->prepare('INSERT INTO users(id,name,email,password_hash,role) VALUES(?,?,?,?,?)');foreach(['admin','financeiro','tecnico'] as $i=>$role)$s->execute([$i+1,'Pessoa fictícia',$role.'@example.invalid',password_hash('Somente teste',PASSWORD_DEFAULT),$role]);
    $pdo->exec("INSERT INTO clients(id,name,address,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES
    (1,'Contrato quitado fictício','Rua fictícia','ativo',1,20,120,35),
    (2,'Novo contrato fictício','Rua fictícia','ativo',0,20,0,0),
    (3,'Inativação fictícia','Rua fictícia','ativo',1,20,120,35),
    (4,'Parcial fictício','Rua fictícia','ativo',1,20,120,35);
    INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,total_amount,paid_amount,status) VALUES
    (1,1,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,155,155,'pago'),
    (4,4,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,120,50,'parcial');
    UPDATE receivables SET extra_visits_amount=35 WHERE id=1;
    INSERT INTO tickets(id,ticket_number,client_id,occurred_at,request_text,service_type,status) VALUES(1,'LEGADO-QUITADO',1,'2026-11-10','Legado sem data comprovada','presencial','fechado'),(2,'LEGADO-QUITADO-2',1,'2026-11-11','Legado sem data comprovada','presencial','fechado');");
    // Capture its financial reference as the deployed status migration would have done.
    $pdo->exec("INSERT INTO ticket_status_legacy_reference(ticket_id,financial_reference_date,legacy_order_at,captured_at_utc) SELECT id,DATE(occurred_at),occurred_at,UTC_TIMESTAMP() FROM tickets");
    $before=cbSnapshot();$activation=$folder.'/activation';mkdir($activation);$toolRoot=$folder.'/legacy-migration';foreach(['src','tools','sql/migrations'] as $dir){mkdir($toolRoot.'/'.$dir,0700,true);foreach(glob(dirname(__DIR__).'/'.$dir.'/*') as $file)if(is_file($file))copy($file,$toolRoot.'/'.$dir.'/'.basename($file));}
$cyclePath=$toolRoot.'/src'.'/billing_cycles.php';$cycleSource=str_replace('function billing_cycles_active():bool { return true; }','function billing_cycles_active():bool { return false; }',file_get_contents($cyclePath),$cycleChanges);if($cycleChanges!==1)throw new RuntimeException('Adapter de ciclos nao isolado.');file_put_contents($cyclePath,$cycleSource);
$migration=$toolRoot.'/tools/contract-billing-migration.php';
    $run=static function(string $mode)use($migration,$activation){$p=proc_open([PHP_BINARY,$migration,$mode,$activation,'unused','--test'],[0=>['pipe','r'],1=>['file',$activation.'/'.$mode.'-out.log','a'],2=>['file',$activation.'/'.$mode.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true]);fclose($pipes[0]);return $p;};
    $p=$run('antes');if(proc_close($p)!==0)throw new RuntimeException('Baseline contratual falhou.');$p=$run('preparar');
    for($i=0;$i<100&&!file_exists($activation.'/activation-ready');$i++)usleep(100000);if(!file_exists($activation.'/activation-ready'))throw new RuntimeException('Ativação contratual não ficou pronta.');
    $probe=new PDO('mysql:host=127.0.0.1;port=13308;dbname='.$database,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$probe->exec('SET innodb_lock_wait_timeout=1');$probe->beginTransaction();$waited=false;try{$probe->query('SELECT id FROM clients WHERE id=1 FOR UPDATE');}catch(PDOException $e){$waited=($e->errorInfo[1]??null)===1205;}finally{$probe->rollBack();}cbCheck($waited,'Ativação bloqueia clientes até código pronto');
    $s=$probe->prepare('SELECT GET_LOCK(?,0)');$s->execute(['helpdesk_finance_'.sha1($database)]);cbCheck((int)$s->fetchColumn()===0,'Ativação coordena escritores financeiros');
    file_put_contents($activation.'/activate','ready');if(proc_close($p)!==0)throw new RuntimeException('Ativação falhou.');$p=$run('depois');if(proc_close($p)!==0)throw new RuntimeException('Conferência de preservação falhou.');
    $after=cbSnapshot();foreach($before as $table=>$hash)cbCheck($after[$table]===$hash,'Preservada tabela original '.$table);
    cbCheck((int)$pdo->query('SELECT COUNT(*) FROM contract_billing_states WHERE first_competence IS NOT NULL')->fetchColumn()===0,'Não inventa início de contratos antigos');
    cbCheck((int)$pdo->query('SELECT COUNT(*) FROM contract_billing_events')->fetchColumn()===0,'Não inventa eventos contratuais históricos');
    foreach([['2026-11-15',20,'2026-11'],['2026-11-16',20,'2026-12'],['2026-11-19',20,'2026-12'],['2026-11-05',10,'2026-11'],['2026-11-06',10,'2026-12'],['2026-12-31',20,'2027-01'],['2028-02-29',20,'2028-03'],['2026-02-15',20,'2026-02']] as [$day,$due,$expected])cbCheck(contract_first_competence($day,$due)===$expected,'Primeira mensalidade '.$day.' / '.$due);
    foreach([['2026-02-30',20],['2026-11-19',28],['9999-12-31',20]] as [$day,$due]){$failed=false;try{contract_first_competence($day,$due);}catch(Throwable){$failed=true;}cbCheck($failed,'Recusa início/vencimento inválido');}
    foreach(['source/src','source/public/assets/js','source/public/assets/css','source/config','sessions'] as $dir)mkdir($folder.'/'.$dir,0700,true);
    foreach(['src','public'] as $dir)foreach(glob(dirname(__DIR__).'/'.$dir.'/*.php') as $file)copy($file,$folder.'/source/'.$dir.'/'.basename($file));$cyclePath=$folder.'/source/src'.'/billing_cycles.php';$cycleSource=str_replace('function billing_cycles_active():bool { return true; }','function billing_cycles_active():bool { return false; }',file_get_contents($cyclePath),$cycleChanges);if($cycleChanges!==1)throw new RuntimeException('Adapter de ciclos nao isolado.');file_put_contents($cyclePath,$cycleSource);
file_put_contents($folder.'/source/src/ticket_monthly_lock.php',$clock);
    foreach(['js','css'] as $dir)foreach(glob(dirname(__DIR__).'/public/assets/'.$dir.'/*') as $file)if(is_file($file))copy($file,$folder.'/source/public/assets/'.$dir.'/'.basename($file));
    file_put_contents($folder.'/source/config/config.php','<?php return '.var_export(['app_name'=>'Contratos fictícios','base_url'=>'','db'=>['host'=>'127.0.0.1','port'=>13308,'name'=>$database,'charset'=>'utf8mb4','user'=>'root','pass'=>'']],true).';');
    session_save_path($folder.'/sessions');$cookies=[];foreach(['admin','financeiro','tecnico'] as $i=>$role){$sid='contracttest'.bin2hex(random_bytes(10));session_id($sid);session_start();$_SESSION=['user'=>['id'=>$i+1,'name'=>'Pessoa fictícia','role'=>$role],'csrf'=>'contract-test-csrf'];session_write_close();$cookies[$role]='PHPSESSID='.$sid;}
    $sock=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr($address,':'),1);$env=getenv();$env['HELPDESK_FINANCIAL_SESSIONS']=$folder.'/sessions';
    $http=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$folder.'/source/public',__DIR__.'/purchase-payables-mysql-router.php'],[0=>['pipe','r'],1=>['file',$folder.'/http.log','a'],2=>['file',$folder.'/http.log','a']],$pipes,null,$env,['bypass_shell'=>true]);fclose($pipes[0]);usleep(400000);
    cbCheck(cbHttp('clients.php')['status']===200,'Cadastro real abre para Administrador');
    cbCheck(cbHttp('clients.php',null,'tecnico')['status']===403,'Técnico não acessa cadastro');
    $r=cbClient(2,['has_contract'=>'1','monthly_fee'=>'120,00','extra_visit_fee'=>'35,00']);cbCheck($r['status']===302&&contract_state($pdo,2)['first_competence']==='2026-12','Conversão real cria primeira mensalidade em dezembro');
    cbRecalculate();cbCheck((cbAccount(2,'2026-11')['monthly_fee']??'0.00')==='0.00'&&cbAccount(2,'2026-12')['monthly_fee']==='120.00','Recálculo não antecipa primeira mensalidade nem proporcionaliza');
    cbClient(1,['monthly_fee'=>'150,00','extra_visit_fee'=>'50,00'],'financeiro');cbRecalculate();
    cbCheck(cbAccount(1,'2026-11')['monthly_fee']==='120.00'&&cbAccount(1,'2026-11')['total_amount']==='155.00'&&cbAccount(1,'2026-11')['status']==='pago','Reajuste preserva mensalidade quitada');
    cbCheck(cbAccount(1,'2026-12')['monthly_fee']==='150.00','Reajuste alcança próxima competência elegível');
    cbCheck(contract_account_settings($pdo,cbAccount(1,'2026-11'))['extra_visit_fee']==='35.00','Tarifa quitada não usa cadastro reajustado');
    cbClient(4,['monthly_fee'=>'150,00']);cbRecalculate();cbCheck(cbAccount(4,'2026-11')['monthly_fee']==='150.00'&&cbAccount(4,'2026-11')['paid_amount']==='50.00','Reajuste em parcial mantém recebido e aplica mensalidade elegível');
    $prices=finance_visit_prices($pdo,cbAccount(1,'2026-11'));cbCheck($prices[1]===0&&$prices[2]===3500,'Reajuste não altera tarifa da visita quitada');
    $wa=cbHttp('receivable_report_wa.php?id=1');cbCheck(str_contains($wa['body'],'11/11/2026 - R$ 35,00')&&!str_contains($wa['body'],'R$ 50,00'),'TXT conserva tarifa protegida');
    $html=cbHttp('receivable_report.php?id=1');cbCheck(str_contains($html['body'],'35,00'),'HTML conserva tarifa protegida');
    $snap=cbSnapshot();cbClient(4,['monthly_fee'=>'10,00']);cbCheck(cbSnapshot()===$snap,'Cadastro recusa redução que deixaria dívida abaixo do recebido');
    $known=cbHttp('clients.php?edit=2');cbCheck($known['status']===200,'Contrato convertido continua editável');$dom=new DOMDocument();@$dom->loadHTML($known['body']);$xp=new DOMXPath($dom);cbCheck($xp->query('//div[@id="contract-fields"]//p[contains(.,"12/2026")]')->length===1,'Primeira mensalidade confirmada aparece dentro do bloco contratual');
    cbClient(3,['status'=>'inativo']);cbRecalculate();cbCheck(cbAccount(3,'2026-11')['monthly_fee']==='120.00'&&(cbAccount(3,'2026-12')['monthly_fee']??'0.00')==='0.00','Inativação antes de gerar conta preserva mensalidade devida e cessa próximas');
    $newDebt=cbHttp('tickets.php',['csrf'=>'contract-test-csrf','id'=>'0','client_id'=>'1','occurred_at'=>'2026-11-01','complainant'=>'Pessoa fictícia','request_text'=>'Nova visita após quitação','service_type'=>'presencial','status'=>'fechado','status_effective_date'=>'2026-11-12','service_amount'=>'0','materials'=>[]],'tecnico');
    cbCheck($newDebt['status']===302&&cbAccount(1,'2026-11')['extra_visits_amount']==='85.00','Nova visita usa tarifa atual sem alterar a visita quitada');
    cbRecalculate();cbCheck(cbAccount(1,'2026-11')['monthly_fee']==='120.00'&&cbAccount(1,'2026-11')['total_amount']==='205.00','Nova dívida não desfaz proteção da mensalidade anteriormente quitada');
    $prices=finance_visit_prices($pdo,cbAccount(1,'2026-11'));cbCheck($prices[2]===3500&&array_sum($prices)===8500,'Visitas protegidas e novas coexistem com preços corretos');
    $pdo->beginTransaction();$pdo->exec("UPDATE receivables SET paid_amount=0,status='pendente' WHERE id=1");finance_release_after_reversal($pdo,1,'estorno_pagamento',1);$pdo->commit();
    cbRecalculate();cbCheck(cbAccount(1,'2026-11')['monthly_fee']==='150.00'&&array_sum(finance_visit_prices($pdo,cbAccount(1,'2026-11')))===10000,'Estorno elegível libera mensalidade e tarifas sem proteção remanescente');
    $pdo->exec("UPDATE receivables SET due_date='2026-11-10' WHERE client_id=3 AND competence='2026-11'");cbRecalculate();cbCheck((cbAccount(3,'2026-12')['previous_balance']??'0.00')==='0.00','Inativação não antecipa processo de transporte nem duplica dívida');
    $new=cbHttp('clients.php',['csrf'=>'contract-test-csrf','id'=>'0','name'=>'Contrato novo zero fictício','address'=>'Rua fictícia','status'=>'ativo','has_contract'=>'1','monthly_fee'=>'0,00','extra_visit_fee'=>'0,00','due_day'=>'10','standard_km'=>'12,5'],'financeiro');
    $newId=(int)$pdo->query('SELECT MAX(id) FROM clients')->fetchColumn();cbCheck($new['status']===302&&contract_state($pdo,$newId)['first_competence']==='2026-12','Cadastro novo pelo Financeiro aceita valores zero e respeita corte dia 05 para primeira mensalidade');
    cbRecalculate();cbCheck(cbAccount($newId,'2026-12')['monthly_fee']==='0.00'&&!finance_is_settled(cbAccount($newId,'2026-12')),'Contrato de valor zero não cria quitação fictícia');
    $snap=cbSnapshot();cbHttp('clients.php',['csrf'=>'invalido','id'=>'1','name'=>'Não gravar']);cbCheck(cbSnapshot()===$snap,'CSRF inválido não altera cadastro nem trilha');
    $snap=cbSnapshot();cbClient(1,['monthly_fee'=>'200,00'],'tecnico');cbCheck(cbSnapshot()===$snap,'Técnico não altera contrato por POST direto');
    // Force the audit insert to fail: the ordinary form must roll back its client change too.
    $pdo->exec("CREATE TRIGGER contract_test_fail BEFORE INSERT ON contract_billing_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Falha fictícia'");$snap=cbSnapshot();cbClient(1,['monthly_fee'=>'999,00']);cbCheck(cbSnapshot()===$snap,'Falha na trilha desfaz cadastro e vigência integralmente');$pdo->exec('DROP TRIGGER contract_test_fail');
    // A request reads the old client, then waits for the gate; another writer changes the row.
    // Instrument only the disposable HTTP copy so the race has an explicit barrier.
    $clientFile=$folder.'/source/public/clients.php';$clientSource=file_get_contents($clientFile);$signal=$folder.'/client-before-gate';
    $instrumented=str_replace('$contractGate=finance_gate_enter($pdo);',"file_put_contents(".var_export($signal,true).",'ready');\$contractGate=finance_gate_enter(\$pdo);",$clientSource,$changed);if($changed!==1)throw new RuntimeException('Barreira de teste não foi isolada.');file_put_contents($clientFile,$instrumented);
    $payload=$folder.'/client-worker.json';$row=$pdo->query('SELECT * FROM clients WHERE id=4')->fetch();file_put_contents($payload,json_encode(['url'=>'http://127.0.0.1:'.$port.'/clients.php','cookie'=>$cookies['admin'],'post'=>['csrf'=>'contract-test-csrf','id'=>'4','name'=>$row['name'],'address'=>$row['address'],'status'=>'ativo','has_contract'=>'1','monthly_fee'=>'999,00','extra_visit_fee'=>'35,00','due_day'=>'20','standard_km'=>'0']],JSON_THROW_ON_ERROR));
    $workerCode=<<<'WORKER'
    $p=json_decode(file_get_contents($argv[1]),true);$ctx=stream_context_create(['http'=>['method'=>'POST','header'=>'Cookie: '.$p['cookie']."\r\nContent-Type: application/x-www-form-urlencoded\r\n",'content'=>http_build_query($p['post']),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]);file_get_contents($p['url'],false,$ctx);exit(str_contains($http_response_header[0]??'','302')?0:1);
    WORKER;
    $gate=finance_gate_enter($pdo);$eventCount=(int)$pdo->query('SELECT COUNT(*) FROM contract_billing_events')->fetchColumn();
    try{
        $worker=proc_open([PHP_BINARY,'-r',$workerCode,$payload],[0=>['pipe','r'],1=>['file',$folder.'/worker-out.log','a'],2=>['file',$folder.'/worker-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true]);fclose($pipes[0]);
        for($i=0;$i<50&&!file_exists($signal);$i++)usleep(100000);cbCheck(file_exists($signal),'Requisição concorrente alcança barreira antes da coordenação');
        $pdo->exec("UPDATE clients SET name='Alteração concorrente fictícia' WHERE id=4");
    }finally{finance_gate_leave($pdo,$gate);}
    cbCheck(proc_close($worker)===0,'Requisição concorrente termina com resposta controlada');file_put_contents($clientFile,$clientSource);
    $row=$pdo->query('SELECT * FROM clients WHERE id=4')->fetch();cbCheck($row['monthly_fee']==='150.00'&&$row['name']==='Alteração concorrente fictícia'&&(int)$pdo->query('SELECT COUNT(*) FROM contract_billing_events')->fetchColumn()===$eventCount,'Formulário desatualizado não sobrescreve alteração concorrente nem gera vigência falsa');
    $before=cbSnapshot();usleep(1100000);cbRecalculate();cbCheck(cbSnapshot()===$before,'Repetição de recálculo não duplica cobrança, estados ou eventos');
    cbCheck(cbHttp('receivable_report.php?id=1')['status']===200&&cbHttp('receivable_report_wa.php?id=1')['status']===200,'Relatórios HTML/TXT reais permanecem acessíveis');
    cbCheck(!preg_match('/PHP (Warning|Fatal error|Parse error)/',file_get_contents($folder.'/http.log')),'Rotas testadas não geram warnings nem erros PHP');
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)foreach($pdo->query('CHECK TABLE `'.$table.'`') as $row)cbCheck($row['Msg_type']!=='error','Integridade '.$table);
    $dump=$folder.'/synthetic.sql';$p=proc_open(['C:/xampp/mysql/bin/mysqldump.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--single-transaction','--hex-blob','--result-file='.$dump,$database],[0=>['pipe','r'],1=>['file',$folder.'/dump-out.log','a'],2=>['file',$folder.'/dump-err.log','a']],$pipes);fclose($pipes[0]);if(proc_close($p)!==0)throw new RuntimeException('Dump fictício falhou.');
    $restore=$database.'_restored';$pdo->exec('CREATE DATABASE '.$restore);$p=proc_open(['C:/xampp/mysql/bin/mysql.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--database='.$restore],[0=>['file',$dump,'r'],1=>['file',$folder.'/restore-out.log','a'],2=>['file',$folder.'/restore-err.log','a']],$pipes);if(proc_close($p)!==0)throw new RuntimeException('Restauração fictícia falhou.');$before=cbSnapshot();$pdo->exec('USE '.$restore);cbCheck(cbSnapshot()===$before,'Restauração conserva todas as linhas novas e antigas');$pdo->exec('USE '.$database);
    $report=['checks'=>$checks,'failures'=>$failures,'scope'=>'Vigência contratual ativa em HTTP real, banco fictício 13308, preservação, concorrência de ativação, rollback e restauração; cortes de chamados ainda vigentes'];file_put_contents($folder.'/resultado-contratos.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($http)){proc_terminate($http);proc_close($http);}$pdo->exec('SHUTDOWN');}
exit($failures?1:0);
