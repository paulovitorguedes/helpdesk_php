<?php
declare(strict_types=1);

function contract_billing_active():bool { return true; }

/** Only new contract starts use this rule; existing ticket schedules are not migrated. */
function contract_first_competence(string $date,int $dueDay):string
{
    if(!in_array($dueDay,[10,20],true))throw new RuntimeException('Contrato exige vencimento dia 10 ou dia 20.');
    $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date);$errors=DateTimeImmutable::getLastErrors();
    if(!$day||($errors&&($errors['warning_count']||$errors['error_count']))||$day->format('Y-m-d')!==$date||!preg_match('/^[1-9][0-9]{3}-/D',$date))throw new RuntimeException('Data de início do contrato inválida.');
    $month=$day->modify('first day of this month');
    if((int)$day->format('d')>($dueDay===10?5:15))$month=$month->modify('+1 month');
    if(!preg_match('/^[1-9][0-9]{3}-[0-9]{2}$/D',$month->format('Y-m')))throw new RuntimeException('Competência fora do intervalo suportado.');
    return $month->format('Y-m');
}

function contract_state(PDO $pdo,int $client,bool $lock=false):?array
{
    if(!contract_billing_active())return null;
    $s=$pdo->prepare('SELECT * FROM contract_billing_states WHERE client_id=?'.($lock?' FOR UPDATE':''));$s->execute([$client]);return $s->fetch(PDO::FETCH_ASSOC)?:null;
}

function contract_monthly_amount(PDO $pdo,array $client,string $competence,?array $account):string
{
    if(!contract_billing_active())return !empty($client['has_contract'])?(string)$client['monthly_fee']:'0.00';
    if($account){$snapshot=$pdo->prepare('SELECT monthly_fee,monthly_locked FROM contract_billing_accounts WHERE receivable_id=?');$snapshot->execute([(int)$account['id']]);$saved=$snapshot->fetch(PDO::FETCH_ASSOC);if($saved&&!empty($saved['monthly_locked']))return (string)$saved['monthly_fee'];}
    // Settlement freezes the monthly component, not the creation of later eligible ticket charges.
    if($account&&($account['closed_at']!==null||$account['competence']<ticket_financial_today()->format('Y-m')||finance_is_settled($account)))return (string)$account['monthly_fee'];
    $state=contract_state($pdo,(int)$client['id']);if(!$state)throw new RuntimeException('A vigência do contrato precisa de conferência.');
    if($state['first_competence']!==null&&$competence<$state['first_competence'])return '0.00';
    if($state['last_competence']!==null&&$competence>$state['last_competence'])return '0.00';
    if($client['status']!=='ativo'){
        // Inactivation preserves the last owed monthly fee, even if the account was not yet generated.
        return $state['last_competence']!==null&&$competence===$state['last_competence']?(string)$state['last_monthly_fee']:'0.00';
    }
    return !empty($client['has_contract'])?(string)$client['monthly_fee']:'0.00';
}

function contract_account_settings(PDO $pdo,array $account):array
{
    $s=$pdo->prepare('SELECT has_contract,extra_visit_fee FROM clients WHERE id=?');$s->execute([(int)$account['client_id']]);$fallback=$s->fetch(PDO::FETCH_ASSOC);
    if(!$fallback)throw new RuntimeException('Cliente não encontrado.');
    if(!contract_billing_active())return $fallback;
    $s=$pdo->prepare('SELECT has_contract,extra_visit_fee FROM contract_billing_accounts WHERE receivable_id=?');$s->execute([(int)$account['id']]);
    // A new account receives its snapshot inside its creation transaction.
    return $s->fetch(PDO::FETCH_ASSOC)?:$fallback;
}

function contract_refresh_account(PDO $pdo,array $account,array $client):void
{
    if(!contract_billing_active())return;
    if(!$pdo->inTransaction())throw new LogicException('Condições de cobrança exigem transação.');
    $s=$pdo->prepare('SELECT receivable_id FROM contract_billing_accounts WHERE receivable_id=?');$s->execute([(int)$account['id']]);$exists=(bool)$s->fetchColumn();
    if($exists&&($account['closed_at']!==null||$account['competence']<ticket_financial_today()->format('Y-m')||finance_is_settled($account)))return;
    $s=$pdo->prepare('INSERT INTO contract_billing_accounts(receivable_id,has_contract,monthly_fee,extra_visit_fee,observed_at_utc) VALUES(?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE observed_at_utc=IF(has_contract<>VALUES(has_contract) OR extra_visit_fee<>VALUES(extra_visit_fee) OR (monthly_locked=0 AND monthly_fee<>VALUES(monthly_fee)),VALUES(observed_at_utc),observed_at_utc),has_contract=VALUES(has_contract),monthly_fee=IF(monthly_locked=1,monthly_fee,VALUES(monthly_fee)),extra_visit_fee=VALUES(extra_visit_fee)');
    $s->execute([(int)$account['id'],(int)$client['has_contract'],$account['monthly_fee'],$client['extra_visit_fee']]);
}

