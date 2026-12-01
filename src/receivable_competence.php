<?php
declare(strict_types=1);

/** Parse only the selected competence; obsolete date parameters do not select another month. */
function receivable_competence_selection(array $query,DateTimeImmutable $today):array
{
    $year=$query['year']??$today->format('Y');$month=$query['month']??$today->format('n');
    if(!is_string($year)||!preg_match('/^[1-9][0-9]{3}$/D',$year)||!is_string($month)||!preg_match('/^(?:0?[1-9]|1[0-2])$/D',$month))throw new InvalidArgumentException('Selecione um mês e um ano de referência válidos.');
    return ['year'=>(int)$year,'month'=>(int)$month,'competence'=>$year.'-'.str_pad((string)(int)$month,2,'0',STR_PAD_LEFT)];
}
/** Global settlement state, deliberately independent of client/group filters. */
function receivable_competence_states(PDO $pdo,int $year):array
{
    $states=array_fill(1,12,['accounts'=>0,'settled'=>false]);
    $s=$pdo->prepare('SELECT competence,monthly_fee,services_amount,materials_amount,extra_visits_amount,previous_balance,discount_amount,advances_amount,total_amount,paid_amount FROM receivables WHERE competence BETWEEN ? AND ?');$s->execute([sprintf('%04d-01',$year),sprintf('%04d-12',$year)]);
    foreach($s->fetchAll(PDO::FETCH_ASSOC) as $row){
        $month=(int)substr($row['competence'],5,2);if($month<1||$month>12)throw new RuntimeException('Competência financeira precisa de conferência.');
        $settled=finance_is_settled($row);
        $states[$month]['settled']=$states[$month]['accounts']===0?$settled:($states[$month]['settled']&&$settled);
        $states[$month]['accounts']++;
    }
    return $states;
}
function receivable_competence_years(PDO $pdo,int $selected,DateTimeImmutable $today):array
{
    $current=(int)$today->format('Y');$years=[$selected,$current,max(1000,$current-1),min(9999,$current+1)];
    foreach($pdo->query('SELECT DISTINCT SUBSTR(competence,1,4) FROM receivables UNION SELECT DISTINCT SUBSTR(due_date,1,4) FROM ticket_billing_installments')->fetchAll(PDO::FETCH_COLUMN) as $year)if(preg_match('/^[1-9][0-9]{3}$/D',(string)$year))$years[]=(int)$year;
    $years=array_values(array_unique($years));sort($years,SORT_NUMERIC);return $years;
}
