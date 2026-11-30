<?php

require_once __DIR__ . '/../src/layout.php';
require_once __DIR__ . '/../src/ticket_billing_integrity.php';
require_once __DIR__ . '/../src/ticket_finance.php';

require_page_access('receivables.php');

$pdo = db();
$filterGroup=in_array($_GET['group']??'all',['all','with','without'],true)?($_GET['group']??'all'):'all';


/*
|--------------------------------------------------------------------------
| INÍCIO DO CONTROLE FINANCEIRO
|--------------------------------------------------------------------------
|
| 09/2026 é a competência inicial do Contas a Receber.
| Competências anteriores não carregam mensalidades antigas como pendência.
|--------------------------------------------------------------------------
*/

// Início financeiro preservado no calculador compartilhado.


/*
|--------------------------------------------------------------------------
| VALIDAR DATA
|--------------------------------------------------------------------------
*/

function validDate(string $date): bool
{
    $d = DateTime::createFromFormat(
        'Y-m-d',
        $date
    );

    return
        $d
        &&
        $d->format('Y-m-d') === $date;
}


/*
|--------------------------------------------------------------------------
| URL DE RETORNO DO CONTAS A RECEBER
|--------------------------------------------------------------------------
|
| Mantém o período e o cliente selecionados depois de registrar pagamento.
|
*/

function receivablesReturnUrl(
    string $dateStart = '',
    string $dateEnd = '',
    int $clientId = 0,
    string $group = 'all'
): string {

    $params = [];

    if ($dateStart !== '') {
        $params['date_start'] = $dateStart;
    }

    if ($dateEnd !== '') {
        $params['date_end'] = $dateEnd;
    }

    if ($clientId > 0) {
        $params['client_id'] = $clientId;
    }

    if(in_array($group,['with','without'],true))$params['group']=$group;
    $url = base_url('receivables.php');

    if ($params) {
        $url .= '?' . http_build_query($params);
    }

    return $url;
}


/*
|--------------------------------------------------------------------------
| NOME AMIGÁVEL DA FORMA DE PAGAMENTO
|--------------------------------------------------------------------------
*/

function paymentMethodLabel(string $method): string
{
    return match ($method) {
        'pix' => 'PIX',
        'debito' => 'Cartão de débito',
        'credito' => 'Cartão de crédito',
        'dinheiro' => 'Dinheiro',
        'boleto' => 'Boleto',
        'transferencia' => 'Transferência bancária',
        default => ucfirst($method),
    };
}


/*
|--------------------------------------------------------------------------
| IDENTIFICAR COMPETÊNCIA DE UMA DATA
|--------------------------------------------------------------------------
|
| Regra:
| 01 a 15  -> competência do próprio mês
| 16 em diante -> competência do mês seguinte
|
*/

require_once __DIR__.'/../src/receivable_calculator.php';

/*
|--------------------------------------------------------------------------
| PERÍODO PADRÃO
|--------------------------------------------------------------------------
|
| Sempre:
|
| 16 do mês anterior
| até
| 15 do mês atual
|
*/

$today =
    ticket_financial_today();


$defaultStart =
    $today
    ->modify(
        'first day of previous month'
    )
    ->format('Y-m-16');


$defaultEnd =
    $today
    ->format('Y-m-15');


