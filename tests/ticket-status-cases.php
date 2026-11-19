<?php
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
function statusSave(int $ticket,array $changes=[],string $role='tecnico'):array{
    global $pdo;$t=$pdo->query('SELECT * FROM tickets WHERE id='.$ticket)->fetch();$event=ticket_status_current($pdo,$ticket);
    $items=$pdo->query('SELECT material_id,quantity,unit_price FROM ticket_materials WHERE ticket_id='.$ticket.' ORDER BY id')->fetchAll();
    $data=['csrf'=>'cost-test-csrf','id'=>(string)$ticket,'client_id'=>(string)$t['client_id'],'occurred_at'=>substr($t['occurred_at'],0,10),'complainant'=>$t['complainant']??'','request_text'=>$t['request_text'],'service_type'=>$t['service_type'],'status'=>$t['status'],'solution_text'=>$t['solution_text']??'','notes'=>$t['notes']??'','service_description'=>$t['service_description']??'','service_amount'=>$t['service_amount'],'materials'=>$items,'status_effective_date'=>$event['effective_date']??''];
    if($t['service_charged'])$data['service_charged']='1';
    if(isset($changes['status'])&&$changes['status']!==$t['status']&&!array_key_exists('status_effective_date',$changes))$data['status_effective_date']='';
    return costHttp('tickets.php',array_replace($data,$changes),$role);
}
function statusAccount(int $id):array{global $pdo;return $pdo->query('SELECT * FROM receivables WHERE id='.$id)->fetch();}
function statusTicket(int $id):array{global $pdo;return $pdo->query('SELECT * FROM tickets WHERE id='.$id)->fetch();}
function statusEventCount(int $id):int{global $pdo;return (int)$pdo->query('SELECT COUNT(*) FROM ticket_status_events WHERE ticket_id='.$id)->fetchColumn();}

