<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
date_default_timezone_set('America/Sao_Paulo');
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');if(!$folder||!is_dir($folder))exit(1);
$helper=$folder.'/helpers';
if(!is_dir($helper)){
    mkdir($helper);foreach(['ticket_finance.php','ticket_monthly_lock.php','ticket_status.php','contract_billing.php','billing_cycles.php','financial_closure.php','receivable_calculator.php'] as $file)copy(dirname(__DIR__).'/src/'.$file,$helper.'/'.$file);
    $text=file_get_contents($helper.'/ticket_monthly_lock.php');$text=str_replace("return new DateTimeImmutable('today');","return new DateTimeImmutable(trim(file_get_contents(".var_export($folder.'/day',true).")));",$text,$count);if($count!==1)exit(1);file_put_contents($helper.'/ticket_monthly_lock.php',$text);
}
require $helper.'/financial_closure.php';require $helper.'/receivable_calculator.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=13308;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$database='closure_test';$checks=0;$failures=[];$http=null;
function check(bool $ok,string $label):void{global $checks,$failures;$checks++;if(!$ok)$failures[]=$label;}
function auth_user():?array{return ['id'=>1,'name'=>'Admin ficticio','role'=>'admin'];}
function account(int $client,string $month):?array{global $pdo;$s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence=?');$s->execute([$client,$month]);return $s->fetch()?:null;}
function mark(string $day):void{global $folder;file_put_contents($folder.'/day',$day);}
function projected(string $month):void{global $pdo;$owned=finance_gate_enter($pdo);try{recalculate_cycle_current($pdo,(new DateTimeImmutable($month.'-01'))->modify('-1 month')->format('Y-m-16'),$month.'-15');}finally{finance_gate_leave($pdo,$owned);}}
function pay(int $client,string $month,string $amount):void{global $pdo;$r=account($client,$month);$s=$pdo->prepare("INSERT INTO payments(receivable_id,payment_date,amount,payment_method) VALUES(?,?,?,'pix')");$s->execute([$r['id'],$month.'-20',$amount]);$s=$pdo->prepare('UPDATE receivables SET paid_amount=paid_amount+? WHERE id=?');$s->execute([$amount,$r['id']]);}
function ticket(int $id,int $client,string $month,string $amount,string $status='fechado'):void{
    global $pdo;$s=$pdo->prepare("INSERT INTO tickets(id,ticket_number,client_id,occurred_at,request_text,service_type,status,service_charged,service_amount) VALUES(?,?,?,?,?,'remoto',?,1,?)");$s->execute([$id,'FICTICIO-'.$id,$client,$month.'-10','Teste isolado',$status,$amount]);
    $s=$pdo->prepare("INSERT INTO billing_cycle_tickets(ticket_id,client_id,competence,status_event_id,source,recorded_at_utc) VALUES(?,?,?,NULL,'legado',UTC_TIMESTAMP())");$s->execute([$id,$client,$month]);
    $s=$pdo->prepare("INSERT INTO ticket_billing_installments(ticket_id,charge_type,installment_number,installment_count,due_date,amount,receivable_id) VALUES(?,'servico',1,1,?,?,?)");$r=account($client,$month);$s->execute([$id,$month.'-20',$amount,$r['id']??null]);
}
function balances():array{global $pdo;return $pdo->query('SELECT id,total_amount,paid_amount,previous_balance FROM receivables ORDER BY id')->fetchAll();}
function http(string $path,string $role='admin',?array $post=null):array{
    global $port,$cookies;$headers='Cookie: '.$cookies[$role]."\r\n";if($post!==null)$headers.="Content-Type: application/x-www-form-urlencoded\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>$headers,'content'=>$post===null?'':http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]);
    $body=file_get_contents('http://127.0.0.1:'.$port.'/'.$path,false,$ctx);preg_match('/^HTTP\/\S+\s+(\d+)/',$http_response_header[0]??'',$m);return ['status'=>(int)($m[1]??0),'body'=>(string)$body];
}
function allTables():array{global $pdo;$out=[];foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)$out[$table]=hash('sha256',serialize($pdo->query('SELECT * FROM `'.$table.'` ORDER BY 1,2')->fetchAll()));return $out;}
if(in_array('--worker',$argv,true)){$pdo->exec('USE '.$database);financial_closure_run($pdo);exit;}
try{
    mark('2026-11-27');$pdo->exec('CREATE DATABASE '.$database);$pdo->exec('USE '.$database);$pdo->exec(file_get_contents(__DIR__.'/fixtures/purchase-integration-base.sql'));
    foreach(['20261105_purchase_payables.sql','20261105_payable_payments.sql','20261109_material_invoices.sql','20261118_ticket_financial_locks.sql','20261118_material_cost_origins.sql','20261118_ticket_status_events.sql','20261119_contract_billing.sql','20261123_billing_cycles.sql','20261127_financial_closure.sql'] as $file)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/'.$file));
    $pdo->exec("INSERT INTO users(id,name,email,password_hash,role) VALUES(1,'Admin ficticio','admin@example.test','x','admin'),(2,'Financeiro ficticio','financeiro@example.test','x','financeiro'),(3,'Tecnico ficticio','tecnico@example.test','x','tecnico');
    INSERT INTO clients(id,name,address,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES
    (1,'Origem ficticia','Rua teste','ativo',0,20,0,0),(2,'Contrato pago ficticio','Rua teste','ativo',1,20,120,35),
    (3,'Destino pago ficticio','Rua teste','ativo',0,20,0,0),(4,'Inativo ficticio','Rua teste','inativo',0,20,0,0),
    (5,'Contrato ativo ficticio','Rua teste','ativo',1,10,50,10),(6,'Desconto ficticio','Rua teste','ativo',0,20,0,0),(7,'Aberto ficticio','Rua teste','ativo',0,20,0,0);
    INSERT INTO contract_billing_states(client_id,first_competence,last_competence,last_monthly_fee,observed_month,observed_at_utc) SELECT id,NULL,IF(id=4,'2026-11',NULL),0,'2026-11',UTC_TIMESTAMP() FROM clients;
    INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,services_amount,previous_balance,discount_amount,total_amount,paid_amount,status) VALUES
    (1,1,'2026-08','2026-07-16','2026-08-15','2026-08-20',40,60,0,0,100,0,'pendente'),
    (2,1,'2026-09','2026-08-16','2026-09-15','2026-09-20',0,0,60,0,60,60,'pago'),
    (3,2,'2026-10','2026-09-16','2026-10-15','2026-10-20',120,0,0,0,120,120,'pago'),
    (11,1,'2026-11','2026-10-29','2026-11-28','2026-11-28',0,100,0,0,100,0,'pendente'),
    (12,2,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,0,0,0,120,120,'pago'),
    (13,3,'2026-11','2026-10-29','2026-11-28','2026-11-28',0,100,0,0,100,0,'pendente'),
    (14,4,'2026-11','2026-10-29','2026-11-28','2026-11-28',0,300,0,0,300,0,'pendente'),
    (15,5,'2026-11','2026-10-06','2026-11-05','2026-11-10',50,0,0,0,50,0,'pendente'),
    (16,6,'2026-11','2026-10-29','2026-11-28','2026-11-28',0,100,0,100,0,0,'pago'),
    (23,3,'2026-12','2026-11-29','2026-12-28','2026-12-28',0,300,0,0,300,300,'pago');
    INSERT INTO payments(receivable_id,payment_date,amount,payment_method) VALUES(2,'2026-09-20',60,'pix'),(3,'2026-10-20',120,'pix'),(12,'2026-11-20',120,'pix'),(23,'2026-12-20',300,'pix');
    INSERT INTO discounts(client_id,receivable_id,discount_date,amount,reference_text,consumed_at) VALUES(6,16,'2026-11-20',100,'Desconto ficticio',NOW());
    INSERT INTO billing_cycle_accounts(receivable_id,initial_cycle_start,initial_cycle_end,initial_due_date,due_origin,recorded_at_utc) SELECT id,cycle_start,cycle_end,due_date,'legado',UTC_TIMESTAMP() FROM receivables;
    INSERT INTO contract_billing_accounts(receivable_id,has_contract,monthly_fee,monthly_locked,extra_visit_fee,observed_at_utc) SELECT r.id,c.has_contract,r.monthly_fee,IF(r.paid_amount>=r.total_amount AND r.total_amount>0,1,0),c.extra_visit_fee,UTC_TIMESTAMP() FROM receivables r JOIN clients c ON c.id=r.client_id;");
    foreach([[101,1,'2026-11','100'],[103,3,'2026-11','100'],[104,4,'2026-11','300'],[106,6,'2026-11','100'],[123,3,'2026-12','300']] as $t)ticket(...$t);
    ticket(107,7,'2026-11','100','aberto');
    $pdo->exec('UPDATE receivables SET previous_balance=0.01,total_amount=100.01 WHERE id=11');
    $owned=finance_gate_enter($pdo);$pdo->beginTransaction();try{financial_closure_initialize($pdo);check(false,'Recusar saldo inicial sem origem');}catch(RuntimeException){check(true,'Saldo vivo sem origem impede ativação');}finally{$pdo->rollBack();finance_gate_leave($pdo,$owned);}
    check((int)$pdo->query('SELECT COUNT(*) FROM financial_closures')->fetchColumn()===0,'Ativação recusada não deixa fechamento parcial');$pdo->exec('UPDATE receivables SET previous_balance=0,total_amount=100 WHERE id=11');
    $activation=$folder.'/activation';mkdir($activation);$tool=dirname(__DIR__).'/tools/financial-closure-migration.php';
    $start=static function(string $mode)use($tool,$activation){$p=proc_open([PHP_BINARY,$tool,$mode,$activation,'--test'],[0=>['pipe','r'],1=>['file',$activation.'/'.$mode.'-out.log','a'],2=>['file',$activation.'/'.$mode.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true]);fclose($pipes[0]);return $p;};
    $p=$start('antes');if(proc_close($p)!==0)throw new RuntimeException('Baseline de implantação falhou.');$p=$start('preparar');for($i=0;$i<100&&!file_exists($activation.'/activation-ready');$i++)usleep(100000);if(!file_exists($activation.'/activation-ready'))throw new RuntimeException('Ativação não ficou pronta.');
    $probe=new PDO('mysql:host=127.0.0.1;port=13308;dbname='.$database,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$s=$probe->prepare('SELECT GET_LOCK(?,0)');$s->execute(['helpdesk_finance_'.sha1($database)]);check((int)$s->fetchColumn()===0,'Implantação coordena escritores financeiros');
    file_put_contents($activation.'/activate','ready');if(proc_close($p)!==0)throw new RuntimeException('Ativação falhou.');$p=$start('depois');if(proc_close($p)!==0)throw new RuntimeException('Conferência de preservação falhou.');$preserved=json_decode(file_get_contents($activation.'/preservacao.json'),true);check($preserved['all_business_values_dates_installments_and_schema_unchanged'],'Implantação preserva valores/datas/parcelas/schema das36 tabelas');
    check(financial_closure_active($pdo),'Ativação explícita');check(account(1,'2026-08')['closed_at']===null,'Agosto preservado sem encerramento retroativo inventado');check(account(1,'2026-09')['closed_at']!==null,'Legado quitado formalizado sem mudar valores');check((int)$pdo->query('SELECT COUNT(*) FROM financial_closures')->fetchColumn()===2,'Baseline somente setembro em diante');
    $before=balances();financial_closure_run($pdo);check(balances()===$before,'Não fechar novembro antes de dezembro');
    $august=account(1,'2026-08');mark('2026-12-05');financial_closure_run($pdo);
    check(account(1,'2026-11')['closed_at']!==null,'Execução tardia encerra novembro');check($pdo->query('SELECT effective_on FROM financial_closures WHERE receivable_id=11')->fetchColumn()==='2026-12-01','Efeito desde dia1');
    check(account(1,'2026-12')['previous_balance']==='100.00','Saldo remanescente transportado');check(financial_closure_origins($pdo,(int)account(1,'2026-12')['id'])===['2026-11'],'Origem identificada');
    check(account(3,'2026-12')['total_amount']==='400.00'&&account(3,'2026-12')['paid_amount']==='300.00','Destino quitado ganha nova dívida sem mudar recebimento');check(finance_ticket_locked($pdo,123),'Chamado quitado anterior permanece protegido');
    check(account(4,'2026-12')['total_amount']==='300.00'&&account(4,'2026-12')['monthly_fee']==='0.00','Inativo transporta dívida sem mensalidade');
    check(account(5,'2026-12')['total_amount']==='100.00','Mensalidade atual mais saldo anterior');
    check((int)$pdo->query('SELECT COUNT(*) FROM financial_closures WHERE receivable_id=16 AND carried_amount=0')->fetchColumn()===1,'Desconto integral não transporta dívida');check(account(7,'2026-11')===null,'Aberto não gera receita');check(account(1,'2026-08')===$august,'Agosto não é recobrado nem alterado');
    $before=balances();$count=(int)$pdo->query('SELECT COUNT(*) FROM financial_closures')->fetchColumn();financial_closure_run($pdo);check(balances()===$before&&(int)$pdo->query('SELECT COUNT(*) FROM financial_closures')->fetchColumn()===$count,'Repetição não duplica transporte');
    foreach(['pay','discount','reversal'] as $operation){try{finance_assert_open(account(1,'2026-11'));check(false,'Bloqueio '.$operation);}catch(RuntimeException){check(true,'Origem encerrada impede '.$operation);}}
    ticket(201,1,'2026-12','200');projected('2026-12');pay(1,'2026-12','50');ticket(301,1,'2027-01','300');
    mark('2027-01-05');
    $pdo->exec("CREATE TRIGGER fail_carry BEFORE INSERT ON financial_carry_origins FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='falha sintetica'");
    try{financial_closure_run($pdo);check(false,'Falha artificial deveria interromper');}catch(Throwable){check(true,'Falha interrompe fechamento');}
    check($pdo->query('SELECT last_closed_competence FROM financial_closure_state')->fetchColumn()==='2026-11','Checkpoint não avança após falha');check(account(1,'2026-12')['closed_at']===null,'Origem não fica parcialmente encerrada');check((int)$pdo->query("SELECT COUNT(*) FROM financial_closures f JOIN receivables r ON r.id=f.receivable_id WHERE r.competence='2026-12'")->fetchColumn()===0,'Nenhum transporte parcial permanece');$pdo->exec('DROP TRIGGER fail_carry');
    $workers=[];for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['file',$folder.'/worker-'.$i.'.log','a'],2=>['file',$folder.'/worker-'.$i.'-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true]);fclose($pipes[0]);$workers[]=$p;}foreach($workers as $p)check(proc_close($p)===0,'Concorrência serializada');
    check(account(1,'2027-01')['previous_balance']==='250.00'&&account(1,'2027-01')['total_amount']==='550.00','Parcial abate agregado e transporta somente restante');check(financial_closure_origins($pdo,(int)account(1,'2027-01')['id'])===['2026-11','2026-12'],'Múltiplas origens históricas sem rateio');check(account(4,'2027-01')['total_amount']==='300.00','Inativo mantém dívida no segundo transporte');
    mark('2027-03-05');financial_closure_run($pdo);check(account(4,'2027-03')['total_amount']==='300.00','Vários meses desligado não multiplicam dívida');check(account(5,'2027-03')['total_amount']==='250.00','Meses ativos sem acesso cobram mensalidade uma vez cada');check($pdo->query('SELECT last_closed_competence FROM financial_closure_state')->fetchColumn()==='2027-02','Processa todos os meses em sequência');
    foreach(['source/src','source/public/assets/js','source/public/assets/css','source/config','sessions'] as $dir)mkdir($folder.'/'.$dir,0700,true);
    foreach(['src','public'] as $dir)foreach(glob(dirname(__DIR__).'/'.$dir.'/*.php') as $file)copy($file,$folder.'/source/'.$dir.'/'.basename($file));copy($helper.'/ticket_monthly_lock.php',$folder.'/source/src/ticket_monthly_lock.php');
    foreach(['js','css'] as $dir)foreach(glob(dirname(__DIR__).'/public/assets/'.$dir.'/*') as $file)if(is_file($file))copy($file,$folder.'/source/public/assets/'.$dir.'/'.basename($file));
    file_put_contents($folder.'/source/config/config.php','<?php return '.var_export(['app_name'=>'Fechamento ficticio','base_url'=>'','db'=>['host'=>'127.0.0.1','port'=>13308,'name'=>$database,'charset'=>'utf8mb4','user'=>'root','pass'=>'']],true).';');
    session_save_path($folder.'/sessions');$cookies=[];foreach(['admin','financeiro','tecnico'] as $i=>$role){session_id('closure'.bin2hex(random_bytes(12)));session_start();$_SESSION=['user'=>['id'=>$i+1,'name'=>'Pessoa ficticia','role'=>$role],'csrf'=>'closure-test'];$cookies[$role]='PHPSESSID='.session_id();session_write_close();}
    $sock=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr($address,':'),1);$env=getenv();$env['HELPDESK_FINANCIAL_SESSIONS']=$folder.'/sessions';
    $http=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$folder.'/source/public',__DIR__.'/purchase-payables-mysql-router.php'],[0=>['pipe','r'],1=>['file',$folder.'/http.log','a'],2=>['file',$folder.'/http.log','a']],$pipes,null,$env,['bypass_shell'=>true]);fclose($pipes[0]);usleep(300000);
    $id=(int)account(1,'2027-03')['id'];foreach(['admin','financeiro'] as $role){foreach(['receivable_report.php','receivable_report_wa.php'] as $page){$result=http($page.'?id='.$id,$role);check($result['status']===200,'Relatório autorizado '.$role.'/'.$page);check(str_contains($result['body'],'11/2026, 12/2026, 01/2027'),'Mesmas origens históricas no relatório '.$page);}}
    check(http('receivables.php','tecnico')['status']===403,'Técnico não ganha acesso ao financeiro');
    $r=account(1,'2027-03');pay(1,'2027-03',$r['total_amount']);mark('2027-04-01');
    check(http('tickets.php','tecnico')['status']===200,'Primeiro acesso do Técnico executa rotina automática sem ampliar permissões');
    check(account(1,'2027-04')===null||account(1,'2027-04')['previous_balance']==='0.00','Quitação interrompe transporte');
    foreach(['pay','add_discount','reverse_payment','reverse_discount'] as $action){$before=allTables();$post=['csrf'=>'closure-test','action'=>$action,'receivable_id'=>11,'amount'=>'1','payment_date'=>'2027-04-01','payment_method'=>'pix','discount_date'=>'2027-04-01','reference_text'=>'teste','payment_id'=>1,'discount_id'=>1,'reversal_reason'=>'teste'];$response=http('receivables.php','financeiro',$post);check($response['status']===302,'Ação histórica responde controladamente '.$action);check(allTables()===$before,'POST não altera conta fechada '.$action);}
    projected('2027-05');$pdo->exec("UPDATE clients SET due_day=20 WHERE id=5");mark('2027-05-01');check(http('tickets.php','tecnico')['status']===200,'Execução automática conserva perfil Técnico mesmo com alteração contratual');
    check((int)$pdo->query("SELECT COUNT(*) FROM billing_cycle_due_events WHERE new_due_date='2027-05-20' AND recorded_by IS NULL")->fetchColumn()===1,'Auditoria identifica sistema automático sem atribuir alteração financeira ao Técnico');
    $paidBefore=$pdo->query('SELECT SUM(amount) FROM payments WHERE reversed_at IS NULL')->fetchColumn();ticket(501,1,'2027-05','0.03');projected('2027-05');pay(1,'2027-05','0.01');mark('2027-06-01');financial_closure_run($pdo);check(account(1,'2027-06')['previous_balance']==='0.02','Centavos preservados no transporte e recálculo');projected('2027-06');check(account(1,'2027-06')['total_amount']==='0.02','Recálculo não multiplica centavos nem saldo');
    check($pdo->query('SELECT SUM(amount) FROM payments WHERE reversed_at IS NULL')->fetchColumn()===(string)number_format((float)$paidBefore+0.01,2,'.',''),'Transporte não cria recebimento fictício');
    $post=['csrf'=>'closure-test','id'=>'0','client_id'=>'1','occurred_at'=>'2027-06-01','complainant'=>'Pessoa ficticia','request_text'=>'Novo serviço ficticio','service_type'=>'remoto','status'=>'fechado','status_effective_date'=>'2027-06-10','service_charged'=>'1','service_amount'=>'100','service_description'=>'Teste','materials'=>[]];
    $before=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();check(http('tickets.php','tecnico',$post)['status']===302,'Técnico cria chamado no mês com saldo anterior');$id=(int)$pdo->query('SELECT MAX(id) FROM tickets')->fetchColumn();check($id>$before&&account(1,'2027-06')['total_amount']==='100.02','Nova cobrança soma ao saldo transportado sem duplicá-lo');
    $payment=['csrf'=>'closure-test','action'=>'pay','receivable_id'=>account(1,'2027-06')['id'],'amount'=>'50','payment_date'=>'2027-06-01','payment_method'=>'pix'];check(http('receivables.php','financeiro',$payment)['status']===302,'Financeiro registra recebimento agregado');check(account(1,'2027-06')['paid_amount']==='50.00','Pagamento parcial gravado na competência aberta');
    $post['id']=(string)$id;$post['service_amount']='0';unset($post['service_charged']);$snapshot=allTables();http('tickets.php','tecnico',$post);check(allTables()===$snapshot,'Redução abaixo do recebido com saldo anterior é recusada atomicamente');
    $post['service_amount']='49.98';$post['service_charged']='1';http('tickets.php','tecnico',$post);check(account(1,'2027-06')['total_amount']==='50.00'&&finance_ticket_locked($pdo,$id),'Redução elegível quita e bloqueia também com saldo anterior');
    $post['status']='aberto';http('tickets.php','tecnico',$post);check($pdo->query('SELECT status FROM tickets WHERE id='.$id)->fetchColumn()==='fechado','Quitação impede reabrir chamado');
    $july=$post;$july['id']='0';$july['status']='fechado';$july['status_effective_date']='2027-07-10';$july['service_amount']='10';http('tickets.php','tecnico',$july);projected('2027-07');check(account(1,'2027-07')['previous_balance']==='0.00','Consulta futura não antecipa transporte antes do dia1');
    $bad=$pdo->query('SELECT receivable_id,snapshot_json,snapshot_sha256 FROM financial_closures')->fetchAll();$valid=true;foreach($bad as $row)$valid=$valid&&hash('sha256',$row['snapshot_json'])===$row['snapshot_sha256'];check($valid,'Snapshots íntegros e auditáveis');
    check((int)$pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn()===0,'Fechamento não cria movimentação de estoque');check((int)$pdo->query('SELECT COUNT(*) FROM material_cost_allocations')->fetchColumn()===0,'Fechamento não cria custo fictício');
    check(!preg_match('/PHP (Warning|Fatal error|Parse error)/',file_get_contents($folder.'/http.log')),'HTTP sem warnings ou fatais');
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table)foreach($pdo->query('CHECK TABLE `'.$table.'`') as $row)check(!in_array($row['Msg_type'],['error','warning'],true),'Integridade '.$table);
    $dump=$folder.'/synthetic.sql';$p=proc_open(['C:/xampp/mysql/bin/mysqldump.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--single-transaction','--hex-blob','--result-file='.$dump,$database],[0=>['pipe','r'],1=>['file',$folder.'/dump-out.log','a'],2=>['file',$folder.'/dump-err.log','a']],$pipes);fclose($pipes[0]);if(proc_close($p)!==0)throw new RuntimeException('Backup fictício falhou.');
    $before=allTables();$pdo->exec('CREATE DATABASE closure_restored');$p=proc_open(['C:/xampp/mysql/bin/mysql.exe','--no-defaults','--host=127.0.0.1','--port=13308','--user=root','--database=closure_restored'],[0=>['file',$dump,'r'],1=>['file',$folder.'/restore-out.log','a'],2=>['file',$folder.'/restore-err.log','a']],$pipes);if(proc_close($p)!==0)throw new RuntimeException('Restauração fictícia falhou.');$pdo->exec('USE closure_restored');check(allTables()===$before,'Restauração preserva dados e fechamento das40 tabelas');$pdo->exec('USE '.$database);
    $report=['checks'=>$checks,'failures'=>$failures,'scope'=>'MariaDB isolado 13308; dados fictícios; legado, parcial, inativo, atraso, concorrência, rollback, quitação, HTTP, perfis, centavos, restauração'];file_put_contents($folder.'/resultado-fechamento.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($http)){proc_terminate($http);proc_close($http);}$pdo->exec('SHUTDOWN');}
exit($failures?1:0);