/*
|--------------------------------------------------------------------------
| PROCESSAR PAGAMENTO
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD']
    === 'POST'
) {

    csrf_check();
    try { finance_request_gate($pdo); }
    catch (RuntimeException $error) { flash('danger',$error->getMessage()); redirect(base_url('receivables.php')); }

    $action =
        $_POST['action']
        ?? '';

    /*
    |--------------------------------------------------------------------------
    | DADOS PARA RETORNO
    |--------------------------------------------------------------------------
    */

    $returnDateStart =
        trim(
            $_POST['return_date_start']
                ?? ''
        );

    $returnDateEnd =
        trim(
            $_POST['return_date_end']
                ?? ''
        );

    $returnClientId =
        (int)(
            $_POST['return_client_id']
            ?? 0
        );

    $returnUrl =
        receivablesReturnUrl(
            $returnDateStart,
            $returnDateEnd,
            $returnClientId,
            is_string($_POST['return_group']??null)?$_POST['return_group']:$filterGroup
        );


    /*
    |--------------------------------------------------------------------------
    | REGISTRAR PAGAMENTO
    |--------------------------------------------------------------------------
    */

    if($action==='set_due_date'&&billing_cycles_active()){
        try{$pdo->beginTransaction();if(!is_string($_POST['due_date']??null)||!is_string($_POST['due_current']??null))throw new RuntimeException('Informe um vencimento válido.');billing_cycle_set_due($pdo,(int)($_POST['receivable_id']??0),$_POST['due_date'],$_POST['due_current'],(int)auth_user()['id']);$pdo->commit();flash('success','Vencimento atualizado somente para esta competência.');}
        catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();flash('danger',$error->getMessage());}
        redirect($returnUrl);
    }

    if ($action === 'pay') {

        $receivableId =
            (int)(
                $_POST['receivable_id']
                ?? 0
            );

        $paymentDate =
            trim(
                $_POST['payment_date']
                    ?? ''
            );

        $amount =
            (float)str_replace(
                ',',
                '.',
                $_POST['amount']
                    ?? 0
            );

        $paymentMethod =
            trim(
                $_POST['payment_method']
                    ?? ''
            );

        $notes =
            trim(
                $_POST['notes']
                    ?? ''
            );


        /*
        |--------------------------------------------------------------------------
        | FORMAS DE PAGAMENTO PERMITIDAS
        |--------------------------------------------------------------------------
        */

        $allowedPaymentMethods = [
            'pix',
            'debito',
            'credito',
            'dinheiro',
            'boleto',
            'transferencia'
        ];


        /*
        |--------------------------------------------------------------------------
        | VALIDAÇÕES BÁSICAS
        |--------------------------------------------------------------------------
        */

        if (!$receivableId) {

            flash(
                'danger',
                'Conta a receber inválida.'
            );

            redirect($returnUrl);
        }

        if (
            $paymentDate === ''
            ||
            !validDate($paymentDate)
        ) {

            flash(
                'danger',
                'Informe uma data de pagamento válida.'
            );

            redirect($returnUrl);
        }

        if ($amount <= 0) {

            flash(
                'danger',
                'Informe um valor de pagamento maior que zero.'
            );

            redirect($returnUrl);
        }

        if (
            !in_array(
                $paymentMethod,
                $allowedPaymentMethods,
                true
            )
        ) {

            flash(
                'danger',
                'Selecione uma forma de pagamento válida.'
            );

            redirect($returnUrl);
        }


        /*
        |--------------------------------------------------------------------------
        | TRANSAÇÃO
        |--------------------------------------------------------------------------
        */

        $pdo->beginTransaction();

        try {

            /*
            |--------------------------------------------------------------------------
            | BLOQUEAR A CONTA E CONFERIR SALDO
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    r.id,
                    r.total_amount,
                    r.paid_amount,
                    r.status,
                    c.name AS client
                FROM receivables r
                INNER JOIN clients c
                    ON c.id = r.client_id
                WHERE r.id = ?
                FOR UPDATE
            ");

            $stmt->execute([
                $receivableId
            ]);

            $receivable =
                $stmt->fetch();

            if (!$receivable) {

                throw new Exception(
                    'Conta a receber não encontrada.'
                );
            }

            finance_assert_open(finance_account($pdo,$receivableId,true));
            finance_observe_settlement($pdo,$receivableId);

            $currentBalance =
                max(
                    0,
                    (float)$receivable['total_amount']
                        -
                        (float)$receivable['paid_amount']
                );

            if ($currentBalance <= 0) {

                throw new Exception(
                    'Esta conta não possui saldo pendente.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | NÃO PERMITIR PAGAMENTO MAIOR QUE O SALDO
            |--------------------------------------------------------------------------
            */

            if (
                $amount
                >
                ($currentBalance + 0.00001)
            ) {

                throw new Exception(
                    'O pagamento informado é maior que o saldo da conta. '
                        . 'Saldo atual: '
                        . money($currentBalance)
                        . '.'
                );
            }


            /*
            |--------------------------------------------------------------------------
            | REGISTRAR PAGAMENTO
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO payments (
                    receivable_id,
                    payment_date,
                    amount,
                    payment_method,
                    notes
                )
                VALUES (
                    ?,
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");

            $stmt->execute([
                $receivableId,
                $paymentDate,
                $amount,
                $paymentMethod,
                $notes
            ]);


            /*
            |--------------------------------------------------------------------------
            | ATUALIZAR VALOR PAGO
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE receivables
                SET paid_amount =
                    paid_amount + ?
                WHERE id = ?
            ");

            $stmt->execute([
                $amount,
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

            flash(
                'success',
                'Pagamento de '
                    . money($amount)
                    . ' registrado para '
                    . $receivable['client']
                    . ' em '
                    . date(
                        'd/m/Y',
                        strtotime(
                            $paymentDate
                        )
                    )
                    . '.'
            );
        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            flash(
                'danger',
                $e->getMessage()
            );
        }

        redirect($returnUrl);
    }


    /*
    |--------------------------------------------------------------------------
    | ESTORNAR ÚLTIMO PAGAMENTO
    |--------------------------------------------------------------------------
    |
    | O pagamento não é apagado.
    | Apenas recebe data, usuário e motivo do estorno.
    |
    */

    if ($action === 'reverse_payment') {

        $paymentId =
            (int)(
                $_POST['payment_id']
                ?? 0
            );

        $reason =
            trim(
                $_POST['reversal_reason']
                    ?? ''
            );

        if (!$paymentId) {

            flash(
                'danger',
                'Pagamento inválido para estorno.'
            );

            redirect($returnUrl);
        }

        if ($reason === '') {

            flash(
                'danger',
                'Informe o motivo do estorno.'
            );

            redirect($returnUrl);
        }


        $pdo->beginTransaction();

        try {

            /*
            |--------------------------------------------------------------------------
            | BUSCAR PAGAMENTO
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    p.*,
                    r.client_id,
                    c.name AS client
                FROM payments p
                INNER JOIN receivables r
                    ON r.id = p.receivable_id
                INNER JOIN clients c
                    ON c.id = r.client_id
                WHERE p.id = ?
                FOR UPDATE
            ");

            $stmt->execute([
                $paymentId
            ]);

            $payment =
                $stmt->fetch();

            if (!$payment) {

                throw new Exception(
                    'Pagamento não encontrado.'
                );
            }

            finance_assert_open(finance_account($pdo,(int)$payment['receivable_id'],true));
            finance_observe_settlement($pdo,(int)$payment['receivable_id']);

            if (!empty($payment['reversed_at'])) {

                throw new Exception(
                    'Este pagamento já foi estornado.'
                );
            }


            /*
            |--------------------------------------------------------------------------
            | GARANTIR QUE É O ÚLTIMO PAGAMENTO ATIVO
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT id
                FROM payments
                WHERE receivable_id = ?
                  AND reversed_at IS NULL
                ORDER BY
                    created_at DESC,
                    id DESC
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([
                $payment['receivable_id']
            ]);

            $lastActivePaymentId =
                (int)$stmt->fetchColumn();

            if (
                $lastActivePaymentId
                !==
                $paymentId
            ) {

                throw new Exception(
                    'Somente o último pagamento ativo desta conta pode ser estornado.'
                );
            }


            /*
            |--------------------------------------------------------------------------
            | MARCAR ESTORNO
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE payments
                SET
                    reversed_at = NOW(),
                    reversed_by = ?,
                    reversal_reason = ?
                WHERE id = ?
                  AND reversed_at IS NULL
            ");

            $stmt->execute([
                auth_user()['id'],
                $reason,
                $paymentId
            ]);


            /*
            |--------------------------------------------------------------------------
            | RECALCULAR TOTAL PAGO A PARTIR DO HISTÓRICO ATIVO
            |--------------------------------------------------------------------------
            |
            | Preferimos recalcular em vez de apenas subtrair o valor.
            | Assim o paid_amount permanece consistente com payments.
            |
            */

            $stmt = $pdo->prepare("
                SELECT
                    COALESCE(
                        SUM(amount),
                        0
                    )
                FROM payments
                WHERE receivable_id = ?
                  AND reversed_at IS NULL
            ");

            $stmt->execute([
                $payment['receivable_id']
            ]);

            $activePaidAmount =
                (float)$stmt->fetchColumn();


            /*
            |--------------------------------------------------------------------------
            | ATUALIZAR CONTA E STATUS
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE receivables
                SET
                    paid_amount = ?,
                    status =
                        CASE
                            WHEN ? >= total_amount
                                THEN 'pago'
                            WHEN ? > 0
                                THEN 'parcial'
                            ELSE 'pendente'
                        END
                WHERE id = ?
            ");

            $stmt->execute([
                $activePaidAmount,
                $activePaidAmount,
                $activePaidAmount,
                $payment['receivable_id']
            ]);

            finance_release_after_reversal($pdo,(int)$payment['receivable_id'],'estorno_pagamento',(int)auth_user()['id']);
            $pdo->commit();

            flash(
                'success',
                'Pagamento de '
                    . money($payment['amount'])
                    . ' estornado com sucesso para '
                    . $payment['client']
                    . '.'
            );
        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            flash(
                'danger',
                $e->getMessage()
            );
        }

        redirect($returnUrl);
    }


    /*
    |--------------------------------------------------------------------------
    | REGISTRAR DESCONTO
    |--------------------------------------------------------------------------
    */

    if ($action === 'add_discount') {

        $receivableId = (int)($_POST['receivable_id'] ?? 0);
        $discountDate = trim($_POST['discount_date'] ?? '');
        $amount = (float)str_replace(',', '.', $_POST['amount'] ?? 0);
        $referenceText = trim($_POST['reference_text'] ?? '');

        if (!$receivableId) {
            flash('danger', 'Conta a receber inválida para desconto.');
            redirect($returnUrl);
        }

        if ($discountDate === '' || !validDate($discountDate)) {
            flash('danger', 'Informe uma data válida para o desconto.');
            redirect($returnUrl);
        }

        if ($amount <= 0) {
            flash('danger', 'Informe um valor de desconto maior que zero.');
            redirect($returnUrl);
        }

        if ($referenceText === '') {
            flash('danger', 'Informe o motivo ou referência do desconto.');
            redirect($returnUrl);
        }

        $pdo->beginTransaction();

        try {

            $stmt = $pdo->prepare("
                SELECT
                    r.*,
                    c.name AS client
                FROM receivables r
                INNER JOIN clients c
                    ON c.id = r.client_id
                WHERE r.id = ?
                FOR UPDATE
            ");

            $stmt->execute([$receivableId]);
            $receivable = $stmt->fetch();

            if (!$receivable) {
                throw new Exception('Conta a receber não encontrada.');
            }

            finance_assert_open($receivable);
            finance_observe_settlement($pdo,$receivableId);

            $currentBalance = max(
                0,
                (float)$receivable['total_amount']
                    - (float)$receivable['paid_amount']
            );

            if ($currentBalance <= 0) {
                throw new Exception(
                    'Esta conta não possui saldo pendente para aplicação de desconto.'
                );
            }

            if ($amount > ($currentBalance + 0.00001)) {
                throw new Exception(
                    'O desconto informado é maior que o saldo atual da conta. '
                        . 'Saldo atual: ' . money($currentBalance) . '.'
                );
            }

            $stmt = $pdo->prepare("
                INSERT INTO discounts (
                    client_id,
                    amount,
                    discount_date,
                    reference_text,
                    consumed_at,
                    receivable_id
                )
                VALUES (?, ?, ?, ?, NOW(), ?)
            ");

            $stmt->execute([
                $receivable['client_id'],
                $amount,
                $discountDate,
                $referenceText,
                $receivableId
            ]);

            $newDiscountAmount =
                (float)$receivable['discount_amount'] + $amount;

            $newTotal =
                max(0, (float)$receivable['total_amount'] - $amount);

            $newStatus =
                (float)$receivable['paid_amount'] >= $newTotal
                ? 'pago'
                : ((float)$receivable['paid_amount'] > 0
                    ? 'parcial'
                    : 'pendente');

            $stmt = $pdo->prepare("
                UPDATE receivables
                SET
                    discount_amount = ?,
                    total_amount = ?,
                    status = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $newDiscountAmount,
                $newTotal,
                $newStatus,
                $receivableId
            ]);

            finance_observe_settlement($pdo,$receivableId);
            $pdo->commit();

            flash(
                'success',
                'Desconto de '
                    . money($amount)
                    . ' registrado para '
                    . $receivable['client']
                    . '.'
            );
        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            flash('danger', $e->getMessage());
        }

        redirect($returnUrl);
    }


    /*
    |--------------------------------------------------------------------------
    | ESTORNAR ÚLTIMO DESCONTO ATIVO
    |--------------------------------------------------------------------------
    */

    if ($action === 'reverse_discount') {

        $discountId = (int)($_POST['discount_id'] ?? 0);
        $reason = trim($_POST['reversal_reason'] ?? '');

        if (!$discountId) {
            flash('danger', 'Desconto inválido para estorno.');
            redirect($returnUrl);
        }

        if ($reason === '') {
            flash('danger', 'Informe o motivo do estorno.');
            redirect($returnUrl);
        }

        $pdo->beginTransaction();

        try {

            $stmt = $pdo->prepare("
                SELECT
                    d.*,
                    c.name AS client
                FROM discounts d
                INNER JOIN clients c
                    ON c.id = d.client_id
                WHERE d.id = ?
                FOR UPDATE
            ");

            $stmt->execute([$discountId]);
            $discount = $stmt->fetch();

            if (!$discount) {
                throw new Exception('Desconto não encontrado.');
            }

            if (!empty($discount['reversed_at'])) {
                throw new Exception('Este desconto já foi estornado.');
            }

            $stmt = $pdo->prepare("
                SELECT id
                FROM discounts
                WHERE receivable_id = ?
                  AND reversed_at IS NULL
                ORDER BY created_at DESC, id DESC
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$discount['receivable_id']]);
            $lastActiveDiscountId = (int)$stmt->fetchColumn();

            if ($lastActiveDiscountId !== $discountId) {
                throw new Exception(
                    'Somente o último desconto ativo desta conta pode ser estornado.'
                );
            }

            $stmt = $pdo->prepare("
                SELECT *
                FROM receivables
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$discount['receivable_id']]);
            $receivable = $stmt->fetch();

            if (!$receivable) {
                throw new Exception('Conta vinculada ao desconto não encontrada.');
            }

            finance_assert_open($receivable);
            finance_observe_settlement($pdo,(int)$discount['receivable_id']);

            $stmt = $pdo->prepare("
                UPDATE discounts
                SET
                    reversed_at = NOW(),
                    reversed_by = ?,
                    reversal_reason = ?
                WHERE id = ?
                  AND reversed_at IS NULL
            ");

            $stmt->execute([
                auth_user()['id'],
                $reason,
                $discountId
            ]);

            $newDiscountAmount = max(
                0,
                (float)$receivable['discount_amount']
                    - (float)$discount['amount']
            );

            $newTotal =
                (float)$receivable['total_amount']
                + (float)$discount['amount'];

            $newStatus =
                (float)$receivable['paid_amount'] >= $newTotal
                ? 'pago'
                : ((float)$receivable['paid_amount'] > 0
                    ? 'parcial'
                    : 'pendente');

            $stmt = $pdo->prepare("
                UPDATE receivables
                SET
                    discount_amount = ?,
                    total_amount = ?,
                    status = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $newDiscountAmount,
                $newTotal,
                $newStatus,
                $discount['receivable_id']
            ]);

            finance_release_after_reversal($pdo,(int)$discount['receivable_id'],'estorno_desconto',(int)auth_user()['id']);
            $pdo->commit();

            flash(
                'success',
                'Desconto de '
                    . money($discount['amount'])
                    . ' estornado com sucesso para '
                    . $discount['client']
                    . '.'
            );
        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            flash('danger', $e->getMessage());
        }

        redirect($returnUrl);
    }
}


/*
|--------------------------------------------------------------------------
| FILTROS
|--------------------------------------------------------------------------
*/

$filterStart =
    trim(
        $_GET['date_start']
            ?? $defaultStart
    );


$filterEnd =
    trim(
        $_GET['date_end']
            ?? $defaultEnd
    );


$filterClient =
    (int)(
        $_GET['client_id']
        ?? 0
    );


/*
|--------------------------------------------------------------------------
| VALIDAR DATA INICIAL
|--------------------------------------------------------------------------
*/

if (!validDate($filterStart)) {

    $filterStart =
        $defaultStart;
}


/*
|--------------------------------------------------------------------------
| VALIDAR DATA FINAL
|--------------------------------------------------------------------------
*/

if (!validDate($filterEnd)) {

    $filterEnd =
        $defaultEnd;
}


/*
|--------------------------------------------------------------------------
| DATA FINAL NÃO PODE SER MENOR QUE INICIAL
|--------------------------------------------------------------------------
*/

if ($filterEnd < $filterStart) {

    flash(
        'danger',
        'A data final não pode ser anterior à data inicial.'
    );


    redirect(
        base_url(
            'receivables.php'
        )
    );
}


/*
|--------------------------------------------------------------------------
| RECALCULAR CICLOS DA PESQUISA
|--------------------------------------------------------------------------
|
| Na abertura normal, recalcula o período padrão.
| Se o usuário pesquisar meses posteriores, os respectivos ciclos também
| serão calculados e apresentados, incluindo as próximas parcelas.
|
*/

try {

    recalculateCyclesForPeriod(
        $pdo,
        $filterStart,
        $filterEnd
    );
} catch (Throwable $e) {

    flash(
        'danger',
        'Não foi possível recalcular o período pesquisado: '
            . $e->getMessage()
    );
}


/*
|--------------------------------------------------------------------------
| CLIENTES PARA FILTRO
|--------------------------------------------------------------------------
*/

$filterClients =
    $pdo->query("
        SELECT
            id,
            name
        FROM clients
        WHERE deleted_at IS NULL
        ORDER BY name
    ")->fetchAll();


/*
|--------------------------------------------------------------------------
| CONSULTA
|--------------------------------------------------------------------------
|
| Um ciclo será exibido quando ele tiver interseção com o período
| pesquisado.
|
*/

$sql = "
    SELECT

        r.*,

        c.name AS client,
        c.has_contract AS current_has_contract,

        (
            SELECT
                GROUP_CONCAT(
                    CONCAT(
                        t.ticket_number,
                        ': ',
                        CASE
                            WHEN tbi.charge_type = 'servico'
                                THEN 'Serviço '
                            ELSE 'Materiais '
                        END,
                        tbi.installment_number,
                        'x',
                        tbi.installment_count
                    )
                    ORDER BY
                        t.ticket_number,
                        tbi.charge_type,
                        tbi.installment_number
                    SEPARATOR '\n'
                )
            FROM ticket_billing_installments tbi
            INNER JOIN tickets t
                ON t.id = tbi.ticket_id
            WHERE tbi.receivable_id = r.id
              AND t.status IN ('fechado','solucionado')
              AND t.deleted_at IS NULL
        ) AS installment_info

    FROM receivables r

    INNER JOIN clients c
        ON c.id = r.client_id

    WHERE
        r.cycle_start <= ?
        AND r.cycle_end >= ?
";


$params = [
    $filterEnd,
    $filterStart
];


/*
|--------------------------------------------------------------------------
| CLIENTE
|--------------------------------------------------------------------------
*/

if ($filterClient > 0) {

    $sql .= "
        AND r.client_id = ?
    ";


    $params[] =
        $filterClient;
}


if($filterGroup==='with')$sql.=' AND c.has_contract=1';
if($filterGroup==='without')$sql.=' AND c.has_contract=0';
$sql .= "
    ORDER BY
        r.competence DESC,
        c.name
";


$stmt =
    $pdo->prepare($sql);


$stmt->execute($params);


$rows =
    $stmt->fetchAll();


/*
|--------------------------------------------------------------------------
| HISTÓRICO DE PAGAMENTOS DAS CONTAS EXIBIDAS
|--------------------------------------------------------------------------
*/

$paymentsByReceivable = [];
$lastActivePaymentByReceivable = [];

if (!empty($rows)) {

    $receivableIds =
        array_map(
            static fn(array $row): int =>
            (int)$row['id'],
            $rows
        );

    $placeholders =
        implode(
            ',',
            array_fill(
                0,
                count($receivableIds),
                '?'
            )
        );

    $stmt = $pdo->prepare("
        SELECT
            p.*,
            u.name AS reversed_by_name
        FROM payments p
        LEFT JOIN users u
            ON u.id = p.reversed_by
        WHERE p.receivable_id IN ({$placeholders})
        ORDER BY
            p.payment_date DESC,
            p.created_at DESC,
            p.id DESC
    ");

    $stmt->execute(
        $receivableIds
    );

    foreach (
        $stmt->fetchAll()
        as $payment
    ) {

        $rid =
            (int)$payment['receivable_id'];

        $paymentsByReceivable[$rid][] =
            $payment;
    }


    /*
    |--------------------------------------------------------------------------
    | IDENTIFICAR ÚLTIMO PAGAMENTO ATIVO POR CONTA
    |--------------------------------------------------------------------------
    */

    foreach (
        $paymentsByReceivable
        as $rid =>
        $paymentList
    ) {

        $lastActiveId = 0;

        foreach ($paymentList as $payment) {

            if (!empty($payment['reversed_at'])) {
                continue;
            }

            /*
            | A lista está ordenada por data de pagamento para exibição,
            | mas "último lançamento" deve respeitar created_at/id.
            */

            if (!$lastActiveId) {
                $lastActiveId =
                    (int)$payment['id'];
            }
        }

        if ($lastActiveId) {

            /*
            | Confirma pelo mesmo critério usado no backend.
            */

            $stmt = $pdo->prepare("
                SELECT id
                FROM payments
                WHERE receivable_id = ?
                  AND reversed_at IS NULL
                ORDER BY
                    created_at DESC,
                    id DESC
                LIMIT 1
            ");

            $stmt->execute([
                $rid
            ]);

            $lastActivePaymentByReceivable[$rid] =
                (int)$stmt->fetchColumn();
        }
    }
}



/*
|--------------------------------------------------------------------------
| HISTÓRICO DE DESCONTOS
|--------------------------------------------------------------------------
*/

$discountsByReceivable = [];
$lastActiveDiscountByReceivable = [];

if (!empty($rows)) {

    $receivableIds = array_map(
        static fn(array $row): int => (int)$row['id'],
        $rows
    );

    $placeholders = implode(
        ',',
        array_fill(0, count($receivableIds), '?')
    );

    $stmt = $pdo->prepare("
        SELECT
            d.*,
            u.name AS reversed_by_name
        FROM discounts d
        LEFT JOIN users u
            ON u.id = d.reversed_by
        WHERE d.receivable_id IN ({$placeholders})
        ORDER BY
            d.discount_date DESC,
            d.created_at DESC,
            d.id DESC
    ");

    $stmt->execute($receivableIds);

    foreach ($stmt->fetchAll() as $discount) {
        $rid = (int)$discount['receivable_id'];
        $discountsByReceivable[$rid][] = $discount;
    }

    foreach ($receivableIds as $rid) {

        $stmt = $pdo->prepare("
            SELECT id
            FROM discounts
            WHERE receivable_id = ?
              AND reversed_at IS NULL
            ORDER BY created_at DESC, id DESC
            LIMIT 1
        ");

        $stmt->execute([$rid]);

        $lastId = (int)$stmt->fetchColumn();

        if ($lastId) {
            $lastActiveDiscountByReceivable[$rid] = $lastId;
        }
    }
}


render_header(
    'Contas a Receber'
);

?>


<!-- ================================================================
     FILTROS
================================================================= -->

<div class="card mb-3">

    <div class="card-body">


        <form
            method="get"
            id="receivablesFilterForm">


            <div
                class="
                    row
                    g-2
                    align-items-end
                ">


                <!-- DE -->

                <div class="col-md-2">

                    <label class="form-label">

                        De

                    </label>


                    <input
                        class="form-control"
                        type="date"
                        name="date_start"
                        id="date_start"
                        value="<?= e(
                                    $filterStart
                                ) ?>"
                        required>

                </div>


                <!-- ATÉ -->

                <div class="col-md-2">

                    <label class="form-label">

                        Até

                    </label>


                    <input
                        class="form-control"
                        type="date"
                        name="date_end"
                        id="date_end"
                        min="<?= e(
                                    $filterStart
                                ) ?>"
                        value="<?= e(
                                    $filterEnd
                                ) ?>"
                        required>

                </div>


                <!-- CLIENTE -->

                <div class="col-md-4">

                    <label class="form-label">

                        Cliente

                    </label>


                    <select
                        class="form-select"
                        name="client_id">


                        <option value="0">

                            Todos os clientes

                        </option>


                        <?php
                        foreach (
                            $filterClients
                            as $client
                        ):
                        ?>


                            <option
                                value="<?= (int)$client['id'] ?>"
                                <?= (
                                    $filterClient
                                    ===
                                    (int)$client['id']
                                )
                                    ? 'selected'
                                    : ''
                                ?>>

                                <?= e(
                                    $client['name']
                                ) ?>

                            </option>


                        <?php endforeach; ?>


                    </select>

                </div>


                <div class="col-md-auto">
                    <label class="form-label" for="receivable-group">Grupo de clientes</label>
                    <select class="form-select" name="group" id="receivable-group">
                        <?php foreach(['all'=>'Todos','with'=>'Com contrato','without'=>'Sem contrato'] as $group=>$label): ?>
                        <option value="<?= e($group) ?>" <?= $filterGroup===$group?'selected':'' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <!-- FILTRAR -->

                <div class="col-md-auto">

                    <button
                        class="btn btn-primary"
                        type="submit">

                        Filtrar

                    </button>

                </div>


                <!-- LIMPAR -->

                <div class="col-md-auto">

                    <a
                        href="<?= e(
                                    base_url(
                                        'receivables.php'
                                    )
                                ) ?>"
                        class="
                            btn
                            btn-outline-secondary
                        ">

                        Período padrão

                    </a>

                </div>


            </div>


        </form>


    </div>

</div>


<!-- ================================================================
     INFORMAÇÃO DO PERÍODO
================================================================= -->

<div class="mb-3 text-muted">

    Período exibido:

    <strong>

        <?= date(
            'd/m/Y',
            strtotime(
                $filterStart
            )
        ) ?>

    </strong>

    até

    <strong>

        <?= date(
            'd/m/Y',
            strtotime(
                $filterEnd
            )
        ) ?>

    </strong>

</div>



<style>
    #receivablesTable {
        font-size: 0.92rem;
    }

    #receivablesTable> :not(caption)>*>* {
        padding-top: 0.78rem;
        padding-bottom: 0.78rem;
        padding-left: 0.55rem;
        padding-right: 0.55rem;
        vertical-align: middle;
    }

    #receivablesTable th,
    #receivablesTable td {
        white-space: nowrap;
    }

    #receivablesTable .client-cell {
        white-space: normal;
        min-width: 145px;
    }

    #receivablesTable .installment-cell {
        white-space: normal;
        min-width: 145px;
        line-height: 1.35;
    }

    .receivable-status {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 82px;
        padding: 0.42rem 0.72rem;
        border-radius: 999px;
        font-size: 0.84rem;
        font-weight: 700;
        line-height: 1;
        color: #fff;
        text-transform: capitalize;
    }

    .receivable-status-paid {
        background: var(--bs-success);
    }

    .receivable-status-pending {
        background: tomato;
    }

    .receivable-status-partial {
        background: var(--bs-warning);
        color: #212529;
    }

    .actions-menu-button {
        min-width: 42px;
        font-size: 1.2rem;
        line-height: 1;
        font-weight: 700;
        letter-spacing: 2px;
    }

    .receivable-actions .dropdown-menu {
        min-width: 210px;
    }

    .receivable-actions .dropdown-item {
        padding-top: 0.55rem;
        padding-bottom: 0.55rem;
    }
