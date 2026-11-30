# Fechamento mensal e transporte agregado

Executar `powershell.exe -NoProfile -ExecutionPolicy Bypass -File tests/financial-closure-mysql.ps1`. Cria MariaDB descartável13308; nunca usa dados/configuração de produção. O ensaio inclui migração com preservação das36 tabelas anteriores, concorrência, falha induzida e rollback, meses sem acesso, inativos, origens históricas sem rateio, centavos, HTTP por perfil, bloqueios de pagamentos/descontos/estornos, quitação e restauração das40 tabelas da aplicação.

`src/receivable_calculator.php` contém as funções existentes extraídas de Recebíveis para uso compartilhado, mantendo o cálculo anterior como fallback antes da ativação. Depois da ativação, a fonte do saldo anterior é a soma dos transportes registrados, em vez de procurar uma conta vencida. A interface antiga usa reais; a integração converte explicitamente dos centavos inteiros usados no transporte. `finance_finish_ticket` usa a mesma fonte.

`financial_closure_run` executa antes de operações nas páginas autenticadas, independentemente de filtro/perfil. Meses desde a ativação são processados em sequência, com efeito no dia1 seguinte ao mês encerrado e UTC real separado. Cálculo preparatório reutiliza transações existentes por conta; snapshots, transporte/origens e checkpoint de um mês são atômicos. Falha na preparação pode deixar projeções de contas já calculadas, mas não um transporte parcial. Erro impede seguir com a operação solicitada e pode ser retomado sem duplicação.

Recebimentos não são rateados por mês de origem. Origem é rótulo histórico; não representa saldo residual individual. Quitação impede novo transporte. Não há INSERT de pagamentos, chamados, materiais ou estoque no serviço de fechamento. O recebimento futuro pertence à conta aberta na qual foi lançado. Não há reabertura de competência encerrada.

Migração não recalcula legado nem atribui datas antigas de processamento: registra baseline observado, formaliza closed_at somente nos meses desde09/2026 anteriores à ativação, preservando valores de negócio. Agosto não é recobrado. Inicialização recusa dívida histórica não conciliada, saldo anterior vivo sem origem e cache de recebimentos/componentes divergentes. Esses casos requerem análise, não reparo automático ou duplicação de dívida.

Novos vencimentos contratuais atualizados pelo processamento automático têm autor nulo e nome do sistema na trilha. Não são atribuídos ao Técnico que abriu a primeira página; sua permissão manual permanece inalterada. Mudanças manuais continuam exigindo Administrador/Financeiro.

Ativação exige quatro tabelas novas e `tools/financial-closure-migration.php`, em implantação coordenada. Antes dela o serviço permanece inativo. Não executar migration, exclusões ou dados sintéticos no banco real manualmente. Restauração do ensaio é de dados fictícios; não equivale a importar o backup real desta instalação.
