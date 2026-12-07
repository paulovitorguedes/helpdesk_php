# Dashboard — caixa e atendimentos por competência

Regras confirmadas em 02/12/2026. Sem migração de banco.

- Receita recebida: pagamentos não estornados, no mês de payment_date, mesmo quando a competência da cobrança for outra.
- Despesas: pagamentos não estornados a fornecedores, no mês de payment_date; obrigação não paga não é despesa realizada. Não acrescentar custo FIFO novamente.
- Lucro: diferença entre os dois indicadores acima. Resultado negativo permanece negativo.
- Receita prevista: cobrança própria das contas existentes na competência, descontado o Saldo anterior para não repetir receita transportada. O Dashboard não gera contas futuras.
- Cartões usam o mês atual no ano selecionado. Cadastros e chamados abertos/pendentes representam a situação operacional atual, independentemente do ano.
- Atendimentos: duas linhas por cliente (Presenciais e Todos), somente solucionados/fechados não excluídos; competência financeira vinculada ao chamado, sem inventar datas de fechamento legadas. Presenciais estão incluídos em Todos; não somar as duas linhas. Cada chamado conta uma vez, independentemente das parcelas.
- Somente os clientes com contrato não excluídos, ativos ou inativos, aparecem mesmo sem atendimento concluído no ano. Cadastros excluídos com atendimentos históricos válidos continuam no histórico; cadastros excluídos sem atendimento elegível não são acrescentados.
- Administrador e Financeiro autorizados; Técnico impedido. Nenhuma regra de alteração de chamados, contratos, estoque, pagamentos ou encerramento foi modificada.

## Validação manual

1. Abrir Dashboard como Administrador e Financeiro. Conferir referência financeira e ano.
2. Somar os recebimentos não estornados pelas datas de pagamento do mês e comparar Receita recebida. Uma antecipação para competência futura entra no mês do pagamento.
3. Somar os pagamentos efetivos a fornecedores pelas datas de pagamento e comparar Despesas do mês. Comparar Lucro com recebido menos pago. Contas A configurar não pagas não acrescentam despesa.
4. Conferir a mesma distribuição na tabela anual e no gráfico, inclusive os totais anuais.
5. Conferir duas linhas por cliente com contrato na tabela de atendimentos. Clientes sem atendimentos têm zeros; abertos, pendentes, cancelados e excluídos não entram. Presenciais fazem parte de Todos.
6. Usar um chamado com abertura e conclusão em períodos diferentes: a contagem segue a competência financeira preservada. Parcelas em outras competências não repetem o atendimento.
7. Trocar o ano e verificar cabeçalhos e contagens. Não criar pagamentos ou chamados de teste na produção para esta validação; usar registros existentes.

## Testes automatizados isolados

Executar tests/dashboard-mysql.ps1 com PHP/XAMPP e MariaDB locais. Inicializa uma base nova na porta 13308; recusa porta ocupada e pasta existente. Não usa o banco da produção. Fixtures são fictícias, incluindo situações que não existem na fotografia atual do banco real. O relatório resultado-dashboard.json registra falhas e quantidade de verificações, incluindo preservação das 40 tabelas.

Em competência encerrada, acertos manuais continuam o procedimento de negócio já definido: não reabrir histórico; recebimento informado na competência atual conta como caixa pela sua data, e chamado corretivo cria nova cobrança. Esta entrega não implementa reconciliação retroativa ou módulo de ajuste vinculado.

Ajuste de 07/12/2026: tabela restrita a clientes cujo cadastro tem Possui contrato marcado. Zebra alterna por cliente, mantendo suas duas linhas com o mesmo fundo; usa table-active do Bootstrap, compatível com tema claro/escuro. Indicadores financeiros permanecem com todos os clientes.
