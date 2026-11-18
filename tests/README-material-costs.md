# Custos por compra e devolucao

`material-costs-mysql.ps1 -EvidenceDirectory <pasta-nova>` cria MariaDB descartavel na porta 13308. Executa paginas reais com custos ativos, fixtures sinteticas e data 18/11/2026 apenas na copia descartavel do helper financeiro. Nao copia config real nem conecta na producao.

Valida inicializacao com origem explicitamente informada, conservacao de todas as tabelas anteriores, compras no mesmo dia por ordem de cadastro, rateio entre compras, ultima unidade consumida devolvida primeiro, prioridade da ultima devolucao sobre compras, edicao de texto/preco sem reescrever custo, cancelamento/reativacao/troca, origem legada e perfis, correcoes de compra, exclusao elegivel, custo zero e quatro casas, recusa atomica financeira, concorrencia de duas conexoes e restauracao integral.

As suites antigas `materials.php` e `purchase-payables-mysql.ps1` possuem fixtures anteriores sem origem de compra. Nessas suites o adaptador altera SOMENTE a copia descartavel de material_cost_active para false; validam regressao das funcoes anteriores, nao ativacao dos custos. A suite especifica acima usa o helper real com true e valida os fluxos combinados de custos/financeiro. Nao ha parametro HTTP, sessao ou variavel de ambiente para desligar custos em producao.

As cinco tabelas novas mantem lotes, alocacoes persistentes por movimento, devolucoes, posicoes legadas sem custo e confirmacoes de origem. Nao relacionar o custo somente a ticket_materials.id: a edicao recria essas linhas. Nenhuma venda antiga recebe custo por inferencia. Uma confirmacao de Administrador/Financeiro prepara somente a quantidade legada pretendida para devolucao; nao movimenta estoque. A gravacao do chamado revalida bloqueios e exige a quantidade confirmada exata para a parte legada devolvida. Valores vendidos e Contas a Receber nao sao determinados pelo custo; Dashboard nao recebe nova despesa automatica.

Consumo de compras usa purchase_date/id crescentes; devolucoes usam id persistente do movimento decrescente. Reducao usa alocacoes decrescentes. Divisao nao exata preserva unit_cost de quatro casas da compra, e arredonda somente na apresentacao. Nao altera total pago da compra para compensar fracao de centavo.

Migracao acrescenta tabelas vazias; a inicializacao exige a composicao conferida do saldo positivo e conserva as tabelas anteriores. Compra sem venda/pagamento continua excluivel com lotes sem uso. Compras com custo consumido ou origem confirmada ficam protegidas; descricao, fornecedor e observacoes continuam seguindo as permissoes existentes.
