# Navegação mensal de Contas a Receber

Executar `powershell.exe -NoProfile -ExecutionPolicy Bypass -File tests/receivable-competence-mysql.ps1`. Instância descartável13308, base e HTTP fictícios; nunca importa dados reais. `-Preview` mantém o servidor por até300s para inspeção; arquivo stop na pasta de evidências encerra antes. Banco encerrado normalmente no finally do ensaio.

Verifica mês/ano atuais por padrão, seleção exclusiva sem sobreposição de ciclos, remoção de De/Até/Período padrão,12 botões, cores globais independentes de cliente/grupo, falta de contas em Tomato, preservação da cor histórica de mês que encerrou devendo, desconto/recebimento/estorno, retorno de cinco operações com filtros preservados, entrada inválida, perfis e ausência de escrita em histórico encerrado. Contas zeradas sem atividade continuam sem quitação comprovada, usando finance_is_settled, conforme regra financeira já validada.

Cores consultam contas registradas de todo o ano, sem recalcular todos os meses nem excluir clientes inativos. A tela calcula somente a competência selecionada com recalculate_cycle existente, respeitando fechamento e bloqueio de meses passados. Selecionar um mês futuro pode gerar as projeções previstas pelo sistema; não é uma operação de remanejamento ou pagamento. Não há alteração de schema ou fórmulas financeiras nesta entrega.

Ano oferece anos presentes em contas e parcelas, ano atual/anterior/seguinte e ano selecionado. Trocar ano mantém o mês e envia os filtros; clicar mês preserva cliente/grupo. Mês e ano são validados no servidor; parâmetros antigos de datas não substituem competência. Retorno de ações mantém mês/ano/cliente/grupo. HTML/TXT continuam ligados ao ID da conta, sem alteração de seus cálculos.

Regressão de billing-cycle-mysql usa consultas explícitas para novembro/dezembro/janeiro: o filtro antigo por intervalo foi removido, e consultar novembro não deve preparar outros meses implicitamente. Preservadas as verificações de valores, custos, datas, bloqueios e restauração. financial-closure-mysql continua exercitando a rotina mensal e os perfis com a nova tela.
