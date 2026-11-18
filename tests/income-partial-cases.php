<?php
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
require_once dirname(__DIR__).'/src/ticket_finance.php';
$incomeOriginalCookies=$cookies;
foreach(['admin','financeiro','tecnico'] as $role){$id='incometest'.bin2hex(random_bytes(10));session_id($id);session_start();$_SESSION=['user'=>['id'=>1,'name'=>'Pessoa ficticia','role'=>$role],'csrf'=>'material-test-csrf'];session_write_close();$cookies[$role]='PHPSESSID='.$id;}
function incomeFixture(int $paid=400):array{
    global $pdo;static $number=0;$number++;
    $pdo->exec("INSERT INTO clients(name,status,has_contract,monthly_fee,extra_visit_fee,due_day) VALUES('Cliente parcial ficticio $number','ativo',0,0,0,20)");$client=(int)$pdo->lastInsertId();
    $s=$pdo->prepare("INSERT INTO receivables(client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,services_amount,materials_amount,total_amount,paid_amount,status) VALUES(?,'2026-10','2026-09-16','2026-10-15','2026-10-20',0,300,200,500,?,?)");$s->execute([$client,$paid,$paid===500?'pago':($paid>0?'parcial':'pendente')]);$account=(int)$pdo->lastInsertId();
    if($paid){$s=$pdo->prepare("INSERT INTO payments(receivable_id,payment_date,amount,payment_method) VALUES(?,'2026-10-11',?,'pix')");$s->execute([$account,$paid]);}
    $pdo->exec("INSERT INTO materials(description) VALUES('Peca parcial ficticia $number')");$material=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO stock_movements(material_id,movement_type,quantity,created_by) VALUES($material,'entrada',10,1)");$tickets=[];
    foreach([['servico',300],['materiais',100],['materiais',100]] as $index=>[$type,$amount]){
        $s=$pdo->prepare("INSERT INTO tickets(ticket_number,client_id,occurred_at,complainant,request_text,service_type,status,solution_text,service_charged,service_amount,materials_sold,created_by) VALUES(?,?,'2026-10-10 00:00:00','Pessoa ficticia','Teste parcial','remoto','fechado','Solucao',?,?,?,1)");$s->execute(['PARCIAL-'.$number.'-'.$index,$client,$type==='servico'?1:0,$type==='servico'?$amount:0,$type==='materiais'?1:0]);$ticket=(int)$pdo->lastInsertId();$tickets[]=$ticket;
        $s=$pdo->prepare("INSERT INTO ticket_billing_installments(ticket_id,charge_type,installment_number,installment_count,due_date,amount,receivable_id) VALUES(?,?,1,1,'2026-10-20',?,?)");$s->execute([$ticket,$type,$amount,$account]);
        if($type==='materiais'){$pdo->exec("INSERT INTO ticket_materials(ticket_id,material_id,description,quantity,unit_price) VALUES($ticket,$material,'Peca parcial ficticia',1,100); INSERT INTO stock_movements(material_id,movement_type,quantity,ticket_id,created_by) VALUES($material,'saida',1,$ticket,1)");}
    }
    return compact('client','account','material','tickets');
}
function incomeEdit(array $f,array $changes=[],string $role='admin'):array {
    return materialHttp('tickets.php',array_replace(['csrf'=>'material-test-csrf','id'=>(string)$f['tickets'][2],'client_id'=>(string)$f['client'],'occurred_at'=>'2026-10-10','complainant'=>'Pessoa ficticia','request_text'=>'Teste parcial','service_type'=>'remoto','status'=>'fechado','solution_text'=>'Solucao','service_amount'=>'0','materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'100']]],$changes),$role);
}
function incomeAction(array $f,string $action,array $changes=[]):array{
    return materialHttp('receivables.php',array_replace(['csrf'=>'material-test-csrf','action'=>$action,'receivable_id'=>(string)$f['account'],'amount'=>'100','payment_date'=>'2026-10-12','payment_method'=>'pix','discount_date'=>'2026-10-12','reference_text'=>'Desconto ficticio','reversal_reason'=>'Correcao ficticia','return_date_start'=>'2026-09-16','return_date_end'=>'2026-10-15'],$changes),'financeiro');
}
function incomeAccount(array $f):array {global $pdo;return $pdo->query('SELECT * FROM receivables WHERE id='.$f['account'])->fetch();}
function incomeSnapshot(array $f):string{global $pdo;$result=[];foreach(['tickets','ticket_materials','stock_movements','ticket_billing_installments','receivables','payments','discounts','ticket_financial_locks'] as $table)$result[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();return serialize($result);}
function incomeActiveLocks(array $f):int {global $pdo;return (int)$pdo->query('SELECT COUNT(*) FROM ticket_financial_locks WHERE receivable_id='.$f['account'].' AND released_at IS NULL')->fetchColumn();}

$f=incomeFixture();$before=incomeSnapshot($f);$scheduleBefore=$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id='.$f['tickets'][2])->fetchAll();$accountBefore=incomeAccount($f);$stockBefore=$pdo->query('SELECT * FROM stock_movements ORDER BY id')->fetchAll();$response=incomeEdit($f,[],'tecnico');
checkMaterial($response['status']===302&&incomeAccount($f)===$accountBefore&&incomeActiveLocks($f)===0&&$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id='.$f['tickets'][2])->fetchAll()===$scheduleBefore&&$pdo->query('SELECT * FROM stock_movements ORDER BY id')->fetchAll()===$stockBefore,'Pagamento parcial admite edicao inalterada sem criar trava ou mudar parcela');
$response=incomeEdit($f,['materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'90']]],'tecnico');$r=incomeAccount($f);
checkMaterial($response['status']===302&&(float)$r['total_amount']===490.0&&(float)$r['paid_amount']===400.0&&$r['status']==='parcial','Reducao financeira elegivel atualiza total imediatamente mantendo recebido');
$before=incomeSnapshot($f);incomeEdit($f,['materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'0']],'status'=>'cancelado']);$r=incomeAccount($f);
checkMaterial((float)$r['total_amount']===400.0&&(float)$r['paid_amount']===400.0&&$r['status']==='pago','Remover valor igual ao saldo restante permite quitacao');
checkMaterial($pdo->query('SELECT status FROM tickets WHERE id='.$f['tickets'][2])->fetchColumn()==='cancelado'&&incomeActiveLocks($f)===2,'Cancelamento elegivel devolve material e bloqueia somente chamados remanescentes quitados');
$count=(int)$pdo->query('SELECT COUNT(*) FROM stock_movements WHERE ticket_id='.$f['tickets'][2])->fetchColumn();incomeEdit($f,['status'=>'cancelado']);
checkMaterial((int)$pdo->query('SELECT COUNT(*) FROM stock_movements WHERE ticket_id='.$f['tickets'][2])->fetchColumn()===$count,'Repetir cancelamento nao duplica devolucao');

$f=incomeFixture();$pdo->exec('UPDATE ticket_materials SET unit_price=200 WHERE ticket_id='.$f['tickets'][2].'; UPDATE ticket_billing_installments SET amount=200 WHERE ticket_id='.$f['tickets'][2]);$pdo->exec('UPDATE ticket_materials SET unit_price=0 WHERE ticket_id='.$f['tickets'][1].'; UPDATE ticket_billing_installments SET amount=0 WHERE ticket_id='.$f['tickets'][1]);
$before=incomeSnapshot($f);incomeEdit($f,['status'=>'cancelado','materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'200']]]);
checkMaterial(incomeSnapshot($f)===$before,'Remover R$200 com saldo de R$100 recusa e desfaz chamado estoque parcelas e financeiro');
$page=materialHttp('tickets.php?edit='.$f['tickets'][2]);checkMaterial(str_contains($page['body'],'dívida resultante ficaria menor'),'Recusa informa limite do recebido ao usuario');

$f=incomeFixture();incomeEdit($f,['occurred_at'=>'2026-10-20']);$r=incomeAccount($f);$b=$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id='.$f['tickets'][2])->fetch();
checkMaterial((float)$r['total_amount']===400.0&&$b['due_date']==='2026-11-20'&&$b['receivable_id']===null,'Remanejar R$100 para mes futuro aberto preserva saldo quitado na origem e parcela futura');
checkMaterial(!finance_ticket_locked($pdo,$f['tickets'][2])&&incomeActiveLocks($f)===2,'Chamado transferido nao herda indevidamente quitacao da origem');

$f=incomeFixture();$s=$pdo->prepare("INSERT INTO receivables(client_id,competence,cycle_start,cycle_end,due_date,closed_at,total_amount) VALUES(?,'2026-11','2026-10-16','2026-11-15','2026-11-20','2026-10-21 10:00:00',0)");$s->execute([$f['client']]);$before=incomeSnapshot($f);incomeEdit($f,['occurred_at'=>'2026-10-20']);
checkMaterial(incomeSnapshot($f)===$before,'Destino encerrado recusa remanejamento atomicamente');

$f=incomeFixture();incomeEdit($f,['status'=>'aberto']);$r=incomeAccount($f);
checkMaterial((float)$r['total_amount']===400.0&&$pdo->query('SELECT status FROM tickets WHERE id='.$f['tickets'][2])->fetchColumn()==='aberto','Reabertura elegivel retira cobranca');
checkMaterial((int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE ticket_id=".$f['tickets'][2]." AND movement_type='entrada'")->fetchColumn()===0,'Reabrir sem cancelar mantem material baixado');

$f=incomeFixture();incomeAction($f,'pay');$r=incomeAccount($f);
checkMaterial((float)$r['paid_amount']===500.0&&$r['status']==='pago'&&incomeActiveLocks($f)===3,'Ultimo pagamento quita e grava protecao de todos os chamados');
$before=incomeSnapshot($f);incomeEdit($f,['status'=>'cancelado']);
checkMaterial($pdo->query('SELECT status FROM tickets WHERE id='.$f['tickets'][2])->fetchColumn()==='fechado'&&incomeAccount($f)['total_amount']===$r['total_amount'],'Quitacao impede cancelamento e mudanca de material');
$response=materialHttp('tickets.php',['csrf'=>'material-test-csrf','id'=>'','client_id'=>(string)$f['client'],'occurred_at'=>'2026-10-11','complainant'=>'Pessoa','request_text'=>'Nova divida','service_type'=>'remoto','status'=>'fechado','service_charged'=>'1','service_amount'=>'100','service_description'=>'Servico ficticio','materials'=>[]]);$r=incomeAccount($f);
checkMaterial($response['status']===302&&(float)$r['total_amount']===600.0&&$r['status']==='parcial'&&incomeActiveLocks($f)===3,'Nova divida reabre saldo sem remover travas dos antigos');
$before=incomeAccount($f);incomeEdit($f,['materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'80']]]);
checkMaterial(incomeAccount($f)===$before,'Chamado anteriormente quitado permanece protegido apos nova divida');
$lastPayment=(int)$pdo->query('SELECT MAX(id) FROM payments WHERE receivable_id='.$f['account'])->fetchColumn();incomeAction($f,'reverse_payment',['payment_id'=>(string)$lastPayment]);
checkMaterial((float)incomeAccount($f)['paid_amount']===400.0&&incomeActiveLocks($f)===0,'Estorno em competencia aberta libera travas quando conta deixa de estar quitada');
incomeEdit($f,['materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'80']]]);
checkMaterial((float)incomeAccount($f)['total_amount']===580.0,'Chamado liberado pelo estorno volta a permitir alteracao elegivel');
checkMaterial((int)$pdo->query("SELECT COUNT(*) FROM ticket_financial_locks WHERE receivable_id=".$f['account']." AND released_at IS NOT NULL AND release_reason='estorno_pagamento'")->fetchColumn()===3,'Historico das travas e da liberacao permanece consultavel');

$f=incomeFixture();incomeAction($f,'add_discount');
checkMaterial((float)incomeAccount($f)['total_amount']===400.0&&incomeActiveLocks($f)===3,'Pagamento mais desconto quita e bloqueia');
$discount=(int)$pdo->query('SELECT MAX(id) FROM discounts WHERE receivable_id='.$f['account'])->fetchColumn();incomeAction($f,'reverse_discount',['discount_id'=>(string)$discount]);
checkMaterial((float)incomeAccount($f)['total_amount']===500.0&&incomeActiveLocks($f)===0,'Estorno de desconto reabre saldo e libera chamados elegiveis');
$f=incomeFixture(0);incomeAction($f,'add_discount',['amount'=>'500']);
checkMaterial((float)incomeAccount($f)['total_amount']===0.0&&incomeActiveLocks($f)===3,'Desconto integral sem dinheiro quita e bloqueia');
checkMaterial(!finance_is_settled(['total_amount'=>'0.00','paid_amount'=>'0.00']),'Conta sem qualquer cobranca ou movimento nao equivale a quitacao');

$f=incomeFixture(0);$pdo->exec("CREATE TRIGGER fail_income_lock BEFORE INSERT ON ticket_financial_locks FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Falha simulada ao proteger quitacao'");$before=incomeSnapshot($f);incomeAction($f,'pay',['amount'=>'500']);
checkMaterial(incomeSnapshot($f)===$before,'Falha ao gravar trava desfaz pagamento e atualizacao da conta');$pdo->exec('DROP TRIGGER fail_income_lock');

$f=incomeFixture();$before=incomeSnapshot($f);incomeEdit($f,['materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'90']]],'financeiro');
checkMaterial(incomeSnapshot($f)===$before,'Financeiro nao ganha acesso a edicao de Chamados');
$before=incomeSnapshot($f);materialHttp('receivables.php',['csrf'=>'material-test-csrf','action'=>'pay','receivable_id'=>(string)$f['account'],'amount'=>'100','payment_date'=>'2026-10-12','payment_method'=>'pix'],'tecnico');
checkMaterial(incomeSnapshot($f)===$before,'Tecnico nao registra recebimento por URL direta');
// A zero-charge account must not make a free ticket read-only.
$f=incomeFixture(0);$pdo->exec('DELETE FROM ticket_billing_installments WHERE ticket_id IN ('.implode(',',$f['tickets']).'); UPDATE ticket_materials SET unit_price=0 WHERE ticket_id IN ('.implode(',',$f['tickets']).'); UPDATE tickets SET service_charged=0,service_amount=0 WHERE client_id='.$f['client'].'; UPDATE receivables SET services_amount=0,materials_amount=0,total_amount=0 WHERE id='.$f['account']);
incomeEdit($f,['materials'=>[['material_id'=>(string)$f['material'],'quantity'=>'1','unit_price'=>'25']]]);
checkMaterial((float)incomeAccount($f)['total_amount']===25.0&&incomeActiveLocks($f)===0,'Chamado sem cobranca continua editavel e pode receber valor antes da virada');

// Settlement of the first installment protects the whole ticket and keeps future installments.
$f=incomeFixture();$ticket=$f['tickets'][2];$pdo->exec('UPDATE ticket_billing_installments SET installment_count=3 WHERE ticket_id='.$ticket);
$s=$pdo->prepare("INSERT INTO ticket_billing_installments(ticket_id,charge_type,installment_number,installment_count,due_date,amount) VALUES(?,'materiais',2,3,'2026-11-20',100),(?,'materiais',3,3,'2026-12-20',100)");$s->execute([$ticket,$ticket]);incomeAction($f,'pay');
$before=$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id='.$ticket.' ORDER BY id')->fetchAll();incomeEdit($f,['status'=>'cancelado']);
checkMaterial(incomeActiveLocks($f)===3&&$pdo->query('SELECT status FROM tickets WHERE id='.$ticket)->fetchColumn()==='fechado'&&$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id='.$ticket.' ORDER BY id')->fetchAll()===$before,'Quitacao da primeira parcela bloqueia chamado inteiro preservando futuras parcelas');

// A manual financial close is authoritative even before the calendar rollover.
$f=incomeFixture();$pdo->exec("UPDATE receivables SET closed_at='2026-10-21 12:00:00' WHERE id=".$f['account']);$before=incomeSnapshot($f);incomeAction($f,'pay');
checkMaterial(incomeSnapshot($f)===$before,'Competencia encerrada recusa recebimento sem gravacao parcial');
$payment=(int)$pdo->query('SELECT MAX(id) FROM payments WHERE receivable_id='.$f['account'])->fetchColumn();incomeAction($f,'reverse_payment',['payment_id'=>(string)$payment]);
checkMaterial(incomeSnapshot($f)===$before,'Competencia encerrada recusa estorno e preserva todos os dados');
incomeAction($f,'add_discount');checkMaterial(incomeSnapshot($f)===$before,'Competencia encerrada recusa desconto');

// Creating an earlier visit must not reprice visits protected by a previous settlement.
$f=incomeFixture(500);$pdo->exec('UPDATE clients SET has_contract=1,extra_visit_fee=35 WHERE id='.$f['client'].'; UPDATE tickets SET service_type=\'presencial\' WHERE id IN ('.$f['tickets'][1].','.$f['tickets'][2].'); UPDATE tickets SET occurred_at=\'2026-10-11 00:00:00\' WHERE id='.$f['tickets'][2].'; UPDATE receivables SET extra_visits_amount=35,total_amount=535,paid_amount=535 WHERE id='.$f['account'].'; UPDATE payments SET amount=535 WHERE receivable_id='.$f['account']);
$before=incomeSnapshot($f);materialHttp('tickets.php',['csrf'=>'material-test-csrf','id'=>'','client_id'=>(string)$f['client'],'occurred_at'=>'2026-10-09','complainant'=>'Pessoa','request_text'=>'Visita anterior ficticia','service_type'=>'presencial','status'=>'fechado','service_amount'=>'0','materials'=>[]]);
checkMaterial(incomeSnapshot($f)===$before,'Nova visita anterior nao pode alterar valor de visita ja quitada; inclusao inteira e desfeita');
materialHttp('tickets.php',['csrf'=>'material-test-csrf','id'=>'','client_id'=>(string)$f['client'],'occurred_at'=>'2026-10-12','complainant'=>'Pessoa','request_text'=>'Visita posterior ficticia','service_type'=>'presencial','status'=>'fechado','service_amount'=>'0','materials'=>[]]);
checkMaterial((float)incomeAccount($f)['total_amount']===570.0&&incomeActiveLocks($f)===3,'Nova visita posterior gera divida e conserva chamados antigos protegidos');

// The financial gate must force a second connection to re-read a concurrent settlement.
$f=incomeFixture();$owned=finance_gate_enter($pdo);
$input=['database'=>$pdo->query('SELECT DATABASE()')->fetchColumn(),'ticket'=>$f['tickets'][2]];file_put_contents($folder.'/income-worker-input.json',json_encode($input));
$child=proc_open([PHP_BINARY,__DIR__.'/income-partial-worker.php'],[0=>['pipe','r'],1=>['file',$folder.'/income-worker-out.log','a'],2=>['file',$folder.'/income-worker-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);
try{
    for($i=0;$i<50&&!file_exists($folder.'/income-worker-ready');$i++)usleep(100000);
    if(!file_exists($folder.'/income-worker-ready'))throw new RuntimeException('Worker financeiro nao iniciou.');
    usleep(200000);checkMaterial(!file_exists($folder.'/income-worker-result.json'),'Conexao concorrente aguarda operacao financeira em andamento');
    $pdo->beginTransaction();$pdo->exec('UPDATE receivables SET paid_amount=500,status=\'pago\' WHERE id='.$f['account']);$pdo->commit();
}finally{finance_gate_leave($pdo,$owned);}
$exit=proc_close($child);$child=null;$result=json_decode(file_get_contents($folder.'/income-worker-result.json'),true,512,JSON_THROW_ON_ERROR);
checkMaterial($exit===0&&$result['locked']===true,'Depois de aguardar quitacao concorrente a segunda conexao reavalia e respeita bloqueio');
$lease=finance_gate_enter($pdo);checkMaterial($lease===true,'Fim da operacao libera trava de conexao para proximas requisicoes');finance_gate_leave($pdo,$lease);

$cookies=$incomeOriginalCookies;
