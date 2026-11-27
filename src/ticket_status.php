<?php
declare(strict_types=1);
require_once __DIR__.'/billing_cycles.php';
function ticket_status_active():bool { return true; }
function ticket_status_date(string $value):string
{
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);$errors=DateTimeImmutable::getLastErrors();
    if(!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D',$value)||!$date||($errors&&($errors['warning_count']||$errors['error_count']))||$date->format('Y-m-d')!==$value)throw new RuntimeException('Informe uma data de status válida.');
    return $value;
}
function ticket_status_base_month(string $date):string
{
    $base=new DateTimeImmutable(substr($date,0,7).'-01');if((int)substr($date,8,2)>=16)$base=$base->modify('+1 month');$month=$base->format('Y-m');
    if(!preg_match('/^[1-9][0-9]{3}-[0-9]{2}$/D',$month))throw new RuntimeException('A data ultrapassa o intervalo de competências suportado.');return $month;
}
function ticket_status_current(PDO $pdo,int $ticket):?array
{
    if(!ticket_status_active()||$ticket<=0)return null;
    $s=$pdo->prepare('SELECT e.*,e.id event_id FROM ticket_status_current c JOIN ticket_status_events e ON e.ticket_id=c.ticket_id AND e.id=c.event_id WHERE c.ticket_id=?');$s->execute([$ticket]);return $s->fetch(PDO::FETCH_ASSOC)?:null;
}
function ticket_financial_reference(PDO $pdo,int $ticket,string $fallback):string
{
    if(!ticket_status_active()||$ticket<=0)return substr($fallback,0,10);
    $current=ticket_status_current($pdo,$ticket);if($current)return $current['effective_date'];
    $s=$pdo->prepare('SELECT financial_reference_date FROM ticket_status_legacy_reference WHERE ticket_id=?');$s->execute([$ticket]);return $s->fetchColumn()?:substr($fallback,0,10);
}
/** Safe SQL expression for a static alias; the fallback preserves existing legacy membership. */
function ticket_status_effective_sql(string $alias='t'):string
{
    if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$alias))throw new LogicException('Alias inválido.');
    return ticket_status_active()?'(SELECT se.effective_date FROM ticket_status_current sc JOIN ticket_status_events se ON se.id=sc.event_id AND se.ticket_id=sc.ticket_id WHERE sc.ticket_id='.$alias.'.id)':'NULL';
}
function ticket_financial_date_sql(string $alias='t'):string
{
    if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$alias))throw new LogicException('Alias inválido.');
    if(!ticket_status_active())return 'DATE('.$alias.'.occurred_at)';
    return 'COALESCE('.ticket_status_effective_sql($alias).',(SELECT sl.financial_reference_date FROM ticket_status_legacy_reference sl WHERE sl.ticket_id='.$alias.'.id),DATE('.$alias.'.occurred_at))';
}
function ticket_visit_order_sql(string $alias='t'):string
{
    if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$alias))throw new LogicException('Alias inválido.');
    if(!ticket_status_active())return $alias.'.occurred_at,'.$alias.'.id';
    // Legacy ties retain their old ordering; newly dated ties use the first
    // billable registration in the current continuous billable sequence.
    $first='(SELECT se.first_billable_event_id FROM ticket_status_current sc JOIN ticket_status_events se ON se.id=sc.event_id AND se.ticket_id=sc.ticket_id WHERE sc.ticket_id='.$alias.'.id)';
    return 'COALESCE('.$first.',0),CASE WHEN '.$first.' IS NULL THEN COALESCE((SELECT sl.legacy_order_at FROM ticket_status_legacy_reference sl WHERE sl.ticket_id='.$alias.'.id),'.$alias.'.occurred_at) END,'.$alias.'.id';
}
function ticket_status_resolve(PDO $pdo,int $ticket,string $status,mixed $input,string $opening,bool $lock=false,?int $clientId=null):array
{
    if($lock&&!$pdo->inTransaction())throw new LogicException('Conferência de status exige transação.');
    if(!ticket_status_active()){
        $previous=null;if($ticket>0){$s=$pdo->prepare('SELECT occurred_at FROM tickets WHERE id=?');$s->execute([$ticket]);$previous=substr((string)$s->fetchColumn(),0,10);}
        return ['date'=>null,'financial_date'=>substr($opening,0,10),'financial_date_changed'=>$previous!==null&&$previous!==substr($opening,0,10),'event_type'=>null,'signature'=>null];
    }
    if(!in_array($status,['aberto','pendente','solucionado','fechado','cancelado'],true)||!is_string($input))throw new RuntimeException('Status ou data inválidos.');
    $opening=ticket_status_date(substr($opening,0,10));$old=null;$current=null;
    if($ticket){$s=$pdo->prepare('SELECT status,occurred_at,client_id FROM tickets WHERE id=? AND deleted_at IS NULL'.($lock?' FOR UPDATE':''));$s->execute([$ticket]);$old=$s->fetch(PDO::FETCH_ASSOC);if(!$old)throw new RuntimeException('Chamado não encontrado.');$current=ticket_status_current($pdo,$ticket);
        if($current&&$current['status']!==$old['status'])throw new RuntimeException('O histórico de status precisa de conferência antes de alterar.');
    }
    $input=trim($input);$changedStatus=!$old||$old['status']!==$status;
    $date=$input!==''?ticket_status_date($input):($changedStatus?ticket_financial_today()->format('Y-m-d'):($current['effective_date']??null));
    if($date!==null&&$date<$opening)throw new RuntimeException('A data do status não pode ser anterior à data de abertura do chamado.');
    $event=!$old?'criacao':($changedStatus?'alteracao_status':($date!==($current['effective_date']??null)?($current?'correcao_data':'confirmacao_legada'):null));
    $pin=billing_cycle_assignment($pdo,$ticket);$targetClient=$clientId??(isset($old['client_id'])?(int)$old['client_id']:0);$clientChanged=$old&&(int)$old['client_id']!==$targetClient;
    $financial=$date??($old?ticket_financial_reference($pdo,$ticket,$old['occurred_at']):$opening);
    $base=billing_cycles_active()?($event!==null||$clientChanged||!$pin?billing_cycle_month($financial,billing_cycle_client($pdo,$targetClient)):$pin['competence']):($event!==null?ticket_status_base_month($date):null);
    if(($event!==null||$clientChanged)&&$base!==null&&in_array($status,['fechado','solucionado'],true)&&$base<ticket_financial_today()->format('Y-m'))throw new RuntimeException('A data do status não pode lançar cobrança ou atendimento em competência anterior bloqueada.');
    $before=$old?ticket_financial_reference($pdo,$ticket,$old['occurred_at']):$opening;
    $financial=$date??($old?$before:$opening);
    return ['date'=>$date,'financial_date'=>$financial,'financial_date_changed'=>$before!==$financial||(billing_cycles_active()&&$pin&&$pin['competence']!==$base),'event_type'=>$event,'base_competence'=>$base,'client_id'=>$targetClient,'signature'=>[$old['status']??null,$old['occurred_at']??null,$current['event_id']??null,$old['client_id']??null]];
}
function ticket_status_save(PDO $pdo,int $ticket,string $status,array $context,int $author):void
{
    if(!ticket_status_active())return;
    if($context['event_type']===null){if(billing_cycles_active())billing_cycle_assign($pdo,$ticket,(int)$context['client_id'],$context['base_competence'],null,'remanejamento',$author);return;}
    if(!$pdo->inTransaction())throw new LogicException('Status e financeiro exigem transação conjunta.');
    $s=$pdo->prepare('SELECT name,role FROM users WHERE id=?');$s->execute([$author]);$actor=$s->fetch(PDO::FETCH_ASSOC);
    if(!$actor||!in_array($actor['role'],['admin','tecnico'],true))throw new RuntimeException('Usuário sem permissão para alterar status.');
    $previous=ticket_status_current($pdo,$ticket);$billable=in_array($status,['fechado','solucionado'],true);
    $wasBillable=in_array($previous['status']??($context['signature'][0]??''),['fechado','solucionado'],true);
    $retainOrder=$billable&&$wasBillable;
    // Snapshot of the currently deployed cycle engine; new customer-group cuts are a later migration.
    $s=$pdo->prepare('INSERT INTO ticket_status_events(ticket_id,status,effective_date,base_competence,recorded_at_utc,recorded_by,recorded_by_name,event_type) VALUES(?,?,?,?,UTC_TIMESTAMP(),?,?,?)');$s->execute([$ticket,$status,$context['date'],($context['base_competence']??ticket_status_base_month($context['date'])),$author,$actor['name'],$context['event_type']]);$event=(int)$pdo->lastInsertId();
    if($billable){$first=$retainOrder?($previous['first_billable_event_id']??null):$event;$s=$pdo->prepare('UPDATE ticket_status_events SET first_billable_event_id=? WHERE id=?');$s->execute([$first,$event]);}
    $s=$pdo->prepare('INSERT INTO ticket_status_current(ticket_id,event_id) VALUES(?,?) ON DUPLICATE KEY UPDATE event_id=VALUES(event_id)');$s->execute([$ticket,$event]);
    if(billing_cycles_active())billing_cycle_assign($pdo,$ticket,(int)$context['client_id'],$context['base_competence'],$event,'evento',$author);
}