</style>

<!-- ================================================================
     TABELA
================================================================= -->

<div class="table-wrap">

    <div class="table-responsive">

        <table
            id="receivablesTable"
            class="
                table
                table-striped
                table-hover
                align-middle
            ">


            <thead>

                <tr>

                    <th>
                        Cliente
                    </th>

                    <th>
                        Competência
                    </th>

                    <th>
                        Vencimento
                    </th>

                    <th>
                        Mensalidade
                    </th>

                    <th>
                        Serviços
                    </th>

                    <th>
                        Materiais
                    </th>

                    <th>
                        Visitas
                    </th>

                    <th>
                        Desconto
                    </th>

                    <th>
                        Saldo anterior
                    </th>

                    <th>
                        Total
                    </th>

                    <th>
                        Pago
                    </th>

                    <th>
                        Saldo
                    </th>

                    <th>
                        Parcelas
                    </th>

                    <th>
                        Status
                    </th>

                    <th class="text-center">
                        Ações
                    </th>

                </tr>

            </thead>


            <tbody>


                <?php foreach ($rows as $row): ?>


                    <?php

                    $balance =

                        (float)$row['total_amount']

                        -

                        (float)$row['paid_amount'];

                    ?>


                    <tr>


                        <td class="client-cell">

                            <?= e(
                                $row['client']
                            ) ?>

                        </td>


                        <td>

                            <?= e(
                                $row['competence']
                            ) ?>

                        </td>


                        <td>

                            <?= date(
                                'd/m/Y',
                                strtotime(
                                    $row['due_date']
                                )
                            ) ?>
                            <?php if(billing_cycles_active()&&empty($row['current_has_contract'])&&$row['competence']>=ticket_financial_today()->format('Y-m')&&$row['closed_at']===null): ?>
                            <details class="mt-1">
                                <summary>Alterar vencimento</summary>
                                <form method="post" class="mt-2" data-cycle-due-form>
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="set_due_date">
                                    <input type="hidden" name="receivable_id" value="<?= (int)$row['id'] ?>">
                                    <input type="hidden" name="due_current" value="<?= e($row['due_date']) ?>">
                                    <input type="hidden" name="return_date_start" value="<?= e($filterStart) ?>">
                                    <input type="hidden" name="return_date_end" value="<?= e($filterEnd) ?>">
                                    <input type="hidden" name="return_client_id" value="<?= (int)$filterClient ?>">
                                    <input type="hidden" name="return_group" value="<?= e($filterGroup) ?>">
                                    <label class="form-label" for="cycle-due-<?= (int)$row['id'] ?>">Vencimento de <?= e(substr($row['competence'],5,2).'/'.substr($row['competence'],0,4)) ?></label>
                                    <input id="cycle-due-<?= (int)$row['id'] ?>" class="form-control form-control-sm" type="date" name="due_date" value="<?= e($row['due_date']) ?>" min="<?= e($row['competence'].'-01') ?>" max="<?= e($row['competence'].'-28') ?>">
                                    <small class="d-block">Vazio: dia 28. O corte permanece dia 28.</small>
                                    <button class="btn btn-sm btn-outline-primary mt-1" type="submit">Salvar vencimento</button>
                                </form>
                            </details>
                            <?php endif; ?>


                        </td>


                        <td>

                            <?= money(
                                $row['monthly_fee']
                            ) ?>

                        </td>


                        <td>

                            <?= money(
                                $row['services_amount']
                            ) ?>

                        </td>


                        <td>

                            <?= money(
                                $row['materials_amount']
                            ) ?>

                        </td>


                        <td>

                            <?= money(
                                $row['extra_visits_amount']
                            ) ?>

                        </td>


                        <td>

                            <?= money(
                                $row['discount_amount']
                            ) ?>

                        </td>


                        <td>

                            <?= money(
                                $row['previous_balance']
                            ) ?>
                            <?php $origins=financial_closure_origin_text($pdo,(int)$row['id']);if($origins!==''): ?><div class="small text-muted">Origens históricas: <?= e($origins) ?></div><?php endif; ?>
                            <?php if($row['closed_at']!==null): ?><div class="small text-muted"><?= e(financial_closure_status_text($pdo,$row)) ?></div><?php endif; ?>

                        </td>


                        <th>

                            <?= money(
                                $row['total_amount']
                            ) ?>

                        </th>


                        <td>

                            <?= money(
                                $row['paid_amount']
                            ) ?>

                        </td>


                        <td>

                            <?= money(
                                $balance
                            ) ?>

                        </td>


                        <td class="small installment-cell">

                            <?php if (
                                !empty($row['installment_info'])
                            ): ?>

                                <?= nl2br(
                                    e(
                                        $row['installment_info']
                                    )
                                ) ?>

                            <?php else: ?>

                                <span class="text-muted">
                                    —
                                </span>

                            <?php endif; ?>

                        </td>


                        <td>

                            <?php

                            $statusClass =
                                match ($row['status']) {
                                    'pago' =>
                                    'receivable-status-paid',
                                    'pendente' =>
                                    'receivable-status-pending',
                                    'parcial' =>
                                    'receivable-status-partial',
                                    default =>
                                    'bg-secondary',
                                };

                            ?>

                            <span
                                class="receivable-status <?= e($statusClass) ?>">
                                <?= e($row['status']) ?>
                            </span>

                        </td>


                        <td class="text-center receivable-actions">

                            <div class="dropdown">

                                <button
                                    class="btn btn-sm btn-outline-secondary actions-menu-button"
                                    type="button"
                                    data-bs-toggle="dropdown"
                                    aria-expanded="false"
                                    title="Ações">
                                    ⋮
                                </button>

                                <ul class="dropdown-menu dropdown-menu-end">

                                    <?php if ($balance > 0 && $row['closed_at']===null && $row['competence']>=ticket_financial_today()->format('Y-m')): ?>

                                        <li>
                                            <button
                                                type="button"
                                                class="dropdown-item"
                                                data-bs-toggle="modal"
                                                data-bs-target="#paymentModal<?= (int)$row['id'] ?>">
                                                Registrar pagamento
                                            </button>
                                        </li>

                                        <li>
                                            <button
                                                type="button"
                                                class="dropdown-item"
                                                data-bs-toggle="modal"
                                                data-bs-target="#discountModal<?= (int)$row['id'] ?>">
                                                Desconto
                                            </button>
                                        </li>

                                    <?php endif; ?>

                                    <li>
                                        <button
                                            type="button"
                                            class="dropdown-item"
                                            data-bs-toggle="modal"
                                            data-bs-target="#paymentHistoryModal<?= (int)$row['id'] ?>">
                                            Histórico
                                        </button>
                                    </li>

                                    <li>
                                        <hr class="dropdown-divider">
                                    </li>

                                    <li>
                                        <a
                                            class="dropdown-item"
                                            href="<?= e(
                                                        base_url(
                                                            'receivable_report.php?id='
                                                                . (int)$row['id']
                                                        )
                                                    ) ?>">
                                            Relatório
                                        </a>
                                    </li>

                                </ul>

                            </div>

                        </td>


                    </tr>


                <?php endforeach; ?>


                <?php if (
                    empty($rows)
                ): ?>


                    <tr>

                        <td
                            colspan="15"
                            class="
                                text-center
                                text-muted
                                py-4
                            ">

                            Nenhuma conta encontrada
                            para o período e cliente
                            selecionados.

                        </td>

                    </tr>


                <?php endif; ?>


            </tbody>


        </table>

    </div>

