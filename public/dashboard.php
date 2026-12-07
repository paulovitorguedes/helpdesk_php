<?php

require_once __DIR__ . '/../src/layout.php';

require_page_access('dashboard.php');
require_once __DIR__.'/../src/dashboard_metrics.php';
$today=ticket_financial_today();
try{$year=dashboard_year($_GET['year']??null,$today);}
catch(InvalidArgumentException $error){http_response_code(400);exit(e($error->getMessage()));}

$pdo=db();
try{
    $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
    $k=[];
    foreach(['ativos'=>'ativo','inativos'=>'inativo'] as $key=>$status){$s=$pdo->prepare('SELECT COUNT(*) FROM clients WHERE status=? AND deleted_at IS NULL');$s->execute([$status]);$k[$key]=(int)$s->fetchColumn();}
    foreach(['aberto','pendente'] as $status){$s=$pdo->prepare('SELECT COUNT(*) FROM tickets WHERE status=? AND deleted_at IS NULL');$s->execute([$status]);$k[$status]=(int)$s->fetchColumn();}
    $currentMonth=(int)$today->format('m');$finance=dashboard_financial_metrics($pdo,$year);$fin=$finance['months'];$expenses=[];
    foreach($fin as $month=>$values)$expenses[$month]=$values['desp'];
    $prev=$fin[$currentMonth]['bruto'];$recv=$fin[$currentMonth]['recebido'];$desp=$fin[$currentMonth]['desp'];$profit=$fin[$currentMonth]['liquido'];
    $attMap=dashboard_attendances($pdo,$year);
    $pdo->commit();
}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();error_log('Dashboard não concluído: '.$error->getMessage());http_response_code(503);exit('Não foi possível conferir os indicadores. Solicite a verificação dos registros financeiros.');}
$yearOptions=array_values(array_unique(array_merge(range((int)$today->format('Y')-3,(int)$today->format('Y')+1),[$year])));sort($yearOptions);

render_header(
    'Dashboard Gerencial'
);

$months = [
    'Jan',
    'Fev',
    'Mar',
    'Abr',
    'Mai',
    'Jun',
    'Jul',
    'Ago',
    'Set',
    'Out',
    'Nov',
    'Dez'
];

?>


<div class="d-flex justify-content-between align-items-center mb-3">

    <h4 class="mb-0">
        Visão geral
    </h4>

    <form>

        <select
            class="form-select form-select-sm"
            name="year"
            onchange="this.form.submit()">

            <?php foreach($yearOptions as $y): ?><option value="<?= $y ?>" <?= $y===$year?'selected':'' ?>><?= $y ?></option><?php endforeach; ?>

        </select>

    </form>

</div>


<div class="mb-3 small text-muted">Referência financeira: <strong><?= e($months[$currentMonth-1].'/'.$year) ?></strong>. Recebimentos e despesas pela data de pagamento; previsão pela competência. Cadastros e chamados abertos mostram a situação atual.</div>
<div class="row g-3 mb-4">

    <?php
    foreach (
        [
            [
                'Clientes ativos',
                $k['ativos']
            ],
            [
                'Clientes inativos',
                $k['inativos']
            ],
            [
                'Chamados abertos',
                $k['aberto']
            ],
            [
                'Pendentes',
                $k['pendente']
            ],
            [
                'Receita prevista',
                money($prev)
            ],
            [
                'Receita recebida',
                money($recv)
            ],
            [
                'Despesas do mês',
                money($desp)
            ],
            [
                'Lucro do mês',
                money($profit)
            ]
        ]
        as [
            $label,
            $value
        ]
    ):
    ?>

        <div class="col-6 col-lg-3">

            <div class="card card-kpi">

                <div class="card-body">

                    <div class="text-body-secondary small">
                        <?= e($label) ?>
                    </div>

                    <div class="fs-4 fw-semibold">
                        <?= e(
                            (string)$value
                        ) ?>
                    </div>

                </div>

            </div>

        </div>

    <?php endforeach; ?>

</div>


