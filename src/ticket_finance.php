<?php
declare(strict_types=1);
require_once __DIR__.'/ticket_monthly_lock.php';
require_once __DIR__.'/contract_billing.php';

function finance_cents(mixed $value): int
{
    if(is_float($value))$value=number_format($value,2,'.','');
    $value=(string)$value;
    if(!preg_match('/^(-?)([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D',$value,$m))throw new RuntimeException('Valor financeiro inválido; confira os dados antes de alterar.');
    return ($m[1]==='-'?-1:1)*((int)$m[2]*100+(int)str_pad($m[3]??'',2,'0'));
}
function finance_decimal(int $cents):string
{
    if($cents<0||$cents>999999999999)throw new RuntimeException('Valor financeiro fora do limite permitido.');
    return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
}
function finance_gate_state():WeakMap {static $map;return $map??=new WeakMap();}
function finance_gate_enter(PDO $pdo):bool
{
    $state=finance_gate_state();if(isset($state[$pdo]))return false;
    $name='helpdesk_finance_'.sha1((string)($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?$pdo->query('SELECT DATABASE()')->fetchColumn():'sqlite'));
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $s=$pdo->prepare('SELECT GET_LOCK(?,10)');$s->execute([$name]);
        if((int)$s->fetchColumn()!==1)throw new RuntimeException('Há outra operação financeira em andamento. Aguarde e tente novamente.');
    }
    $state[$pdo]=$name;return true;
}
function finance_gate_leave(PDO $pdo,bool $owned):void
{
    $state=finance_gate_state();if(!$owned||!isset($state[$pdo]))return;$name=$state[$pdo];unset($state[$pdo]);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){$s=$pdo->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$name]);}
}
function finance_request_gate(PDO $pdo):void
{
    $owned=finance_gate_enter($pdo);
    if($owned)register_shutdown_function(static function()use($pdo):void{try{finance_gate_leave($pdo,true);}catch(Throwable){}});
}
function finance_is_settled(array $r):bool
{
    $activity=0;foreach(['monthly_fee','services_amount','materials_amount','extra_visits_amount','previous_balance','paid_amount','discount_amount','advances_amount'] as $key)$activity+=abs(finance_cents($r[$key]??0));
    return $activity>0&&finance_cents($r['paid_amount'])>=finance_cents($r['total_amount']);
}
function finance_assert_open(array $r):void
{
    if(!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D',(string)$r['competence'])||$r['closed_at']!==null||$r['competence']<ticket_financial_today()->format('Y-m')){
        throw new RuntimeException('A competência financeira está bloqueada. Nenhuma alteração foi mantida.');
    }
}
function finance_account(PDO $pdo,int $id,bool $lock=false):?array
{
    $s=$pdo->prepare('SELECT * FROM receivables WHERE id=?'.($lock?' FOR UPDATE':''));$s->execute([$id]);return $s->fetch(PDO::FETCH_ASSOC)?:null;
}
/** Actual membership in the current financial model, including free visits and installment billing. */
function finance_account_ticket_ids(PDO $pdo,array $r):array
{
    $dateSql=billing_cycle_membership_sql('t');
    $c=$pdo->prepare('SELECT has_contract FROM clients WHERE id=?');$c->execute([(int)$r['client_id']]);$contract=(int)$c->fetchColumn();
    $s=$pdo->prepare("SELECT t.id FROM tickets t WHERE t.client_id=? AND t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND (EXISTS(SELECT 1 FROM ticket_billing_installments b WHERE b.ticket_id=t.id AND b.receivable_id=?) OR ({$dateSql} BETWEEN ? AND ? AND ((?=1 AND t.service_type='presencial') OR NOT EXISTS(SELECT 1 FROM ticket_billing_installments b WHERE b.ticket_id=t.id) OR ((t.billed_at IS NULL OR t.receivable_id=?) AND ((t.service_charged=1 AND t.service_amount>0 AND NOT EXISTS(SELECT 1 FROM ticket_billing_installments b WHERE b.ticket_id=t.id AND b.charge_type='servico')) OR (EXISTS(SELECT 1 FROM ticket_materials tm WHERE tm.ticket_id=t.id AND tm.total_price>0) AND NOT EXISTS(SELECT 1 FROM ticket_billing_installments b WHERE b.ticket_id=t.id AND b.charge_type='materiais'))))))) ORDER BY t.id");
    $s->execute([(int)$r['client_id'],(int)$r['id'],$r['cycle_start'],$r['cycle_end'],$contract,(int)$r['id']]);return array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN));
}
function finance_observe_settlement(PDO $pdo,int $accountId):void
{
    if(!$pdo->inTransaction())throw new LogicException('Registro de quitação exige transação.');
    $r=finance_account($pdo,$accountId,true);if(!$r||!finance_is_settled($r))return;
    if($r['competence']<ticket_financial_today()->format('Y-m'))return; // The monthly lock already protects historical calls.
    contract_preserve_settled_visits($pdo,$r,finance_visit_prices($pdo,$r));
    $find=$pdo->prepare('SELECT id FROM ticket_financial_locks WHERE ticket_id=? AND receivable_id=? AND released_at IS NULL');
    $insert=$pdo->prepare('INSERT INTO ticket_financial_locks(ticket_id,receivable_id,total_at_lock,paid_at_lock,discount_at_lock) VALUES(?,?,?,?,?)');
    foreach(finance_account_ticket_ids($pdo,$r) as $ticket){
        $find->execute([$ticket,$accountId]);if($find->fetchColumn())continue;
        $insert->execute([$ticket,$accountId,$r['total_amount'],$r['paid_amount'],$r['discount_amount']]);
    }
}
function finance_release_after_reversal(PDO $pdo,int $accountId,string $reason,?int $author):void
{
    if(!$pdo->inTransaction()||!in_array($reason,['estorno_pagamento','estorno_desconto'],true))throw new LogicException('Liberação inválida.');
    $r=finance_account($pdo,$accountId,true);if(!$r)throw new RuntimeException('Conta não encontrada.');finance_assert_open($r);
    if(finance_is_settled($r))return;
    $s=$pdo->prepare('UPDATE ticket_financial_locks SET released_at=CURRENT_TIMESTAMP,release_reason=?,released_by=? WHERE receivable_id=? AND released_at IS NULL');$s->execute([$reason,$author,$accountId]);
    if(contract_billing_active()){$s=$pdo->prepare('UPDATE contract_billing_accounts SET monthly_locked=0 WHERE receivable_id=?');$s->execute([$accountId]);$s=$pdo->prepare('DELETE FROM contract_billing_visit_prices WHERE receivable_id=?');$s->execute([$accountId]);}
}
function finance_ticket_locked(PDO $pdo,int $ticket):bool
{
    if($ticket<=0)return false;
    $s=$pdo->prepare('SELECT id FROM ticket_financial_locks WHERE ticket_id=? AND released_at IS NULL LIMIT 1');$s->execute([$ticket]);if($s->fetchColumn())return true;
    $s=$pdo->prepare('SELECT client_id,status FROM tickets WHERE id=? AND deleted_at IS NULL');$s->execute([$ticket]);$t=$s->fetch(PDO::FETCH_ASSOC);
    if(!$t||!in_array($t['status'],['fechado','solucionado'],true))return false;
    $s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence>=? ORDER BY competence,id');$s->execute([(int)$t['client_id'],ticket_financial_today()->format('Y-m')]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $r)if(finance_is_settled($r)&&in_array($ticket,finance_account_ticket_ids($pdo,$r),true))return true;
    return false;
}
function finance_visit_prices(PDO $pdo,array $r,?array $settings=null):array
{
    $dateSql=billing_cycle_membership_sql('tickets');$visitActualDateSql=ticket_financial_date_sql('tickets');$visitOrderSql=ticket_visit_order_sql('tickets');
    if($settings!==null)$c=$settings;else{$s=$pdo->prepare('SELECT has_contract,extra_visit_fee FROM clients WHERE id=?');$s->execute([(int)$r['client_id']]);$c=$s->fetch(PDO::FETCH_ASSOC);}
    $protected=[];if(contract_billing_active()){$freeze=$r['closed_at']!==null||$r['competence']<ticket_financial_today()->format('Y-m')||finance_is_settled($r);$filter=$freeze?'':' AND EXISTS(SELECT 1 FROM ticket_financial_locks l WHERE l.receivable_id=p.receivable_id AND l.ticket_id=p.ticket_id AND l.released_at IS NULL)';$s=$pdo->prepare('SELECT p.ticket_id,p.amount FROM contract_billing_visit_prices p WHERE p.receivable_id=?'.$filter);$s->execute([(int)$r['id']]);foreach($s->fetchAll(PDO::FETCH_ASSOC) as $p)$protected[(int)$p['ticket_id']]=finance_cents($p['amount']);}
    $s=$pdo->prepare("SELECT id FROM tickets WHERE client_id=? AND {$dateSql} BETWEEN ? AND ? AND deleted_at IS NULL AND status IN ('fechado','solucionado') AND service_type='presencial' ORDER BY {$visitActualDateSql},{$visitOrderSql}");$s->execute([(int)$r['client_id'],$r['cycle_start'],$r['cycle_end']]);
    $prices=[];$first=true;foreach($s->fetchAll(PDO::FETCH_COLUMN) as $id){$prices[(int)$id]=$protected[(int)$id]??(!empty($c['has_contract'])&&!$first?finance_cents($c['extra_visit_fee']):0);$first=false;}return $prices;
}
function finance_prepare_ticket(PDO $pdo,int $ticket,int $newClient):array
{
    if(!$pdo->inTransaction()||!isset(finance_gate_state()[$pdo]))throw new LogicException('Edição exige transação e coordenação financeira.');
    $old=null;
    if($ticket>0){$s=$pdo->prepare('SELECT * FROM tickets WHERE id=? FOR UPDATE');$s->execute([$ticket]);$old=$s->fetch(PDO::FETCH_ASSOC);if(!$old)throw new RuntimeException('Chamado não encontrado.');
        detach_mismatched_ticket_billing($pdo,$ticket,'servico');detach_mismatched_ticket_billing($pdo,$ticket,'materiais');}
    $clients=array_values(array_unique(array_filter([$newClient,(int)($old['client_id']??0)])));sort($clients,SORT_NUMERIC);
    $ctx=['old'=>$old,'accounts'=>[],'visits'=>[],'first_visits'=>[],'schedules'=>[],'clients'=>$clients];
    foreach($clients as $client){
        $s=$pdo->prepare('SELECT id,has_contract FROM clients WHERE id=? FOR UPDATE');$s->execute([$client]);$lockedClient=$s->fetch(PDO::FETCH_ASSOC);if(!$lockedClient)throw new RuntimeException('Cliente não encontrado.');
        $s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence>=? ORDER BY competence,id FOR UPDATE');$s->execute([$client,ticket_financial_today()->format('Y-m')]);
        foreach($s->fetchAll(PDO::FETCH_ASSOC) as $r){
            finance_observe_settlement($pdo,(int)$r['id']);$ctx['accounts'][(int)$r['id']]=$r;
            $prices=finance_visit_prices($pdo,$r);$first=array_key_first($prices);
            if(billing_cycles_active()&&!empty($lockedClient['has_contract'])&&$first!==null&&finance_ticket_locked($pdo,$first))$ctx['first_visits'][(int)$r['id']]=$first;
            foreach($prices as $id=>$price)if(finance_ticket_locked($pdo,$id))$ctx['visits'][(int)$r['id']][$id]=$price;
        }
    }
    if($ticket>0){$s=$pdo->prepare('SELECT * FROM ticket_billing_installments WHERE ticket_id=? ORDER BY charge_type,installment_number,id');$s->execute([$ticket]);foreach($s->fetchAll(PDO::FETCH_ASSOC) as $b)$ctx['schedules'][$b['charge_type']][]=$b;}
    return $ctx;
}
function finance_preserve_due_dates(array $plan,array $old):array
{
    if(count($plan)!==count($old))return $plan;
    foreach($plan as $i=>$row)if((int)$row['installment_number']!==(int)$old[$i]['installment_number']||(int)$row['installment_count']!==(int)$old[$i]['installment_count'])return $plan;
    foreach($plan as $i=>&$row)$row['due_date']=$old[$i]['due_date'];unset($row);return $plan;
}
function finance_save_plans(PDO $pdo,int $ticket,array $plans,array $ctx,bool $preserveDates):void
{
    $s=$pdo->prepare('SELECT client_id,status FROM tickets WHERE id=?');$s->execute([$ticket]);$t=$s->fetch(PDO::FETCH_ASSOC);$billable=in_array($t['status'],['fechado','solucionado'],true);
    if($billable&&billing_cycles_active()){$pin=billing_cycle_assignment($pdo,$ticket);if(!$pin||(int)$pin['client_id']!==(int)$t['client_id'])throw new RuntimeException('Enquadramento financeiro precisa de conferência.');foreach($ctx['accounts'] as $r)if((int)$r['client_id']===(int)$t['client_id']&&$r['competence']===$pin['competence'])finance_assert_open($r);}
    if($billable&&!billing_cycles_active()){$s=$pdo->prepare('SELECT occurred_at FROM tickets WHERE id=?');$s->execute([$ticket]);$date=ticket_financial_reference($pdo,$ticket,(string)$s->fetchColumn());$s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND ? BETWEEN cycle_start AND cycle_end');$s->execute([(int)$t['client_id'],$date]);foreach($s->fetchAll(PDO::FETCH_ASSOC) as $r)finance_assert_open($r);}
    foreach(['servico','materiais'] as $type){
        $old=$ctx['schedules'][$type]??[];$plan=$plans[$type]??[];
        if($preserveDates)$plan=finance_preserve_due_dates($plan,$old);
        $remaining=[];foreach($old as $row)$remaining[(int)$row['id']]=$row;
        foreach($plan as $row){
            $month=substr($row['due_date'],0,7);$account=null;
            if($billable){
                if(!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D',$month)||$month<ticket_financial_today()->format('Y-m'))throw new RuntimeException('A cobrança não pode ser lançada em competência anterior. Nenhuma alteração foi mantida.');
                foreach($ctx['accounts'] as $r)if((int)$r['client_id']===(int)$t['client_id']&&$r['competence']===$month){finance_assert_open($r);if($account!==null)throw new RuntimeException('Competência duplicada; confira os dados.');$account=(int)$r['id'];}
            }
            $matching=null;foreach($remaining as $id=>$oldRow)if((int)$oldRow['installment_number']===(int)$row['installment_number']&&(int)$oldRow['installment_count']===(int)$row['installment_count']&&$oldRow['due_date']===$row['due_date']){$matching=$id;break;}
            $amount=finance_decimal(finance_cents($row['amount']));
            if($matching!==null){$oldRow=$remaining[$matching];unset($remaining[$matching]);
                if(finance_cents($oldRow['amount'])!==finance_cents($amount)||($oldRow['receivable_id']===null?null:(int)$oldRow['receivable_id'])!==$account){$s=$pdo->prepare('UPDATE ticket_billing_installments SET amount=?,receivable_id=? WHERE id=?');$s->execute([$amount,$account,$matching]);}
            }else{$s=$pdo->prepare('INSERT INTO ticket_billing_installments(ticket_id,charge_type,installment_number,installment_count,due_date,amount,receivable_id) VALUES(?,?,?,?,?,?,?)');$s->execute([$ticket,$type,(int)$row['installment_number'],(int)$row['installment_count'],$row['due_date'],$amount,$account]);}
        }
        foreach(array_keys($remaining) as $id){$s=$pdo->prepare('DELETE FROM ticket_billing_installments WHERE id=?');$s->execute([$id]);}
    }
    $s=$pdo->prepare('SELECT DISTINCT receivable_id FROM ticket_billing_installments WHERE ticket_id=? AND receivable_id IS NOT NULL');$s->execute([$ticket]);$ids=$s->fetchAll(PDO::FETCH_COLUMN);
    $s=$pdo->prepare('UPDATE tickets SET receivable_id=? WHERE id=?');$s->execute([count($ids)===1?(int)$ids[0]:null,$ticket]);
}
/** Read-only projection of the existing billing rules; no dates or historical charges are reconstructed. */
function finance_components(PDO $pdo,array $r):array
{
    $dateSql=billing_cycle_membership_sql('t');
    $totals=['servico'=>0,'materiais'=>0];
    $s=$pdo->prepare("SELECT b.charge_type,b.amount FROM ticket_billing_installments b JOIN tickets t ON t.id=b.ticket_id WHERE t.client_id=? AND t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND SUBSTR(b.due_date,1,7)=? AND (b.receivable_id IS NULL OR b.receivable_id=?)");$s->execute([(int)$r['client_id'],$r['competence'],(int)$r['id']]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $b)$totals[$b['charge_type']]+=finance_cents($b['amount']);
    $s=$pdo->prepare("SELECT t.id,t.service_charged,t.service_amount FROM tickets t WHERE t.client_id=? AND {$dateSql} BETWEEN ? AND ? AND t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND (t.billed_at IS NULL OR t.receivable_id=?) AND NOT EXISTS(SELECT 1 FROM ticket_billing_installments b WHERE b.ticket_id=t.id AND b.charge_type='servico')");$s->execute([(int)$r['client_id'],$r['cycle_start'],$r['cycle_end'],(int)$r['id']]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $t)if($t['service_charged'])$totals['servico']+=finance_cents($t['service_amount']);
    $s=$pdo->prepare("SELECT tm.total_price FROM ticket_materials tm JOIN tickets t ON t.id=tm.ticket_id WHERE t.client_id=? AND {$dateSql} BETWEEN ? AND ? AND t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND (t.billed_at IS NULL OR t.receivable_id=?) AND NOT EXISTS(SELECT 1 FROM ticket_billing_installments b WHERE b.ticket_id=t.id AND b.charge_type='materiais')");$s->execute([(int)$r['client_id'],$r['cycle_start'],$r['cycle_end'],(int)$r['id']]);
    foreach($s->fetchAll(PDO::FETCH_COLUMN) as $amount)$totals['materiais']+=finance_cents($amount);
    $totals['visitas']=array_sum(finance_visit_prices($pdo,$r));return $totals;
}
function finance_finish_ticket(PDO $pdo,array $ctx):void
{
    $today=ticket_financial_today();
    foreach($ctx['accounts'] as $id=>$old){
        $r=finance_account($pdo,$id,true);$parts=finance_components($pdo,$r);$newVisits=finance_visit_prices($pdo,$r);
        if(isset($ctx['first_visits'][$id])&&array_key_first($newVisits)!==$ctx['first_visits'][$id])throw new RuntimeException('A alteração mudaria a primeira visita de uma cobrança já quitada. Nenhuma alteração foi mantida.');
        foreach($ctx['visits'][$id]??[] as $ticket=>$price)if(!array_key_exists($ticket,$newVisits)||$newVisits[$ticket]!==$price)throw new RuntimeException('A alteração mudaria a cobrança de uma visita já quitada. Nenhuma alteração foi mantida.');
        $previous=finance_cents($r['previous_balance']);
        if(function_exists('financial_closure_active')&&financial_closure_active($pdo))$previous=financial_closure_previous($pdo,(int)$r['id']);
        elseif($r['competence']>$today->format('Y-m')){
            // Preserve the existing calculator's rule for already-created future balances; full monthly transport is a later delivery.
            $s=$pdo->prepare('SELECT total_amount,paid_amount FROM receivables WHERE client_id=? AND competence<? AND due_date<? ORDER BY competence DESC LIMIT 1');$s->execute([(int)$r['client_id'],$r['competence'],$today->format('Y-m-d')]);$prior=$s->fetch(PDO::FETCH_ASSOC);$previous=$prior?max(0,finance_cents($prior['total_amount'])-finance_cents($prior['paid_amount'])):0;
        }
        $newTotal=max(0,finance_cents($r['monthly_fee'])+$parts['servico']+$parts['materiais']+$parts['visitas']+$previous-finance_cents($r['discount_amount'])-finance_cents($r['advances_amount']));$paid=finance_cents($r['paid_amount']);
        if($newTotal<$paid)throw new RuntimeException('Alteração não permitida: a dívida resultante ficaria menor que o valor já recebido. Nenhuma alteração foi mantida.');
        $changed=$parts['servico']!==finance_cents($r['services_amount'])||$parts['materiais']!==finance_cents($r['materials_amount'])||$parts['visitas']!==finance_cents($r['extra_visits_amount'])||$previous!==finance_cents($r['previous_balance'])||$newTotal!==finance_cents($r['total_amount']);
        if($changed){finance_assert_open($r);$s=$pdo->prepare('UPDATE receivables SET services_amount=?,materials_amount=?,extra_visits_amount=?,previous_balance=?,total_amount=?,status=? WHERE id=?');$s->execute([finance_decimal($parts['servico']),finance_decimal($parts['materiais']),finance_decimal($parts['visitas']),finance_decimal($previous),finance_decimal($newTotal),$paid>=$newTotal?'pago':($paid>0?'parcial':'pendente'),$id]);}
        $s=$pdo->prepare("UPDATE ticket_billing_installments SET receivable_id=? WHERE receivable_id IS NULL AND SUBSTR(due_date,1,7)=? AND ticket_id IN (SELECT id FROM tickets WHERE client_id=? AND deleted_at IS NULL AND status IN ('fechado','solucionado'))");$s->execute([$id,$r['competence'],(int)$r['client_id']]);
    }
    foreach(array_keys($ctx['accounts']) as $id)finance_observe_settlement($pdo,$id);
}