</div>



<!-- ================================================================
     MODAIS DE PAGAMENTO
================================================================= -->

<?php foreach ($rows as $row): ?>

    <?php

    $modalBalance =
        max(
            0,
            (float)$row['total_amount']
                -
                (float)$row['paid_amount']
        );

    ?>

    <?php if ($modalBalance > 0): ?>

        <div
            class="modal fade"
            id="paymentModal<?= (int)$row['id'] ?>"
            tabindex="-1"
            aria-hidden="true">

            <div class="modal-dialog modal-dialog-centered">

                <div class="modal-content">

                    <form method="post">

                        <div class="modal-header">

                            <h5 class="modal-title">
                                Registrar pagamento
                            </h5>

                            <button
                                type="button"
                                class="btn-close"
                                data-bs-dismiss="modal"
                                aria-label="Fechar"></button>

                        </div>


                        <div class="modal-body">

                            <input
                                type="hidden"
                                name="csrf"
                                value="<?= e(csrf_token()) ?>">

                            <input
                                type="hidden"
                                name="action"
                                value="pay">

                            <input
                                type="hidden"
                                name="receivable_id"
                                value="<?= (int)$row['id'] ?>">

                            <input
                                type="hidden"
                                name="return_date_start"
                                value="<?= e($filterStart) ?>">

                            <input
                                type="hidden"
                                name="return_date_end"
                                value="<?= e($filterEnd) ?>">

                            <input
                                type="hidden"
                                name="return_client_id"
                                value="<?= (int)$filterClient ?>">
                            <input type="hidden" name="return_group" value="<?= e($filterGroup) ?>">


                            <!-- RESUMO -->

                            <div class="card bg-body-tertiary mb-3">

                                <div class="card-body py-2">

                                    <div class="mb-1">
                                        <strong>Cliente:</strong>
                                        <?= e($row['client']) ?>
                                    </div>

                                    <div class="mb-1">
                                        <strong>Competência:</strong>
                                        <?= e($row['competence']) ?>
                                    </div>

                                    <div class="mb-1">
                                        <strong>Total da conta:</strong>
                                        <?= money($row['total_amount']) ?>
                                    </div>

                                    <div class="mb-1">
                                        <strong>Já pago:</strong>
                                        <?= money($row['paid_amount']) ?>
                                    </div>

                                    <div>
                                        <strong>Saldo atual:</strong>
                                        <span class="fw-bold">
                                            <?= money($modalBalance) ?>
                                        </span>
                                    </div>

                                </div>

                            </div>


                            <!-- DATA -->

                            <div class="mb-3">

                                <label class="form-label">
                                    Data do pagamento
                                </label>

                                <input
                                    class="form-control"
                                    type="date"
                                    name="payment_date"
                                    value="<?= date('Y-m-d') ?>"
                                    required>

                            </div>


                            <!-- VALOR -->

                            <div class="mb-3">

                                <label class="form-label">
                                    Valor recebido
                                </label>

                                <input
                                    class="form-control"
                                    type="number"
                                    name="amount"
                                    min="0.01"
                                    max="<?= e(
                                                number_format(
                                                    $modalBalance,
                                                    2,
                                                    '.',
                                                    ''
                                                )
                                            ) ?>"
                                    step="0.01"
                                    value="<?= e(
                                                number_format(
                                                    $modalBalance,
                                                    2,
                                                    '.',
                                                    ''
                                                )
                                            ) ?>"
                                    required>

                                <div class="form-text">
                                    O valor não pode ser maior que o saldo atual.
                                </div>

                            </div>


                            <!-- FORMA -->

                            <div class="mb-3">

                                <label class="form-label">
                                    Forma de pagamento
                                </label>

                                <select
                                    class="form-select"
                                    name="payment_method"
                                    required>

                                    <option value="pix">
                                        PIX
                                    </option>

                                    <option value="transferencia">
                                        Transferência bancária
                                    </option>

                                    <option value="boleto">
                                        Boleto
                                    </option>

                                    <option value="dinheiro">
                                        Dinheiro
                                    </option>

                                    <option value="debito">
                                        Cartão de débito
                                    </option>

                                    <option value="credito">
                                        Cartão de crédito
                                    </option>

                                </select>

                            </div>


                            <!-- OBSERVAÇÃO -->

                            <div class="mb-0">

                                <label class="form-label">
                                    Observação
                                </label>

                                <textarea
                                    class="form-control"
                                    name="notes"
                                    rows="3"
                                    placeholder="Ex.: pagamento referente à cobrança da competência <?= e($row['competence']) ?>"></textarea>

                            </div>

                        </div>


                        <div class="modal-footer">

                            <button
                                type="button"
                                class="btn btn-outline-secondary"
                                data-bs-dismiss="modal">
                                Cancelar
                            </button>

                            <button
                                type="submit"
                                class="btn btn-success">
                                Registrar pagamento
                            </button>

                        </div>

                    </form>

                </div>

            </div>

        </div>

    <?php endif; ?>