function contract_preserve_settled_visits(PDO $pdo,array $account,array $prices):void
{
    if(!contract_billing_active())return;
    if(!$pdo->inTransaction())throw new LogicException('Preservação de visitas exige transação.');
    if(finance_is_settled($account)){$s=$pdo->prepare('UPDATE contract_billing_accounts SET monthly_fee=?,monthly_locked=1 WHERE receivable_id=?');$s->execute([$account['monthly_fee'],(int)$account['id']]);}
    $s=$pdo->prepare('INSERT INTO contract_billing_visit_prices(receivable_id,ticket_id,amount,observed_at_utc) VALUES(?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE observed_at_utc=IF(amount<>VALUES(amount),VALUES(observed_at_utc),observed_at_utc),amount=VALUES(amount)');
    foreach($prices as $ticket=>$price)$s->execute([(int)$account['id'],$ticket,finance_decimal($price)]);
}

/** Capture the real configuration change; never invent the original contract signing date. */
function contract_record_change(PDO $pdo,int $id,?array $before,array $after,int $author):void
{
    if(!contract_billing_active())return;
    if(!$pdo->inTransaction()||!isset(finance_gate_state()[$pdo]))throw new LogicException('Alteração contratual exige transação e coordenação financeira.');
    $fields=['status','has_contract','due_day','monthly_fee','extra_visit_fee'];$changed=$before===null;
    foreach($fields as $field)if($before!==null&&(string)$before[$field]!==(string)$after[$field])$changed=true;
    if(!$changed)return;
    $s=$pdo->prepare("SELECT id,name,role FROM users WHERE id=?");$s->execute([$author]);$actor=$s->fetch(PDO::FETCH_ASSOC);
    if(!$actor||!in_array($actor['role'],['admin','financeiro'],true))throw new RuntimeException('Sem permissão para alterar condições contratuais.');
    $state=contract_state($pdo,$id,true);
    if($before!==null&&!$state)throw new RuntimeException('A vigência do contrato precisa de conferência antes de salvar.');
    $first=$state['first_competence']??null;$last=$state['last_competence']??null;$lastFee=$state['last_monthly_fee']??'0.00';
    if(!empty($after['has_contract'])&&($before===null||empty($before['has_contract'])))$first=contract_first_competence(ticket_financial_today()->format('Y-m-d'),(int)$after['due_day']);
    if($after['status']==='inativo'&&($before===null||$before['status']==='ativo')){$last=ticket_financial_today()->format('Y-m');$lastFee=!empty($before['has_contract'])?$before['monthly_fee']:(!empty($after['has_contract'])?$after['monthly_fee']:'0.00');}
    if($after['status']==='ativo')$last=null;
    $s=$pdo->prepare('INSERT INTO contract_billing_states(client_id,first_competence,last_competence,last_monthly_fee,observed_month,observed_at_utc) VALUES(?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE first_competence=VALUES(first_competence),last_competence=VALUES(last_competence),last_monthly_fee=VALUES(last_monthly_fee),observed_at_utc=VALUES(observed_at_utc)');
    $s->execute([$id,$first,$last,$lastFee,ticket_financial_today()->format('Y-m')]);
    // Refuse a configuration that would make an eligible account smaller than its receipts.
    $s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence>=? ORDER BY competence,id FOR UPDATE');$s->execute([$id,ticket_financial_today()->format('Y-m')]);
    $currentClient=$after+['id'=>$id];
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $account){
        if($account['closed_at']!==null)continue;
        $monthly=finance_cents(contract_monthly_amount($pdo,$currentClient,$account['competence'],$account));
        $visits=array_sum(finance_visit_prices($pdo,$account));
        $projected=finance_cents($account['total_amount'])+$monthly-finance_cents($account['monthly_fee'])+$visits-finance_cents($account['extra_visits_amount']);
        if($projected<finance_cents($account['paid_amount']))throw new RuntimeException('A alteração do contrato deixaria a dívida menor que o valor já recebido. Nenhuma alteração foi mantida.');
    }
    $values=static function(?array $row)use($fields):?array{if($row===null)return null;$out=[];foreach($fields as $field)$out[$field]=$row[$field];return $out;};
    $s=$pdo->prepare('INSERT INTO contract_billing_events(client_id,before_values,after_values,first_competence,last_competence,recorded_by,recorded_by_name,recorded_at_utc) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())');
    $s->execute([$id,json_encode($values($before),JSON_THROW_ON_ERROR),json_encode($values($after),JSON_THROW_ON_ERROR),$first,$last,$author,$actor['name']]);
}
