# Edicao parcial e bloqueio por quitacao

Pagamento parcial permite edicao elegivel, desde que a divida resultante nao fique menor que o recebido. Chamado, parcelas, estoque e conta sao validados na mesma transacao. A competencia e as datas de parcelas existentes permanecem quando cliente, data e estrutura das parcelas nao mudam. Reabertura retira cobranca; somente cancelamento devolve estoque.

Quitacao por dinheiro, dinheiro com desconto ou desconto integral bloqueia os chamados relacionados, inclusive na primeira parcela. Conta sem cobranca, sem desconto e sem pagamento nao bloqueia por quitacao. Nova divida pode reabrir o saldo da conta sem liberar chamados anteriormente quitados. Estorno de pagamento/desconto em competencia aberta libera as travas daquela conta quando deixa de estar quitada; demais bloqueios continuam validos.

`ticket_financial_locks` registra observacao da quitacao e eventual liberacao. A implantacao observa somente contas atuais/futuras com componentes conferidos; nao inventa data historica de pagamento. Competencias anteriores continuam protegidas pela trava mensal. A migracao nao modifica registros existentes. Nao utilizar `tickets.locked_at` legado como prova historica.

Escritas de Chamados e Contas a Receber usam um bloqueio de conexao MySQL para serializar a validacao financeira. Leituras de conta e gravacoes permanecem transacionais. Conflito de deadlock em pagamento de fornecedor repete a transacao inteira no maximo tres vezes, mantendo token de idempotencia; validacoes e outros erros nao sao repetidos.

Testes: `php tests/materials.php <evidencias>`, `powershell -File tests/purchase-payables-mysql.ps1 -EvidenceDirectory <pasta-nova>` e `powershell -File tests/ssd-receivable-mysql.ps1 -EvidenceDirectory <outra-pasta-nova>`. Nao executar duas instancias MariaDB de teste juntas: usam porta 13308. Dados exclusivamente sinteticos e relogio fixado apenas nas copias descartaveis. A configuracao real nao e copiada.

Escopo adiado: custo por origem/FIFO, datas efetivas de status, novos cortes de competencia, transporte completo com origens e ajustes vinculados de recebimentos antigos. Esta entrega nao implementa todo o fechamento financeiro mensal.