<?php endforeach; ?>



<!-- ================================================================
     MODAIS DE HISTÓRICO DE PAGAMENTOS
================================================================= -->

<?php foreach ($rows as $row): ?>

    <?php

    $receivableId =
        (int)$row['id'];

    $paymentHistory =
        $paymentsByReceivable[$receivableId]
        ?? [];

    $lastActivePaymentId =
        $lastActivePaymentByReceivable[$receivableId]
        ?? 0;

    ?>

    <div
        class="modal fade"
        id="paymentHistoryModal<?= $receivableId ?>"
        tabindex="-1"
        aria-hidden="true">

        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">

            <div class="modal-content">

                <div class="modal-header">

                    <div>

                        <h5 class="modal-title mb-1">
                            Histórico de pagamentos
                        </h5>

                        <div class="small text-muted">
                            <?= e($row['client']) ?>
                            — competência
                            <?= e($row['competence']) ?>
                        </div>

                    </div>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Fechar"></button>

                </div>


                <div class="modal-body">

                    <?php if (empty($paymentHistory)): ?>

                        <div class="text-center text-muted py-4">
                            Nenhum pagamento registrado para esta conta.
                        </div>

                    <?php else: ?>

                        <div class="table-responsive">

                            <table class="table table-sm align-middle">

                                <thead>

                                    <tr>
                                        <th>Data</th>
                                        <th>Forma</th>
                                        <th>Valor</th>
                                        <th>Status</th>
                                        <th>Observação / Estorno</th>
                                        <th>Ação</th>
                                    </tr>

                                </thead>

                                <tbody>

                                    <?php foreach ($paymentHistory as $payment): ?>

                                        <?php

                                        $isReversed =
                                            !empty($payment['reversed_at']);

                                        $isLastActive =
                                            !$isReversed
                                            &&
                                            (int)$payment['id']
                                            ===
                                            (int)$lastActivePaymentId;

                                        ?>

                                        <tr>

                                            <td class="text-nowrap">

                                                <?= date(
                                                    'd/m/Y',
                                                    strtotime(
                                                        $payment['payment_date']
                                                    )
                                                ) ?>

                                            </td>


                                            <td>

                                                <?= e(
                                                    paymentMethodLabel(
                                                        $payment['payment_method']
                                                    )
                                                ) ?>

                                            </td>


                                            <td class="text-nowrap fw-semibold">

                                                <?= money(
                                                    $payment['amount']
                                                ) ?>

                                            </td>


                                            <td class="text-nowrap">

                                                <?php if ($isReversed): ?>

                                                    <span class="badge bg-danger">
                                                        Estornado
                                                    </span>

                                                <?php else: ?>

                                                    <span class="badge bg-success">
                                                        Ativo
                                                    </span>

                                                <?php endif; ?>

                                            </td>


                                            <td>

                                                <?php if (
                                                    !empty($payment['notes'])
                                                ): ?>

                                                    <div>
                                                        <?= nl2br(
                                                            e(
                                                                $payment['notes']
                                                            )
                                                        ) ?>
                                                    </div>

                                                <?php endif; ?>


                                                <?php if ($isReversed): ?>

                                                    <div class="small text-danger mt-1">

                                                        <strong>Estorno:</strong>

                                                        <?= date(
                                                            'd/m/Y H:i',
                                                            strtotime(
                                                                $payment['reversed_at']
                                                            )
                                                        ) ?>

                                                        <?php if (
                                                            !empty($payment['reversed_by_name'])
                                                        ): ?>

                                                            por
                                                            <?= e(
                                                                $payment['reversed_by_name']
                                                            ) ?>

                                                        <?php endif; ?>

                                                        <br>

                                                        <strong>Motivo:</strong>
                                                        <?= e(
                                                            $payment['reversal_reason']
                                                                ?? ''
                                                        ) ?>

                                                    </div>

                                                <?php endif; ?>

                                            </td>


                                            <td>

                                                <?php if ($isLastActive && $row['closed_at']===null && $row['competence']>=ticket_financial_today()->format('Y-m')): ?>

                                                    <form method="post">

                                                        <input
                                                            type="hidden"
                                                            name="csrf"
                                                            value="<?= e(csrf_token()) ?>">

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="reverse_payment">

                                                        <input
                                                            type="hidden"
                                                            name="payment_id"
                                                            value="<?= (int)$payment['id'] ?>">

                                                        <input
                                                            type="hidden"
                                                            name="return_date_start"
                                                            value="<?= e($filterStart) ?>">

                                                        <input
                                                            type="hidden"
                                                            name="return_date_end"
                                                            value="<?= e($filterEnd) ?>">

                                                        <input
                                                            type="hidden"
                                                            name="return_client_id"
                                                            value="<?= (int)$filterClient ?>">
                            <input type="hidden" name="return_group" value="<?= e($filterGroup) ?>">

                                                        <div class="input-group input-group-sm">

                                                            <input
                                                                class="form-control"
                                                                name="reversal_reason"
                                                                maxlength="255"
                                                                placeholder="Motivo do estorno"
                                                                required>

                                                            <button
                                                                class="btn btn-outline-danger"
                                                                type="submit"
                                                                data-confirm="Confirma o estorno deste pagamento?">
                                                                Estornar
                                                            </button>

                                                        </div>

                                                    </form>

                                                <?php elseif (!$isReversed): ?>

                                                    <span
                                                        class="small text-muted"
                                                        title="Somente o último pagamento ativo pode ser estornado.">
                                                        —
                                                    </span>

                                                <?php else: ?>

                                                    <span class="small text-muted">
                                                        —
                                                    </span>

                                                <?php endif; ?>

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                        <div class="small text-muted mt-2">
                            Por segurança, somente o último pagamento ativo pode ser estornado.
                            O registro permanece no histórico.
                        </div>

                    <?php endif; ?>

                </div>


                <div class="modal-footer">

                    <button
                        type="button"
                        class="btn btn-secondary"
                        data-bs-dismiss="modal">
                        Fechar
                    </button>

                </div>

            </div>

        </div>

    </div>

