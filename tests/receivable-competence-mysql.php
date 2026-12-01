<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
date_default_timezone_set('America/Sao_Paulo');
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');if(!$folder||!is_dir($folder))exit(1);
$helper=$folder.'/helpers';mkdir($helper);
foreach(['ticket_finance.php','ticket_monthly_lock.php','ticket_status.php','contract_billing.php','billing_cycles.php','financial_closure.php','receivable_calculator.php','receivable_competence.php'] as $file)copy(dirname(__DIR__).'/src/'.$file,$helper.'/'.$file);
$clock=file_get_contents($helper.'/ticket_monthly_lock.php');$clock=str_replace("return new DateTimeImmutable('today');","return new DateTimeImmutable(trim(file_get_contents(".var_export($folder.'/day',true).")));",$clock,$count);if($count!==1)exit(1);file_put_contents($helper.'/ticket_monthly_lock.php',$clock);
require $helper.'/financial_closure.php';require $helper.'/receivable_calculator.php';require $helper.'/receivable_competence.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=13308;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$database='competence_test';$checks=0;$failures=[];$http=null;
function check(bool $ok,string $label):void{global $checks,$failures;$checks++;if(!$ok)$failures[]=$label;}
function auth_user():?array{return ['id'=>1,'name'=>'Admin fictício','role'=>'admin'];}
function mark(string $day):void{global $folder;file_put_contents($folder.'/day',$day);}
function account(int $client,string $month):?array{global $pdo;$s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence=?');$s->execute([$client,$month]);return $s->fetch()?:null;}
function snapshot():array{global $pdo;$out=[];foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)$out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1,2')->fetchAll()));return $out;}
function history():array{global $pdo;return $pdo->query("SELECT * FROM receivables WHERE competence<='2026-11' ORDER BY id")->fetchAll();}
function html(string $body):DOMXPath{$dom=new DOMDocument();@$dom->loadHTML($body);return new DOMXPath($dom);}
function button(DOMXPath $xp,int $month):?DOMNode{return $xp->query('//button[contains(@class,"competence-button") and @value="'.$month.'"]')->item(0);}
function color(DOMXPath $xp,int $month):string{$b=button($xp,$month);return $b&&str_contains($b->getAttribute('class'),'competence-settled')?'green':'tomato';}
function http(string $path,string $role='admin',?array $post=null):array{
    global $port,$cookies;$headers='Cookie: '.$cookies[$role]."\r\n";if($post!==null)$headers.="Content-Type: application/x-www-form-urlencoded\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>$headers,'content'=>$post===null?'':http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]);
    $body=file_get_contents('http://127.0.0.1:'.$port.'/'.$path,false,$ctx);preg_match('/^HTTP\/\S+\s+(\d+)/',$http_response_header[0]??'',$m);$location='';foreach($http_response_header??[] as $header)if(str_starts_with(strtolower($header),'location:'))$location=trim(substr($header,9));return ['status'=>(int)($m[1]??0),'body'=>(string)$body,'location'=>$location];
}
function ticket(int $id,int $client,string $month,string $amount):void{
    global $pdo;$r=account($client,$month);$s=$pdo->prepare("INSERT INTO tickets(id,ticket_number,client_id,occurred_at,request_text,service_type,status,service_charged,service_amount) VALUES(?,?,?,?,?,'remoto','fechado',1,?)");$s->execute([$id,'FICTICIO-'.$id,$client,$month.'-10','Teste isolado',$amount]);
    $s=$pdo->prepare("INSERT INTO billing_cycle_tickets(ticket_id,client_id,competence,status_event_id,source,recorded_at_utc) VALUES(?,?,?,NULL,'legado',UTC_TIMESTAMP())");$s->execute([$id,$client,$month]);
    $s=$pdo->prepare("INSERT INTO ticket_billing_installments(ticket_id,charge_type,installment_number,installment_count,due_date,amount,receivable_id) VALUES(?,'servico',1,1,?,?,?)");$s->execute([$id,$month.'-20',$amount,$r['id']??null]);
}
function post(int $client,string $action,array $extra=[],string $group='all',string $month='2026-12'):array{
    $r=account($client,$month);return http('receivables.php','financeiro',array_replace(['csrf'=>'competence-test','action'=>$action,'receivable_id'=>(string)$r['id'],'return_year'=>substr($month,0,4),'return_month'=>(string)(int)substr($month,5,2),'return_client_id'=>(string)$client,'return_group'=>$group,'payment_date'=>$month.'-01','discount_date'=>$month.'-01','payment_method'=>'pix','reference_text'=>'Teste isolado','reversal_reason'=>'Teste isolado'],$extra));
}
try{
    mark('2026-10-27');$pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec(file_get_contents(__DIR__.'/fixtures/purchase-integration-base.sql'));
    foreach(['20261105_purchase_payables.sql','20261105_payable_payments.sql','20261109_material_invoices.sql','20261118_ticket_financial_locks.sql','20261118_material_cost_origins.sql','20261118_ticket_status_events.sql','20261119_contract_billing.sql','20261123_billing_cycles.sql','20261127_financial_closure.sql'] as $file)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/'.$file));
    $pdo->exec("INSERT INTO users(id,name,email,password_hash,role) VALUES(1,'Admin fictício','admin@example.test','x','admin'),(2,'Financeiro fictício','financeiro@example.test','x','financeiro'),(3,'Técnico fictício','tecnico@example.test','x','tecnico');
    INSERT INTO clients(id,name,address,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES
    (1,'Contrato20 fictício','Rua teste','ativo',1,20,120,35),(2,'Bruno fictício','Rua teste','ativo',0,20,0,0),
    (3,'Contrato10 fictício','Rua teste','ativo',1,10,50,10),(4,'Zero inativo fictício','Rua teste','inativo',0,20,0,0),(5,'Origem fictícia','Rua teste','ativo',0,20,0,0);
    INSERT INTO contract_billing_states(client_id,first_competence,last_competence,last_monthly_fee,observed_month,observed_at_utc) SELECT id,NULL,NULL,0,'2026-10',UTC_TIMESTAMP() FROM clients;
    INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,services_amount,total_amount,paid_amount,status) VALUES
    (1,4,'2026-07','2026-06-29','2026-07-28','2026-07-28',0,0,0,0,'pago'),
    (2,4,'2026-08','2026-07-29','2026-08-28','2026-08-28',0,100,100,0,'pendente'),
    (3,1,'2026-09','2026-08-16','2026-09-15','2026-09-20',120,0,120,120,'pago'),
    (11,1,'2026-10','2026-09-16','2026-10-15','2026-10-20',120,0,120,120,'pago'),
    (13,3,'2026-10','2026-09-06','2026-10-05','2026-10-10',50,0,50,50,'pago'),
    (15,5,'2026-10','2026-09-29','2026-10-28','2026-10-28',0,20,20,0,'pendente'),
    (21,1,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,0,120,120,'pago'),
    (22,2,'2026-11','2026-10-29','2026-11-28','2026-11-13',0,50,50,50,'pago'),
    (23,3,'2026-11','2026-10-06','2026-11-05','2026-11-10',50,0,50,50,'pago'),
    (31,1,'2026-12','2026-11-16','2026-12-15','2026-12-20',120,10,130,0,'pendente'),
    (41,1,'2027-01','2026-12-16','2027-01-15','2027-01-20',120,0,120,0,'pendente'),
    (43,3,'2027-01','2026-12-06','2027-01-05','2027-01-10',50,0,50,50,'pago');
    INSERT INTO payments(receivable_id,payment_date,amount,payment_method) VALUES(3,'2026-09-20',120,'pix'),(11,'2026-10-20',120,'pix'),(13,'2026-10-10',50,'pix'),(21,'2026-11-20',120,'pix'),(22,'2026-11-13',50,'pix'),(23,'2026-11-10',50,'pix'),(43,'2027-01-10',50,'pix');
    INSERT INTO billing_cycle_accounts(receivable_id,initial_cycle_start,initial_cycle_end,initial_due_date,due_origin,recorded_at_utc) SELECT id,cycle_start,cycle_end,due_date,'legado',UTC_TIMESTAMP() FROM receivables;
    INSERT INTO contract_billing_accounts(receivable_id,has_contract,monthly_fee,monthly_locked,extra_visit_fee,observed_at_utc) SELECT r.id,c.has_contract,r.monthly_fee,IF(r.paid_amount>=r.total_amount AND r.total_amount>0,1,0),c.extra_visit_fee,UTC_TIMESTAMP() FROM receivables r JOIN clients c ON c.id=r.client_id;");
    ticket(115,5,'2026-10','20');ticket(122,2,'2026-11','50');ticket(131,1,'2026-12','10');ticket(135,5,'2026-12','30');
    $owned=finance_gate_enter($pdo);$pdo->beginTransaction();try{financial_closure_initialize($pdo);$pdo->commit();}finally{if($pdo->inTransaction())$pdo->rollBack();finance_gate_leave($pdo,$owned);}
    mark('2026-11-30');financial_closure_run($pdo);$r=account(5,'2026-11');$pdo->exec("INSERT INTO payments(receivable_id,payment_date,amount,payment_method) VALUES(".(int)$r['id'].",'2026-11-20',20,'pix')");$pdo->exec("UPDATE receivables SET paid_amount=20,status='pago' WHERE id=".(int)$r['id']);
    foreach(['source/src','source/public/assets/js','source/public/assets/css','source/config','sessions'] as $dir)mkdir($folder.'/'.$dir,0700,true);
    foreach(['src','public'] as $dir)foreach(glob(dirname(__DIR__).'/'.$dir.'/*.php') as $file)copy($file,$folder.'/source/'.$dir.'/'.basename($file));copy($helper.'/ticket_monthly_lock.php',$folder.'/source/src/ticket_monthly_lock.php');
    foreach(['js','css'] as $dir)foreach(glob(dirname(__DIR__).'/public/assets/'.$dir.'/*') as $file)if(is_file($file))copy($file,$folder.'/source/public/assets/'.$dir.'/'.basename($file));
    file_put_contents($folder.'/source/config/config.php','<?php return '.var_export(['app_name'=>'Competências fictícias','base_url'=>'','db'=>['host'=>'127.0.0.1','port'=>13308,'name'=>$database,'charset'=>'utf8mb4','user'=>'root','pass'=>'']],true).';');
    session_save_path($folder.'/sessions');$cookies=[];foreach(['admin','financeiro','tecnico'] as $i=>$role){session_id('competence'.bin2hex(random_bytes(12)));session_start();$_SESSION=['user'=>['id'=>$i+1,'name'=>'Pessoa fictícia','role'=>$role],'csrf'=>'competence-test'];$cookies[$role]='PHPSESSID='.session_id();session_write_close();}
    $sock=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr($address,':'),1);$env=getenv();$env['HELPDESK_FINANCIAL_SESSIONS']=$folder.'/sessions';
    $http=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$folder.'/source/public',__DIR__.'/purchase-payables-mysql-router.php'],[0=>['pipe','r'],1=>['file',$folder.'/http.log','a'],2=>['file',$folder.'/http.log','a']],$pipes,null,$env,['bypass_shell'=>true]);fclose($pipes[0]);usleep(300000);
    require __DIR__.'/receivable-competence-cases.php';
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)foreach($pdo->query('CHECK TABLE `'.$table.'`') as $row)check(!in_array($row['Msg_type'],['error','warning'],true),'Integridade '.$table);
    check(!preg_match('/PHP (Warning|Fatal error|Parse error)/',file_get_contents($folder.'/http.log')),'HTTP sem warnings ou fatais');
    $report=['checks'=>$checks,'failures'=>$failures,'scope'=>'Somente dados fictícios MariaDB13308; filtros de competência, cores globais, histórico, retorno de operações, perfis e preservação'];file_put_contents($folder.'/resultado-competencia.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
    if(in_array('--serve',$argv,true)){echo json_encode(['preview_url'=>'http://127.0.0.1:'.$port.'/__test_login','receivables_url'=>'http://127.0.0.1:'.$port.'/receivables.php','stop_file'=>$folder.'/stop','scope'=>'Somente dados fictícios']).PHP_EOL;flush();$deadline=time()+300;while(!file_exists($folder.'/stop')&&time()<$deadline)usleep(100000);}
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($http)){proc_terminate($http);proc_close($http);}$pdo->exec('SHUTDOWN');}
exit($failures?1:0);
