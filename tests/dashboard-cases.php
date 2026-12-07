<?php
$before=snapshot();$data=dashboard_financial_metrics($pdo,2026);$m=$data['months'];
check($m[12]['recebido']==='1630.03','Caixa de dezembro reúne recebimentos de outras competências pela data');
check($m[11]['recebido']==='100.00','Mês anterior recebe somente o pagamento efetivamente datado naquele mês');
check($m[12]['bruto']==='830.03','Previsto por competência exclui saldo transportado e respeita descontos/adiantamentos');
check($m[12]['desp']==='800.03','Despesas somam pagamentos efetivos, inclusive parcela parcial e antecipada');
check($m[12]['liquido']==='830.00','Lucro de dezembro é caixa recebido menos caixa pago');
check($m[1]['liquido']==='-10.00','Resultado negativo preservado');
check($data['totals']['bruto']==='2130.03','Previsto anual correto sem duplicar transporte');
check($data['totals']['recebido']==='1730.03'&&$data['totals']['desp']==='860.03'&&$data['totals']['liquido']==='870.00','Totais anuais usam as mesmas fontes e centavos');
$next=dashboard_financial_metrics($pdo,2027);check($next['months'][1]['bruto']==='500.00'&&$next['months'][1]['recebido']==='0.00'&&$next['totals']['desp']==='0.00','Pagamento antecipado não é repetido no ano da cobrança/vencimento');
$old=dashboard_financial_metrics($pdo,2025);check($old['months'][12]['recebido']==='300.00','Recebimento que cruza ano segue sua data');
check(snapshot()===$before,'Leitura financeira não altera qualquer tabela');
$pdo->beginTransaction();dashboard_financial_metrics($pdo,2026);check($pdo->inTransaction(),'Agregação não confirma transação do chamador');$pdo->rollBack();
foreach([null,'2026','2025',2027] as $year)check(dashboard_year($year,ticket_financial_today())===(int)($year??2026),'Ano aceito '.($year??'atual'));
foreach(['0','0999','10000','texto',[],2026.5] as $year){try{dashboard_year($year,ticket_financial_today());check(false,'Ano inválido deveria ser recusado');}catch(InvalidArgumentException){check(true,'Ano inválido recusado');}}
$r=page();$xp=dom($r['body']);check($r['status']===200,'Dashboard abre por HTTP');
$expected=['Receita prevista'=>'R$ 830,03','Receita recebida'=>'R$ 1.630,03','Despesas do mês'=>'R$ 800,03','Lucro do mês'=>'R$ 830,00'];
foreach($expected as $label=>$value){$nodes=$xp->query('//div[contains(@class,"card-kpi")][.//div[normalize-space()="'.$label.'"]]');check($nodes->length===1&&str_contains($nodes->item(0)->textContent,$value),'Cartão '.$label.' coerente com a agregação');}
check(str_contains($r['body'],'Dez/2026'),'Referência financeira identificada');
check(str_contains($r['body'],'1.730,03')&&str_contains($r['body'],'860,03')&&str_contains($r['body'],'870,00'),'Tabela anual apresenta totais corretos');
check(str_contains($r['body'],'1630.03')&&str_contains($r['body'],'800.03'),'Gráfico reutiliza caixa e despesas efetivas');
check(page('dashboard.php?year=2025')['status']===200&&str_contains(page('dashboard.php?year=2025')['body'],'Dez/2025'),'Filtro de ano aplicado aos indicadores financeiros');
foreach(['year=0','year=texto','year%5B%5D=2026'] as $query){$snap=snapshot();check(page('dashboard.php?'.$query)['status']===400,'Ano inválido na URL recusado');check(snapshot()===$snap,'Ano inválido não modifica dados');}
check(page('dashboard.php','financeiro')['status']===200,'Financeiro autorizado');check(page('dashboard.php','tecnico')['status']===403,'Técnico continua sem permissão');
check(snapshot()===$before,'Acessos HTTP não mudam histórico, pagamentos, parcelas ou estoque');
$att=dashboard_attendances($pdo,2026);
check(count($att)===4&&!isset($att[3],$att[5],$att[7],$att[8]),'Somente clientes com contrato aparecem, inclusive inativos e zerados');
check($att[1]['presenciais'][12]===2&&$att[1]['todos'][12]===3,'Dezembro inclui somente presenciais/remotos concluídos, sem cancelados/excluídos/abertos/pendentes');
check($att[1]['todos'][11]===1&&$att[1]['todos'][10]===0,'Competência preservada prevalece sobre abertura antiga');
check(array_sum($att[1]['todos'])===4,'Atendimento não é contado novamente em meses de parcelas');
check(array_sum($att[2]['todos'])===0,'Cliente inativo continua visível zerado no ano sem atendimento elegível');
check(!isset($att[3]),'Cliente sem contrato com atendimento concluído não aparece');
check($att[6]['todos'][12]===1&&$att[6]['presenciais'][12]===0,'Nomes iguais não misturam clientes nem modalidades');
foreach([4] as $id)check(array_sum($att[$id]['todos'])===0&&array_sum($att[$id]['presenciais'])===0,'Cliente sem atendimento tem duas séries zeradas: '.$id);
foreach($att as $client)foreach(range(1,12) as $month)check($client['presenciais'][$month]<=$client['todos'][$month],'Presenciais integram Todos');
$attNext=dashboard_attendances($pdo,2027);
check($attNext[2]['presenciais'][1]===1&&$attNext[2]['todos'][1]===1,'Atendimento de dezembro vinculado a janeiro conta em janeiro do próximo ano');
check($xp->query('//table[@id="dashboard-attendances"]/tbody/tr')->length===8,'HTTP apresenta duas linhas para cada um dos quatro clientes com contrato');
foreach(array_keys($att) as $id){
    foreach(['presenciais','todos'] as $type){
        $row=$xp->query('//tr[@data-client-id="'.$id.'" and @data-attendance-type="'.$type.'"]');
        check($row->length===1,'Linha HTTP por cliente e modalidade: '.$id.'/'.$type);
        $cells=$xp->query('./td[not(@rowspan)]',$row->item(0));
        foreach(range(1,12) as $month)check((int)trim($cells->item($month)->textContent)===$att[$id][$type][$month],'Célula HTTP por competência corresponde à contagem');
        check((int)trim($xp->query('./th',$row->item(0))->item(0)->textContent)===array_sum($att[$id][$type]),'Total anual HTTP da modalidade');
    }
}
check($xp->query('//table[@id="dashboard-attendances"]//th[normalize-space()="01/2026"]')->length===1&&$xp->query('//table[@id="dashboard-attendances"]//th[normalize-space()="12/2026"]')->length===1,'Cabeçalhos identificam competências do ano selecionado');
foreach(['Clientes ativos'=>'6','Clientes inativos'=>'1','Chamados abertos'=>'1','Pendentes'=>'1'] as $label=>$value){$nodes=$xp->query('//div[contains(@class,"card-kpi")][.//div[normalize-space()="'.$label.'"]]//div[contains(@class,"fs-4")]');check($nodes->length===1&&trim($nodes->item(0)->textContent)===$value,'Contador operacional atual exclui registros removidos: '.$label);}
$pdo->beginTransaction();dashboard_attendances($pdo,2026);check($pdo->inTransaction(),'Atendimentos preservam transação do chamador');$pdo->rollBack();
check(snapshot()===$before,'Contagens por competência e renderização preservam todas as tabelas');

check($xp->query('//tr[@data-client-id="3" or @data-client-id="7" or @data-client-id="8"]')->length===0,'HTTP exclui clientes sem contrato');
$lastClass=null;foreach(array_keys($att) as $id){
    $rows=$xp->query('//tr[@data-client-id="'.$id.'"]');$class=$rows->item(0)->getAttribute('class');
    check($class===$rows->item(1)->getAttribute('class'),'Duas modalidades do cliente têm o mesmo fundo zebra');
    if($lastClass!==null)check($class!==$lastClass,'Fundo zebra alterna entre clientes');$lastClass=$class;
}