<?php endforeach; ?>



<!-- ================================================================
     MODAIS DE DESCONTO
================================================================= -->

<?php foreach ($rows as $row): ?>

    <?php

    $discountBalance = max(
        0,
        (float)$row['total_amount']
            - (float)$row['paid_amount']
    );

    $discountHistory =
        $discountsByReceivable[(int)$row['id']]
        ?? [];

    $lastActiveDiscountId =
        $lastActiveDiscountByReceivable[(int)$row['id']]
        ?? 0;

    ?>

    <div
        class="modal fade"
        id="discountModal<?= (int)$row['id'] ?>"
        tabindex="-1"
        aria-hidden="true">

        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">

            <div class="modal-content">

                <div class="modal-header">

                    <div>
                        <h5 class="modal-title mb-1">
                            Desconto
                        </h5>

                        <div class="small text-muted">
                            <?= e($row['client']) ?>
                            — competência
                            <?= e($row['competence']) ?>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Fechar"></button>

                </div>


                <div class="modal-body">

                    <?php if ($discountBalance > 0 && $row['closed_at']===null && $row['competence']>=ticket_financial_today()->format('Y-m')): ?>

                        <form method="post" class="mb-4">

                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="add_discount">
                            <input type="hidden" name="receivable_id" value="<?= (int)$row['id'] ?>">
                            <input type="hidden" name="return_date_start" value="<?= e($filterStart) ?>">
                            <input type="hidden" name="return_date_end" value="<?= e($filterEnd) ?>">
                            <input type="hidden" name="return_client_id" value="<?= (int)$filterClient ?>">
                            <input type="hidden" name="return_group" value="<?= e($filterGroup) ?>">

                            <div class="card bg-body-tertiary mb-3">
                                <div class="card-body py-2">
                                    <div><strong>Total atual:</strong> <?= money($row['total_amount']) ?></div>
                                    <div><strong>Já pago:</strong> <?= money($row['paid_amount']) ?></div>
                                    <div><strong>Saldo atual:</strong> <?= money($discountBalance) ?></div>
                                </div>
                            </div>

                            <div class="row g-3">

                                <div class="col-md-4">
                                    <label class="form-label">Data do desconto</label>
                                    <input
                                        class="form-control"
                                        type="date"
                                        name="discount_date"
                                        value="<?= date('Y-m-d') ?>"
                                        required>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label">Valor do desconto</label>
                                    <input
                                        class="form-control"
                                        type="number"
                                        name="amount"
                                        min="0.01"
                                        max="<?= e(number_format($discountBalance, 2, '.', '')) ?>"
                                        step="0.01"
                                        required>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label">Motivo / referência</label>
                                    <input
                                        class="form-control"
                                        type="text"
                                        name="reference_text"
                                        maxlength="190"
                                        placeholder="Ex.: desconto comercial"
                                        required>
                                </div>

                            </div>

                            <div class="mt-3">
                                <button type="submit" class="btn btn-primary">
                                    Registrar desconto
                                </button>
                            </div>

                        </form>

                    <?php else: ?>

                        <div class="alert alert-success">
                            Esta conta não possui saldo pendente para receber desconto.
                        </div>

                    <?php endif; ?>

                    <hr>

                    <h6>Histórico de descontos</h6>

                    <?php if (empty($discountHistory)): ?>

                        <div class="text-muted">
                            Nenhum desconto registrado para esta conta.
                        </div>

                    <?php else: ?>

                        <div class="table-responsive">

                            <table class="table table-sm align-middle">

                                <thead>
                                    <tr>
                                        <th>Data</th>
                                        <th>Valor</th>
                                        <th>Motivo</th>
                                        <th>Status</th>
                                        <th>Ação</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php foreach ($discountHistory as $discount): ?>

                                        <?php
                                        $isReversed = !empty($discount['reversed_at']);

                                        $isLastActive =
                                            !$isReversed
                                            &&
                                            (int)$discount['id']
                                            ===
                                            (int)$lastActiveDiscountId;
                                        ?>

                                        <tr>

                                            <td class="text-nowrap">
                                                <?= date(
                                                    'd/m/Y',
                                                    strtotime($discount['discount_date'])
                                                ) ?>
                                            </td>

                                            <td class="text-nowrap fw-semibold">
                                                <?= money($discount['amount']) ?>
                                            </td>

                                            <td>
                                                <?= e($discount['reference_text']) ?>

                                                <?php if ($isReversed): ?>
                                                    <div class="small text-danger mt-1">
                                                        <strong>Estorno:</strong>
                                                        <?= date(
                                                            'd/m/Y H:i',
                                                            strtotime($discount['reversed_at'])
                                                        ) ?>

                                                        <?php if (!empty($discount['reversed_by_name'])): ?>
                                                            por <?= e($discount['reversed_by_name']) ?>
                                                        <?php endif; ?>

                                                        <br>
                                                        <strong>Motivo:</strong>
                                                        <?= e($discount['reversal_reason'] ?? '') ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>

                                            <td>
                                                <?php if ($isReversed): ?>
                                                    <span class="badge bg-danger">Estornado</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success">Ativo</span>
                                                <?php endif; ?>
                                            </td>

                                            <td>

                                                <?php if ($isLastActive && $row['closed_at']===null && $row['competence']>=ticket_financial_today()->format('Y-m')): ?>

                                                    <form method="post">

                                                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                                        <input type="hidden" name="action" value="reverse_discount">
                                                        <input type="hidden" name="discount_id" value="<?= (int)$discount['id'] ?>">
                                                        <input type="hidden" name="return_date_start" value="<?= e($filterStart) ?>">
                                                        <input type="hidden" name="return_date_end" value="<?= e($filterEnd) ?>">
                                                        <input type="hidden" name="return_client_id" value="<?= (int)$filterClient ?>">
                            <input type="hidden" name="return_group" value="<?= e($filterGroup) ?>">

                                                        <div class="input-group input-group-sm">

                                                            <input
                                                                class="form-control"
                                                                name="reversal_reason"
                                                                maxlength="255"
                                                                placeholder="Motivo do estorno"
                                                                required>

                                                            <button
                                                                class="btn btn-outline-danger"
                                                                type="submit"
                                                                data-confirm="Confirma o estorno deste desconto?">
                                                                Estornar
                                                            </button>

                                                        </div>

                                                    </form>

                                                <?php else: ?>

                                                    <span class="text-muted">—</span>

                                                <?php endif; ?>

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    <?php endif; ?>

                </div>


                <div class="modal-footer">

                    <button
                        type="button"
                        class="btn btn-secondary"
                        data-bs-dismiss="modal">
                        Fechar
                    </button>

                </div>

            </div>

        </div>

    </div>