<div class="table-wrap mb-4">

    <h5>
        Painel Financeiro Anual
    </h5>

    <div class="table-responsive">

        <table class="table table-sm align-middle">

            <thead>

                <tr>

                    <th></th>

                    <?php foreach ($months as $month): ?>

                        <th>
                            <?= $month ?>
                        </th>

                    <?php endforeach; ?>

                    <th>
                        Total
                    </th>

                </tr>

            </thead>


            <tbody>

                <?php

                foreach (
                    [
                        'Receita prevista' =>
                        'bruto',
                        'Recebido' =>
                        'recebido',
                        'Despesas pagas' =>
                        'desp',
                        'Líquido' =>
                        'liquido'
                    ]
                    as $label =>
                    $type
                ):

                    $total = 0;

                ?>

                    <tr>

                        <th>
                            <?= e($label) ?>
                        </th>


                        <?php
                        for (
                            $month = 1;
                            $month <= 12;
                            $month++
                        ):

                            $value=$fin[$month][$type];
                            $total=dashboard_add_cents($total,finance_cents($value));

                        ?>

                            <td class="money">
                                <?= money($value) ?>
                            </td>

                        <?php endfor; ?>


                        <th class="money">
                            <?= money(dashboard_decimal($total)) ?>
                        </th>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

    </div>

</div>


<div class="card mb-4">

    <div class="card-body">

        <canvas
            id="financeChart"
            height="90">
        </canvas>

    </div>

</div>


<div class="table-wrap">
    <h5>Atendimentos por cliente com contrato e competência</h5>
    <p class="small text-muted">Somente clientes com contrato e chamados solucionados ou fechados. Presenciais fazem parte de Todos. Cada chamado conta uma vez na sua competência, independentemente das parcelas.</p>
    <div class="table-responsive">
        <table class="table table-sm" id="dashboard-attendances">
            <thead><tr><th>Cliente</th><th>Atendimentos</th>
                <?php for($month=1;$month<=12;$month++): ?><th><?= e(str_pad((string)$month,2,'0',STR_PAD_LEFT).'/'.$year) ?></th><?php endfor; ?>
                <th>Total</th>
            </tr></thead>
            <tbody>
                <?php $clientIndex=0; foreach($attMap as $clientId=>$client): $striped=($clientIndex++%2)===1; ?>
                <?php foreach(['presenciais'=>'Presenciais','todos'=>'Todos'] as $type=>$label): ?>
                <tr class="<?= $striped?'table-active':'' ?>" data-client-id="<?= $clientId ?>" data-attendance-type="<?= e($type) ?>">
                    <?php if($type==='presenciais'): ?><td rowspan="2" class="align-middle"><?= e($client['name']) ?></td><?php endif; ?>
                    <td><?= e($label) ?></td>
                    <?php for($month=1;$month<=12;$month++): ?><td><?= $client[$type][$month] ?></td><?php endfor; ?>
                    <th><?= array_sum($client[$type]) ?></th>
                </tr>
                <?php endforeach; ?>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
    document.addEventListener(
        'DOMContentLoaded',
        () => {

            new Chart(
                document.getElementById(
                    'financeChart'
                ), {

                    type: 'bar',

                    data: {

                        labels: <?= json_encode(
                                    $months
                                ) ?>,

                        datasets: [

                            {
                                label: 'Receita prevista',
                                data: <?= json_encode(
                                            array_map(
                                                fn($month) =>
                                                (float)(
                                                    $fin[$month]['bruto']
                                                    ?? 0
                                                ),
                                                range(
                                                    1,
                                                    12
                                                )
                                            )
                                        ) ?>
                            },

                            {
                                label: 'Recebido',
                                data: <?= json_encode(
                                            array_map(
                                                fn($month) =>
                                                (float)(
                                                    $fin[$month]['recebido']
                                                    ?? 0
                                                ),
                                                range(
                                                    1,
                                                    12
                                                )
                                            )
                                        ) ?>
                            },

                            {
                                label: 'Despesas pagas',
                                data: <?= json_encode(
                                            array_map(
                                                fn($month) =>
                                                (float)(
                                                    $expenses[$month]
                                                    ?? 0
                                                ),
                                                range(
                                                    1,
                                                    12
                                                )
                                            )
                                        ) ?>
                            }

                        ]

                    },

                    options: {

                        responsive: true,

                        interaction: {
                            mode: 'index',
                            intersect: false
                        }

                    }

                }
            );

        }
    );
</script>


<?php render_footer(); ?>
