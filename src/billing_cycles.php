<?php
declare(strict_types=1);
function billing_cycles_active():bool { return true; }
function billing_cycle_rule(array $client):array
{
    if(empty($client['has_contract']))return ['cut'=>28,'due'=>28,'has_contract'=>0];
    $due=(int)$client['due_day'];if(!in_array($due,[10,20],true))throw new RuntimeException('O contrato precisa de vencimento dia 10 ou dia 20.');
    return ['cut'=>$due===10?5:15,'due'=>$due,'has_contract'=>1];
}
function billing_cycle_month(string $date,array $client):string
{
    ticket_status_date($date);$rule=billing_cycle_rule($client);$month=new DateTimeImmutable(substr($date,0,7).'-01');
    if((int)substr($date,8,2)>$rule['cut'])$month=$month->modify('+1 month');
    $value=$month->format('Y-m');if(!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D',$value))throw new RuntimeException('A data ultrapassa o intervalo de competências suportado.');return $value;
}
function billing_cycle_period(string $month,array $client):array
{
    if(!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D',$month))throw new RuntimeException('Competência inválida.');
    $rule=billing_cycle_rule($client);$base=new DateTimeImmutable($month.'-01');$previous=$base->modify('-1 month');
    $start=$previous->setDate((int)$previous->format('Y'),(int)$previous->format('m'),$rule['cut'])->modify('+1 day')->format('Y-m-d');$end=$base->setDate((int)$base->format('Y'),(int)$base->format('m'),$rule['cut'])->format('Y-m-d');
    if(!preg_match('/^[1-9][0-9]{3}-/D',$start))throw new RuntimeException('Período fora do intervalo suportado.');return ['start'=>$start,'end'=>$end]+$rule;
}
function billing_cycle_client(PDO $pdo,int $id):array
{
    $s=$pdo->prepare('SELECT id,has_contract,due_day FROM clients WHERE id=?');$s->execute([$id]);$row=$s->fetch(PDO::FETCH_ASSOC);if(!$row)throw new RuntimeException('Cliente não encontrado.');return $row;
}
function billing_cycle_assignment(PDO $pdo,int $ticket):?array
{
    if(!billing_cycles_active()||$ticket<=0)return null;$s=$pdo->prepare('SELECT * FROM billing_cycle_tickets WHERE ticket_id=?');$s->execute([$ticket]);return $s->fetch(PDO::FETCH_ASSOC)?:null;
}
/** The first of a financial month lies within every supported cycle. It is membership, never a display/status date. */
function billing_cycle_membership_sql(string $alias='t'):string
{
    if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$alias))throw new LogicException('Alias inválido.');
    if(!billing_cycles_active())return ticket_financial_date_sql($alias);
    return "COALESCE((SELECT CONCAT(bc.competence,'-01') FROM billing_cycle_tickets bc WHERE bc.ticket_id={$alias}.id AND bc.client_id={$alias}.client_id),".ticket_financial_date_sql($alias).')';
}
function billing_cycle_assign(PDO $pdo,int $ticket,int $client,string $month,?int $event,string $source,?int $author=null,bool $record=true):void
{
    if(!billing_cycles_active())return;if(!$pdo->inTransaction())throw new LogicException('Enquadramento exige transação.');
    if(!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D',$month)||!in_array($source,['legado','evento','remanejamento'],true))throw new RuntimeException('Enquadramento inválido.');
    $s=$pdo->prepare('SELECT client_id FROM tickets WHERE id=?');$s->execute([$ticket]);if((int)$s->fetchColumn()!==$client)throw new RuntimeException('O enquadramento deve pertencer ao cliente do chamado.');
    $before=billing_cycle_assignment($pdo,$ticket);if($before&&(int)$before['client_id']===$client&&$before['competence']===$month&&($event===null||$before['status_event_id']===$event))return;
    if($record){
        $s=$pdo->prepare('SELECT name,role FROM users WHERE id=?');$s->execute([$author]);$actor=$s->fetch(PDO::FETCH_ASSOC);if(!$actor||!in_array($actor['role'],['admin','tecnico'],true)||!in_array($source,['evento','remanejamento'],true))throw new RuntimeException('Sem permissão para alterar enquadramento de chamado.');
        $s=$pdo->prepare('INSERT INTO billing_cycle_ticket_events(ticket_id,previous_client_id,previous_competence,client_id,competence,status_event_id,reason,recorded_by,recorded_by_name,recorded_at_utc) VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');$s->execute([$ticket,$before['client_id']??null,$before['competence']??null,$client,$month,$event,$source,$author,$actor['name']]);
    }
    $s=$pdo->prepare('INSERT INTO billing_cycle_tickets(ticket_id,client_id,competence,status_event_id,source,recorded_at_utc) VALUES(?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE client_id=VALUES(client_id),competence=VALUES(competence),status_event_id=VALUES(status_event_id),source=VALUES(source),recorded_at_utc=VALUES(recorded_at_utc)');$s->execute([$ticket,$client,$month,$event,$source]);
}
function billing_cycle_due_date(PDO $pdo,array $client,string $month,?array $account):string
{
    $rule=billing_cycle_rule($client);$default=$month.'-'.str_pad((string)$rule['due'],2,'0',STR_PAD_LEFT);
    if(!$account)return $default;
    if(empty($client['has_contract']))return (string)$account['due_date']; // Existing deadlines change only through the explicit per-account action.
    if($account['closed_at']!==null||$account['competence']<ticket_financial_today()->format('Y-m')||finance_is_settled($account))return (string)$account['due_date'];
    $s=$pdo->prepare('SELECT monthly_locked FROM contract_billing_accounts WHERE receivable_id=?');$s->execute([(int)$account['id']]);if((int)$s->fetchColumn()===1)return (string)$account['due_date'];return $default;
}
function billing_cycle_capture_account(PDO $pdo,array $account,array $client):void
{
    if(!billing_cycles_active())return;if(!$pdo->inTransaction())throw new LogicException('Referência do ciclo exige transação.');$rule=billing_cycle_rule($client);
    $s=$pdo->prepare("INSERT INTO billing_cycle_accounts(receivable_id,initial_cycle_start,initial_cycle_end,initial_due_date,due_origin,recorded_at_utc) VALUES(?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE receivable_id=VALUES(receivable_id)");$s->execute([(int)$account['id'],$account['cycle_start'],$account['cycle_end'],$account['due_date'],$rule['has_contract']?'contrato':'padrao']);
}
function billing_cycle_set_due(PDO $pdo,int $accountId,string $input,string $expected,int $author):void
{
    if(!$pdo->inTransaction()||!isset(finance_gate_state()[$pdo]))throw new LogicException('Vencimento exige coordenação financeira e transação.');
    $s=$pdo->prepare('SELECT name,role FROM users WHERE id=?');$s->execute([$author]);$actor=$s->fetch(PDO::FETCH_ASSOC);if(!$actor||!in_array($actor['role'],['admin','financeiro'],true))throw new RuntimeException('Sem permissão para alterar vencimento.');
    $r=finance_account($pdo,$accountId,true);if(!$r)throw new RuntimeException('Conta não encontrada.');finance_assert_open($r);$client=billing_cycle_client($pdo,(int)$r['client_id']);if(!empty($client['has_contract']))throw new RuntimeException('O vencimento de contrato é definido no cadastro do cliente.');
    $s=$pdo->prepare('SELECT receivable_id FROM billing_cycle_accounts WHERE receivable_id=?');$s->execute([$accountId]);if(!$s->fetchColumn())throw new RuntimeException('A referência do vencimento precisa de conferência.');
    $date=trim($input)===''?$r['competence'].'-28':ticket_status_date(trim($input));if(substr($date,0,7)!==$r['competence']||(int)substr($date,8,2)>28)throw new RuntimeException('Informe vencimento na mesma competência, até o dia 28.');
    if($date===$r['due_date'])return;if($expected!==$r['due_date'])throw new RuntimeException('O vencimento mudou durante a edição. Atualize a tela antes de salvar.');
    $s=$pdo->prepare('UPDATE receivables SET due_date=?,due_date_confirmed=1 WHERE id=?');$s->execute([$date,$accountId]);
    $s=$pdo->prepare('UPDATE billing_cycle_accounts SET due_origin=? WHERE receivable_id=?');$s->execute([trim($input)===''?'padrao':'manual',$accountId]);
    billing_cycle_note_due($pdo,$accountId,$r['due_date'],$date,$author,trim($input)===''?'padrao':'manual');
}
function billing_cycle_note_due(PDO $pdo,int $id,string $before,string $after,?int $author,string $type):void
{
    if(!billing_cycles_active()||$before===$after)return;if(!$pdo->inTransaction()||!isset(finance_gate_state()[$pdo])||!in_array($type,['manual','padrao','contrato'],true))throw new LogicException('Histórico de vencimento exige operação financeira coordenada.');
    if($author===null&&$type==='contrato'&&function_exists('financial_closure_running')&&financial_closure_running($pdo))$actor=['name'=>'Processamento mensal automático'];
    else{$s=$pdo->prepare('SELECT name,role FROM users WHERE id=?');$s->execute([$author]);$actor=$s->fetch(PDO::FETCH_ASSOC);if(!$actor||!in_array($actor['role'],['admin','financeiro'],true))throw new RuntimeException('Sem permissão para alterar vencimento.');}
    $s=$pdo->prepare('INSERT INTO billing_cycle_due_events(receivable_id,previous_due_date,new_due_date,change_type,recorded_by,recorded_by_name,recorded_at_utc) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())');$s->execute([$id,$before,$after,$type,$author,$actor['name']]);
}

function billing_cycle_has_preserved_dates(PDO $pdo,array $account):bool
{
    if(!billing_cycles_active())return false;$actual=ticket_financial_date_sql('t');
    $s=$pdo->prepare("SELECT COUNT(*) FROM billing_cycle_tickets b JOIN tickets t ON t.id=b.ticket_id AND t.client_id=b.client_id WHERE b.client_id=? AND b.competence=? AND t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND ({$actual}<? OR {$actual}>?)");$s->execute([(int)$account['client_id'],$account['competence'],$account['cycle_start'],$account['cycle_end']]);return (int)$s->fetchColumn()>0;
}
