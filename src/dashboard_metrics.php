<?php
declare(strict_types=1);
require_once __DIR__.'/ticket_finance.php';

function dashboard_year(mixed $input,DateTimeImmutable $today):int
{
    $input??=$today->format('Y');
    if((!is_string($input)&&!is_int($input))||!preg_match('/^[1-9][0-9]{3}$/D',(string)$input))throw new InvalidArgumentException('Selecione um ano válido.');
    return (int)$input;
}
function dashboard_add_cents(int $a,int $b):int
{
    if(($b>0&&$a>PHP_INT_MAX-$b)||($b<0&&$a<PHP_INT_MIN-$b))throw new RuntimeException('Total financeiro fora do intervalo suportado.');
    return $a+$b;
}
function dashboard_decimal(int $amount):string
{
    if($amount===PHP_INT_MIN)throw new RuntimeException('Total financeiro fora do intervalo suportado.');
    $absolute=abs($amount);return ($amount<0?'-':'').intdiv($absolute,100).'.'.str_pad((string)($absolute%100),2,'0',STR_PAD_LEFT);
}
/** Cash belongs to payment_date; expected charges belong to their stored competence. No writes. */
function dashboard_financial_metrics(PDO $pdo,int $year):array
{
    dashboard_year($year,ticket_financial_today());
    $months=array_fill(1,12,['bruto'=>0,'recebido'=>0,'desp'=>0,'liquido'=>0]);
    $owned=!$pdo->inTransaction();
    if($owned){if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();}
    try{
        $s=$pdo->prepare('SELECT competence,total_amount,previous_balance FROM receivables WHERE competence BETWEEN ? AND ?');$s->execute([sprintf('%04d-01',$year),sprintf('%04d-12',$year)]);
        while($row=$s->fetch(PDO::FETCH_ASSOC)){
            if(!preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$row['competence']))throw new RuntimeException('Competência financeira precisa de conferência.');
            $month=(int)substr($row['competence'],5,2);$amount=max(0,finance_cents($row['total_amount'])-finance_cents($row['previous_balance']));
            $months[$month]['bruto']=dashboard_add_cents($months[$month]['bruto'],$amount);
        }
        foreach(['payments'=>'recebido','payable_payments'=>'desp'] as $table=>$field){
            $s=$pdo->prepare('SELECT payment_date,amount FROM '.$table.' WHERE reversed_at IS NULL AND payment_date BETWEEN ? AND ?');$s->execute([sprintf('%04d-01-01',$year),sprintf('%04d-12-31',$year)]);
            while($row=$s->fetch(PDO::FETCH_ASSOC)){
                $month=(int)substr($row['payment_date'],5,2);
                if(!checkdate($month,(int)substr($row['payment_date'],8,2),(int)substr($row['payment_date'],0,4)))throw new RuntimeException('Data do pagamento precisa de conferência.');
                $months[$month][$field]=dashboard_add_cents($months[$month][$field],finance_cents($row['amount']));
            }
        }
        if($owned)$pdo->commit();
    }catch(Throwable $error){if($owned&&$pdo->inTransaction())$pdo->rollBack();throw $error;}
    $totals=['bruto'=>0,'recebido'=>0,'desp'=>0,'liquido'=>0];
    foreach($months as &$row){
        $row['liquido']=dashboard_add_cents($row['recebido'],-$row['desp']);
        foreach($row as $field=>$amount){$totals[$field]=dashboard_add_cents($totals[$field],$amount);$row[$field]=dashboard_decimal($amount);}
    }unset($row);
    foreach($totals as &$amount)$amount=dashboard_decimal($amount);unset($amount);
    return ['months'=>$months,'totals'=>$totals];
}

/** Concluded tickets count once in their preserved billing competence, never once per installment. */
function dashboard_attendances(PDO $pdo,int $year):array
{
    dashboard_year($year,ticket_financial_today());$range=[sprintf('%04d-01',$year),sprintf('%04d-12',$year)];$clients=[];
    $owned=!$pdo->inTransaction();if($owned){if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();}
    try{
        // Keep existing historical customers with concluded tickets; do not add empty deleted registrations.
        $s=$pdo->prepare("SELECT c.id,c.name FROM clients c WHERE c.has_contract=1 AND (c.deleted_at IS NULL OR EXISTS(SELECT 1 FROM tickets t JOIN billing_cycle_tickets b ON b.ticket_id=t.id AND b.client_id=t.client_id WHERE t.client_id=c.id AND t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND b.competence BETWEEN ? AND ?)) ORDER BY c.name,c.id");$s->execute($range);
        foreach($s->fetchAll(PDO::FETCH_ASSOC) as $row)$clients[(int)$row['id']]=['name'=>$row['name'],'presenciais'=>array_fill(1,12,0),'todos'=>array_fill(1,12,0)];
        $s=$pdo->prepare("SELECT t.client_id,b.competence,t.service_type,COUNT(*) AS total FROM tickets t JOIN clients c ON c.id=t.client_id AND c.has_contract=1 JOIN billing_cycle_tickets b ON b.ticket_id=t.id AND b.client_id=t.client_id WHERE t.deleted_at IS NULL AND t.status IN ('fechado','solucionado') AND b.competence BETWEEN ? AND ? GROUP BY t.client_id,b.competence,t.service_type");$s->execute($range);
        foreach($s->fetchAll(PDO::FETCH_ASSOC) as $row){
            if(!preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$row['competence']))throw new RuntimeException('Competência do atendimento precisa de conferência.');
            $id=(int)$row['client_id'];if(!isset($clients[$id]))throw new RuntimeException('Cliente do atendimento precisa de conferência.');
            $month=(int)substr($row['competence'],5,2);$count=(int)$row['total'];$clients[$id]['todos'][$month]+=$count;
            if($row['service_type']==='presencial')$clients[$id]['presenciais'][$month]+=$count;
        }
        if($owned)$pdo->commit();return $clients;
    }catch(Throwable $error){if($owned&&$pdo->inTransaction())$pdo->rollBack();throw $error;}
}