costCheck((int)$pdo->query('SELECT COUNT(*) FROM ticket_status_events')->fetchColumn()===0,'Migracao nao cria datas de status para registros legados');
$prices=finance_visit_prices($pdo,statusAccount(5));costCheck($prices[$legacyEarlier]===0&&$prices[$legacyLater]===3500,'Legado conserva a ordenacao antiga com horario, sem substituir por ordem de cadastro');
statusSave($legacyLater,['request_text'=>'Texto legado corrigido sem mudar ordenacao']);$prices=finance_visit_prices($pdo,statusAccount(5));costCheck($prices[$legacyEarlier]===0&&$prices[$legacyLater]===3500&&statusEventCount($legacyLater)===0,'Editar texto legado nao altera isencao mesmo se formulario normalizar abertura para meia noite');
$legacy=statusTicket(1);$before=statusAccount(1);statusSave(1,['request_text'=>'Texto legado corrigido']);
costCheck(statusEventCount(1)===0&&statusAccount(1)['total_amount']===$before['total_amount']&&statusTicket(1)['closed_at']===$legacy['closed_at']&&statusTicket(1)['status_changed_at']===$legacy['status_changed_at'],'Editar texto legado nao inventa status/data nem troca competencia');
$page=costHttp('tickets.php?edit=1',null,'tecnico');costCheck($page['status']===200&&str_contains($page['body'],'data do último status sem confirmação'),'Formulario identifica data legada sem apresentá-la como fechamento comprovado');
costCheck(preg_match('/name="status_effective_date"\s+value=""/',$page['body'])===1&&statusEventCount(1)===0,'Data legada igual a abertura nao preenche campo novo nem gera evento automaticamente');
$before=statusAccount(1);$schedule=$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id=1 ORDER BY id')->fetchAll();statusSave(1,['occurred_at'=>'2026-11-17']);
costCheck(statusEventCount(1)===0&&statusAccount(1)===$before&&$pdo->query('SELECT * FROM ticket_billing_installments WHERE ticket_id=1 ORDER BY id')->fetchAll()===$schedule&&ticket_financial_reference($pdo,1,statusTicket(1)['occurred_at'])==='2026-11-10','Editar abertura legada preserva referencia financeira, parcelas e competencia sem inventar evento');
statusSave(1,['occurred_at'=>'2026-11-10']);
statusSave(1,['status_effective_date'=>'2026-11-10']);costCheck(ticket_status_current($pdo,1)['event_type']==='confirmacao_legada'&&ticket_status_current($pdo,1)['first_billable_event_id']===null&&statusAccount(1)['total_amount']==='100.00','Data legada so ganha evento por confirmacao explicita, sem inventar ordem historica');
$m=costNewMaterial(30,'300');$before=statusAccount(1);$open=costTicket($m,1,0,['status_effective_date'=>'2026-11-10','service_charged'=>'1','service_amount'=>'25','service_description'=>'Servico ficticio']);$event=ticket_status_current($pdo,$open);
costCheck($event['status']==='aberto'&&$event['effective_date']==='2026-11-10'&&$event['event_type']==='criacao','Criacao grava data efetiva informada e evento de status');
costCheck(statusAccount(1)['total_amount']===$before['total_amount']&&(int)$pdo->query('SELECT COUNT(*) FROM ticket_billing_installments WHERE ticket_id='.$open.' AND receivable_id IS NOT NULL')->fetchColumn()===0,'Chamado aberto com servico e material nao entra em Contas a Receber');
costCheck(count(costActive($open))===1&&material_cost_balance($pdo,$m)===29,'Estoque e custo sao baixados mesmo sem faturar chamado aberto');
$events=statusEventCount($open);statusSave($open,['request_text'=>'Texto sem troca de status']);costCheck(statusEventCount($open)===$events,'Edicao textual nao altera data nem historico de status');
$default=costTicket($m,1);costCheck(ticket_status_current($pdo,$default)['effective_date']==='2026-11-18','Nova transicao sem data usa dia atual do relogio da aplicacao');
$before=costSnapshot();statusSave($open,['status_effective_date'=>'2026-11-09']);costCheck(costSnapshot()===$before,'Data anterior a abertura e recusada sem escrita parcial');
$before=costSnapshot();statusSave($open,['status_effective_date'=>'2026-02-30']);costCheck(costSnapshot()===$before,'Data inexistente e recusada no servidor');
$before=costSnapshot();statusSave($open,['status_effective_date'=>['2026-12-01']]);costCheck(costSnapshot()===$before,'Data malformada por POST nao altera chamado');
$before=costSnapshot();statusSave($open,['status_effective_date'=>'9999-12-16']);costCheck(costSnapshot()===$before,'Limite fisico do calendario financeiro e validado sem gravacao parcial');