<?php endforeach; ?>


<!-- ================================================================
     VALIDAÇÃO DAS DATAS
================================================================= -->

<script>
    document.addEventListener(
        'DOMContentLoaded',
        function() {

            const start =
                document.getElementById(
                    'date_start'
                );

            const end =
                document.getElementById(
                    'date_end'
                );

            const form =
                document.getElementById(
                    'receivablesFilterForm'
                );


            if (
                !start ||
                !end ||
                !form
            ) {

                return;
            }


            /*
            |--------------------------------------------------------------------------
            | ALTEROU DATA INICIAL
            |--------------------------------------------------------------------------
            */

            start.addEventListener(
                'change',
                function() {

                    end.min =
                        start.value;


                    if (
                        end.value &&
                        end.value <
                        start.value
                    ) {

                        end.value =
                            start.value;
                    }

                }
            );


            /*
            |--------------------------------------------------------------------------
            | SUBMIT
            |--------------------------------------------------------------------------
            */

            form.addEventListener(
                'submit',
                function(event) {

                    if (
                        start.value &&
                        end.value &&
                        end.value <
                        start.value
                    ) {

                        event.preventDefault();


                        alert(
                            'A data final não pode ser anterior à data inicial.'
                        );


                        end.focus();
                    }

                }
            );

        }
    );
</script>


<?php render_footer(); ?>
