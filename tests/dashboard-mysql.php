<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
date_default_timezone_set('America/Sao_Paulo');
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');if(!$folder||!is_dir($folder))exit(1);
$helper=$folder.'/helpers';mkdir($helper);
foreach(['ticket_finance.php','ticket_monthly_lock.php','ticket_status.php','contract_billing.php','billing_cycles.php','dashboard_metrics.php'] as $file)copy(dirname(__DIR__).'/src/'.$file,$helper.'/'.$file);
$clock=file_get_contents($helper.'/ticket_monthly_lock.php');$clock=str_replace("return new DateTimeImmutable('today');","return new DateTimeImmutable('2026-12-02');",$clock,$count);if($count!==1)exit(1);file_put_contents($helper.'/ticket_monthly_lock.php',$clock);require $helper.'/dashboard_metrics.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=13308;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$database='dashboard_test';$checks=0;$failures=[];$http=null;
function check(bool $ok,string $label):void{global $checks,$failures;$checks++;if(!$ok)$failures[]=$label;}
function snapshot():array{global $pdo;$out=[];foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)$out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1,2')->fetchAll()));return $out;}
function page(string $path='dashboard.php',string $role='admin'):array{
    global $port,$cookies;$ctx=stream_context_create(['http'=>['header'=>'Cookie: '.$cookies[$role]."\r\n",'ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]);
    $body=file_get_contents('http://127.0.0.1:'.$port.'/'.$path,false,$ctx);preg_match('/^HTTP\/\S+\s+(\d+)/',$http_response_header[0]??'',$m);return ['status'=>(int)($m[1]??0),'body'=>(string)$body];
}
function dom(string $body):DOMXPath{$d=new DOMDocument();@$d->loadHTML($body);return new DOMXPath($d);}
try{
    $pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec(file_get_contents(__DIR__.'/fixtures/purchase-integration-base.sql'));
    foreach(['20261105_purchase_payables.sql','20261105_payable_payments.sql','20261109_material_invoices.sql','20261118_ticket_financial_locks.sql','20261118_material_cost_origins.sql','20261118_ticket_status_events.sql','20261119_contract_billing.sql','20261123_billing_cycles.sql','20261127_financial_closure.sql'] as $file)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/'.$file));
    $pdo->exec("INSERT INTO users(id,name,email,password_hash,role) VALUES(1,'Admin fictício','admin@example.test','x','admin'),(2,'Financeiro fictício','financeiro@example.test','x','financeiro'),(3,'Técnico fictício','tecnico@example.test','x','tecnico');
    INSERT INTO clients(id,name,address,status,has_contract,due_day,monthly_fee,extra_visit_fee,deleted_at) VALUES
    (1,'Alfa fictício','Rua teste','ativo',1,20,120,35,NULL),(2,'Beta fictício','Rua teste','inativo',1,10,50,10,NULL),
    (3,'Gama fictício','Rua teste','ativo',0,20,0,0,NULL),(4,'Sem atendimento fictício','Rua teste','ativo',1,20,0,0,NULL),
    (5,'Cadastro excluído fictício','Rua teste','ativo',0,20,0,0,NOW()),(6,'Alfa fictício','Rua teste','ativo',1,20,0,0,NULL),
    (7,'Centavos A fictício','Rua teste','ativo',0,20,0,0,NULL),(8,'Centavos B fictício','Rua teste','ativo',0,20,0,0,NULL);
    INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,services_amount,materials_amount,previous_balance,discount_amount,advances_amount,total_amount,paid_amount,status) VALUES
    (1,1,'2026-11','2026-10-16','2026-11-15','2026-11-20',1000,0,0,0,0,0,1000,1000,'pago'),
    (2,2,'2027-01','2026-12-06','2027-01-05','2027-01-10',0,500,0,0,0,0,500,200,'parcial'),
    (3,1,'2026-12','2026-11-16','2026-12-15','2026-12-20',700,0,0,300,0,0,1000,500,'parcial'),
    (4,2,'2026-08','2026-07-06','2026-08-05','2026-08-10',0,300,0,0,0,0,300,300,'pago'),
    (5,3,'2026-12','2026-11-29','2026-12-28','2026-12-28',0,0,0,50,0,50,0,0,'pago'),
    (6,4,'2026-12','2026-11-29','2026-12-28','2026-12-28',0,100,0,0,100,0,0,0,'pago'),
    (7,6,'2026-12','2026-11-29','2026-12-28','2027-01-10',20,0,80,0,0,0,100,0,'pendente'),
    (8,7,'2026-12','2026-11-29','2026-12-28','2026-12-28',0,10.01,0,0,0,0,10.01,10.01,'pago'),
    (9,8,'2026-12','2026-11-29','2026-12-28','2026-12-28',0,20.02,0,0,0,0,20.02,20.02,'pago');
    INSERT INTO payments(id,receivable_id,payment_date,amount,payment_method,reversed_at) VALUES
    (1,1,'2026-12-02',1000,'pix',NULL),(2,2,'2026-12-01',200,'pix',NULL),(3,3,'2026-12-10',400,'pix',NULL),
    (4,3,'2026-11-29',100,'pix',NULL),(5,3,'2026-12-20',500,'pix',NOW()),(6,4,'2025-12-31',300,'pix',NULL),
    (8,8,'2026-12-31',10.01,'pix',NULL),(9,9,'2026-12-31',20.02,'pix',NULL);
    INSERT INTO payables(id,due_date,description,total_amount,installments,current_installment,installment_value,status,paid_at,configuration_pending) VALUES
    (1,'2026-12-20','Compra fictícia',500,1,1,500,'pendente','2026-11-30',0),
    (2,'2026-11-10','Parcelamento fictício',900,3,1,300,'pendente','2026-12-01',0),
    (3,'2026-12-01','Legado sem prova de pagamento',1200,1,1,1200,'pago','2026-12-01',0),
    (4,NULL,'A configurar fictício',400,1,1,400,'pendente',NULL,1),
    (5,'2027-01-10','Antecipação fictícia',300,1,1,300,'pago','2026-12-01',0),
    (6,'2026-12-20','Centavos fictícios',500,1,1,500,'pendente','2026-01-05',0);");
    $insert=$pdo->prepare("INSERT INTO payable_payments(id,payable_id,installment_number,amount,payment_date,payment_method,request_token,request_hash,created_by,reversed_at) VALUES(?,?,?,?,?,'pix',?,?,1,?)");
    foreach([[1,1,1,'200.00','2026-12-02',null],[2,1,1,'50.00','2026-11-30',null],[3,2,1,'300.00','2026-12-01',null],[4,2,1,'70.00','2026-12-05','2026-12-06 00:00:00'],[5,5,1,'300.00','2026-12-01',null],[6,6,1,'0.01','2026-12-01',null],[7,6,1,'0.02','2026-12-01',null],[8,6,1,'10.00','2026-01-05',null]] as $v)$insert->execute([$v[0],$v[1],$v[2],$v[3],$v[4],hash('sha256','token-'.$v[0]),hash('sha256','request-'.$v[0]),$v[5]]);
    $tickets=[[1,1,'remoto','fechado','2026-11-30','2026-12',null],[2,1,'presencial','fechado','2026-11-02','2026-12',null],[3,1,'presencial','solucionado','2026-12-02','2026-12',null],[4,1,'presencial','cancelado','2026-12-02','2026-12',null],[5,1,'remoto','aberto','2026-12-02','2026-12',null],[6,1,'remoto','pendente','2026-12-02','2026-12',null],[7,1,'presencial','fechado','2026-12-02','2026-12','2026-12-02 00:00:00'],[8,1,'remoto','fechado','2026-10-01','2026-11',null],[9,2,'presencial','fechado','2026-12-01','2027-01',null],[10,3,'presencial','fechado','2026-11-29','2026-12',null],[12,6,'remoto','fechado','2026-12-02','2026-12',null],[13,6,'remoto','aberto','2026-12-02','2026-12','2026-12-02 00:00:00']];
    foreach($tickets as [$id,$client,$type,$status,$opening,$competence,$deleted]){
        $s=$pdo->prepare('INSERT INTO tickets(id,ticket_number,client_id,occurred_at,request_text,service_type,status,deleted_at) VALUES(?,?,?,?,?,?,?,?)');$s->execute([$id,'FICTICIO-'.$id,$client,$opening,'Atendimento fictício',$type,$status,$deleted]);
        $s=$pdo->prepare("INSERT INTO billing_cycle_tickets(ticket_id,client_id,competence,status_event_id,source,recorded_at_utc) VALUES(?,?,?,NULL,'legado',UTC_TIMESTAMP())");$s->execute([$id,$client,$competence]);
    }
    foreach(['source/src','source/public/assets/js','source/public/assets/css','source/config','sessions'] as $dir)mkdir($folder.'/'.$dir,0700,true);
    foreach(['src','public'] as $dir)foreach(glob(dirname(__DIR__).'/'.$dir.'/*.php') as $file)copy($file,$folder.'/source/'.$dir.'/'.basename($file));copy($helper.'/ticket_monthly_lock.php',$folder.'/source/src/ticket_monthly_lock.php');
    foreach(['js','css'] as $dir)foreach(glob(dirname(__DIR__).'/public/assets/'.$dir.'/*') as $file)if(is_file($file))copy($file,$folder.'/source/public/assets/'.$dir.'/'.basename($file));
    file_put_contents($folder.'/source/config/config.php','<?php return '.var_export(['app_name'=>'Dashboard fictício','base_url'=>'','db'=>['host'=>'127.0.0.1','port'=>13308,'name'=>$database,'charset'=>'utf8mb4','user'=>'root','pass'=>'']],true).';');
    session_save_path($folder.'/sessions');$cookies=[];foreach(['admin','financeiro','tecnico'] as $i=>$role){session_id('dashboard'.bin2hex(random_bytes(12)));session_start();$_SESSION=['user'=>['id'=>$i+1,'name'=>'Pessoa fictícia','role'=>$role],'csrf'=>'dashboard-test'];$cookies[$role]='PHPSESSID='.session_id();session_write_close();}
    $sock=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr($address,':'),1);$env=getenv();$env['HELPDESK_FINANCIAL_SESSIONS']=$folder.'/sessions';
    $http=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$folder.'/source/public',__DIR__.'/purchase-payables-mysql-router.php'],[0=>['pipe','r'],1=>['file',$folder.'/http.log','a'],2=>['file',$folder.'/http.log','a']],$pipes,null,$env,['bypass_shell'=>true]);fclose($pipes[0]);usleep(300000);
    require __DIR__.'/dashboard-cases.php';
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)foreach($pdo->query('CHECK TABLE `'.$table.'`') as $r)check(!in_array($r['Msg_type'],['error','warning'],true),'Integridade '.$table);
    check(!preg_match('/PHP (Warning|Fatal error|Parse error)/',file_get_contents($folder.'/http.log')),'HTTP sem warnings ou fatais');
    $report=['checks'=>$checks,'failures'=>$failures,'scope'=>'Dashboard: caixa por data, despesas efetivas, competência prevista, histórico preservado, HTTP/perfis e centavos em base fictícia13308'];file_put_contents($folder.'/resultado-dashboard.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
    if(in_array('--serve',$argv,true)){echo json_encode(['preview_url'=>'http://127.0.0.1:'.$port.'/__test_login','dashboard_url'=>'http://127.0.0.1:'.$port.'/dashboard.php','stop_file'=>$folder.'/stop','scope'=>'Somente dados fictícios']).PHP_EOL;flush();$end=time()+300;while(!file_exists($folder.'/stop')&&time()<$end)usleep(100000);}
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($http)){proc_terminate($http);proc_close($http);}$pdo->exec('SHUTDOWN');}
exit($failures?1:0);