$pdo->exec("INSERT INTO clients(id,name,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES(2,'Cliente contrato ficticio','ativo',1,20,120,35);
INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,total_amount) VALUES(2,2,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,120),(3,2,'2026-12','2026-11-16','2026-12-15','2026-12-20',120,120)");
$free=costTicket($m,0,0,['client_id'=>'2','occurred_at'=>'2026-11-01','status'=>'solucionado','status_effective_date'=>'2026-11-05','service_type'=>'presencial','materials'=>[]]);
$pending=costTicket($m,1,0,['client_id'=>'2','occurred_at'=>'2026-11-01','status'=>'aberto','status_effective_date'=>'2026-11-06','service_type'=>'presencial','service_charged'=>'1','service_amount'=>'25','service_description'=>'Servico ficticio']);
costCheck(statusAccount(2)['total_amount']==='120.00','Primeira visita solucionada isenta e visita aberta com valores nao geram adicionais');
statusSave($pending,['status'=>'pendente','status_effective_date'=>'2026-11-07']);costCheck(statusAccount(2)['total_amount']==='120.00','Pendente com material, servico e segunda visita potencial nao fatura');
statusSave($pending,['status'=>'cancelado','status_effective_date'=>'2026-11-08']);costCheck(statusAccount(2)['total_amount']==='120.00'&&costActive($pending)===[],'Cancelado nao fatura e devolve estoque/custo');
statusSave($pending,['status'=>'aberto','status_effective_date'=>'2026-11-09','service_charged'=>'1','service_amount'=>'25','service_description'=>'Servico ficticio','materials'=>[['material_id'=>(string)$m,'quantity'=>'1','unit_price'=>'100']]]);costCheck(statusAccount(2)['total_amount']==='120.00'&&count(costActive($pending))===1,'Reativacao aberta volta a baixar material sem faturar');
statusSave($pending,['status'=>'fechado','status_effective_date'=>'2026-11-12']);$r=statusAccount(2);
costCheck($r['services_amount']==='25.00'&&$r['materials_amount']==='100.00'&&$r['extra_visits_amount']==='35.00'&&$r['total_amount']==='280.00','Fechar na data informada inclui servico, material e visita adicional na competencia correta');
$later=costTicket($m,0,0,['client_id'=>'2','occurred_at'=>'2026-10-20','status'=>'fechado','status_effective_date'=>'2026-11-14','service_type'=>'presencial','materials'=>[]]);
$prices=finance_visit_prices($pdo,statusAccount(2));costCheck($prices[$free]===0&&$prices[$pending]===3500&&$prices[$later]===3500,'Abertura antiga nao toma isencao de visita com solucao anterior');
statusSave($free,['status_effective_date'=>'2026-11-13']);$prices=finance_visit_prices($pdo,statusAccount(2));
costCheck($prices[$pending]===0&&$prices[$free]===3500&&$prices[$later]===3500&&statusAccount(2)['total_amount']==='315.00','Corrigir somente data reordena primeira visita por solucao/fechamento');
$response=costHttp('receivables.php?date_start=2026-10-16&date_end=2026-11-15&client_id=2',null,'financeiro');
costCheck($response['status']===200&&statusAccount(2)['total_amount']==='315.00','Recalculo real de Contas a Receber concorda com data efetiva e visitas');
$wa=costHttp('receivable_report_wa.php?id=2',null,'financeiro');$html=costHttp('receivable_report.php?id=2',null,'financeiro');
costCheck($wa['status']===200&&$html['status']===200&&str_contains($wa['body'],'315,00')&&str_contains($html['body'],'315,00'),'Relatorios HTML e WhatsApp concordam com cobranca por data de status');
costCheck(str_contains($wa['body'],'status em 13/11/2026')&&str_contains($html['body'],'Data do status: 13/11/2026'),'Relatorios distinguem atendimento original da data de status que gerou visita');
$costBefore=$pdo->query('SELECT * FROM material_cost_allocations WHERE ticket_id='.$pending.' ORDER BY id')->fetchAll();statusSave($pending,['status_effective_date'=>'2026-12-05']);
costCheck(statusAccount(2)['total_amount']==='155.00'&&statusAccount(3)['total_amount']==='245.00','Data futura remaneja cobranca para competencia futura aberta com efeito agregado');
costCheck($pdo->query('SELECT * FROM material_cost_allocations WHERE ticket_id='.$pending.' ORDER BY id')->fetchAll()===$costBefore,'Remanejamento de data nao recria custos nem baixa estoque novamente');
$event=ticket_status_current($pdo,$pending);costCheck($event['event_type']==='correcao_data'&&$event['effective_date']==='2026-12-05'&&substr($event['recorded_at_utc'],0,7)!=='2026-12','Data futura informada e separada do instante real de registro');
statusSave($pending,['status'=>'solucionado','status_effective_date'=>'2026-12-10']);costCheck(ticket_status_current($pdo,$pending)['status']==='solucionado'&&statusAccount(3)['total_amount']==='245.00','Transicao fechado para solucionado usa nova data sem duplicar cobranca');
costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'pay','receivable_id'=>'3','amount'=>'100','payment_date'=>'2026-11-18','payment_method'=>'pix'],'financeiro');
statusSave($pending,['status'=>'aberto','status_effective_date'=>'2026-12-11']);costCheck(statusAccount(3)['total_amount']==='120.00'&&statusAccount(3)['paid_amount']==='100.00'&&count(costActive($pending))===1,'Reabrir retira cobranca elegivel mantendo recebimento e estoque baixado');
statusSave($pending,['status'=>'fechado','status_effective_date'=>'2026-12-12']);costCheck(statusAccount(3)['total_amount']==='245.00','Novo fechamento recoloca cobranca na competencia da nova data');
costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'pay','receivable_id'=>'3','amount'=>'100','payment_date'=>'2026-11-18','payment_method'=>'pix'],'financeiro');
$before=costSnapshot();statusSave($pending,['status'=>'aberto','status_effective_date'=>'2026-12-13']);costCheck(costSnapshot()===$before,'Remover cobranca acima do saldo parcial desfaz tambem evento/data de status');
$before=costSnapshot();statusSave($pending,['status'=>'fechado','status_effective_date'=>'2026-10-02']);costCheck(costSnapshot()===$before,'Remanejamento para competencia anterior bloqueada e recusado');

