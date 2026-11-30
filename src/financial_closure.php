<?php
declare(strict_types=1);
require_once __DIR__.'/ticket_finance.php';

function financial_closure_context():WeakMap {static $map;return $map??=new WeakMap();}
function financial_closure_running(PDO $pdo):bool {return isset(financial_closure_context()[$pdo])&&isset(finance_gate_state()[$pdo]);}

function financial_closure_active(PDO $pdo):bool
{
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return false;
    if(!(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='financial_closure_state'")->fetchColumn())return false;
    return (int)$pdo->query('SELECT active FROM financial_closure_state WHERE id=1')->fetchColumn()===1;
}
function financial_closure_month(string $month):string
{
    if(!preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$month))throw new RuntimeException('Competência financeira inválida.');
    return $month;
}
function financial_closure_next(string $month):string
{
    return financial_closure_month((new DateTimeImmutable(financial_closure_month($month).'-01'))->modify('+1 month')->format('Y-m'));
}
function financial_closure_previous(PDO $pdo,int $account):int
{
    $s=$pdo->prepare('SELECT previous_amount FROM financial_carry_bases WHERE receivable_id=?');$s->execute([$account]);$base=$s->fetchColumn();
    $sum=$pdo->prepare('SELECT COALESCE(SUM(carried_amount),0) FROM financial_closures WHERE destination_id=?');$sum->execute([$account]);
    return ($base===false?0:finance_cents($base))+finance_cents($sum->fetchColumn());
}
/** Historical labels only: never an allocation of receipts to individual origin months. */
function financial_closure_origins(PDO $pdo,int $account):array
{
    if(!financial_closure_active($pdo))return [];
    $s=$pdo->prepare('SELECT origin_competence FROM financial_carry_origins WHERE receivable_id=? ORDER BY origin_competence');$s->execute([$account]);return $s->fetchAll(PDO::FETCH_COLUMN);
}
function financial_closure_origin_text(PDO $pdo,int $account):string
{
    return implode(', ',array_map(static fn(string $m):string=>substr($m,5,2).'/'.substr($m,0,4),financial_closure_origins($pdo,$account)));
}
function financial_closure_status_text(PDO $pdo,array $account):string
{
    if($account['closed_at']===null)return '';
    if(!financial_closure_active($pdo))return 'Competência encerrada. Consulta histórica.';
    $s=$pdo->prepare('SELECT f.carried_amount,r.competence FROM financial_closures f LEFT JOIN receivables r ON r.id=f.destination_id WHERE f.receivable_id=?');$s->execute([(int)$account['id']]);$row=$s->fetch(PDO::FETCH_ASSOC);
    if($row&&finance_cents($row['carried_amount'])>0)return 'Competência encerrada. Saldo histórico de R$ '.number_format(finance_cents($row['carried_amount'])/100,2,',','.').' transportado para '.substr($row['competence'],5,2).'/'.substr($row['competence'],0,4).'; consulte essa competência ou as seguintes para recebimentos.';
    return 'Competência encerrada. Documento histórico, sem saldo a transportar.';
}
function financial_closure_validate_account(PDO $pdo,array $r):void
{
    foreach(['monthly_fee','services_amount','materials_amount','extra_visits_amount','previous_balance','total_amount','paid_amount','discount_amount','advances_amount'] as $field)if(finance_cents($r[$field])<0)throw new RuntimeException('Valor negativo precisa de conferência antes do fechamento.');
    $paid=$pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE receivable_id=? AND reversed_at IS NULL');$paid->execute([(int)$r['id']]);
    if(finance_cents($paid->fetchColumn())!==finance_cents($r['paid_amount']))throw new RuntimeException('Os recebimentos precisam de conferência antes do fechamento.');
    $total=0;foreach(['monthly_fee','services_amount','materials_amount','extra_visits_amount','previous_balance'] as $field)$total+=finance_cents($r[$field]);
    $total=max(0,$total-finance_cents($r['discount_amount'])-finance_cents($r['advances_amount']));
    if($total!==finance_cents($r['total_amount'])||finance_cents($r['paid_amount'])>$total)throw new RuntimeException('Os componentes da conta precisam de conferência antes do fechamento.');
}
function financial_closure_snapshot(PDO $pdo,array $r,string $source,int $amount,?int $destination):void
{
    if(!$pdo->inTransaction()||!isset(finance_gate_state()[$pdo]))throw new LogicException('Fechamento exige transação e coordenação financeira.');
    financial_closure_validate_account($pdo,$r);
    $json=json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $s=$pdo->prepare('INSERT INTO financial_closures(receivable_id,effective_on,recorded_at_utc,source,snapshot_json,snapshot_sha256,carried_amount,destination_id) VALUES(?,?,UTC_TIMESTAMP(),?,?,?,?,?)');
    $s->execute([(int)$r['id'],financial_closure_next($r['competence']).'-01',$source,$json,hash('sha256',$json),finance_decimal($amount),$destination]);
    $s=$pdo->prepare('UPDATE receivables SET closed_at=UTC_TIMESTAMP() WHERE id=? AND closed_at IS NULL');$s->execute([(int)$r['id']]);
}
/** Activation does not recalculate legacy charges or fabricate historical execution dates. */
function financial_closure_initialize(PDO $pdo):void
{
    if(!$pdo->inTransaction()||!isset(finance_gate_state()[$pdo]))throw new LogicException('Ativação exige transação e coordenação financeira.');
    if($pdo->query('SELECT id FROM financial_closure_state')->fetchColumn())throw new RuntimeException('Fechamento já inicializado.');
    $month=ticket_financial_today()->format('Y-m');
    foreach($pdo->query('SELECT * FROM receivables ORDER BY competence,client_id,id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC) as $r){
        financial_closure_month($r['competence']);financial_closure_validate_account($pdo,$r);
        if($r['competence']>=$month&&finance_cents($r['previous_balance'])!==0)throw new RuntimeException('Saldo anterior vivo sem origem comprovada: conferir antes da ativação.');
        if($r['competence']>='2026-09'&&$r['competence']<$month&&finance_cents($r['total_amount'])!==finance_cents($r['paid_amount']))throw new RuntimeException('Há dívida histórica a conciliar antes de ativar o fechamento.');
        $s=$pdo->prepare('INSERT INTO financial_carry_bases(receivable_id,previous_amount,recorded_at_utc) VALUES(?,?,UTC_TIMESTAMP())');$s->execute([(int)$r['id'],$r['previous_balance']]);
        if($r['competence']>='2026-09'&&$r['competence']<$month)financial_closure_snapshot($pdo,$r,'baseline',0,null);
    }
    $previous=(new DateTimeImmutable($month.'-01'))->modify('-1 month')->format('Y-m');
    $s=$pdo->prepare('INSERT INTO financial_closure_state(id,active,activation_competence,last_closed_competence,recorded_at_utc) VALUES(1,1,?,?,UTC_TIMESTAMP())');$s->execute([$month,$previous]);
}
/** Prepare a carry-only account when the normal calculator omitted an inactive/zero-billing client. */
function financial_closure_destination(PDO $pdo,array $source,string $month):array
{
    $s=$pdo->prepare('SELECT * FROM receivables WHERE client_id=? AND competence=? FOR UPDATE');$s->execute([(int)$source['client_id'],$month]);$r=$s->fetch(PDO::FETCH_ASSOC);if($r)return $r;
    $s=$pdo->prepare('SELECT * FROM clients WHERE id=?');$s->execute([(int)$source['client_id']]);$client=$s->fetch(PDO::FETCH_ASSOC);
    if(!$client)throw new RuntimeException('Cliente da dívida não encontrado.');$period=billing_cycle_period($month,$client);
    $s=$pdo->prepare("INSERT INTO receivables(client_id,competence,cycle_start,cycle_end,due_date,status) VALUES(?,?,?,?,?,'pendente')");
    $s->execute([(int)$client['id'],$month,$period['start'],$period['end'],billing_cycle_due_date($pdo,$client,$month,null)]);
    $r=finance_account($pdo,(int)$pdo->lastInsertId(),true);billing_cycle_capture_account($pdo,$r,$client);contract_refresh_account($pdo,$r,$client);return $r;
}
function financial_closure_transfer(PDO $pdo,array $source):void
{
    $amount=max(0,finance_cents($source['total_amount'])-finance_cents($source['paid_amount']));
    if(!$amount){financial_closure_snapshot($pdo,$source,'automatico',0,null);return;}
    $target=financial_closure_destination($pdo,$source,financial_closure_next($source['competence']));
    if($target['closed_at']!==null)throw new RuntimeException('O destino do saldo anterior já está encerrado.');
    finance_observe_settlement($pdo,(int)$target['id']);
    $origins=financial_closure_origins($pdo,(int)$source['id']);
    $local=0;foreach(['monthly_fee','services_amount','materials_amount','extra_visits_amount'] as $key)$local+=finance_cents($source[$key]);
    if($local>0)$origins[]=$source['competence'];$origins=array_values(array_unique($origins));
    if(!$origins)throw new RuntimeException('A origem do saldo precisa de conferência; transporte não realizado.');
    financial_closure_snapshot($pdo,$source,'automatico',$amount,(int)$target['id']);
    $previous=financial_closure_previous($pdo,(int)$target['id']);$newTotal=finance_cents($target['total_amount'])+$previous-finance_cents($target['previous_balance']);
    if($newTotal<finance_cents($target['paid_amount']))throw new RuntimeException('O transporte conflita com os recebimentos existentes.');
    $s=$pdo->prepare('UPDATE receivables SET previous_balance=?,total_amount=?,status=? WHERE id=?');
    $paid=finance_cents($target['paid_amount']);$s->execute([finance_decimal($previous),finance_decimal($newTotal),$paid>=$newTotal?'pago':($paid>0?'parcial':'pendente'),(int)$target['id']]);
    $s=$pdo->prepare('INSERT IGNORE INTO financial_carry_origins(receivable_id,origin_competence,recorded_at_utc) VALUES(?,?,UTC_TIMESTAMP())');
    foreach($origins as $origin)$s->execute([(int)$target['id'],$origin]);
}
/** One month is closed atomically. Preparatory recalculations retain their existing per-account transactions. */
function financial_closure_run(PDO $pdo):void
{
    if(!financial_closure_active($pdo))return;
    if($pdo->inTransaction())throw new LogicException('O fechamento deve ocorrer antes da operação financeira.');
    $today=ticket_financial_today()->format('Y-m');
    $last=(string)$pdo->query('SELECT last_closed_competence FROM financial_closure_state WHERE id=1')->fetchColumn();
    if(financial_closure_next($last)>=$today)return;
    require_once __DIR__.'/receivable_calculator.php';
    $owned=finance_gate_enter($pdo);
    financial_closure_context()[$pdo]=true;
    try{
        $last=(string)$pdo->query('SELECT last_closed_competence FROM financial_closure_state WHERE id=1')->fetchColumn();
        for($month=financial_closure_next($last);$month<$today;$month=financial_closure_next($month)){
            $next=financial_closure_next($month);
            foreach([$month,$next] as $prepare){$end=$prepare.'-15';$start=(new DateTimeImmutable($prepare.'-01'))->modify('-1 month')->format('Y-m-16');recalculate_cycle_current($pdo,$start,$end);}
            $pdo->beginTransaction();
            try{
                $s=$pdo->prepare('SELECT * FROM receivables WHERE competence=? ORDER BY client_id,id FOR UPDATE');$s->execute([$month]);
                foreach($s->fetchAll(PDO::FETCH_ASSOC) as $source){
                    if($source['closed_at']!==null)throw new RuntimeException('Fechamento parcial externo encontrado; conferir antes de continuar.');
                    financial_closure_transfer($pdo,$source);
                }
                $s=$pdo->prepare('UPDATE financial_closure_state SET last_closed_competence=? WHERE id=1 AND last_closed_competence=?');$s->execute([$month,$last]);
                if($s->rowCount()!==1)throw new RuntimeException('O processamento mensal mudou durante a operação.');
                $pdo->commit();$last=$month;
            }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        }
    }finally{unset(financial_closure_context()[$pdo]);finance_gate_leave($pdo,$owned);}
}
