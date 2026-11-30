<?php
declare(strict_types=1);
require_once __DIR__.'/ticket_finance.php';
require_once __DIR__.'/financial_closure.php';
const FINANCIAL_START_COMPETENCE = '2026-09';

function competenceFromDate(string $date): DateTimeImmutable
{
    $d = new DateTimeImmutable($date);

    if ((int)$d->format('d') >= 16) {
        return $d
            ->modify('first day of next month');
    }

    return $d
        ->modify('first day of this month');
}


/*
|--------------------------------------------------------------------------
| PRIMEIRA COMPETÊNCIA A RECALCULAR
|--------------------------------------------------------------------------
*/

function firstReceivableCompetenceToRecalculate(
    PDO $pdo,
    DateTimeImmutable $requestedFirstCompetence
): DateTimeImmutable {

    $candidates = [
        $requestedFirstCompetence
    ];

    $minReceivable =
        $pdo->query("
            SELECT MIN(competence)
            FROM receivables
        ")->fetchColumn();

    if (
        is_string($minReceivable)
        &&
        preg_match('/^\d{4}-\d{2}$/', $minReceivable)
    ) {
        $candidates[] =
            new DateTimeImmutable(
                $minReceivable . '-01'
            );
    }

    $minInstallment =
        $pdo->query("
            SELECT MIN(due_date)
            FROM ticket_billing_installments
        ")->fetchColumn();

    if ($minInstallment) {
        $candidates[] =
            (new DateTimeImmutable($minInstallment))
            ->modify('first day of this month');
    }

    $first =
        $requestedFirstCompetence;

    foreach ($candidates as $candidate) {
        if ($candidate < $first) {
            $first = $candidate;
        }
    }

    return $first;
}


/*
|--------------------------------------------------------------------------
| RECALCULAR TODOS OS CICLOS DO PERÍODO PESQUISADO
|--------------------------------------------------------------------------
|
| Exemplo:
| pesquisa 16/09/2026 até 15/12/2026
|
| recalcula:
| competência 10/2026
| competência 11/2026
| competência 12/2026
|
| Assim as parcelas futuras já aparecem quando o usuário pesquisar
| os meses seguintes.
|
*/

function recalculateCyclesForPeriod(
    PDO $pdo,
    string $filterStart,
    string $filterEnd
): void {

    $requestedFirstCompetence =
        competenceFromDate(
            $filterStart
        );

    if(billing_cycles_active())$requestedFirstCompetence=(new DateTimeImmutable($filterStart))->modify('first day of this month');
    $firstCompetence =
        firstReceivableCompetenceToRecalculate(
            $pdo,
            $requestedFirstCompetence
        );

    $lastCompetence =
        competenceFromDate(
            $filterEnd
        );

    if(billing_cycles_active())$lastCompetence=(new DateTimeImmutable($filterEnd))->modify('first day of next month');
    $current =
        $firstCompetence;

    while (
        $current <=
        $lastCompetence
    ) {

        $cycleEnd =
            $current
            ->setDate(
                (int)$current->format('Y'),
                (int)$current->format('m'),
                15
            );

        $previousMonth =
            $current
            ->modify(
                'first day of previous month'
            );

        $cycleStart =
            $previousMonth
            ->setDate(
                (int)$previousMonth->format('Y'),
                (int)$previousMonth->format('m'),
                16
            );

        recalculate_cycle(
            $pdo,
            $cycleStart->format('Y-m-d'),
            $cycleEnd->format('Y-m-d'),
            billing_cycles_active()?$filterEnd:null
        );

        $current =
            $current
            ->modify(
                'first day of next month'
            );
    }
}


/*
|--------------------------------------------------------------------------
| RECALCULAR CICLO
|--------------------------------------------------------------------------
|
| Esta rotina substitui o antigo botão "Fechar ciclo".
|
| Ela será executada automaticamente ao abrir a página para o
| ciclo padrão:
|
| 16 do mês anterior
| até
| 15 do mês atual
|
|--------------------------------------------------------------------------
*/

function recalculate_cycle(PDO $pdo,string $start,string $end,?string $requestedEnd=null):void
{
    if(financial_closure_active($pdo))financial_closure_run($pdo);
    $month=(new DateTimeImmutable($end))->format('Y-m');
    if($month<ticket_financial_today()->format('Y-m'))return;
    $owned=finance_gate_enter($pdo);
    try { recalculate_cycle_current($pdo,$start,$end,$requestedEnd); }
    finally { finance_gate_leave($pdo,$owned); }
}

function recalculate_cycle_current(
    PDO $pdo,
    string $start,
    string $end,
    ?string $requestedEnd=null
): void {
    $ticketDateSql=billing_cycle_membership_sql('t');$visitDateSql=billing_cycle_membership_sql('tickets');$visitActualDateSql=ticket_financial_date_sql('tickets');$visitOrderSql=ticket_visit_order_sql('tickets');

    /*
    |--------------------------------------------------------------------------
    | COMPETÊNCIA
    |--------------------------------------------------------------------------
    |
    | Exemplo:
    | ciclo 16/08/2026 até 15/09/2026 = competência 2026-09
    |
    */

    $competence =
        (new DateTimeImmutable($end))
        ->format('Y-m');


    /*
    |--------------------------------------------------------------------------
    | CLIENTES ATIVOS
    |--------------------------------------------------------------------------
    */

    $contractClientFilter=contract_billing_active()?"(status = 'ativo' OR EXISTS(SELECT 1 FROM contract_billing_states cs WHERE cs.client_id=clients.id AND cs.last_competence IS NOT NULL))":"status = 'ativo'";
    $clients =
        $pdo->query("
            SELECT *
            FROM clients
            WHERE deleted_at IS NULL
              AND {$contractClientFilter}
            ORDER BY name
        ")->fetchAll();


    $originalStart=$start;$originalEnd=$end;
    foreach ($clients as $client) {
        $start=$originalStart;$end=$originalEnd;
        if(billing_cycles_active()){$period=billing_cycle_period($competence,$client);$start=$period['start'];$end=$period['end'];if($requestedEnd!==null&&$start>$requestedEnd)continue;}

        /*
        |--------------------------------------------------------------------------
        | CONTA JÁ EXISTENTE DA COMPETÊNCIA
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT id
            FROM receivables
            WHERE client_id = ?
              AND competence = ?
            LIMIT 1
        ");

        $stmt->execute([
            $client['id'],
            $competence
        ]);

        $existingReceivableId =
            (int)($stmt->fetchColumn() ?: 0);


        /*
        |--------------------------------------------------------------------------
        | MENSALIDADE
        |--------------------------------------------------------------------------
        |
        | A mensalidade NÃO é parcelada.
        |
        */

        $existingAccount=$existingReceivableId?finance_account($pdo,$existingReceivableId):null;
        if($existingAccount&&$existingAccount['closed_at']!==null)continue;
        $monthly=(float)contract_monthly_amount($pdo,$client,$competence,$existingAccount);
        $billingSettings=($existingAccount&&($existingAccount['closed_at']!==null||finance_is_settled($existingAccount)))?contract_account_settings($pdo,$existingAccount):['has_contract'=>$client['has_contract'],'extra_visit_fee'=>$client['extra_visit_fee']];


        /*
        |--------------------------------------------------------------------------
        | PARCELAS DE SERVIÇOS DA COMPETÊNCIA
        |--------------------------------------------------------------------------
        |
        | Serviços parcelados entram somente no mês de vencimento
        | de cada parcela.
        |
        */

        $stmt = $pdo->prepare("
            SELECT
                COALESCE(
                    SUM(tbi.amount),
                    0
                )
            FROM ticket_billing_installments tbi
            INNER JOIN tickets t
                ON t.id = tbi.ticket_id
            WHERE t.client_id = ?
              AND t.deleted_at IS NULL
              AND t.status IN ('solucionado', 'fechado')
              AND tbi.charge_type = 'servico'
              AND DATE_FORMAT(tbi.due_date, '%Y-%m') = ?
              AND (
                    tbi.receivable_id IS NULL
                    OR tbi.receivable_id = ?
                  )
        ");

        $stmt->execute([
            $client['id'],
            $competence,
            $existingReceivableId
        ]);

        $services =
            (float)$stmt->fetchColumn();


        /*
        |--------------------------------------------------------------------------
        | PARCELAS DE MATERIAIS DA COMPETÊNCIA
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT
                COALESCE(
                    SUM(tbi.amount),
                    0
                )
            FROM ticket_billing_installments tbi
            INNER JOIN tickets t
                ON t.id = tbi.ticket_id
            WHERE t.client_id = ?
              AND t.deleted_at IS NULL
              AND t.status IN ('solucionado', 'fechado')
              AND tbi.charge_type = 'materiais'
              AND DATE_FORMAT(tbi.due_date, '%Y-%m') = ?
              AND (
                    tbi.receivable_id IS NULL
                    OR tbi.receivable_id = ?
                  )
        ");

        $stmt->execute([
            $client['id'],
            $competence,
            $existingReceivableId
        ]);

        $materials =
            (float)$stmt->fetchColumn();


        /*
        |--------------------------------------------------------------------------
        | COMPATIBILIDADE COM CHAMADOS ANTIGOS - SERVIÇOS
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT
                t.id,
                t.service_amount
            FROM tickets t
            WHERE t.client_id = ?
              AND {$ticketDateSql} BETWEEN ? AND ?
              AND t.deleted_at IS NULL
              AND t.status IN ('solucionado', 'fechado')
              AND t.service_charged = 1
              AND t.service_amount > 0
              AND NOT EXISTS (
                    SELECT 1
                    FROM ticket_billing_installments tbi
                    WHERE tbi.ticket_id = t.id
                      AND tbi.charge_type = 'servico'
                  )
              AND (
                    t.billed_at IS NULL
                    OR t.receivable_id = ?
                  )
        ");

        $stmt->execute([
            $client['id'],
            $start,
            $end,
            $existingReceivableId
        ]);

        $legacyServiceTickets =
            $stmt->fetchAll();

        foreach ($legacyServiceTickets as $ticket) {
            $services +=
                (float)$ticket['service_amount'];
        }


        /*
        |--------------------------------------------------------------------------
        | COMPATIBILIDADE COM CHAMADOS ANTIGOS - MATERIAIS
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT
                t.id,
                COALESCE(
                    (
                        SELECT SUM(tm.total_price)
                        FROM ticket_materials tm
                        WHERE tm.ticket_id = t.id
                    ),
                    0
                ) AS materials_total
            FROM tickets t
            WHERE t.client_id = ?
              AND {$ticketDateSql} BETWEEN ? AND ?
              AND t.deleted_at IS NULL
              AND t.status IN ('solucionado', 'fechado')
              AND NOT EXISTS (
                    SELECT 1
                    FROM ticket_billing_installments tbi
                    WHERE tbi.ticket_id = t.id
                      AND tbi.charge_type = 'materiais'
                  )
              AND EXISTS (
                    SELECT 1
                    FROM ticket_materials tm2
                    WHERE tm2.ticket_id = t.id
                  )
              AND (
                    t.billed_at IS NULL
                    OR t.receivable_id = ?
                  )
        ");

        $stmt->execute([
            $client['id'],
            $start,
            $end,
            $existingReceivableId
        ]);

        $legacyMaterialTickets =
            $stmt->fetchAll();

        foreach ($legacyMaterialTickets as $ticket) {
            $materials +=
                (float)$ticket['materials_total'];
        }


        /*
        |--------------------------------------------------------------------------
        | VISITAS PRESENCIAIS
        |--------------------------------------------------------------------------
        |
        | O parcelamento se aplica somente a serviços e materiais.
        |
        */

        $stmt = $pdo->prepare("
            SELECT
                id,
                occurred_at
            FROM tickets
            WHERE client_id = ?
              AND {$visitDateSql} BETWEEN ? AND ?
              AND deleted_at IS NULL
              AND status IN ('solucionado', 'fechado')
              AND service_type = 'presencial'
            ORDER BY {$visitActualDateSql}, {$visitOrderSql}
        ");

        $stmt->execute([
            $client['id'],
            $start,
            $end
        ]);

        $presentialTickets =
            $stmt->fetchAll();

        $visits = 0;
        $freeVisitUsed = false;

        if ($billingSettings['has_contract']) {

            foreach ($presentialTickets as $ticket) {

                if (!$freeVisitUsed) {
                    $freeVisitUsed = true;
                    continue;
                }

                $visits +=
                    (float)$billingSettings['extra_visit_fee'];
            }
        }


        if(contract_billing_active())$visits=array_sum(finance_visit_prices($pdo,$existingAccount??['id'=>0,'client_id'=>$client['id'],'cycle_start'=>$start,'cycle_end'=>$end,'closed_at'=>null,'competence'=>$competence,'paid_amount'=>'0','total_amount'=>'0'],$billingSettings))/100;

        /*
        |--------------------------------------------------------------------------
        | SALDO ANTERIOR
        |--------------------------------------------------------------------------
        |
        | 09/2026 é a competência de implantação:
        | - antes dela, não propagamos mensalidades antigas;
        | - em 09/2026, entram somente serviços e materiais históricos pendentes;
        | - após 09/2026, segue a cadeia normal apenas para contas vencidas.
        |--------------------------------------------------------------------------
        */

        $todayDate =
            (ticket_financial_today())
            ->format('Y-m-d');

        if (
            $competence
            <
            FINANCIAL_START_COMPETENCE
        ) {

            $previous = 0.0;
        } elseif (
            $competence
            ===
            FINANCIAL_START_COMPETENCE
        ) {

            $stmt = $pdo->prepare("
                SELECT
                    COALESCE(
                        SUM(
                            LEAST(
                                GREATEST(
                                    services_amount
                                    + materials_amount,
                                    0
                                ),
                                GREATEST(
                                    total_amount
                                    - paid_amount,
                                    0
                                )
                            )
                        ),
                        0
                    )
                FROM receivables
                WHERE client_id = ?
                  AND competence < ?
            ");

            $stmt->execute([
                $client['id'],
                FINANCIAL_START_COMPETENCE
            ]);

            $previous =
                (float)$stmt->fetchColumn();
        } else {

            $stmt = $pdo->prepare("
                SELECT
                    GREATEST(
                        total_amount - paid_amount,
                        0
                    )
                FROM receivables
                WHERE client_id = ?
                  AND competence < ?
                  AND due_date < ?
                ORDER BY competence DESC
                LIMIT 1
            ");

            $stmt->execute([
                $client['id'],
                $competence,
                $todayDate
            ]);

            $previous =
                (float)($stmt->fetchColumn() ?: 0);
        }


        if(financial_closure_active($pdo))$previous=financial_closure_previous($pdo,$existingReceivableId)/100;
        // Legacy fallback remains only while the monthly process is not activated.
        if(!financial_closure_active($pdo)&&contract_billing_active()&&$client['status']!=='ativo'){
            $previous=(float)($existingAccount['previous_balance']??0);
            if(!$existingReceivableId&&$monthly<=0&&$services<=0&&$materials<=0&&$visits<=0)continue;
        }

        /*
        |--------------------------------------------------------------------------
        | ADIANTAMENTOS
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT
                COALESCE(
                    SUM(amount),
                    0
                )
            FROM advances
            WHERE client_id = ?
              AND advance_date <= ?
              AND (
                    consumed_at IS NULL
                    OR receivable_id = ?
                  )
        ");

        $stmt->execute([
            $client['id'],
            $end,
            $existingReceivableId
        ]);

        $advances =
            (float)$stmt->fetchColumn();


        /*
        |--------------------------------------------------------------------------
        | DESCONTOS
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT
                COALESCE(
                    SUM(amount),
                    0
                )
            FROM discounts
            WHERE client_id = ?
              AND reversed_at IS NULL
              AND discount_date <= ?
              AND (
                    consumed_at IS NULL
                    OR receivable_id = ?
                  )
        ");

        $stmt->execute([
            $client['id'],
            $end,
            $existingReceivableId
        ]);

        $discount =
            (float)$stmt->fetchColumn();


        /*
        |--------------------------------------------------------------------------
        | TOTAL
        |--------------------------------------------------------------------------
        */

        $total = max(
            0,
            $monthly
                + $services
                + $materials
                + $visits
                + $previous
                - $advances
                - $discount
        );


        /*
        |--------------------------------------------------------------------------
        | CLIENTE SEM MOVIMENTO
        |--------------------------------------------------------------------------
        */

        if (
            $total <= 0
            &&
            !$client['has_contract']
            &&
            $services <= 0
            &&
            $materials <= 0
            &&
            $visits <= 0
            &&
            !$existingReceivableId
        ) {
            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | VENCIMENTO
        |--------------------------------------------------------------------------
        */

        $endDate =
            new DateTimeImmutable($end);

        $year =
            (int)$endDate->format('Y');

        $month =
            (int)$endDate->format('m');

        $dueDay =
            max(
                1,
                min(
                    (int)$client['due_day'],
                    28
                )
            );

        $dueDate =
            $endDate
            ->setDate(
                $year,
                $month,
                $dueDay
            )
            ->format('Y-m-d');


        if(billing_cycles_active())$dueDate=billing_cycle_due_date($pdo,$client,$competence,$existingAccount);

        /*
        |--------------------------------------------------------------------------
        | TRANSAÇÃO
        |--------------------------------------------------------------------------
        */

        $pdo->beginTransaction();

        try {
            if($existingReceivableId){$existing=finance_account($pdo,$existingReceivableId,true);if($existing['closed_at']!==null){$pdo->rollBack();continue;}if(finance_cents($total)<finance_cents($existing['paid_amount']))throw new RuntimeException('O recálculo deixaria a dívida menor que o valor recebido. Confira os lançamentos antes de continuar.');finance_observe_settlement($pdo,$existingReceivableId);}

            /*
            |--------------------------------------------------------------------------
            | CRIAR / RECALCULAR CONTA
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO receivables (
                    client_id,
                    competence,
                    cycle_start,
                    cycle_end,
                    due_date,
                    monthly_fee,
                    services_amount,
                    materials_amount,
                    extra_visits_amount,
                    discount_amount,
                    advances_amount,
                    previous_balance,
                    total_amount
                )
                VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                )
                ON DUPLICATE KEY UPDATE
                    cycle_start = VALUES(cycle_start),
                    cycle_end = VALUES(cycle_end),
                    due_date = VALUES(due_date),
                    monthly_fee = VALUES(monthly_fee),
                    services_amount = VALUES(services_amount),
                    materials_amount = VALUES(materials_amount),
                    extra_visits_amount = VALUES(extra_visits_amount),
                    discount_amount = VALUES(discount_amount),
                    advances_amount = VALUES(advances_amount),
                    previous_balance = VALUES(previous_balance),
                    total_amount = VALUES(total_amount)
            ");

            $stmt->execute([
                $client['id'],
                $competence,
                $start,
                $end,
                $dueDate,
                $monthly,
                $services,
                $materials,
                $visits,
                $discount,
                $advances,
                $previous,
                $total
            ]);


            /*
            |--------------------------------------------------------------------------
            | BUSCAR ID DA CONTA
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT id
                FROM receivables
                WHERE client_id = ?
                  AND competence = ?
                LIMIT 1
            ");

            $stmt->execute([
                $client['id'],
                $competence
            ]);

            $receivableId =
                (int)$stmt->fetchColumn();


            contract_refresh_account($pdo,finance_account($pdo,$receivableId),$client);
            billing_cycle_capture_account($pdo,finance_account($pdo,$receivableId),$client);
            if(billing_cycles_active()&&$existingAccount)billing_cycle_note_due($pdo,$receivableId,$existingAccount['due_date'],$dueDate,financial_closure_running($pdo)?null:(int)auth_user()['id'],'contrato');

            /*
            |--------------------------------------------------------------------------
            | VINCULAR PARCELAS DA COMPETÊNCIA
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE ticket_billing_installments tbi
                INNER JOIN tickets t
                    ON t.id = tbi.ticket_id
                SET tbi.receivable_id = ?
                WHERE t.client_id = ?
                  AND t.deleted_at IS NULL
                  AND t.status IN ('solucionado', 'fechado')
                  AND DATE_FORMAT(tbi.due_date, '%Y-%m') = ?
                  AND (
                        tbi.receivable_id IS NULL
                        OR tbi.receivable_id = ?
                      )
            ");

            $stmt->execute([
                $receivableId,
                $client['id'],
                $competence,
                $receivableId
            ]);


            /*
            |--------------------------------------------------------------------------
            | MARCAR SOMENTE CHAMADOS LEGADOS COMO FATURADOS
            |--------------------------------------------------------------------------
            */

            $legacyTicketIds = [];

            foreach ($legacyServiceTickets as $ticket) {
                $legacyTicketIds[] =
                    (int)$ticket['id'];
            }

            foreach ($legacyMaterialTickets as $ticket) {
                $legacyTicketIds[] =
                    (int)$ticket['id'];
            }

            $legacyTicketIds =
                array_values(
                    array_unique(
                        $legacyTicketIds
                    )
                );

            if (!empty($legacyTicketIds)) {

                $placeholders =
                    implode(
                        ',',
                        array_fill(
                            0,
                            count($legacyTicketIds),
                            '?'
                        )
                    );

                $stmt = $pdo->prepare("
                    UPDATE tickets
                    SET
                        billed_at = COALESCE(
                            billed_at,
                            NOW()
                        ),
                        receivable_id = ?
                    WHERE id IN ({$placeholders})
                ");

                $stmt->execute([
                    $receivableId,
                    ...$legacyTicketIds
                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | CONSUMIR ADIANTAMENTOS
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE advances
                SET
                    consumed_at = COALESCE(
                        consumed_at,
                        NOW()
                    ),
                    receivable_id = ?
                WHERE client_id = ?
                  AND advance_date <= ?
                  AND (
                        consumed_at IS NULL
                        OR receivable_id = ?
                      )
            ");

            $stmt->execute([
                $receivableId,
                $client['id'],
                $end,
                $receivableId
            ]);


            /*
            |--------------------------------------------------------------------------
            | CONSUMIR DESCONTOS
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE discounts
                SET
                    consumed_at = COALESCE(
                        consumed_at,
                        NOW()
                    ),
                    receivable_id = ?
                WHERE client_id = ?
                  AND reversed_at IS NULL
                  AND discount_date <= ?
                  AND (
                        consumed_at IS NULL
                        OR receivable_id = ?
                      )
            ");

            $stmt->execute([
                $receivableId,
                $client['id'],
                $end,
                $receivableId
            ]);


            /*
            |--------------------------------------------------------------------------
            | RECALCULAR STATUS
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE receivables
                SET status =
                    CASE
                        WHEN paid_amount >= total_amount
                            THEN 'pago'
                        WHEN paid_amount > 0
                            THEN 'parcial'
                        ELSE 'pendente'
                    END
                WHERE id = ?
            ");

            $stmt->execute([
                $receivableId
            ]);

            finance_observe_settlement($pdo,$receivableId);
            $pdo->commit();
        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }
}