$before=costSnapshot();$r=costHttp('tickets.php',['csrf'=>'cost-test-csrf','id'=>(string)$pending,'status'=>'cancelado','status_effective_date'=>'2026-12-14'],'financeiro');costCheck($r['status']===403&&costSnapshot()===$before,'Financeiro nao ganha acesso a alteracao de status dos chamados');
$pdo->exec("UPDATE receivables SET closed_at='2026-11-18 12:00:00' WHERE id=3");$before=costSnapshot();costHttp('tickets.php',['csrf'=>'cost-test-csrf','id'=>(string)$pending,'status'=>'cancelado','status_effective_date'=>'2026-12-14'],'tecnico');costCheck(costSnapshot()===$before,'Competencia encerrada bloqueia status/data mesmo por POST direto');
$page=costHttp('tickets.php?edit='.$pending,null,'tecnico');costCheck(str_contains($page['body'],'data-ticket-edit-locked')&&str_contains($page['body'],'status_effective_date'),'Formulario bloqueado inclui data protegida sem liberar status');
$page=costHttp('tickets.php?status=fechado&client_id=2',null,'tecnico');costCheck($page['status']===200&&str_contains($page['body'],'Última alteração de status')&&str_contains($page['body'],'data-ticket-edit=')&&!str_contains($page['body'],'<th>Ações</th>'),'Listagem substitui Acoes e oferece linha clicavel preservando filtros');

// Free dated tickets remain editable without inventing an invoice just to establish the lock boundary.
$pdo->exec("INSERT INTO clients(id,name,status,has_contract,due_day) VALUES(3,'Cliente gratuito ficticio','ativo',0,20)");
$zero=costTicket($m,0,0,['client_id'=>'3','status'=>'fechado','status_effective_date'=>'2026-11-14','materials'=>[]]);
statusSave($zero,['status_effective_date'=>'2026-11-13']);costCheck(ticket_status_current($pdo,$zero)['effective_date']==='2026-11-13'&&!finance_ticket_locked($pdo,$zero),'Chamado de valor zero segue editavel sem conta artificial nem quitacao automatica');
statusSave($zero,['status_effective_date'=>'2026-12-05']);statusSave($zero,['status_effective_date'=>'2026-12-06']);costCheck(ticket_status_current($pdo,$zero)['effective_date']==='2026-12-06','Chamado gratuito com data futura permanece editavel pela competencia registrada no novo evento');
$before=costSnapshot();statusSave($zero,['occurred_at'=>'2026-09-01','status_effective_date'=>'2026-09-10']);costCheck(costSnapshot()===$before,'Chamado gratuito tambem nao pode ser remanejado para competencia anterior bloqueada');

$pdo->exec("CREATE TRIGGER fail_status_event BEFORE INSERT ON ticket_status_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Falha de evento sintetica'");$before=costSnapshot();statusSave($open,['status'=>'fechado','status_effective_date'=>'2026-11-14']);costCheck(costSnapshot()===$before,'Falha no historico desfaz status parcelas estoque custos e financeiro');$pdo->exec('DROP TRIGGER fail_status_event');

statusSave($open,['status'=>'pendente']);costCheck(ticket_status_current($pdo,$open)['effective_date']==='2026-11-18'&&statusAccount(1)['total_amount']==='100.00','Trocar status sem data explicita usa hoje e pendente continua sem faturar');
statusSave($zero,['status_effective_date'=>'2026-12-04']);costCheck(ticket_status_current($pdo,$zero)['effective_date']==='2026-12-04','Correcao pode retroceder a data anterior informada respeitando abertura e bloqueios');
costCheck(ticket_monthly_lock_reason($pdo,$zero,new DateTimeImmutable('2027-01-01'))!==null,'Evento gratuito com competencia futura conhecida tambem bloqueia na virada correspondente');

costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'pay','receivable_id'=>'2','amount'=>'155','payment_date'=>'2026-11-18','payment_method'=>'pix'],'financeiro');
$before=costSnapshot();costHttp('tickets.php',['csrf'=>'cost-test-csrf','id'=>(string)$free,'status'=>'cancelado','status_effective_date'=>'2026-11-14'],'tecnico');costCheck(costSnapshot()===$before,'Quitacao bloqueia status/data inclusive em visita isenta sem parcela propria');
$before=costSnapshot();costTicket($m,0,0,['client_id'=>'2','occurred_at'=>'2026-11-01','status'=>'fechado','status_effective_date'=>'2026-11-12','service_type'=>'presencial','materials'=>[]]);costCheck(costSnapshot()===$before,'Nova data anterior nao pode mudar isencao de visita ja quitada; criacao inteira desfeita');
$newDebt=costTicket($m,0,0,['client_id'=>'2','occurred_at'=>'2026-11-01','status'=>'fechado','status_effective_date'=>'2026-11-15','service_type'=>'presencial','materials'=>[]]);costCheck(statusAccount(2)['total_amount']==='190.00'&&finance_ticket_locked($pdo,$free)&&!finance_ticket_locked($pdo,$newDebt),'Visita posterior reabre saldo mantendo datas e cobrancas antigas protegidas');

// Even a stale draft link cannot leak pending/open charges into the customer reports.
$pdo->exec('UPDATE ticket_billing_installments SET receivable_id=1 WHERE ticket_id='.$open);$number=statusTicket($open)['ticket_number'];
$wa=costHttp('receivable_report_wa.php?id=1',null,'financeiro');$html=costHttp('receivable_report.php?id=1',null,'financeiro');
costCheck(!str_contains($wa['body'],$number)&&!str_contains($html['body'],$number),'Relatorios excluem chamado pendente mesmo se fixture possuir vinculo antigo inconsistente');

$before=costSnapshot();$failed=false;try{$pdo->beginTransaction();$other=ticket_status_current($pdo,$zero);$pdo->exec('UPDATE ticket_status_current SET event_id='.(int)$other['event_id'].' WHERE ticket_id='.$newDebt);$pdo->commit();}catch(PDOException){if($pdo->inTransaction())$pdo->rollBack();$failed=true;}
costCheck($failed&&costSnapshot()===$before,'FK composta impede atribuir a um chamado o evento de outro');

// A dated edit must re-evaluate a concurrent close before creating any new event.
$pdo->beginTransaction();$q=$pdo->prepare('SELECT id FROM tickets WHERE id=? FOR UPDATE');$q->execute([$newDebt]);$q=$pdo->prepare('SELECT id FROM receivables WHERE id=2 FOR UPDATE');$q->execute();
file_put_contents($folder.'/monthly-worker-input.json',json_encode(['url'=>'http://127.0.0.1:'.$port.'/tickets.php','cookie'=>$cookies['tecnico'],'post'=>['csrf'=>'cost-test-csrf','id'=>(string)$newDebt,'status'=>'fechado','status_effective_date'=>'2026-11-14']],JSON_THROW_ON_ERROR));
$worker=proc_open([PHP_BINARY,__DIR__.'/ticket-monthly-worker.php'],[0=>['pipe','r'],1=>['file',$folder.'/monthly-worker-out.log','a'],2=>['file',$folder.'/monthly-worker-err.log','a']],$pipes,null,getenv(),['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);
try{
    for($i=0;$i<50&&!file_exists($folder.'/monthly-worker-ready');$i++)usleep(100000);if(!file_exists($folder.'/monthly-worker-ready'))throw new RuntimeException('Worker de status nao iniciou.');usleep(200000);
    costCheck(!file_exists($folder.'/monthly-worker-result.json'),'Edicao de data aguarda bloqueio financeiro concorrente');
    $pdo->exec("UPDATE receivables SET closed_at='2026-11-18 12:00:00' WHERE id=2");$pdo->commit();$before=costSnapshot();$exit=proc_close($worker);$worker=null;
    $result=json_decode(file_get_contents($folder.'/monthly-worker-result.json'),true,512,JSON_THROW_ON_ERROR);
    costCheck($exit===0&&$result['status']===302&&costSnapshot()===$before,'Encerramento concorrente impede evento novo e remanejamento de data');
}finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($worker)){proc_terminate($worker);proc_close($worker);}}

// Same date: status-registration order wins over the ticket creation order.
$pdo->exec("INSERT INTO clients(id,name,status,has_contract,due_day,monthly_fee,extra_visit_fee) VALUES(4,'Cliente empate ficticio','ativo',1,20,120,35); INSERT INTO receivables(id,client_id,competence,cycle_start,cycle_end,due_date,monthly_fee,total_amount) VALUES(4,4,'2026-11','2026-10-16','2026-11-15','2026-11-20',120,120)");
$older=costTicket($m,0,0,['client_id'=>'4','occurred_at'=>'2026-11-01','status'=>'aberto','status_effective_date'=>'2026-11-01','service_type'=>'presencial','materials'=>[]]);
$newer=costTicket($m,0,0,['client_id'=>'4','occurred_at'=>'2026-11-02','status'=>'aberto','status_effective_date'=>'2026-11-02','service_type'=>'presencial','materials'=>[]]);
statusSave($newer,['status'=>'solucionado','status_effective_date'=>'2026-11-10']);$first=ticket_status_current($pdo,$newer)['first_billable_event_id'];
costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'pay','receivable_id'=>'4','amount'=>'120','payment_date'=>'2026-11-18','payment_method'=>'pix'],'financeiro');
statusSave($older,['status'=>'fechado','status_effective_date'=>'2026-11-10']);$prices=finance_visit_prices($pdo,statusAccount(4));
costCheck(statusTicket($older)['status']==='fechado'&&$prices[$newer]===0&&$prices[$older]===3500&&statusAccount(4)['total_amount']==='155.00','Chamado antigo fechado depois nao tira isencao do chamado novo solucionado primeiro no mesmo dia');
costCheck(finance_ticket_locked($pdo,$newer)&&!finance_ticket_locked($pdo,$older),'Nova visita do mesmo dia pode cobrar apos quitacao sem alterar a visita protegida');
$payment=(int)$pdo->query('SELECT MAX(id) FROM payments WHERE receivable_id=4')->fetchColumn();costHttp('receivables.php',['csrf'=>'cost-test-csrf','action'=>'reverse_payment','payment_id'=>(string)$payment,'reversal_reason'=>'Correcao ficticia'],'financeiro');
statusSave($newer,['status'=>'fechado','status_effective_date'=>'2026-11-10']);$prices=finance_visit_prices($pdo,statusAccount(4));
costCheck(ticket_status_current($pdo,$newer)['first_billable_event_id']===$first&&$prices[$newer]===0&&$prices[$older]===3500,'Solucionado para fechado conserva primeiro registro faturavel na mesma data');
$response=costHttp('receivables.php?date_start=2026-10-16&date_end=2026-11-15&client_id=4',null,'financeiro');
$wa=costHttp('receivable_report_wa.php?id=4',null,'financeiro');$html=costHttp('receivable_report.php?id=4',null,'financeiro');
costCheck($response['status']===200&&statusAccount(4)['total_amount']==='155.00'&&str_contains($wa['body'],'01/11/2026 (status em 10/11/2026)')&&!str_contains($wa['body'],'02/11/2026 (status em 10/11/2026)'),'Recalculo e WhatsApp aplicam o mesmo desempate por primeiro status registrado');
costCheck(str_contains($html['body'],statusTicket($older)['ticket_number'])&&!str_contains($html['body'],statusTicket($newer)['ticket_number']),'Relatorio HTML cobra a visita correta do empate');
statusSave($newer,['status'=>'aberto','status_effective_date'=>'2026-11-11']);costCheck(statusAccount(4)['extra_visits_amount']==='0.00','Reabertura retira a visita da contagem e da cobranca');
statusSave($newer,['status'=>'fechado','status_effective_date'=>'2026-11-10']);$prices=finance_visit_prices($pdo,statusAccount(4));
costCheck(ticket_status_current($pdo,$newer)['first_billable_event_id']!==$first&&$prices[$older]===0&&$prices[$newer]===3500,'Novo fechamento depois de reabertura registra novo ingresso na contagem faturavel');
