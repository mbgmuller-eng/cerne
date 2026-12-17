# Cerne — instruções para o agente

App de finanças pessoais e consultoria financeira. Um consultor acompanha vários
clientes; cada cliente é um **perfil financeiro** que pode ser individual ou de
casal. Português do Brasil em tudo que o usuário lê.

**Stack:** Laravel 13 · PHP 8.3 · MySQL 8.4 (local) / MariaDB 11.8 (produção) ·
Livewire 4 · Tailwind 4 · Alpine.

---

## As cinco regras que não se quebram

Estas não são preferências de estilo. Cada uma existe porque a alternativa
quebra o app de um jeito que os testes comuns não pegam.

### 1. Todo model de domínio usa `BelongsToProfile`

O MySQL não tem RLS. O isolamento entre clientes é feito por *global scope*:
a trait injeta `where profile_id = ?` em toda query.

**Um model novo sem a trait vaza dados financeiros de um cliente para outro.**

`tests/Feature/TenancyCoverageTest.php` varre `app/Models` e falha se algum
model de domínio não estiver coberto. Se ele falhar, adicione a trait — não
adicione o model à lista de exceções sem entender por quê.

Exceções legítimas já existentes: taxonomia compartilhada (categorias padrão com
`profile_id = null`) usa `BelongsToProfileOrShared`. Os dados do profissional que
ainda não são do cliente (`Lead`, `LeadQuote`, `LeadAttachment`, `LeadAlertDigest`,
`LeadSuggestionDismissal`) não têm `profile_id`: o isolamento é por `consultant_id`,
conferido onde o dado é lido (ver `LeadAttachmentController` e `LeadsIndex`), e cada
um está justificado na lista de exceções do `TenancyCoverageTest`.

### 2. Privacidade do casal é uma camada *acima* do tenancy, e é SIMÉTRICA

Cada lançamento decide por si (`is_private`, ver `MemberPrivacyScope`) se fica
oculto do cônjuge — não existe mais uma configuração por casal nem um "dono"
que enxerga tudo por natureza. Passar no teste de tenancy não significa passar
na privacidade.

- `is_joint = true` → sempre visível para os dois, ignora `is_private`.
- Um lançamento com `is_private = true` só é visível a quem é o dono dele
  (`member_id`) — **vale igual pros dois do casal**, titular incluído.
- **Consultor vinculado e ativo vê tudo**, inclusive o que é privado entre o casal.
- `FinancialReserve` não tem `is_private` próprio — ela fica oculta
  automaticamente se o dono tem QUALQUER gasto essencial marcado como oculto
  (ver `ReservePrivacyScope`), porque o total já entregaria o que o gasto
  escondido devia proteger.

- **Lançamento GERADO a partir de algo oculto herda o `is_private` do pai**: pagar conta fixa (`FixedBillService::pay`), receber receita recorrente (`RecurringIncomeService::receive`), pagar parcela de dívida e
  vender ou receber provento de investimento criam despesa ou receita, e ela nasce com a mesma marca do que a originou. Quem cria lançamento novo a partir de outro registro copia `is_private`
  (`GeneratedRecordsPrivacyTest`). **A importação de extrato e de fatura (`DocumentCommitService`) também herda**: o que vem de conta ou cartão que não é conjunto e não é visível ao cônjuge nasce oculto (`hiddenFromPartner`), e o que casa com conta fixa ou receita recorrente oculta (e a parcela de dívida oculta) segue a marca do pai (`ImportedRecordsPrivacyTest`).

Ao mexer em qualquer listagem, pergunte: *isso vaza por agregado?* Um total
consolidado pode revelar um gasto privado por subtração. Por isso o cache do
dashboard tem a identidade de quem pergunta na chave.

### 3. Dinheiro é `DECIMAL`, nunca float

- Banco: `DECIMAL(15,2)`, cast `decimal:2`.
- Preço médio de investimento: escala **6**, com `bcmath` (`InvestmentTransactionService`).
- Somas em SQL (`SUM()`), nunca `->get()->sum()` em coleção — são milhares de
  linhas e a hospedagem compartilhada tem CPU contada.

### 4. Toda rotina agendada é idempotente

O cron da hospedagem compartilhada pode disparar concorrente ou repetido. A
proteção é **índice único**, não `if (existe)` — que perde a corrida. Quem grava ao abrir uma tela (vencimentos de conta fixa, ocorrência de receita) corre também contra o cron e contra outra aba:
`create` dentro de `try/catch (UniqueConstraintViolationException)` (ou `createOrFirst`), nunca `exists()` seguido de `create` sozinho.

Já existem em: `credit_card_invoices(credit_card_id, year, month)`,
`fixed_bill_payments(fixed_bill_id, year, month)`,
`investment_snapshots(investment_id, year, month)`,
`leads(consultant_id, automation_key)` (leads de renovação e venda cruzada),
`lead_alert_digests(consultant_id, sent_on)` (resumo diário de leads),
`insurance_policies(source_lead_quote_id)` (uma cotação gera uma apólice).

### 5. Dado extraído por IA passa por revisão humana

A extração de PDF grava em `extraction_summary` (JSON) e **só vira lançamento
depois que a pessoa confirma na tela**. Não crie caminho que pule essa etapa.

Vale para todas as leituras: extrato, fatura, apólice, relatório de outro app e a
simulação em PDF de um lead (`lead_attachments.extraction_summary`, que só vira
cotação quando o formulário pré-preenchido é salvo). Sugestões de casamento
(fatura de cartão, transferência entre contas, conta fixa) também nunca são
automáticas: a linha vem sugerida e a pessoa confirma.

---

## Convenções

| Assunto | Regra |
|---|---|
| Enums | `VARCHAR` + enum PHP com a trait `HasOptions`. Nunca `ENUM` do MySQL. |
| PKs | UUID (`HasUuids`), coluna `CHAR(36)`. |
| Ano/mês | Colunas `year`/`month` desnormalizadas, preenchidas por observer a partir da data. Servem aos índices do dashboard. |
| Soft delete | Flag `is_active` (é o que a spec define), não `SoftDeletes`. |
| Idioma do código | Nomes em inglês, comentários e textos de tela em português. |
| Comentários | Explicam **por que**, não o que. Se o código já diz, não comente. |
| Formulários | Campos lado a lado ficam alinhados: o rótulo cabe em **uma linha** (até 38 caracteres) e a explicação vai numa dica abaixo do campo (`<p class="mt-1 text-xs text-slate-400">`). Rótulo comprido na coluna da metade empurra o campo para baixo. `FormLayoutTest` barra o que escapar. |

## Estrutura

```
app/Support/ProfileContext.php        perfil ativo da requisição
app/Models/Concerns/                  as traits que sustentam tudo
app/Policies/ProfilePolicy.php        dono / cônjuge / consultor
app/Http/Middleware/SetProfileContext.php
app/Services/                         regra de negócio pesada
app/Services/Extraction/              leitura por IA e casamento das linhas importadas
routes/console.php                    rotinas agendadas
```

### Rotinas agendadas (`routes/console.php`)

Todas idempotentes (regra 4). O cron da Hostinger chama `schedule:run` a cada minuto.

| Nome | Quando | O que faz |
|---|---|---|
| `batimento` | todo minuto | marca que o agendador está vivo (o `cerne:check` confere) |
| `contas-fixas`, `receitas-recorrentes`, `faturas` | 03:10 a 03:20 | gera vencimentos e avisos; `contas-fixas` também põe cada dívida em Contas fixas antes de gerar o mês (`DebtFixedBillSync::syncAll`, ver "Dívida em Contas fixas") e lança na fatura do cartão a conta fixa de cartão que venceu (`FixedBillService::postDueCardCharges`, ver "Conta fixa no cartão") |
| `datas-importantes` | 03:25 | avisos de aniversário e de vencimento de apólice (não avisa apólice que renova sozinha) |
| `regra-de-orcamento` | 08:30 | a partir do dia 20, avisa uma vez por mês cada pessoa de um perfil com regra quando falta para a meta de investimentos (`BudgetGapNotifier::notifyShortfalls`; calculado sob o contexto da PRÓPRIA pessoa; livro `engagement_reminders`, tipo `gap_AAAA-MM`) |
| `objetivos-atrasados` | 08:15 | avisa, no máximo uma vez por mês por objetivo, quem guardou menos de 70% do planejado nos últimos meses fechados (`GoalPaceService::notifyBehind`; objetivo privado só avisa o dono; livro `engagement_reminders`, tipo `behind_AAAA-MM`) |
| `aposentadoria-aporte` | 08:35 | avisa a pessoa e o consultor vinculado, a cada 7 dias, enquanto o aporte mensal da aposentadoria não couber no que a regra de orçamento reserva a Objetivos (`RetirementFundingService::notifyShortfalls`; calculado sob o contexto de cada destinatário; livro `engagement_reminders`, assunto `retirement_goal`, tipo `ret_AAMMDD`) |
| `parcelas-de-dividas` | 03:45 | avisa parcela de financiamento, empréstimo ou consórcio a vencer, a em atraso (a quem deve no 1º dia e uma semana depois; ao consultor do cliente uma vez, com uma semana; até 45 dias de atraso) e a data de reajuste da carta do consórcio (índice único por usuário e parcela em `engagement_reminders`, via `ReminderLedger`) |
| `cotacoes-moedas` | 03:00 | cotação de USDT, BTC e ETH em reais (CoinGecko, depois Binance, depois AwesomeAPI) e novo valor em reais dos investimentos nessas moedas (`CurrencyRateService`; índice único `currency_rates(currency, rate_date)`) |
| `selic` | 03:02 | meta Selic do dia no Banco Central e novo valor dos objetivos de aposentadoria que a usam (`SelicRateService`, `RetirementGoalService::refreshAll`; índice único `selic_rates(rate_date)`) |
| `indices-de-mercado` | 03:04 | CDI do dia e IPCA mensal do Banco Central, para estimar o rendimento de investimento pós-fixado ligado a um objetivo (`MarketIndexService::update`; índice único por data e por mês) |
| `cotas-de-fundos` | 04:40 | cota de fechamento mensal, na CVM, dos fundos com CNPJ cadastrado (`FundQuoteService::sync`, lê o arquivo mensal em fluxo; índice único por CNPJ, subclasse e mês) e limpa o que ninguém usa mais |
| `snapshots` | dia 1, 03:30 | foto mensal dos investimentos |
| `agenda-saude`, `cuidados-saude` | 03:35 | avisos de saúde; `agenda-saude` também avisa no dia previsto para o resultado de um exame (`HealthExamForecastService::notifyExpected`; `engagement_reminders`, tipo `due_AAAA-MM-DD`) |
| `rotinas-saude` | 03:37 | avisa o check-up ou rotina que vence em 60 dias ou hoje, sem compromisso marcado (`HealthRoutineService::notifyDue`) |
| cobrança (`lembrete-pix`, `pix-automatico-*`, `nota-fiscal-pendentes`, `lembrete-fim-do-teste`, `aviso-acesso-encerrando`) | 03:35 a 04:00 | assinatura e Asaas |
| `acompanhamento-roteiro` | 06:30 | reavalia os itens automáticos do passo a passo dos clientes com vínculo ativo (só grava o que mudou de estado) |
| `acompanhamento-lembretes` | 07:45 | lembrete de reunião no dia seguinte e de tarefa que vence amanhã ou venceu (só com vínculo ativo; índice único em `engagement_reminders`) |
| `resumo-da-familia` | segunda, 08:20 | resumo da semana das finanças a cada familiar que as acompanha (só o que ele enxerga; `FamilyNotifier::sendWeeklySummaries`, livro `engagement_reminders` tipo `weekly`) |
| `honorarios-previstos` | 04:05 | estende, para cada contrato de honorário ativo, os recebimentos previstos (12 meses à frente; índice único `fee_agreement_id` + `due_on`) |
| `comissoes-de-seguros` | 04:07 | vincula as apólices que cada profissional vendeu e refaz a previsão de comissão e agenciamento (chave `origin_key` única por profissional) |
| `percentual-patrimonio` | 04:09 | refaz a previsão do percentual sobre patrimônio de cada consultor (estimativa com o patrimônio de hoje) |
| `comissoes-de-consorcio` | 04:11 | refaz a previsão da comissão de consórcio dos consultores (percentual da carta nas parcelas combinadas) |
| `academia-revisao-de-treino` | 09:00 | avisa (uma vez por fase, só o dono) que a fase de treino passou do ponto de troca (`GymPhaseReviewService::notifyDue`, livro `engagement_reminders` tipo `review_due`; monta e solta o `ProfileContext` de cada pessoa) |
| `relatorio-de-erros` | 08:10, repetindo de hora em hora até 12:10 | e-mail com os erros do dia anterior (`cerne:error-report`, `ErrorDigest`; índice único `error_report_digests(sent_on)`), importa o arquivo de reserva e limpa o antigo |
| `assentos-de-cuidado` | 04:15 | alinha o valor que a Asaas cobra ao número de pessoas acompanhadas de cada assinatura direta (`CareBillingService::reconcile`; só age quando `subscriptions.care_seats_billed` difere da contagem de hoje) |
| `exclusao-de-contas` | 04:20 | apaga as contas cuja carência de 7 dias (pedida em Minha conta) venceu: `DataRetentionService::deleteDueAccounts` → `AccountDeletionService` (conta que falha, ex.: cobrança não cancelada, fica para a rodada seguinte) |
| `retencao-de-dados` | 04:30 | apaga cópia de dados vencida (7 dias) e o PDF original de importação 90 dias depois de confirmado, descartado ou falho (`DataRetentionService::purge`) |
| `anexos-de-leads` | 04:10 | apaga arquivos de leads perdidos há mais de 12 meses |
| `leads-de-renovacao` | 07:30 | cria lead para apólice que vence (preferências em `users.renewal_lead_*`) |
| `resumo-de-leads` | 08:00 | uma notificação por profissional com o que pede atenção nos leads |
| `documentos-pendentes` | a cada 5 min | despacha leitura por IA dos envios que ficaram na fila sem chave da API |

**Rotina agendada nunca abre subprocesso**: o PHP da linha de comando da hospedagem não tem `proc_open`, então `Schedule::command()` e `exec()` falham todo dia
com "The Process class relies on proc_open". Use `Schedule::call(fn () => Artisan::call('comando'))`. `ScheduleHostingTest` barra.

A leitura por IA roda em fila do banco (`queue:work --stop-when-empty` no cron):
`ProcessDocumentJob` (documentos) e `ExtractLeadQuoteJob` (simulação de lead).

### Dívidas (financiamento, empréstimo, consórcio e dívida em aberto)

Módulo `Debt` + `DebtInstallment` + `DebtAdjustment` (reajustes do consórcio). Regras:

- **Cada parcela paga fica ligada a uma despesa** (`debt_installments.expense_id`, único): o dinheiro sai uma vez só, na despesa, e o saldo da dívida cai junto. A despesa é a parcela **inteira**; a divisão amortização/juros/taxas só aparece na tela da dívida. O contrato guarda a classificação **padrão**, mas é a despesa que carrega a categoria de cada pagamento (reclassificar o contrato só vale para as próximas, a menos que se peça).
- **Desfazer** um pagamento solta a ligação e **nunca apaga a despesa**.
- O cronograma vem do contrato (`DebtScheduleCalculator`, bcmath: SAC, Price ou parcelas informadas); a última parcela absorve a sobra de centavos. Saldo devedor e totais em SQL.
- Dívida **não** altera o "Patrimônio investido" do painel: sem cadastro de bens, subtrair um financiamento mostraria um número enganoso. Ela aparece à parte, em "Dívidas".
- **Consórcio antes da contemplação é investimento, não dívida nem patrimônio.** A parcela paga vira despesa na categoria de investimento "Consórcio" (não cria `InvestmentRecord`); o que vale é a **carta** (`credit_amount`), mostrada à parte ("Cartas de consórcio") e fora do total devedor. Objetivo ligado (`goals.linked_debt_id`) avança por **parcelas pagas / total**, não por dinheiro.
- **Reajuste** (`registerAdjustment`): o Cerne avisa na data (`next_adjustment_on`, rotina `parcelas-de-dividas`), mas o percentual do índice é informado por quem registra; sobe carta, parcelas em aberto e o valor do objetivo, e guarda o histórico em `debt_adjustments`.
- **Contemplação** (`contemplate`): quem registra informa o **novo valor da parcela** e **quantas faltam** (lance baixa a parcela; sorteio em parcela flex pode subir muito). As abertas são refeitas, a classificação passa a Habitação/Transporte e o que falta pagar entra no total devedor. As parcelas já pagas continuam como investimento.
- **Dívida em aberto** (`status` open/negotiating) não tem parcela: conta no total devedor pelo `current_balance`, mas fora das parcelas do mês até o **acordo** (`registerAgreement`), que cria as parcelas e guarda valor negociado e desconto.
- **Extrato do consórcio (importação)**: o jeito certo de cadastrar um consórcio é pelo PDF do "Extrato do Consorciado" (`DocumentType::ConsortiumStatement`, `ConsortiumImport` + `ConsortiumImportService`, leitura por IA com revisão antes de gravar, regra 5). O extrato traz o valor realmente pago e a data de cada parcela; parcela vencida sem pagamento vira `DebtInstallmentStatus::Diluted` ("pulada": o valor foi diluído nas seguintes, fica fora do que está em aberto e do que foi pago). `importConsortiumStatement` é idempotente e **nunca mexe em parcela paga pelo Cerne** (com `expense_id`). O PDF é apagado ao confirmar ou descartar (traz CPF e endereço). O cadastro manual continua, com campo de parcelas puladas.
- **Flex**: `flex_percent` (10 a 50) diz quanto a parcela é menor até a contemplação; a estimativa da parcela cheia (`Debt::estimatedFullInstallment`) vem do saldo a pagar do último extrato e é só ordem de grandeza.
- **Decidir (`DebtStrategyService`, `DebtSimulator`)**: "qual quitar primeiro" ordena por taxa (a do contrato, ou a implícita calculada pelas parcelas e o valor tomado) ou por saldo; dívida sem taxa vai para o fim e é marcada. O simulador (antecipação e portabilidade) só existe para contrato com taxa (SAC/Price) e é **estimativa pelo contrato**. Consórcio fica fora do ranking e da projeção de saldo.
- **Imposto de renda (`DebtTaxReportService`)**: saldo em 31/12 por dívida, pelo que o cronograma ainda não tinha quitado na data (parcela em aberto ou paga depois dela; pulada não conta). A data do contrato é `contracted_on`, ou, sem ela, um mês antes do 1º vencimento (estimativa, sinalizada); consórcio só conta depois de contemplado. `creditor_document` guarda o CPF/CNPJ do credor.
- **Carteira do consultor (`ConsultantPortfolioService::debtOverview`)**: dívidas dos clientes com vínculo ativo, somas em SQL; `Debt` está em `PrivacyGovernedModels`.
- **Extrato bancário**: saída que parece parcela de dívida (valor e data perto, ou o credor na descrição) vem **sugerida** (`DebtInstallmentMatcher`) e só vira baixa quando a pessoa confirma; vira a despesa da parcela, ligada a ela, e o saldo da conta cai uma vez só. Estorno e linhas com outro destino (conta fixa, fatura, transferência) ficam de fora.
- **Acordo de dívida em aberto (`DebtAgreementSimulator`)**: compara até 4 propostas (total, parcelas, desconto sobre o saldo, taxa implícita de parcelar em vez de pagar à vista) e leva a escolhida ao "Registrar acordo". Não grava nada.
- **Consórcio assistido**: a prévia do reajuste (`DebtService::previewAdjustment`) usa a mesma conta do registro; a sugestão de percentual vem do último reajuste registrado ou, sem histórico, do salto visto nas parcelas pagas (`Debt::observedAdjustment`). O lance na contemplação (`DebtSimulator::bid`, base em `Debt::contemplationBase`: extrato ou parcelas em aberto) mostra "baixar a parcela" x "encurtar o prazo" e só preenche o formulário; lance embutido sai da carta.
- **Acordo com entrada e simulação guardada** (`DebtAgreementSimulator`, `DebtService::agreementSchedule`, `DebtSimulation`): cada proposta do simulador tem total (entrada + parcelas), **entrada** opcional e parcelas DEPOIS dela (até `DebtShow::MAX_SIM_PROPOSALS` = 10). Registrar o acordo com `down_payment` cria a entrada como a **1ª parcela** (no 1º vencimento) e as N seguintes mês a mês; a parcela regular (`installment_amount`) é a de depois da entrada. O cronograma, o aviso "Serão criadas..." (`FormConsequence::agreement`) e a parcela do simulador saem da MESMA conta (`agreementSchedule`). A taxa implícita desconta a entrada do que está sendo financiado (com a mesma despesa de juros sobre um valor financiado menor, a taxa sobe). **Simulação guardada** (`debt_simulations`, até `MAX_SAVED_SIMULATIONS` = 30 por dívida) guarda só as propostas digitadas e o saldo DA DATA; o resultado é recalculado com esse saldo (nunca destoa do simulador). Segue o dono e a privacidade da dívida (copiados na criação e propagados em `DebtService::update`, como parcelas e reajustes), é fechada ao familiar que só acompanha, e as propostas ficam cifradas (`SensitiveArray`, em `EncryptSensitiveData::COLUMNS`). "Comparar com a atual" mostra a melhor proposta (menor custo) de cada uma, a diferença no total e na parcela e quanto o saldo mudou.
- **Propostas de acordo na tela da dívida** (`DebtProposalsPanel`, `App\Support\Debts\DebtProposals`): a seção "Propostas de acordo" lista TODAS as propostas guardadas numa lista só, da mais nova para a mais antiga (as de uma simulação guardada e as cadastradas uma a uma em "Nova proposta"), com data de recebimento, observação, edição, exclusão, "Usar esta proposta" (leva ao Registrar acordo preenchido, pelo evento `use-agreement-proposal`) e comparação lado a lado de duas ou mais marcadas. **Não há tabela de proposta**: o armazenamento é o de `DebtSimulation` (recipiente com nome, saldo da data e as propostas cifradas); a proposta cadastrada sozinha vira um recipiente de uma proposta só, e proposta sem `received_on` vale a data em que a simulação foi guardada. A comparação tem duas visões: **desconto no saldo da ÉPOCA** de cada proposta e **contra o saldo de HOJE** (a régua comum), com a taxa implícita, o menor custo e a menor parcela vindos do `DebtAgreementSimulator`. A chave de uma proposta é `idDaSimulação:posição` e é sempre resolvida DENTRO da dívida aberta (`resolve`): chave de outra dívida ou inventada dá 404. Excluir muda as posições, então a seleção é limpa. `DebtShow` e o painel se avisam por `simulations-changed`. A taxa de "parcelar custa X% ao mês" só aparece quando a proposta parcelada NÃO sai mais barata que a de referência (senão a conta daria taxa zero ou negativa). Teste: `DebtProposalsPanelTest`.
- **Objetivos** têm cadastro próprio (`GoalsIndex`): avançam pelo dinheiro informado, pelo saldo de UM OU MAIS investimentos (ver "Objetivos: ligados a investimentos") ou pelas parcelas pagas de um consórcio (um consórcio, um objetivo).
- Fora de produção o projeto **proíbe lazy loading** (`Model::shouldBeStrict` em ambiente local): carregue as relações que a view usa (`with`/`loadMissing`).

### Dívida em Contas fixas (financiamento, empréstimo, consórcio e acordo)

Cadastrar uma dívida a põe sozinha em Contas fixas, para ninguém lançar duas vezes (`DebtFixedBillSync`, chamado no fim de `DebtService::refreshStatus` e nas mudanças da dívida, e pela rotina `contas-fixas`; `cerne:sync-debt-bills` simula, e `--apply` grava). Regras que não se quebram:

- **A conta fixa é um ESPELHO das parcelas**, não uma recorrência: cada vencimento é UMA parcela em aberto (`fixed_bill_payments.debt_installment_id`, único), com a data e o valor da parcela real (`expected_amount`; `effectiveAmount()` lê dele). SAC, reajuste do consórcio, contemplação e parcela editada mudam o valor, e a próxima sincronização leva a mudança ao vencimento. Uma conta por dívida (`fixed_bills.debt_id`, único, regra 4). Vencimento só nasce para parcela em aberto: pulada (diluída) e paga não geram.
- **O dinheiro sai uma vez só, pela parcela**: "Pagar" na conta fixa chama `DebtService::pay` (a despesa e o saldo saem lá) e baixa o vencimento com a MESMA despesa; pagar a parcela na dívida (ou vincular despesa, ou importar o extrato) baixa o vencimento, e desfazer o pagamento o reabre. Nunca crie um caminho que pague o vencimento sem pagar a parcela: contaria o mês duas vezes.
- **Acaba com a dívida**: sem parcela em aberto a conta é encerrada (`is_active = false`, `auto_ended_at`) e o que estava em aberto é pulado; se o pagamento da última parcela for desfeito, ela volta. Conta que a PESSOA tirou da lista (`auto_ended_at` nulo) nunca é reativada nem recriada. Dívida excluída encerra a conta (`release`). Dívida em aberto (sem acordo) não tem conta até o acordo criar as parcelas.
- **Vincula em vez de duplicar** (`findCandidate`): conta fixa que já existia, mensal, ativa, de conta (não de cartão) e sem dívida, com nome parecido com o da dívida ou do credor, ou o mesmo valor no mesmo dia da parcela. Havendo várias, a de maior pontuação (depois, a mais antiga). A ligação nunca deixa a conta menos oculta do que as duas eram.
- **Privacidade, categoria, necessidade, dono e conta bancária seguem a dívida** (a cada sincronização): dívida oculta gera conta oculta do cônjuge (regra 2).
- **Fora dos outros caminhos, para não contar em dobro**: o aviso de vencimento da conta fixa não sai para parcela de dívida (`parcelas-de-dividas` já avisa); regra de categorização e "Conciliar" não baixam vencimento de dívida (`whereNull('debt_installment_id')`; quem baixa é a parcela, pelo `DebtInstallmentMatcher`); a regra de orçamento não soma conta fixa de dívida entre os compromissos (o consórcio já entra por ele mesmo); o aviso de atraso à família não inclui parcela de dívida.
- **Na tela**: conta de dívida mostra "parcela da dívida" (link), sem "Editar" nem "Pular" (o valor, o vencimento e a categoria seguem a dívida; `editBill` e `saveBill` recusam no servidor), e "Tirar da lista". O "Ao salvar" do cadastro da dívida diz se vincula uma conta que já existe ou se cria uma, até quando (`FormConsequence::debtFixedBill`). Teste: `DebtFixedBillSyncTest` (inclui a rotina agendada rodando de ponta a ponta).

### Conta fixa no cartão

A conta fixa vai para UMA forma de pagamento (`fixed_bills.bank_account_id` ou `credit_card_id`, excludentes no formulário). Regras que não se quebram:

- **Automático no vencimento** (`FixedBillService::postDueCardCharges`, na rotina diária `contas-fixas`, ANTES de marcar atraso; também ao cadastrar e ao passar a conta para o cartão): a compra entra na fatura que recebe compras da DATA do vencimento (`CreditCard::billingPeriodFor`), o vencimento fica **pago** (`amount_paid`, `paid_at` = a data do vencimento) e nenhum saldo mexe: o dinheiro sai quando a fatura é paga. A despesa herda `is_private` e o dono da conta fixa, e o total da fatura é refeito por `recalculateTotal` (soma no banco).
- **Idempotente por UPDATE condicional**, não por `exists()` (regra 4): o vencimento é "reivindicado" (em aberto -> pago) e só quem conseguiu mudar a linha lança. O cron, o cadastro e outra aba podem chegar juntos. Um vencimento que falha não derruba os outros (`report`) e segue em aberto.
- **Valor variável (luz, água) nunca é lançado sozinho**: espera a pessoa informar o valor em "Pagar", e aí `pay()` o lança na fatura (não na conta bancária). Cartão inativo, apagado ou de outro perfil (`activeCard`) não recebe: o vencimento segue em aberto e "Pagar" só marca como paga.
- **Fatura que já não aceita compra** (`InvoiceStatus::acceptsNewExpenses`: fechada, paga, vencida) empurra a cobrança para a do ciclo seguinte, como uma compra feita agora cairia. Vencimento do mês já passado ao cadastrar a conta é lançado na hora, com a data do vencimento.
- O aviso "Ao salvar" (`FormConsequence::payBillOnCard`) diz em qual fatura cai o próximo vencimento pela mesma conta (`billingPeriodFor`, `dueDateFor`). Teste: `FixedBillOnCardTest`.

### Acompanhamento de erros da plataforma

Todo erro que o Laravel reporta (tela, ação do Livewire, fila, rotina agendada) é anotado na hora por `ErrorRecorder`, ligado em `bootstrap/app.php` (`reportable`, sem `stop()`: o log em arquivo
continua). Regras que não se quebram:

- **Agrupado, não empilhado**: o mesmo erro (classe + arquivo + linha = `fingerprint`, índice único) é UMA linha em `error_logs` com contador, mais `error_log_days` (por dia) e
  `error_log_users` (quem bateu). A gravação é uma instrução atômica (`ON DUPLICATE KEY UPDATE`). Erro **resolvido que volta reabre sozinho** (`regressions`, `reopened_at`); ignorado segue ignorado.
- **Nunca dado de cliente**: a mensagem perde e-mail, CPF, número longo e token (`scrub`); consulta SQL entra com `?` e nunca com os valores; a origem é o nome da rota ou o padrão do endereço
  (`/convite/{token}`), nunca o endereço; o usuário é só o id; o corpo da requisição nem é lido; o passo a passo traz só código do Cerne, sem argumentos. `ErrorLog` está em `EXEMPT` do `TenancyCoverageTest`.
- **Nunca derruba quem estava fazendo outra coisa**: qualquer falha ao gravar (inclusive banco fora do ar) vira uma linha em `storage/logs/erros-pendentes.jsonl`, importada na próxima rodada do relatório.
- Não são anotados: validação, login, permissão, 4xx. `ERROR_TRACKING=false` desliga (os testes rodam assim; quem testa o acompanhamento liga em `setUp`).
- **Relatório diário** (`cerne:error-report`, 08:10): cobre ontem, do mais frequente para o menos, com novos e reabertos em destaque; vai para `ERROR_REPORT_EMAILS` (vírgula) ou, sem isso, para os administradores da plataforma.
  Sai uma vez por dia (índice único); se o e-mail falha a reserva do dia é solta e a rotina tenta de novo de hora em hora até 12:10 (sem isso o relatório se perdia, porque o dia seguinte cobre outro dia). Falha do servidor de e-mail só vira erro anotado na última tentativa. Erro resolvido/ignorado some depois de 90 dias parado, aberto depois de 180.
- **Tela** `/admin/erros` (`AdminErrors`, só administrador, `wire:poll.30s`): abertos, resolvidos, ignorados, busca, passo a passo e ações; o menu do administrador mostra quantos estão abertos.

### Push e avisos de rotina

Teste: `PushNotificationsTest`. Regras que não se quebram:

- **Aviso de ROTINA espera a janela de entrega** (`cerne.notifications.deliver_between`, 08:00 a 21:00 no fuso do app; `DeliveryWindow`, trait `DeliversInTheMorning` em cada aviso que as rotinas geram): o **sino é gravado na hora**, e-mail e push seguram para a abertura seguinte (`withDelay` por canal). Aviso que nasce de uma ação de pessoa (mudança numa consulta, documento lido) NÃO usa a trait e chega na hora. Aviso de rotina novo usa a trait. A verificação da fila (`cerne:check`) só chama de preso o que já devia ter rodado (`available_at`), senão o envio segurado até as 08:00 daria alarme falso.
- **Push não depende de sessão nem de o app estar aberto**: a inscrição é do aparelho e fica na conta (`push_subscriptions`). `notify_push_enabled` quer dizer "a pessoa quer push", não "tem aparelho": a verdade do aparelho é o que o `push.js` mostra (`cernePush.status()`) e a tela de administrador conta.
- **O aparelho se mantém em dia sozinho** (`cernePush.sync`, ao abrir o app e ao voltar a ele, no máximo uma vez por dia por aparelho): quem já quer push e já deu a permissão refaz a inscrição que o navegador perdeu, sem pedir nada. **Nunca pede permissão sozinho.** O `<meta name="push-user">` não existe durante "Entrar como": o aparelho é do administrador e nunca entra na conta vista (o servidor também recusa).
- **Sair da conta solta o aparelho** (`push.js` manda `push_endpoint`; `LoginController::destroy` apaga pelo endereço exato, só da própria conta): os avisos trazem título de consulta e de conta. Sessão que apenas expira não solta (o push continua valendo).
- **O resultado de cada envio é anotado** (`push_deliveries`: tipo do aviso, chegou/falhou/aparelho não existe mais e o código HTTP; nunca texto nem endereço; 60 dias; `PushDeliveryRecorder` ouve os eventos do pacote). A tela `/admin/avisos` (`AdminPush`) mostra só números. O aparelho que o serviço de push dá como inexistente (404/410) tem a inscrição apagada pelo pacote; a pessoa o refaz ao abrir o app.
- **Inscrição vencida se conserta sozinha** (2026-12-02): se o teste volta "aparelho não existe mais" (410), o navegador AINDA guarda a inscrição, então o estado seguia "ativo" e o botão Ativar não aparecia (beco sem saída). `cernePush.repair()` solta a inscrição, cria outra, avisa o servidor e o teste repete UMA vez. `enable()` e `sync()` também conferem se a inscrição foi feita com a chave VAPID de hoje (`usesCurrentKey`). O registro de envio guarda o **domínio do serviço** e o **motivo** devolvido (`push_deliveries.service/reason`, sem endereço, cortado em 200; aparece em `/admin/avisos`). `cerne:check` confere que a pública e a privada formam um PAR (`App\Support\VapidKeys`; o validador da biblioteca só olha o formato). O PHP do Windows local sem `OPENSSL_CONF` não gera chave: `VapidKeysTest` pula nesse caso.
- **O teste diz se o NAVEGADOR recebeu** (2026-12-03): o servidor só sabe que o serviço de push aceitou o envio (`sent`), não que o aparelho mostrou. O service worker (`public/sw.js`) avisa as abas abertas (`postMessage` `push-recebido`, `includeUncontrolled`) quando o push chega ao navegador, e a tela do teste mostra "o navegador recebeu" (se não apareceu, é o sistema: Não perturbe, Foco do Windows, notificações do navegador desligadas, importância baixa no Android) ou, passados 10 s sem confirmação, "o navegador não confirmou". Só conta o teste pedido nos últimos 60 s (`testStartedAt`). O aviso de teste vai com prioridade alta, validade de 10 min, vibração, `requireInteraction` e `tag` fixa; **o texto nunca diz "celular"** (quem ativa no computador não tem celular na mão). O SW também mostra aviso cujo payload não é JSON e vibra por padrão (sem isso o aviso entra mudo na bandeja do Android). A importância/pop-up no Android é do canal de notificação do navegador e a página não controla.
- **Aviso de teste** (`POST /preferencias/push/teste`, só push, não vai ao sino nem ao e-mail): responde quantos aparelhos receberam, falharam ou não existem mais.
- **Ativação na tela** (decisões do dono em 2026-12-01): o **cartão** `<x-push-cartao>` fica SÓ no alto da Visão geral e só enquanto ESTE aparelho não recebe avisos (estado do navegador, `cernePush.status()`: ativo, desligado, bloqueado, precisa-instalar, sem-suporte; sem suporte não mostra nada). Ativar leva a "Falta só conferir" e ao aviso de teste com "Chegou / Não chegou" (com as causas comuns). **"Agora não" volta em 14 dias e "Não quero" não volta, só neste aparelho** (`localStorage`); quem desativou o aparelho em Minha conta também não é incomodado. O **interruptor de push de Minha conta foi trocado** pelo estado do aparelho (chip, "Ativar", "Enviar um aviso de teste", "Desativar neste aparelho" = `DELETE /preferencias/push` pelo endereço exato; a flag acompanha o último aparelho) e pela contagem de aparelhos da conta. Toda falha ao ativar aparece escrita, nunca em silêncio. O cartão carrega `wire:ignore` (o Alpine guarda o estado) e some no "Entrar como". **Capturas do site: o cartão tem de ficar escondido** (`[data-push-cartao]`, no `limpar` do script).

### Contas fixas: início, recorrência, desfazer e exclusão (2026-12-17)

Nasceu do caso André e Chantal: a tela gerava vencimentos para QUALQUER mês navegado, e a conta no cartão ainda lançou sozinha, em faturas antigas, as compras desses vencimentos. Teste: `FixedBillStartAndUndoTest`, `CleanFixedBillHistoryTest`. Regras que não se quebram:

- **A conta tem começo** (`fixed_bills.starts_on`, 1º dia do mês; no cadastro vale o mês de hoje, e "Começa em" da tela deixa escolher). `FixedBill::occurrencesInMonth` nunca devolve data anterior ao mês do início (nulo = sem limite, o caso das contas de dívida e das de antes da coluna). **`generateForMonth` também não passa de `FixedBillService::HORIZON_MONTHS` (12) à frente**: navegar adiante não enche o banco. Mudar o início para mais tarde tira os vencimentos em aberto de antes dele (`dropOpenBeforeStart`); o pago fica.
- **Recorrência a cada N** (`RecurrenceType::EveryMonths` e `EveryDays`, `fixed_bills.interval_count`): a cada N meses conta do mês do início, no dia de vencimento (dia 31 vale o último do mês curto); a cada N dias conta da data do 1º vencimento (que é o `starts_on`) em passos de N dias, e pode cair duas vezes no mesmo mês. **Só contas fixas** têm esses tipos: a receita recorrente segue com semanal, mensal e anual (`RecurrenceType::basic()`).
- **Desfazer o pagamento** (`FixedBillService::unpay`, `undoPreview`; botão "Desfazer" com confirmação que diz o efeito): exclui a despesa que o "Pagar" gerou, devolve o saldo da conta ou refaz o total da fatura do cartão (`releaseExpense`) e reabre o vencimento (a pagar ou vencido, pela data). O que o "Pagar" gera fica marcado em `fixed_bill_payments.expense_generated`; pagamento antigo, sem a ligação, é achado pelo que o "Pagar" lança (`legacyCardExpense`, só se houver exatamente um). **Pagamento conciliado com o extrato (`expense_id` sem `expense_generated`) só solta a ligação e NUNCA apaga o lançamento do extrato.** Fatura paga bloqueia (`InvalidArgumentException`). Conta de dívida desfaz pela parcela (`DebtService::unlink`), não pelo vencimento. "Pulada" volta a em aberto (`reopen`).
- **Trocar a forma de pagamento de conta já paga refaz o lançamento** (`FixedBillService::update` → `repostPaidPayments`): dos pagamentos do mês de hoje em diante, solta o lançamento antigo (saldo ou fatura) e lança no novo destino, com a data do pagamento; conciliado e fatura paga ficam como estão (`keptPayments`, dito na mensagem). O quadro "Ao salvar" avisa antes (`FormConsequence::repostBillPayments`).
- **Excluir a conta** (`deactivate`) apaga os vencimentos em aberto, vencidos ou pulados do mês de hoje em diante; o pago e os meses anteriores ficam. **Nunca vira "pulada"**.
- **Limpeza do que já foi gerado** (`cerne:clean-fixed-bill-history`, simulação por padrão, `--apply` grava; só conta que não vem de dívida): tira vencimento antes do início, desfaz o lançamento que a rotina fez no cartão de vencimento antes do início (só pago NO DIA do vencimento, valor fixo; pago à mão só é listado), apaga fatura que ficou vazia, o que passa do horizonte e a "pulada" que a exclusão deixou. Em produção, só com a simulação mostrada ao dono e a confirmação dele (apaga dado, não volta).

### Banco que recusa conexão por um instante

A hospedagem compartilhada recusa conexões (`[2002] Connection refused` / `Operation not permitted`, `[1040]`, `[1203]`) e o Laravel só repete uma vez, na hora. `App\Database\RetryingMySqlConnector` (e o do MariaDB), ligados por `db.connector.*` no `AppServiceProvider`, insistem com pausas (`cerne.database_retry`: tela até ~2 s de pausa, cron ~10 s). **Só na hora de conectar** (nada executado, repetir é seguro): nunca repita consulta. Senha errada falha na hora; banco que continua fora ainda vira erro e é anotado. Teste: `DatabaseConnectionRetryTest`.

### Privacidade e LGPD

Texto da política em `/privacidade` (versão `terms_version` e `health_consent_version` de 2026-11-30; o aviso de rascunho saiu da política e dos Termos de Uso por decisão do dono, **mas o texto ainda não passou por advogado**), plano de incidente em `INCIDENTES.md`. **Política e recurso andam juntos: quem passa a mandar dado a um terceiro novo (nova leitura por IA, novo operador) atualiza as seções 2, 3 e 13 da política e sobe a versão.** Regras que não se quebram:

- **Aceite versionado** (`config cerne.legal.terms_version`, `RequiresCurrentTerms`, grupo `termos` de toda rota autenticada): mudar o texto dos Termos ou da
  Política exige subir a versão, e todo mundo aceita de novo no próximo acesso. Todo caminho que cria conta grava `terms_accepted_at` **e** `terms_version`.
  A `UserFactory` já nasce aceitando; `->withoutLegalConsent()` simula a conta de antes.
- **Saúde exige consentimento específico** (LGPD art. 11; `RequiresHealthConsent`, `users.health_consent_at/version`). Sem ele a área fecha e as rotinas de
  aviso de saúde pulam a pessoa (`hasCurrentHealthConsent()`). Rota nova de Saúde entra no grupo `consentimento-saude`. Quem se passa por outro ("Entrar como") não é barrado.
- **"Entrar como" tem motivo obrigatório e deixa registro** (`ImpersonationLog`, /admin/acessos): quem, quando, por quê, IP. O registro sobrevive à conta e
  perde nome e e-mail dela na exclusão.
- **Campo sensível é cifrado** (`App\Casts\Sensitive`, `APP_KEY`): CPF/CNPJ e o texto da ficha e da agenda de saúde. Lê cifrado ou texto puro (a troca não derruba tela),
  grava sempre cifrado; `cerne:encrypt-sensitive [--dry-run]` cifra o que sobrou (lista em `EncryptSensitiveData::COLUMNS`). **Não dá para filtrar nem ordenar
  por esses campos em SQL**: ordene em PHP. Campo sensível novo: cast + coluna `TEXT` + entrada em `COLUMNS`. Perder a `APP_KEY` é perder esses dados.
- **Cópia dos dados** (`UserDataExporter`, `ExportUserDataJob`, `DataExport`): roda SOB o `ProfileContext` da pessoa, perfil a perfil, com todos os escopos ligados,
  então o privado do cônjuge e a saúde alheia não saem. Zip em disco privado por 7 dias, link assinado **e** dono logado. Um pedido por dia.
- **Exclusão da conta** (`AccountDeletionService`, nunca `$user->delete()` direto): cancela assinatura e débito na Asaas **antes** (se falhar, não apaga), apaga em
  cascata, apaga o que não tem chave estrangeira (notificações, sessões, convites pelo e-mail...), apaga **os arquivos do disco** (que a cascata do banco não alcança)
  só depois de o banco confirmar, e grava em `account_deletions` um registro sem dado pessoal. Em Minha conta tem carência de 7 dias, senha e e-mail digitado; titular
  de perfil compartilhado confirma que o cônjuge perde o perfil. Cônjuge que não é titular só perde o login. Administrador da plataforma não se exclui por aqui.
  **Tabela nova com dado do usuário sem chave estrangeira, ou disco novo com arquivo da pessoa: acrescente em `AccountDeletionService` e em `UserDataExporter`.**

### Pessoa acompanhada e cuidadores (saúde e documentos de quem não usa o app)

Mãe, pai ou quem mais o usuário ajuda a cuidar: um perfil de cuidado (`ProfileType::Care`, `FinancialProfile`) com UM membro sem login. Quem cadastra é o **dono** e paga
(R$ 4,90 por pessoa, `billing.care_seat_price`; o recurso fica atrás de `CERNE_CARE_ENABLED`). Quem cuida junto entra como
**cuidador** (`ProfileCaregiver`, leitura ou edição) e não precisa de assinatura nem de perfil próprio. Regras que não se quebram:

- **Perfil de cuidado é invisível a todo código antigo**: `CareProfileScope` (global em `FinancialProfile`) o esconde de toda consulta por dono (carteira do consultor, agenda,
  perfil padrão ao entrar, datas importantes...). Só aparece por `FinancialProfile::withCareProfiles()`. Consulta nova que precise dele diz isso de propósito.
  Consultor e corretor **nunca** abrem esse perfil (a policy nega), mesmo vinculados ao dono.
- **Cuidador = lista de permitidos, fail-closed**: `ProfileScope` só devolve linhas ao cuidador dos models que declaram `visibleToCaregiver()` (as 7 tabelas de saúde por
  `IsCoupleHealthData` e `Document` por `HasDocumentVisibility`); todo o resto (finanças, seguros, academia, taxonomias) devolve zero. `CaregiverTest` varre `app/Models` e trava a
  lista: mudá-la é decisão de privacidade. Segunda trava por rota: `RestrictCareContext` (alias `cuidado`) só deixa abertas as rotas permitidas dentro do perfil de cuidado.
- **Escrita travada no model** (`CaregiverWriteGuard`): leitor não grava nem apaga; editor cria e altera, mas só apaga o que ele mesmo registrou. Todo registro novo guarda
  `created_by_user_id`/`changed_by_user_id` (o cuidador não tem membro no perfil). Quem não pode gravar não pode nem criar linha ao abrir a tela (`HealthCardService::cardFor`).
- **Documentos**: o cuidador vê só o `shared_with_caregivers` (o dono libera); o que ele mesmo cadastra já nasce liberado para todos. Sem pastas (estrutura do dono).
- **Consentimento é o da pessoa acompanhada**, declarado por quem cadastra (`care_consent_*`: ela autorizou, ou ele é o representante legal). Sem a declaração a Saúde dessa pessoa
  fecha e ninguém é avisado (`RequiresHealthConsent`, `HealthReminderRecipients`). O texto da declaração precisa de advogado.
- **Avisos** de consulta e de troca de item vão ao dono e aos cuidadores com `notify_reminders` (a pessoa não lê o app): `HealthReminderRecipients`.
- **Só o dono** convida, muda o nível, revoga e exclui a pessoa (`FinancialProfilePolicy::manageCaregivers`). Revogar corta na hora (o `SetProfileContext` reautoriza a cada requisição).
  Excluir a pessoa ou a conta do dono apaga dados **e arquivos** (`AccountDeletionService::deleteProfile`).
- **Quem me acompanha** (o mesmo cuidador, em PERFIL COMUM): qualquer um convida alguém para ver a PRÓPRIA saúde, **sem assinatura** (de quem convida e de quem acompanha; `CaregiverService::inviteFollower`,
  tela `/pessoas`, seção "Quem me acompanha"). O acesso é **por pessoa**, não por perfil: `profile_caregivers.member_id` diz de quem é, e num casal o cuidador de um **não vê o outro** (`CoupleHealthScope` e
  `DocumentVisibilityScope` filtram por `grantedMemberIds()`; as listas de pessoas usam `ProfileMember::visibleHere()`; nome do cônjuge nem aparece). O nível (leitura/edição) também vale por pessoa
  (`ProfileContext::canWriteAsCaregiver($memberId)`, conferido pelo `CaregiverWriteGuard` na linha gravada). Só a própria pessoa convida, muda o nível e revoga (`ProfileCaregiverPolicy::manageGrant`): o titular
  do perfil não mexe no acesso do cônjuge. O consentimento de saúde que vale é o de QUEM É ACOMPANHADO (`RequiresHealthConsent`); o lembrete só chega ao cuidador das consultas dessa pessoa
  (`HealthReminderRecipients::forProfile($id, $tipo, $memberId)`). Consultor/corretor com vínculo ao dono abre como profissional, nunca como cuidador. Convidar quem já divide o perfil é recusado.
- **Cobrança por pessoa** (`CareBillingService`, `Subscription::monthlyPrice()`): cada pessoa soma o preço ao valor da assinatura DIRETA do dono (profissional e cuidador não pagam). `monthlyPrice()` é a fonte
  única: o Pix Automático cobra esse valor a cada ciclo (modo MANUAL, sem nova autorização) e a Asaas recebe o mesmo valor ao criar a assinatura. Em cartão e boleto, cadastrar ou apagar uma pessoa troca o valor da
  assinatura na Asaas (a partir da PRÓXIMA cobrança, sem proporcional). Falha da Asaas **não** trava o cuidado: fica em `care_seats_billed` e a rotina `assentos-de-cuidado` corrige. Sem a assinatura direta do dono
  em vigor (`EntitlementService::careProfileEntitled`), a pessoa fica suspensa para todos e ninguém é avisado; os dados continuam guardados. Não vale a assinatura de um profissional vinculado.
- Os avisos de pessoa acompanhada levam a `care.goto` (escolhe a pessoa depois de autorizar e segue para a agenda ou os cuidados): o link comum abriria o perfil de quem lê.
- **A própria pessoa com login** (`CarePersonService`, `CarePersonInvite`, `/convite-pessoa/{token}`): o dono a convida; ao aceitar, o login dela é ligado ao membro que já existe (o dado não muda de lugar;
  dono e cobrança seguem com quem cadastrou) e o consentimento passa a ser DELA (`care_consent_basis = self`). Ela é **membro**, não cuidadora: escreve no próprio espaço, vê quem tem acesso, encerra o
  acesso de cada cuidador, revoga o consentimento (fecha a saúde e os avisos) e pode apagar o espaço inteiro (dados e arquivos; o dono é avisado e deixa de pagar por ela). Sem perfil financeiro, o espaço dela
  é a casa dela (`SetProfileContext`, `User::selfCareProfiles`); os avisos chegam também a ela e a cópia de dados dela inclui o espaço (`manageOwnAccess` na policy).
- **"Quem leva?"** (`health_appointments.escort_user_id`, `HealthAppointmentService::volunteerEscort/assignEscort/releaseEscort`, `<x-escort-line>`): só em pessoa acompanhada. Quem pode ser escolhido:
  dono, cuidadores ativos e a própria pessoa (`CareParticipants`). Qualquer participante, **inclusive o cuidador de leitura**, se oferece ("Eu levo"): é a ÚNICA escrita que o leitor faz, e por isso grava só
  a coluna `escort_user_id` por consulta em lote, sem os eventos do model que barram a escrita dele. Escolher outra pessoa é do dono e do cuidador de edição, e o escolhido é avisado
  (`HealthEscortAssigned`); o lembrete do dia anterior diz quem leva.
- **Avisos de mudança na consulta** (`HealthAppointmentChanged`, `HealthAppointmentService::announce`): agendada, remarcada, alterada (título, tipo, profissional, especialidade, local, endereço, telefone), cancelada, realizada, não realizada,
  reaberta, removida e quem leva ("fulano vai levar" / "não vai mais levar") avisam quem acompanha a pessoa, **menos quem fez a mudança**. Público (`HealthReminderRecipients::forAppointmentChange`): na pessoa acompanhada, o dono,
  os cuidadores com o aviso de consultas ligado e a própria pessoa; em perfil comum, a pessoa e os cuidadores DELA (o cônjuge não entra). Só o que ainda vai acontecer é novidade: registro de consulta que já passou, ou corrigir um
  registro antigo, não avisa. A comparação do que mudou é pelo texto decifrado (o campo cifrado muda a cada gravação). Falha no aviso nunca derruba a ação (`report`). O escolhido para levar recebe também o aviso próprio (`HealthEscortAssigned`), e só ele.
- **Avisos de mudança no item de cuidado** (`HealthCareItemChanged`, `HealthCareItemService::announce`): cadastrado, alterado (item, aparelho, categoria, frequência ou próxima data; anotação não conta), troca registrada,
  pausado, retomado e removido, com a mesma regra de público (`HealthReminderRecipients::forCareItemChange`, que divide o `forChange` com a consulta) mas valendo o aviso de **itens** (`notify_care_items`); item pausado não avisa alteração.
- **Avisos por tipo**: cada cuidador liga ou desliga separadamente consultas e exames (`notify_reminders`) e troca de itens de cuidado (`notify_care_items`); `HealthReminderRecipients::forProfile($id, $tipo)`.
- O "registrado por Fulano" vem do usuário que gravou (`HasActorUser`, `<x-registered-by>`), só dentro do perfil de uma pessoa acompanhada.
- Tela `/pessoas` (`CareIndex`) é a porta de entrada, sem perfil ativo (quem só cuida pode não ter perfil próprio). Convite: `/convite-cuidador/{token}`, POST puro.

### Família acompanha as finanças (só leitura)

O acesso de quem acompanha (`ProfileCaregiver`) diz **o que** a pessoa vê: `can_view_health` (padrão, como sempre foi) e/ou `can_view_finance`. Finanças são **sempre só leitura**
e **só o que não é privado**. Regras que não se quebram:

- **Lista de permitidos das finanças** (`VisibleToFamily`, `visibleToFamily()`), irmã da `visibleToCaregiver()` da saúde: `ProfileScope` só devolve linhas de finanças a quem tem
  `hasFinanceAccess()`, e só dos models que se declaram. Model novo nasce fechado. `FamilyFinanceAccessTest` trava a lista (inclui as categorias; bancos, seguradoras e o catálogo da academia
  seguem fechados em `SharedTaxonomyScope`). A saúde só abre com `hasHealthAccess()`: `grantLevels()`/`grantedMemberIds()` contam **só** os acessos de saúde.
- **Privacidade do casal vale também para os filhos** (`MemberPrivacyScope`, ramo de quem acompanha): vê o da família (`member_id` nulo), o conjunto (`is_joint`) e o que as pessoas que
  ele acompanha **não** marcaram como privado. O que um cônjuge escondeu do outro fica escondido deles. **Fatura e vencimento de conta fixa não herdavam a privacidade do pai**:
  `ParentPrivacyScope` exige, de **todo** o que opera dentro de um perfil (cônjuge e familiar; não o consultor nem as rotinas sem perfil), que o cartão, a conta fixa ou a receita recorrente de origem esteja visível (fatura, vencimento e ocorrência de receita). **Model filho de um model com privacidade que a tela soma ou lista direto precisa desse escopo** (`ChildPrivacyCoverageTest` acha o que ficou sem proteção e trava a lista dos que são lidos só pelo pai). A **importação** de extrato ou fatura (`DocumentUpload`) herda a privacidade da conta ou do cartão (`UploadPrivacyScope`); quem a enviou sempre a vê. O cache do painel tem chave própria por conjunto de pessoas acompanhadas
  (`DashboardService::remember`; sem isso o filho receberia o total do dono).
- **Nunca grava**: `BelongsToProfile` recusa criar, alterar e apagar de quem acompanha em tudo que não é saúde (a saúde segue a trava por pessoa do `CaregiverWriteGuard`). As telas são
  próprias e sem botão de gravar (`FamilyFinance`, rota `family.index`), não as telas de finanças com o botão escondido. `RestrictCareContext` só abre `family.*` a quem tem finanças e só
  abre as rotas de saúde a quem tem saúde; quem só acompanha finanças entra direto em `family.index` (`CareSwitchController`). Rota de consultor **não** usa o prefixo `family.*`.
- **Quem libera o acesso é só o próprio usuário** ("Quem me acompanha", `CaregiverService::inviteFollower`, saúde, finanças ou as duas; cada um do casal só para o que é seu). **O consultor não vê nem abre o acesso da família do cliente** (decisão do dono em 2026-11-19): nem o item do menu, nem a tela, nem a lista de quem tem acesso. A rota `consultant.family-access` e a tela `FamilyAccessAssist` foram removidas; `FamilyInviteTest` trava (menu, rota 404 e a lista não aparece). **Não recrie essa visão do consultor.** O que sobrou do antigo "convite assistido" é só o backend dormente (`CaregiverService::assistedGrant`, `FinancialProfilePolicy::manageFamilyAccess`, `ProfileCaregiverPolicy::manageGrant`), sem nenhuma rota que o alcance, mantido porque pedidos já criados ainda esperam a aprovação do dono (`AccessApprovals`). Limpeza futura: remover o serviço quando não houver pedido pendente.
- **Avisos** (`FamilyNotifier`, `FamilyFinanceNotice`, flags `notify_finance`, `notify_alerts`, `notify_weekly` por acesso): conta e fatura a vencer (ganchos nos serviços de contas fixas e de
  faturas), atraso uma vez por vencimento até 30 dias (`notifyOverdue`, na rotina `faturas`), gasto a partir do limite do perfil (`financial_profiles.family_alert_threshold`, vazio = desligado;
  ignora privado, estorno, parcela que não é a 1ª e data com mais de 3 dias) e o **resumo da semana** (rotina `resumo-da-familia`, segunda 08:20, calculado sob o contexto do próprio familiar,
  idempotente pelo livro de lembretes com o assunto em hash porque a coluna cabe 36 caracteres). Todos seguem a mesma regra: nada privado, só as pessoas que o familiar acompanha.
- **"Quem leva?" em perfil comum** (`CareParticipants::forMember/forAppointment`): só existe para a pessoa cuja **saúde** alguém de fora acompanha; participantes: ela, quem divide o perfil e esses familiares.

### Reserva de paz: gasto essencial automático ou informado

A meta da reserva de paz é o gasto essencial mensal x os meses do tipo de atuação (`InvestorProfile::peaceReserveTarget`). A base tem duas origens,
**por pessoa** (`investor_profiles.essential_source`, enum `EssentialSource`; padrão `auto`): média dos meses fechados do fluxo de caixa, ou o valor
digitado (`essential_monthly_manual`, para quem usa o Cerne só nos investimentos). Regras que não se quebram:

- **Manual = reserva individual**: valor x meses, sem olhar lançamento nem divisão da casa. Quem informa à mão **sai da divisão** entre os provedores
  (`scopeAutoEssential`, em `providersCount` e na reserva do casal). Modo manual sem valor não vale (cai no automático). Voltar ao automático guarda o valor digitado.
- **O valor digitado é só da pessoa (e do consultor)**: `InvestmentsIndex::canManageEssential` governa ver e mudar; o cônjuge que edita o perfil de outro não altera nem lê o
  campo (o servidor ignora). A reserva de quem informou à mão fica oculta do cônjuge (`ReservePrivacyScope`), como a de quem tem gasto essencial oculto: o total entregaria o valor.
- **A data só anda quando o valor muda** (`essential_manual_updated_at`); com mais de 6 meses a tela pergunta se quer revisar (`manualEssentialIsStale`).

### Investimento em outra moeda (USDT, BTC, ETH)

Tipos de ativo `usdt`, `btc`, `eth` e `brl` (`AssetClass`; `brl` é saldo em reais numa corretora). Regras que não se quebram:

- **`current_amount` é SEMPRE em reais**: toda soma, o painel, a carteira do consultor e o cálculo de honorários leem ele, e somar 0,05 BTC com R$ 1.000 em uma `SUM()` daria um número errado sem aviso. A quantidade na moeda de origem fica em `native_amount` (`DECIMAL(24,10)`, BTC e ETH vêm com 8 casas) e `current_amount` = quantidade × cotação do dia.
- A moeda (`currency`) é consequência da classe e o model a grava no `saving`: nunca se informa à parte.
- **Cotação diária** (`CurrencyRateService`, rotina `cotacoes-moedas` 03:00, antes da foto mensal das 03:30): grava `currency_rates` (uma por moeda por dia, `upsert`) e refaz o valor em reais com **uma `UPDATE` por moeda** (nada de carregar os ativos; derruba o cache do painel de cada perfil afetado). O arredondamento é o mesmo do cadastro (`toBrl` soma meio centavo antes de cortar), para o valor não mudar um centavo só por ser recalculado. Se todas as fontes falharem, ficam as cotações de ontem e o `cerne:check` avisa depois de 3 dias.
- **Filtro "Em reais / Por moeda"** no painel (`Dashboard::exibir`, lembrado na sessão) e no resumo de Investimentos (`currencyView`): `CurrencyBreakdown` e `<x-currency-breakdown>`. Só aparece para quem tem algo em USDT, BTC ou ETH. USDT mostra 2 casas (como dólar), BTC e ETH 8 (`Money::native`).
- **Carga da Onil** (`OnilPositionsImporter`, `cerne:import-onil`, simulação antes de `--apply`): um investimento por moeda com saldo + saque em processamento, instituição "Onil", chave `external_asset_id = onil:{id}:{moeda}` (rodar de novo atualiza e desativa quem zerou). Cliente sem conta é cadastrado por `ClientOnboardingService::createManagedClient` (senha aleatória, **sem e-mail e sem marcar o e-mail como verificado**; a pessoa entra pelo "esqueci a senha"). Conta existente **sem vínculo ativo não é vinculada**: o vínculo depende da autorização dela. Nunca toca no que foi cadastrado à mão. `--merge=origem:destino` soma uma conta em outra (ex.: a empresa na conta do sócio).

- **Base e performance** (`invested_native`, `realized_native`, `realized_amount`; `OnilBasePerformance`): em USDT, BTC e ETH a base e o resgate ficam na moeda e o
  desempenho é medido em **quantidade**, sem o sobe e desce da cotação; `invested_amount` e `realized_amount` (reais) são essas quantidades vezes a cotação do dia,
  refeitas na mesma `UPDATE` diária. **Ganho = valor atual + já resgatado − base** (`unrealizedGain`, `gainPercentage`, `nativePerformance`); quem não tem resgate
  fica como sempre foi. Regra da carga: base = depósitos da moeda (sem depósito, o valor inicial dos contratos); o resultado por fluxo vale quando concorda com a
  performance dos contratos (até 5% da base). Quando não concorda houve **conversão entre moedas**: vale a performance dos contratos e a base é o que fecha a conta; sem
  nenhum dos dois, `sem base` (resultado zero). A linha da carga diz qual regra saiu em cada moeda.
- **Painel da carteira do consultor**: o filtro "Em reais / Por moeda" (`PortfolioOverview::exibir`, sessão `carteira_exibicao`, vale também em Investimentos da carteira) só
  aparece quando algum cliente tem USDT, BTC ou ETH. Patrimônio de cliente e da carteira aparece **inteiro** (`Money::format`), nunca em `Money::compact`. O último mês do
  gráfico é o valor de hoje (o mesmo do cartão, antes das faturas); mês sem foto segue com o último valor conhecido do ativo até a última foto dele (e até hoje, se ainda ativo).

### Recebimentos do profissional (consultor e corretor)

Tela `/recebimentos` (`ProfessionalIncome`, serviço `ProfessionalIncomeService`): quanto o profissional recebe por mês.
O livro é `IncomeEntry` (previsto, recebido ou cancelado; competência = `due_on`, com `year`/`month` por `HasCompetence`)
e o honorário fixo por cliente é `FeeAgreement` (mensal, trimestral, semestral ou anual). Regras:

- **Sigilo**: o dado é do profissional (`professional_id`), nunca do cliente nem do outro profissional do mesmo cliente.
  Os dois models não usam `BelongsToProfile` (estão em `EXEMPT` do `TenancyCoverageTest`, com o motivo) e toda leitura
  passa por `ownedBy()`. Não crie caminho que mostre recebimento a quem não é o dono.
- **Previsto vs recebido**: o Cerne só *prevê*; quem recebe confirma ("Dar baixa", com valor e data reais). Nada vira
  "recebido" sozinho. Cancelar mantém a linha (o índice único do contrato depende dela e o previsto não ressuscita).
- **Contrato gera previsto** (`FeeForecastService`): só do mês atual em diante (histórico se lança à mão, senão tudo nasceria
  "atrasado"); editar ou pausar refaz só o que ainda é previsão; o recebido e o cancelado ficam. Lançamento gerado por
  contrato não se edita nem exclui, só se dá baixa ou se cancela; o manual se edita e exclui.
- Somas em SQL. Contrato de honorário é só do consultor; o corretor usa o livro com lançamentos manuais.
- **Comissão de seguros (fase 2)**: aba "Regras de comissionamento" (`CommissionRules`, `InsuranceCommissionService`,
  `InsuranceCommissionCalculator`). A regra (`CommissionRule`) é por seguradora (nome canônico via `Insurer::canonicalizer()`) e,
  opcionalmente, por tipo de seguro (a do tipo vale mais): percentual do 1º ano, percentual da renovação (vazio = igual ao 1º ano),
  agenciamento (percentual do prêmio do **1º mês**, a primeira parcela, nunca o do ano todo; ou valor fixo) e prazo de pagamento em dias (a seguradora só paga depois que o cliente
  paga a parcela). A comissão é o percentual do ano da apólice sobre **cada parcela** (mensal, trimestral ou anual); o agenciamento só
  existe para apólice que começa do mês atual em diante. Apólice entra em `PolicyCommission` sozinha quando é do corretor
  (`broker_id`) ou nasceu de cotação de lead do profissional; o consultor inclui outras de clientes ativos à mão. Um vínculo desligado
  não é reativado pela rotina. A previsão (`reconcile`) cria o que falta, corrige o valor do previsto e tira o que deixou de valer;
  recebido e cancelado ficam. Lançamento gerado (`origin_key`) só recebe baixa ou cancelamento (`IncomeEntry::isGenerated()`).
- **Percentual sobre patrimônio (fase 3)**: contrato `AssetFeeAgreement` por cliente (`AssetFeeContracts`, na aba Contratos) e regras de
  investimento (`InvestmentRules`, na aba Regras; são `CommissionRule` com `kind = investment`, `type_key` = escopo produto, empresa ou tipo de
  ativo, `annual_percent`). O percentual é **ao ano**; cada cobrança vale `percentual × meses do período ÷ 12` (mensal, trimestral, semestral
  ou anual) sobre o patrimônio de **hoje** (`current_amount` dos investimentos ativos, sem consórcio): é estimativa. Modo "total" = um
  percentual para tudo; modo "regras" = cada produto paga a regra mais específica (produto > empresa > tipo) e o que não tem regra fica fora.
  Os períodos contam da data de início do contrato e cobram no último dia; só valem os que terminam do mês atual em diante e os que o término do
  contrato completa. Cobrança de período já encerrado deixa de ser recalculada (o valor fica o último estimado até dar baixa). Só cliente com
  vínculo ativo gera previsão (ler o patrimônio exige o vínculo). Rotina `percentual-patrimonio` (04:09), chave `origin_key` `asset:{contrato}:{fim}`.
- **Comissão de consórcio (fase 4)**: regra por administradora (`CommissionRule` com `kind = consortium`: `credit_percent` da carta e
  `installment_schedule`, que `ConsortiumSchedule` lê como "2, 4, 6" = partes iguais ou "2:40, 4:30, 6:30" = divisão em %; os centavos que
  sobram ficam na última parcela) e `DebtCommission` ligando o consultor a um consórcio de cliente ativo, **incluído à mão** (o Cerne não
  sabe quem vendeu): `sold` usa a regra da administradora (casada pelo credor do consórcio, sem acento nem maiúscula) e `third_party` só vale
  o percentual informado no vínculo (que também pode trazer parcelas próprias). Cada parte cai no vencimento da parcela (mais o prazo da
  regra), do mês atual em diante; a carta é a de hoje, então reajuste muda a previsão. Consórcio quitado ou de cliente sem vínculo ativo não
  gera previsão. Rotina `comissoes-de-consorcio` (04:11), chave `origin_key` `consortium:{consórcio}:{parcela}`. Componente `ConsortiumCommissions`.
- **Fase seguinte (combinada)**: 5) conferência por extrato de comissão (IA com revisão), ainda não feita.

### Academia: troca de exercício e treino automático

Dado de saúde pessoal (só o dono vê; `IsPersonalHealthData`). Regras que não se quebram:

- **Cada série guarda o exercício que foi feito** (`gym_set_logs.exercise_id`), por isso trocar o exercício de um item do treino
  (`GymPlanService::swapExercise`) **não muda o histórico**. O detalhe de uma sessão **finalizada** é montado pelas séries gravadas
  (`GymSessionRun::historyRows`), nunca pelo plano de hoje: se voltasse a ler o plano, a troca apagaria o que foi feito na tela.
- **Troca definitiva** (no plano ou na sessão): muda o item e vale nas próximas vezes. Recusa trocar exercício que já tem série numa
  sessão em andamento e exercício que já está no treino. **A meta é a do exercício NOVO, nunca a do que saiu** (`GymPlanService::prescriptionFor`):
  1) o que a pessoa já definiu para ele em outro treino ou fase (meta e observação dele); 2) sem isso, a regra do treino automático para o
  objetivo, nível e esporte da fase (`GymWorkoutGenerator::prescriptionFor`), ajustada por séries e repetições do último treino finalizado em que
  ele foi feito; 3) sem respostas guardadas na fase, hipertrofia de nível intermediário. A observação do exercício que saiu não vai junto; só o
  aquecimento do 1º exercício do dia, que é do espaço (`GymWorkoutGenerator::WARM_UP`).
- **Troca "só por hoje"** (`GymSessionSwap`, só na sessão): o plano não muda; `GymSessionService::applySwaps` troca o exercício do item
  **só na memória** (a tela da sessão nunca salva o item). A meta de hoje (mesma regra acima) fica guardada na própria troca (`target_*`,
  `rest_seconds`, `notes`, `default_equipment_id`); troca antiga, sem meta guardada, segue com a do item. Só antes da primeira série do item;
  a troca definitiva do mesmo item substitui a de hoje.
- **Treino automático** (`GymPlanGenerator` → `GymWorkoutGenerator`, `GymExerciseClassifier`): regras fixas, sem IA e sem gravar nada
  até a pessoa revisar e salvar (`GymPlanService::createPlanFromDraft`, tudo ou nada; encerra a fase ativa). Usa só o catálogo.
  O catálogo não traz "composto/isolado", nível nem equipamento padronizado: o classificador infere por palavra-chave no nome e na
  dica de equipamento (decisão: marcar o catálogo à mão fica para depois). Entradas: objetivo, nível, dias (2 a 6), tempo, onde treina
  e regiões a proteger. É orientação geral, não prescrição: a tela avisa. Exercício de reabilitação ou muito específico nunca entra
  sozinho (`NEVER_AUTO`), condicionamento (salto, corda, burpee) só no bloco de cardio.
- **Exercício em tempo e séries**: cada série é uma rodada do cronômetro (prancha 3 × 40 s). A pausa entre séries é **opcional** também em tempo
  (`rest_seconds`; vazia na prancha) e conta em regressiva depois de cada série, **menos da última** (`GymSessionRun::completeTimedSet`).
  Condicionamento **intervalado** (HIIT) nasce como séries de esforço com pausa leve (8 × 30 s + 60 s), nunca um cronômetro único e longo
  (`GymWorkoutGenerator::cardioRow`: rodadas = tempo do bloco ÷ (esforço + pausa), de 4 a 12); cardio contínuo segue com 1 série.
- **Partes do corpo de cada treino** (`GymBodyPart`, mais fino que o grupo muscular: braços vira bíceps e tríceps, pernas vira quadríceps, posterior e panturrilha, tudo pelo NOME; entra no `RuleBook`). O treino automático da Academia e o da semana
  perguntam o foco e as partes de cada treino (`<x-gym.workout-parts>`; trocar o foco repõe o marcado, ao menos uma por treino) e o gerador monta POR ELAS (`GymWorkoutGenerator::slotsFromParts`): **cada parte marcada ganha um exercício antes de
  qualquer extra**, mesmo passando do usual para o tempo (a tela avisa). Já aconteceu: o abdômen em todos os treinos tomava os últimos lugares e bíceps e tríceps sumiam. Guardado em `gym_plans.workout_layout` e `activity_profiles.gym_parts`
  (na semana, as partes andam junto do foco quando o treino de pernas muda de dia). Com esporte, a tela já mostra o número de treinos que a temporada permite. Onde se lista um treino, a linha "Trabalha:" (`<x-gym.trains>`) sai dos exercícios de agora.
- **Incluir exercício começa pelo grupo muscular** (as mesmas partes): a lista (`GymPlanService::exercisesOfPart`) só traz exercícios daquela parte, inclusive na busca; digitar um nome novo continua valendo e ele nasce no grupo escolhido. Na troca, os da mesma parte vêm primeiro.
- **A fase guarda as respostas do gerador** (`gym_plans.goal/level/days_per_week/session_minutes/equipment_access/restrictions`, preenchidas
  por `createPlanFromDraft`; fase montada à mão fica sem objetivo até a pessoa defini-lo na tela da Academia, `setPlanGoal`).
- **Hora de trocar a fase** (`GymPhaseReviewService::review`, status ok/soon/due/slow): prazo por objetivo (hipertrofia e saúde geral 8 a 12
  semanas, força, emagrecimento e resistência 6 a 8, iniciante +2; sem objetivo, 8 a 12), **ou** metade dos exercícios acompanhados parados
  (platô), **mas** com menos da metade dos treinos previstos o aviso vira "retome a rotina" (`slow`), não "troque". O aviso aparece na
  Academia e vira notificação **uma vez por fase**. Sugerir subir de nível exige tempo e volume (`levelSuggestion`) e nunca troca sozinho.
- **Treino novo pergunta "seus objetivos continuam os mesmos?"** (passo `review` do `GymPlanGenerator`): mostra a fase (tempo, treinos,
  o que evoluiu), as respostas anteriores e a variedade (variar, manter os que evoluíram, tanto faz; vira `avoid`/`keep` no
  `GymGeneratorInput`). "Sim" gera direto; "Mudou" abre o pedido preenchido.
- **Relatório** (`/saude/academia/relatorio`, `GymReport`, `GymReportService`, PDF `pdf/gym-report`): resumo, frequência, destaques e cada
  exercício dentro do seu treino com recorde, variação e gráfico (SVG por `GymReportCharts`). Lê o histórico inteiro até o fim do período
  para comparar com o que veio antes.

- **Biblioteca de exercícios** (`database/data/gym-exercise-library.json`, tradução em português do free-exercise-db, domínio público; criada
  por `GymLibraryImporter` / `cerne:gym-library-import`): dá o **passo a passo** (`gym_exercise_catalog.instructions`, lista de frases) aos exercícios
  que já existiam e cadastra os que não existiam, com as duas fotos. É idempotente (`source_id`), tem `--dry-run`, **nunca troca foto que já
  está lá nem reescreve texto** (só com `--force`) e não toca `notes`. As fotos **não entram no repositório**: vão por `scp` para uma pasta
  e o comando lê `--images=`. O exercício pessoal (`GymExercise`) não guarda ligação com o catálogo, então o "Como fazer" é achado **pelo nome**
  (`GymExerciseCatalog::instructionsFor`, componente `<x-gym.instructions>`). O treino automático só sorteia o que tem `in_auto_workout`: a lista curada e,
  dos importados, só a força comum de academia (`GymLibraryImporter::eligibleForAuto`: categoria força, nível não avançado, composto ou isolado
  conhecido, equipamento do dia a dia, sem variação rara); a troca à mão enxerga tudo. A biblioteca guarda `source_level/mechanic/category`, que o
  gerador usa no lugar das palavras do nome (nível e composto/isolado) nos importados; o `--force` não é preciso para completar a metadata: ela
  só é preenchida quando falta, para nunca desfazer uma escolha do admin.
- **Fotos dos exercícios são uma requisição ao PHP cada** (disco privado, a rota confere quem pede), e a hospedagem compartilhada recusa conexões demais ao banco ao mesmo tempo
  (`SQLSTATE[HY000] [2002] Operation not permitted` ao ler a sessão, em `health.gym.exercise-image`). Por isso `<x-gym.exercise-photo>` não põe `src` direto: o `gymPhoto` (`resources/js/app.js`) busca
  as fotos numa fila de 3 por vez, repete com pausa se falhar e só pede o 2º quadro depois do 1º. As rotas de imagem respondem com cache longo e `immutable` (a URL leva `?v=` da última alteração). Foto nova em
  tela de lista: use o componente, nunca um `<img src>` direto. Mudou o JS: `npm run build` (assets versionados).
- **Foco esportivo** (`GymSport`, `GymSeason`; colunas `gym_plans.sport/sport_days/season`): o esporte **não é um objetivo a mais**. O objetivo continua
  dizendo como prescrever (séries, repetições, descanso); o esporte diz **quais exercícios** ganham prioridade (`emphasis`: o maior peso que bater, nunca
  soma), quais **espaços extras** entram no lugar dos últimos do dia (`extraSlots`, revezando entre os treinos), o que sai do "nunca automático" só
  para ele (`unlocks`: rotação externa para quem nada ou joga tênis, antebraço, trenó) e as **orientações** (`tips`, que viram "Orientações da fase").
  Esporte de resistência (corrida, ciclismo, natação) com 2+ vezes por semana, ou qualquer esporte em competição, **não soma bloco de cardio**.
  A temporada limita os dias (fora 6, pré 4, competição 3; esporte 5+ vezes por semana, 3) e, em competição, tira uma série dos exercícios de carga.
  Prazo de troca da fase com esporte: pré-temporada 4 a 6 semanas, o resto 8 a 12. A revisão pergunta a temporada de novo (é o que mais muda). Listas que carregam o catálogo inteiro usam `withoutInstructions()`.

### Segurança de acesso (revisão de 2026-11, regras que não se quebram)

Nasceu de uma revisão completa de segurança. Cada item abaixo fechou uma brecha real; `AccessSecurityGatesTest` e `SecurityReviewTest` travam.

- **Convite NUNCA troca a senha de conta já ativada** (`ClientOnboardingService::acceptInvite`). Só a conta criada por profissional com senha aleatória (`users.password_pending`, ligado em `createManagedClient`) pode ser ativada pelo convite de acesso; depois de ativada, `password_pending` cai e nenhum convite a toca. `enviarConviteDeAcesso` recusa cliente que já ativou. Antes, o consultor vinculado definia a senha de um cliente e entrava como ele.
- **Casal cadastrado pelo consultor** (`ClientOnboardingService::createManagedCouple`, comando `cerne:create-managed-couple`, teste `ManagedCoupleTest`): um perfil `couple` e um login por pessoa, os dois com `password_pending`, e-mail NÃO verificado e nenhum e-mail enviado; só o titular tem vínculo com o consultor. Nunca use `addPartner` para isso (ele verifica o e-mail e pede senha).
- **O profissional nunca recebe link de convite**: o link só existe no e-mail da pessoa convidada (cliente, cônjuge, familiar). As telas do consultor e do corretor não mostram link (quem tem o link define a senha).
- **O que o consultor monta em nome do cliente espera o dono do perfil**: convite de cônjuge (`PartnerInviteService::send`) e, até o fim do convite assistido (2026-11-19), acesso de familiar (`CaregiverService::assistedGrant`) nascem com `owner_approved_at` nulo, NENHUM e-mail sai, o dono recebe `ConsultantAccessRequested` e decide em Minha conta (`Profile\AccessApprovals`, só o dono vê e aprova). Aprovar troca o token (o original nunca saiu) e só então o e-mail vai ao convidado. `findValid` e `findValidByToken` exigem `owner_approved_at`. Cliente que ainda não ativou o acesso (`password_pending`) não recebe pedido: ninguém aprovaria. Quando o DONO convida o próprio cônjuge, o link e o e-mail saem na hora, como sempre. Antes, o consultor convidava um e-mail que ele controlava e virava "cônjuge" ou "familiar" com login, vendo saúde e documentos.
- **Resposta única ao convidar e-mail** (`PortfolioOverview::invite`, `ConsultantLinkService::inviteOrRequest`): conta de outro tipo, já cliente, pedido pendente e pedido novo dão a MESMA mensagem; o profissional não descobre se um e-mail tem conta. Pedido ainda não autorizado mostra o e-mail digitado, nunca o nome da conta.
- **Vínculo encerrado corta a leitura viva**: `ConsultantClient::activeProfileIds($profissional)` é o critério. Prévia de contrato de patrimônio (`AssetFeeService::preview`), lista de consórcios (`ConsortiumCommissionService::linkRows`) e de apólices incluídas à mão (`InsuranceCommissionService::policyRows`) só leem cliente com vínculo ativo. A apólice que o corretor VENDEU (`broker_id`) continua na lista dele (é o registro da venda).
- **Cópia de dados** (`UserDataExporter`): `AuditLog` não sai (guarda valor completo e IP, inclusive do que o cônjuge ocultou) e o `InvestorProfile` só sai o da própria pessoa. `Auditable::auditNever()`: campos que nunca vão para a trilha (`DocumentUpload.extraction_summary`).
- **A média mostrada na reserva é a que a pessoa vê** (`InvestorProfile::essentialMonthlyAverageVisibleToMe`), nunca a da casa inteira (somar o oculto do cônjuge entregava o valor por subtração).
- **QR de emergência**: rota com `throttle:30,1`, `X-Robots-Tag: noindex` e `Cache-Control: no-store`; sem consentimento de saúde vigente da pessoa a página dá 404, e `User::revokeHealthConsent` apaga o `emergency_token` (um QR já impresso deixa de funcionar; ao consentir de novo nasce outro).
- **Perfil preso à aba** (`Livewire\Hooks\BindToActiveProfile`): cada componente guarda o perfil ativo no memo assinado do snapshot; se a sessão mudou de perfil em outra aba, a requisição dá 409 ("recarregue"). Sem isso o consultor gravava no cliente errado.
- **Administrador**: toda ação de `AdminUsers` reconfere `isPlatformAdmin()` e que NÃO há personificação em curso (`guard()`); "Entrar como" regenera a sessão, vence em `ImpersonationController::MAX_MINUTES` (60) e volta sozinha ao administrador (`SetProfileContext`); `admin.impersonate.stop` está na lista sempre aberta do contexto de cuidado.
- **Push**: o servidor ENVIA a notificação ao endereço guardado, então só entra `https` de serviço de push conhecido (`PushSubscriptionController`); qualquer outro seria requisição a rede interna.
- **Chave estrangeira vinda de formulário** é conferida no perfil (`DocumentVaultIndex`: pessoa e apólice). `InvoiceShow` recusa corretor. `ProcessDocumentJob` limpa o `ProfileContext` ao terminar.

### Segurança de acesso, parte 2 (revisão de 2026-11: autenticação, tetos, cabeçalhos, log e cifragem)

Continuação da seção acima. Testes: `RateLimitingTest`, `PasswordResetTest`, `TwoFactorTest`, `SecurityHeadersTest`, `LogScrubTest`, `NotificationEncryptionTest`, `ExtendedEncryptionTest`. Regras que não se quebram:

- **Dependências**: `composer audit` limpo é condição de publicar. Depois de `composer update`, a suíte inteira roda (o Livewire 4.4.8 passou a devolver a recusa 403/404 como resposta, e não como exceção: teste de acesso negado usa `->assertNotFound()` / `->assertForbidden()`, não `expectException`). Em produção, `trustHosts()` (bootstrap/app.php) e `URL::forceRootUrl(APP_URL)` impedem que um `Host` forjado entre em link de e-mail.
- **Tetos de tentativa** (`AppServiceProvider::configureRateLimiting`, `RateLimitingTest`): `login-ip` (20/min por IP, além do e-mail+IP do `LoginController`), `registration` (cadastro e compra dividem o contador), `invite-token` (abrir e aceitar convite por token), `password-reset`. **E-mail de convite a endereço de fora passa por `MailThrottle::guard($remetente, $email)`** (4 por destino por hora, 100 por remetente por dia): serviço novo que manda convite ou pedido chama o guard ANTES de gravar o convite. Exclusão de conta e troca de senha têm teto de tentativa de senha por usuário. O envio de documento para leitura por IA tem teto diário por perfil para todo tipo (`cerne.ai.document_imports_per_day`).
- **Webhook da Asaas**: o registro do evento (`subscription_webhook_events`, índice único) e o tratamento rodam na MESMA transação (`SubscriptionWebhookService::handle`): se o tratamento falha, o registro desfaz e a reentrega da Asaas tenta de novo.
- **Senha**: regra única `Password::defaults()` (8, letras e números; em produção também `uncompromised()`). "Esqueci minha senha" (`PasswordResetController`, `/esqueci-a-senha`): resposta SEMPRE igual, e-mail sem a conta na URL (a pessoa digita o e-mail na tela de nova senha), redefinir apaga as sessões da conta, zera `password_pending` e verifica o e-mail (quem recebe o link prova ser dono dele). Troca em Minha conta (`Profile\ChangePassword`) pede a senha atual e derruba os outros aparelhos; não existe durante "Entrar como". `AuthenticateSession` está no grupo `web`: sessão aberta com a senha antiga deixa de valer.
- **Segundo passo (TOTP)** (`TwoFactorService`, RFC 6238 próprio; `TwoFactorChallengeController`; `Profile\TwoFactorSettings`; `RequiresTwoFactor`, alias `dois-passos`): `users.two_factor_secret` e `two_factor_recovery_codes` cifrados e `#[Hidden]`; só vale depois de confirmado com um código (`two_factor_confirmed_at`); o código aceito não repete (`two_factor_last_step`); código de recuperação vale uma vez. **Senha certa sozinha não abre a sessão**: o `LoginController` guarda só o id (10 min) e a sessão nasce no desafio, com teto por pessoa e por IP. Com `CERNE_TWO_FACTOR_REQUIRED=true`, administrador, consultor e corretor só usam o app depois de configurar (`/seguranca/dois-passos`) e não podem desligar; "Entrar como" fica de fora. Ligar em produção é decisão do dono (obriga cada profissional a configurar no próximo acesso); o `cerne:check` avisa enquanto desligado.
- **"Confiar neste navegador" e "manter conectado"** (`TrustedDeviceService`, `TrustedDevice`, `TrustedDeviceTest`): na tela do código a pessoa pode marcar a caixa e, naquele navegador, só o CÓDIGO deixa de ser pedido (a SENHA continua). Cookie cifrado `cerne_td_{hash do id}` (HttpOnly, SameSite=Lax) com um token de 64 caracteres; o banco guarda só o sha256 (`trusted_devices.token_hash`, único). **Prazo absoluto de 30 dias, 14 para administrador, consultor e corretor** (`mustUseTwoFactor`; `CERNE_TRUSTED_DEVICE_DAYS`, `CERNE_TRUSTED_DEVICE_DAYS_PROFESSIONAL`); usar NÃO estende o prazo, mas **troca o token** a cada entrada (`renew`: cookie copiado e já usado cai no código). Máximo de 10 por pessoa (os mais antigos saem). **Trocar a senha, redefinir a senha e ligar, refazer ou desligar o segundo passo tiram todos** (`revokeAll`). Lista e revogação em Minha conta (`TwoFactorSettings`, "Navegadores confiáveis"). `TrustedDevice` está em `EXEMPT` do `TenancyCoverageTest` (é da conta). O **"manter conectado" do login caiu de 400 para 30 dias** (`auth.guards.web.remember`, `CERNE_REMEMBER_MINUTES`, padrão 43200); a migração `reset_long_remember_tokens` zerou os `remember_token` existentes, então todo cookie antigo de 400 dias parou de valer (cada pessoa entra de novo uma vez, quando a sessão vencer). Teste de cookie de lembrança usa `withUnencryptedCookie` (o valor já vem cifrado).
- **Cabeçalhos** (`SecurityHeaders`): `Content-Security-Policy` ENFORCED só com o que não depende de script (`frame-ancestors`, `base-uri`, `object-src`, `form-action`); a política estrita (`default-src 'self'`...) vai em `Content-Security-Policy-Report-Only` com `report-uri /csp-report` (`CspReportController`, só grava diretiva, host e primeiro trecho do caminho). **Promover a estrita a `Content-Security-Policy` só depois de uns dias sem relato de tela legítima no log.** Resposta de quem está logado sai `no-store, private` (arquivo que define o próprio cache, como a foto de exercício, não é sobrescrito). `X-Powered-By` removido. `/.well-known/security.txt` sai do `CERNE_DPO_EMAIL`.
- **Log** (`App\Logging\ScrubLogs`, `tap` dos canais `single` e `daily`): tira e-mail, CPF, número longo e token, troca os valores literais de consulta SQL por `'?'` e transforma a exceção em "mensagem limpa + só as chamadas do app" (sem argumento). Padrões: `LOG_STACK=daily`, `LOG_LEVEL=warning`. CSV de relatório passa por `CsvSafe::row` (célula que começa com `=`, `+`, `-`, `@` vira texto).
- **Fila e notificação cifradas**: todo e-mail (`app/Mail`) e notificação (`app/Notifications`) que vai para a fila declara `ShouldBeEncrypted` (o conteúdo, que leva link de convite e título de consulta, não fica em texto puro em `jobs` nem em `failed_jobs`). `notifications.data` guarda os TEXTOS cifrados campo a campo (`SensitiveNotificationData::PROTECTED`: título, mensagem, nome da pessoa, aparelho) e os `*_id` à vista, porque a deduplicação consulta `whereJsonContains('data->...')`. **`User::notifications()` aponta para `App\Models\DatabaseNotification`**: notificação nova nunca grava texto sensível em campo fora da lista.
- **Segunda leva de colunas cifradas** (`Sensitive`, `SensitiveArray`; migração `*widen_more_sensitive_columns*`; `EncryptSensitiveData::COLUMNS`): telefone, agência e número de conta, notas, CPF/CNPJ do credor, nome do segurado, endereço e telefone de consulta, item de cuidado, textos do acompanhamento e as listas lidas por IA (`extraction_summary`, JSON guardado como texto cifrado). **Campo novo com dado pessoal: cast + coluna `TEXT` + entrada em `COLUMNS` + teste em `ExtendedEncryptionTest`.** Antes de cifrar, confira que nenhuma consulta filtra, ordena ou compara a coluna em SQL (não funciona em texto cifrado). Ficou de fora de propósito, por filtro em SQL: `policy_number` (casamento de apólice), `birthdate` (aviso de aniversário), nome de pessoa, de dívida e de instituição. `Sensitive` nunca mostra texto cifrado por outra chave: devolve `[ilegível]`, avisa o acompanhamento de erros, e o comando não cifra de novo por cima. Retenção: ao apagar o PDF de importação (90 dias), o `extraction_summary` vai junto.
- **Regra de acesso da rota vale também para a AÇÃO da tela** (`/livewire/update`; `Livewire::addPersistentMiddleware` em `AppServiceProvider::boot`, `LivewirePersistentMiddlewareTest`): `termos`, `dois-passos`, `assinatura`, `consentimento-saude` e `cuidado` são reaplicados contra a rota ORIGINAL da tela, e quem perdeu o acesso com a página aberta (consentimento revogado, termos novos, plano vencido, segundo passo desligado, acesso de cuidador encerrado) é redirecionado em vez de seguir agindo. **Middleware de acesso novo entra nessa lista**, senão só a abertura da página é conferida. Teste desse tipo é HTTP de ponta a ponta (`Livewire::test()` desliga os middlewares) e chama `app('livewire')->flushState()` entre as ações, porque o Livewire guarda "já apliquei as regras desta rota" dentro do processo.
- **Conta do formulário vem do navegador**: `DebtService::ownAccountId` confere que o `bank_account_id` é do perfil ativo (o escopo global faz o `findOrFail` dar 404 para conta alheia). Id de relação vindo de formulário sempre passa por `findOrFail` sob escopo.
- **Operação** (`DEPLOY.md`): o endereço do servidor não fica no repositório; o backup usa `~/.my.cnf`, é cifrado (`openssl`) e inclui `storage/app/private`; `.env` de produção leva `SESSION_ENCRYPT=true`, `LOG_*` e `CERNE_TWO_FACTOR_REQUIRED`. `APP_KEY` e a frase do backup ficam no cofre, fora do servidor e fora de pasta sincronizada.

### Navegação no celular (menu lateral)

Não há barra inferior: o celular tem um **menu lateral que desliza da esquerda** (componente `x-menu-celular`, chamado no fim de `components/layouts/app.blade.php`), aberto pelo botão de três linhas do cabeçalho (`data-abrir-menu`). Vale para as três áreas (cliente dentro do perfil, consultor e administrador), e é o mesmo layout da barra lateral do desktop: **as mesmas listas** (`$navSections`, `$secoesProfissional`, `$gavetaSecoes`), então item novo aparece nos dois. Testes: `MobileMenuTest`, `ProfessionalMobileNavTest`, `ProfessionalHeaderTest`, `AdminNavTest`, `ProfessionalNavTest`. Regras:

- **O estado é `menu`, no `x-data` do `<body>`**. Fecha tocando no fundo escuro, no X, com Esc, arrastando para a esquerda, ao escolher uma tela e se a janela virar larga (lg). Aberto, a página por baixo não rola (`overflow-hidden` no `<html>`). O fundo escuro fica FORA da gaveta, de propósito: assim cobre a tela toda e um toque nele fecha. Não existe abrir arrastando da borda: no Android o gesto da borda é o "voltar" do sistema.
- **O menu leva o que a barra inferior e o cabeçalho espalhavam**: grupos de telas, Minha conta, o tema e o Sair. Onde há menu lateral, o cabeçalho do celular fica só com o botão do menu, a marca, a ajuda e o sino (um cabeçalho com tema e Sair só existe quando NÃO há menu: sem perfil). Dentro do perfil o menu leva a cor do módulo (como a barra lateral do desktop); nas áreas do profissional e do admin é claro/escuro.
- **Profissional dentro do perfil de um cliente**: "Área do profissional", recolhida, com todas as telas dele em grupos (`data-menu-area-profissional`), e o atalho "Voltar para o painel" no alto. Na própria área do profissional esse atalho não aparece (seria um link para a mesma tela). O corretor só vê o que é dele.
- **Os grupos do menu recolhem** (um de cada vez abre sozinho: o que tem a tela de agora, ou o primeiro). O botão "voltar ao topo" (`data-voltar-topo`) aparece depois de rolar, logo acima do "+" (`bottom-[calc(5.25rem+env(safe-area-inset-bottom))]`), só no celular e some com o menu aberto.
- **O botão "+" (`x-quick-add`) mora no canto de baixo** (`bottom-[calc(1.25rem+env(safe-area-inset-bottom))]`) e some com o menu aberto (`x-show="! menu"`). `main` mantém `pb-24` só para o botão não cobrir o fim da página.
- **Nada passa da largura da tela no celular.** Um elemento mais largo que a tela (linha com nome + valor + dois botões sem quebrar, faixa de abas com rótulo longo) alarga a PÁGINA INTEIRA no Chrome do Android e a deixa deslocável para o lado. Linha de lista com vários blocos empilha (`flex-col ... sm:flex-row`, `min-w-0` + `truncate` no texto) e faixa de abas longa rola por dentro (`overflow-x-auto`), nunca o documento. Tabela larga vai dentro de `overflow-x-auto`. Para conferir uma tela: no celular emulado, `document.documentElement.scrollWidth` tem de ser igual a `innerWidth`.

### Site (raiz `/`) e painel

`cerne.app.br/` é **sempre o site** (vitrine), logado ou não; o login é `/entrar`. Quem está logado vê no site "Ir para o painel" no lugar de "Minha conta" / "Já tenho conta" (`marketing.blade.php`, `landing.blade.php`), e dentro do app há o link "Site do Cerne" (`data-site-do-cerne`) nas três barras laterais e no menu do celular. **Nunca volte a redirecionar a raiz para o painel**: o login e o aceite já levam ao `dashboard` por conta própria (`intended`), e o redirecionamento da raiz escondia o site de quem estava logado. Teste: `LandingPageTest`.

### Site público (`landing.blade.php`, `professionals.blade.php`)

O site foi revisado em 2026-11-19: o texto tinha parado na primeira fase do produto e as capturas eram de outubro. Regras para ele não envelhecer de novo:

- **Feature nova que o cliente ou o profissional percebe entra no site** (vitrine, "Recursos" ou lista do módulo) **no mesmo trabalho que a entrega**, com o texto escrito a partir do código, nunca da intenção. Não anuncie o que está desligado (o assistente `Pergunte ao Cerne` fica fora enquanto `CERNE_ASSISTANT_ENABLED` for falso) nem número que não confirmamos (ex.: quantidade de exercícios).
- **Capturas** (`public/images/marketing`) saem de `node scripts/capture-marketing-screenshots.cjs` (Chrome local, servidor em 127.0.0.1:8000, dados do `DevSeeder` e de demonstração; `--only=` e `--out=` para refazer ou revisar antes de trocar). **Mudou uma tela do app, refaça a captura dela.** Confira cada imagem antes de publicar: nada de aviso de "chave da API", tela vazia, saldo negativo ou o cartão de "primeira vez nesta tela" (o script já esconde esses dois últimos). Os Termos precisam estar aceitos no banco local, senão a captura sai na tela de aceite.
- **Tom**: sem travessão, sem "num", "numa" e "pra" (o `LandingPageTest::test_tom_de_voz_das_duas_paginas_publicas` barra nas duas páginas). Toda imagem referenciada tem de existir no disco (`test_toda_imagem_das_paginas_publicas_existe`).
- **A fonte do resumo de cada módulo** nos planos, no checkout e na assinatura é `PlatformModule::summary()`; o preço da pessoa acompanhada vem de `billing.care_seat_price`. Não copie esses valores para o texto da página.
- O layout público (`marketing.blade.php`) leva `description` (e as marcas de compartilhamento) por página: página nova passa o `description`.

### Menu lateral (desktop)

As três barras (cliente dentro do perfil, área do consultor e do administrador) ficam em `components/layouts/app.blade.php` e valem as mesmas regras (`SidebarMenuTest`):

- **Recolhível**: o botão `data-alternar-menu` (hambúrguer, no topo) troca a barra de 256 px por uma trilha de 72 px só com ícones. A preferência é do NAVEGADOR (`localStorage` `cerne.menu`), não da conta. A classe `menu-recolhido` mora na tag `<html>`; o `<head>` a aplica ANTES do primeiro desenho (senão a barra piscava larga e encolhia) e `resources/js/app.js` a reaplica a cada `livewire:navigated` (o `wire:navigate` refaz a tag `<html>` e levaria a classe embora, como já acontecia com o tema). O estilo é CSS puro no fim de `resources/css/app.css`, FORA de `@layer`, de propósito, para vencer o `w-64` da barra.
- **Item novo no menu**: o rótulo vai em `<span class="lateral-texto">` (é o que some quando recolhido) e o link leva `title="Nome"` (a dica de quem só vê o ícone). Título de seção leva `lateral-titulo` (vira uma linha fina que separa os grupos); bloco só de texto (aviso, nome e e-mail) leva `lateral-texto`; o seletor de tema leva `lateral-tema`. Mudou CSS: `npm run build` (assets versionados).
- **Cada área abre e fecha** (`<x-lateral-titulo>`, `data-secao` + `data-secao-itens`), nas três barras: a lista das FECHADAS fica no navegador (`cerne.menu.secoes`; tudo aberto por padrão). O `<head>` define `window.cerneSecoes` e aplica antes do primeiro desenho, por um `<style>` com uma regra por área fechada;
  `app.js` trata o clique e reaplica no `livewire:navigated`. A área da tela de agora (`data-ativa`, `$chaveSecaoAtiva`) aparece aberta mesmo que esteja fechada, SEM mudar a escolha guardada, e dá para fechá-la no título. Com a barra em trilha de ícones nada fica fechado e o título vira a linha divisória. Área nova no menu usa o mesmo componente e uma chave com o prefixo da barra (`perfil-`, `pro-`, `admin-`).
- **Finanças tem o que se olha todo dia no alto e os cadastros juntos no fim**, sob o subtítulo "Cadastros e regras" (`'cadastrosDe'` em `$navSections`): Contas & Cartões, Regras de categorização e Regra de orçamento. O índice é calculado DEPOIS de inserir Acompanhamento e Acesso da família (que empurram o resto para baixo).

### Painel, extrato da conta e componentes visuais (revisão de 2026-11-19, inspirada em apps de finanças)

Testes: `DashboardRedesignTest`, `AccountStatementTest`. Regras:

- **Componentes reutilizáveis** (`resources/views/components`): `<x-seletor-mes>` (‹ mês ›, a tela dona define `previousMonth`/`nextMonth`/`currentMonth`; no celular fica fixo sob o cabeçalho), `<x-icone-categoria>` (ícone redondo e colorido pelo NOME da categoria, sem coluna nova; sem palavra conhecida cai na inicial), `<x-barra-progresso>` (com o marcador "Hoje" só no mês corrente), `<x-anel-progresso>` (objetivos), `<x-variacao>`. Tela nova que lista categoria usa o ícone, não um círculo próprio.
- **O cartão "Regra do mês" do painel segue o mês escolhido** (`<livewire:budget.rule-summary :year :month>`, com `key` por mês): sem passar o mês, ele caía no mês de hoje e mostrava "receita de R$ 0,00" a quem olhava (ou importava) um mês passado. Teste: `BudgetRuleConsultantTest::test_o_cartao_do_painel_acompanha_o_mes_escolhido_e_nao_o_de_hoje`. Componente novo embutido numa tela com seletor de mês recebe o mês da tela.
- **Painel** (`Dashboard`, `DashboardService::overview`): mês escolhido por `?ano=&mes=` (o mês fora do intervalo é ajustado, nunca quebra). Variação contra o mês anterior (`variation`: base zero = sem percentual, nunca divide por zero; despesa que sobe é "ruim"), ranking de categorias, tabela de contas (inicial, saldo, previsto) e últimas despesas, **tudo em SQL e sob o escopo da pessoa** (o cache já leva a identidade de quem pergunta na chave). Só arrays no cache.
- **Extrato da conta** (`/contas/{conta}/extrato`, `AccountStatement`): o saldo de cada dia sai do saldo ATUAL desfazendo, de trás para frente, tudo o que veio depois (o último dia sempre bate com a conta, sem depender do saldo inicial digitado). Só entram lançamentos com `affects_balance`; compra no cartão só mexe quando a fatura é paga. **"Efetivar"** dá baixa pelo MESMO serviço da tela de origem (`FixedBillService::pay`, `RecurringIncomeService::receive`), só na conta aberta (outra conta dá 404) e nunca em valor variável (pede o valor em Contas fixas).
- **Cartões** (`AccountsIndex::cardUsed`): limite usado = soma das faturas em aberto do cartão, em SQL.

### Análises (gráficos e PDF por área)

Cada área tem uma tela "Análises" e um PDF próprio: Fluxo de caixa (`/fluxo-de-caixa/analises`, rosca por categoria com subcategorias ao clicar, colunas por mês, ritmo de gasto contra o mês anterior, destino de cada R$ 100 de receita), Dívidas (`/dividas/analises`, juros × amortização das próximas parcelas) e Investimentos (`/investimentos/analises`, concentração por instituição). Testes: `AnalyticsTest`. Regras:

- **Uma estrutura de relatório alimenta tela e PDF** (`App\Services\Analytics\{CashFlowAnalytics,DebtAnalytics,InvestmentAnalytics}::report`: `kpis`, `secoes` com `svg`, `legenda`, `tabela`, `nota`). Só a paleta muda (`ChartPalette::screen()` = variáveis CSS `--chart-*` do tema claro e escuro em `app.css`; `::pdf()` = hexadecimais). Gráfico novo entra como uma seção nessa estrutura, nunca como HTML solto na tela.
- **Gráficos são SVG próprio** (`App\Support\Charts\SvgCharts`, sem biblioteca), com `<title>` em cada marca (dica ao passar o mouse e texto para leitor de tela) e a tabela equivalente em "Ver em tabela". **Todo texto do banco passa por `esc()`**: o SVG é impresso sem escape na tela. O PDF lê o SVG como imagem (data URI) pela biblioteca do dompdf, que **não lê caminho com curvas `Q`**: barra arredondada é `<rect rx>`, nunca `<path>` com `Q`. Fundo de hover é `fill="none" pointer-events="all"`, nunca `transparent`.
- **Cor segue a categoria, não o ranking** (`CategoryColors`: cada nome prefere sempre a mesma cor; só vai à próxima livre se colidir no mesmo gráfico). Paleta de oito cores em ordem fixa; a nona nunca existe (o resto vira "Outras", cinza). Uma escala por gráfico, nunca eixo duplo.
- **Privacidade por agregado**: as consultas rodam pelos models (escopos de perfil e de privacidade do casal) e somam em SQL, então o privado do cônjuge não entra no total de quem não o enxerga. A categoria aberta na rosca e a dívida escolhida vêm do navegador e são resolvidas SOB o escopo (404 se não for visível). Corretor leva 403; cuidador e familiar não têm as rotas (fora das listas do `RestrictCareContext`).
- Os números de dívida vêm do cronograma do contrato (sem correção que o credor aplique por fora), e a tela diz isso. O Cerne mostra a concentração por instituição, mas não recomenda quanto manter em cada uma.

### Busca global e assistente de conversa

- **Busca** (`/busca`, `GlobalSearch`, lupa no cabeçalho do celular e na barra lateral, tecla `/` em qualquer tela; `GlobalSearchTest`): lançamentos, contas fixas, dívidas, objetivos, investimentos, apólices e documentos. **Toda consulta passa pelos escopos do model** (perfil, privacidade do casal, documento), então nunca mostra o que a tela de origem esconderia; o `LIKE` escapa `%` e `_`; no máximo 8 por grupo. **Campo cifrado (`Sensitive`) não é pesquisável** (nome do segurado, notas): a apólice se acha por seguradora, item e número. Corretor leva 403 e perfil de cuidado/cuidador não vê a lupa (a rota fica fora da lista do `RestrictCareContext`).
- **Assistente "Pergunte ao Cerne"** (`/pergunte`, `AskCerne`, `App\Services\Assistant\*`; `AssistantTest`): **desligado por padrão** (`CERNE_ASSISTANT_ENABLED`); ligar é decisão do dono (cada pergunta é chamada paga e leva dado financeiro à API; a Política de Privacidade precisa citar isso). As ferramentas (`AssistantTools`) são **só de leitura** e rodam sob o `ProfileContext` de quem perguntou, sem parâmetro de perfil: o privado do cônjuge não chega ao modelo. Ferramenta nova é decisão de privacidade (o teste trava a lista). Limite diário por pessoa (`RateLimiter`, conta a tentativa que falhou), teto de voltas (`max_steps`), conversa só na tela (nada gravado, histórico `#[Locked]`). O texto das ferramentas é dado de terceiros: o prompt manda tratá-lo como dado. Erro técnico nunca chega à tela. **Os testes usam um cliente de mentira (`AssistantClient`); a chamada real à API ainda não foi exercitada com chave de verdade.**

### Tutoriais das telas (botão "?" e cartão de primeira visita)

O conteúdo mora em `config/tutorials.php`, indexado pelo **nome da rota**, e `App\Support\Tutorials\TutorialCatalog` o lê. Regras que não se quebram:

- **Tela sem entrada no catálogo não ganha botão nem cartão**: nunca existe um "?" sem conteúdo por trás. O layout (`$temTutorial`) mostra o `<x-help-button>` nos quatro lugares do sino (barras laterais do cliente, do profissional e do admin, e o cabeçalho do celular) e põe `<livewire:tutorial.page-help>` no topo do conteúdo.
- **Tela nova importante = entrada nova no catálogo** (título, resumo de até 110 caracteres, de 3 a 6 passos, `tip` opcional). Só tela fixa: rota com parâmetro na URL (`debts.show`...) não entra. `TutorialCatalogTest` confere rota existente, de 3 a 6 passos, tom (sem travessão, sem "pra" ou "num") e resumo curto.
- **O que a pessoa viu é da CONTA, não do perfil** (`tutorial_progress`, uma linha por usuário e tela, índice único): o consultor que entra em 40 perfis vê o cartão uma vez por tela. `TutorialProgress` está em `EXEMPT` do `TenancyCoverageTest`. Abrir o tutorial grava `viewed`, dispensar o cartão grava `dismissed`; **abrir vale mais que dispensar** (nunca o contrário) e a gravação é `upsert` / `insertOrIgnore` por causa do índice único (duas abas). Apagar a conta apaga as linhas (cascata).
- **Quem está vendo como outra pessoa ("Entrar como", `session('impersonator_id')`) não grava nada** na conta dela, e não vê o cartão.
- `PageHelp` recebe o nome da rota na montagem (`#[Locked]`): numa ação do Livewire a requisição já é a do Livewire, e `request()->route()` não diria mais em que tela a pessoa está. Em Minha conta, `ResetTutorials` apaga só o progresso de quem pediu ("Mostrar os avisos de novo").
- Ainda **sem vídeo**: a entrada do catálogo é só texto. O espaço do vídeo (e a medição de quem viu e dispensou) entram depois; o progresso já guarda o suficiente para contar.

### Dicas e avisos "Ao salvar" nos formulários de cadastro

Auditoria dos 6 formulários mais usados (lançamento, conta fixa, conta e cartão, investimento, dívida, apólice) achou campos que a pessoa entendia errado e efeitos que ela não via antes de salvar. Regras:

- **Dica sob o campo** (`<p class="mt-1 text-xs text-slate-400">`, convenção de Formulários) para o que o campo REALMENTE faz, escrita a partir do código, não da intenção: "Recorrente" na receita só põe uma etiqueta (não repete nada), "Ocultar do meu cônjuge" vale para o MEMBRO escolhido (não para quem digita), conta bancária no lançamento mexe no saldo na hora, sem conta o "Pagar" da conta fixa só marca como paga. Texto de tela novo: sem travessão, sem "pra" nem "num".
- **Quadro "Ao salvar"** (`<x-form-consequence :lines="...">`) mostra o que vai acontecer, com os valores da própria pessoa. **O texto sai de `App\Support\Forms\FormConsequence`, que chama a MESMA conta que grava** (`CreditCard::billingPeriodFor` e `dueDateFor` para a fatura, `Money::split` para as parcelas, `FixedBill::occurrencesInMonth` para os vencimentos do mês): se a regra mudar lá, o aviso muda junto. Nunca reescreva a conta dentro do aviso.
- Só ao **cadastrar**: na edição o efeito depende do que já estava gravado (o aviso fica vazio, ou diz a partir de quando a mudança vale). Os campos que alimentam o aviso usam `wire:model.live` (`.live.blur` em número e valor, para não pedir ao servidor a cada tecla).
- **Mensagem de validação em português**: `required_if` cru sai como "quando recorrência for monthly". Dê `messages:` próprias ao campo e `attributes:` ao que for citado. Cada aviso novo tem teste que confere o texto **e o que é gravado** (`CashFlowConsequenceTest`, `FixedBillsConsequenceTest`).
- **Valor em dinheiro digitado como texto** (`Money::parse` ignora letra e devolveria 0,00 sem avisar): campo de valor valida com `regex` (só dígito, ponto, vírgula e "R$") e mensagem "Informe só números, como 1250,00." (`DebtsIndex::MONEY`, `DebtShow::pay`).
- **Erro de regra de negócio do serviço** (`InvalidArgumentException` ao cadastrar) volta como mensagem do FORMULÁRIO (`addError('form', ...)`, `data-form-error` acima do botão), nunca pendurado num campo que não tem a ver (era o "Nome" da dívida).
- **Pagar parcela de dívida**: a tela já vem com a conta do contrato marcada; **"Nenhuma" quer dizer nenhuma** (`semConta: true`: só a despesa, nenhum saldo muda). Quem chama `DebtService::pay` sem conta nem `semConta` cai na conta do contrato.
- Feito (cadastro, edição e revisão): Fluxo de caixa, Contas fixas, Conta e cartão, Apólice, Investimento (cadastro, comprar, vender, cotação, provento e desdobramento) e Dívida (financiamento, empréstimo, consórcio, dívida em aberto, pagar parcela, editar contrato), mais a **revisão da importação** de extrato e fatura ("Ao importar: ..." em `DocumentsIndex::importConsequence`, que conta cada linha pronta pelo mesmo caminho de decisão do `DocumentCommitService`). O cronograma do aviso de dívida chama `DebtScheduleCalculator`, a mesma conta que grava.
- **Edição também avisa, mas só o que é verdade na edição**: despesa e receita **desfazem o efeito antigo no saldo e aplicam o novo** (`FormConsequence::editedBalance`, mesma ordem de `CashFlowIndex::updateExpense/updateIncome`); compra de cartão **não troca de fatura ao mudar a data** (a fatura recalcula o total); despesa em fatura paga nem abre a edição (`editExpense`), por isso não há aviso para ela; conta fixa e receita recorrente dizem que ocultar vale já para os vencimentos mas não muda o que pagamentos antigos criaram; apólice diz que o dado acompanhado que mudar entra na linha do tempo; dívida diz o que vale para os próximos pagamentos e o que vale para a dívida inteira.
- **Dono e privacidade da dívida valem para a dívida inteira** (`DebtService::update`): mudar `member_id` ou `is_private` propaga para as parcelas e para as despesas dos pagamentos já feitos (as duas nasceram com a marca antiga; sem isto, ocultar a dívida depois deixava parcelas e pagamentos à vista do cônjuge). Conta fixa e receita recorrente NÃO propagam para os lançamentos já gerados (os vencimentos e ocorrências seguem o pai ao vivo, `ParentPrivacyScope`).
- **Objetivos e configuração também têm o quadro**: Objetivos (`GoalsIndex::goalConsequence`, monta um `Goal` sem gravar e usa `accumulated`/`progressPercentage`/`monthlyNeeded`, a mesma conta da lista), Regras de categorização (a regra vale nas próximas importações com confirmação na revisão; a contagem de lançamentos existentes é a mesma consulta da oferta de recategorizar, que nunca age sozinha), Minha conta (convite de cônjuge, cônjuge sem login, aniversário) e Preferências de renovação do profissional. "Como vai juntar" do objetivo é só informativo; "Quanto vou guardar por mês" (coluna `installment_amount`, que antes era o "Valor da parcela") alimenta a PREVISÃO (`Goal::forecast`, ver "Objetivos: previsão"). O aniversário avisa o PROFISSIONAL vinculado (`ImportantDatesService`), não a própria pessoa.
- **Erro de validação nunca fica mudo**: formulário em janela (`<x-modal>`) leva `<x-form-errors />` junto do botão de salvar, que lista TODAS as mensagens (já está em Contas fixas, receitas recorrentes, conta e cartão; **formulário novo ou ainda sem ele entra com o componente**). Sem isso, um erro num campo escondido ou fora da área visível deixava o "Salvar" parecendo morto: a requisição voltava 200, recusada, e nada indicava o porquê.
- **Campo vazio nunca vira 0**: propriedade do Livewire é string, `(int) ''` é 0, e o 0 gravado voltava na edição. Só se grava o que a regra usa e o resto vai NULO (`FixedBillsIndex::dueFields`: mensal usa o dia; semanal, o dia da semana, onde 0 é domingo e vale; anual, o dia e o mês), e a carga da edição só devolve o que a recorrência usa. Foi o que fez "Salvar alterações" não responder em conta fixa cadastrada pela tela (18 de 24 na produção tinham 0 em mês e dia da semana; migração `clean_zero_due_fields`). Teste: `FixedBillEditDueFieldsTest`.
- **Falta**: nada conhecido. Tela nova ou campo novo de cadastro, edição ou configuração entra com a dica e o quadro "Ao salvar" desde o primeiro dia (e com teste que confere o texto e o que é gravado).

### Objetivos: previsão com aporte mensal

`Goal::forecast()` e `Goal::forecastLine()` (a MESMA frase na lista de Objetivos e no aviso "Ao salvar", `GoalsIndex::goalConsequence`; teste `GoalForecastTest`). Regras:

- **A previsão sai do "Quanto vou guardar por mês"** (`installment_amount`, opcional em qualquer forma de juntar): meses = o que falta ÷ o aporte, **arredondado para cima em bcmath**; a data é hoje + esses meses (sem rendimento, a menos que o objetivo tenha um: ver "Objetivos: rendimento esperado"). Com data-alvo no futuro compara com os meses até ela (a mesma contagem de `monthlyNeeded`) e diz "antes da data-alvo" ou "N meses depois", com quanto aumentar por mês para chegar a tempo. Data-alvo que já passou só diz "depois da data-alvo". Passando de 600 meses vira o aviso "mais de 50 anos" em vez de uma data absurda.
- **Sem previsão** (`forecast()` nulo) quando não há aporte informado, o objetivo já foi alcançado ou é ligado a consórcio (aí o avanço é pelas parcelas pagas, não por dinheiro).
- Mudar o dono de uma dívida (ou o "oculto") **pede confirmação antes de gravar** quando há o que ela leva junto (`DebtShow::ownerChangeImpact`: parcelas, despesas dos pagamentos já feitos e simulações guardadas): o 1º "Salvar" só mostra a contagem (`editAwaitingOwnerConfirm`), o 2º ("Confirmar e salvar") grava; mexer no dono depois do pedido desfaz o pedido. Sem nada para levar junto, ou sem mudança de dono, grava direto (`DebtOwnerChangeConfirmTest`).

### Objetivos: histórico de aportes

`GoalContribution` (`goal_contributions`), `Goal::accumulated`, `GoalHistory` (janela aberta por "Aportes" na lista; evento `open-goal-history`). Regras:

- **O que o objetivo tem (sem ligação a investimento ou consórcio) = saldo inicial (`goals.current_amount`) + a SOMA dos lançamentos**, nunca abaixo de zero. Duas fontes separadas, nenhum número à mão para divergir: o formulário do objetivo continua editando só o saldo inicial. Objetivo ligado a investimento ou consórcio NÃO tem histórico (`Goal::acceptsContributions`): o avanço vem do saldo do investimento ou das parcelas pagas.
- **Aporte é valor positivo, retirada é negativo** (o tipo escolhido na tela decide o sinal). Retirada que deixaria o objetivo abaixo de zero é recusada, e na edição a conta ignora o próprio lançamento. Data não pode ser futura. Registrar, editar ou excluir muda o progresso, o quanto falta e a previsão (`forecast` usa `accumulated`).
- **Soma sempre em SQL, uma consulta para todos**: quem percorre vários objetivos usa `Goal::withContributionTotal()` (`withSum`, atributo `contributions_total`): lista, painel (`DashboardService::goalsSummary`) e tela da família já usam. Objetivo lido sem o escopo cai numa consulta por objetivo (funciona, mas não percorra uma lista assim). A linha do tempo agrupa por mês em SQL; o acumulado parte do saldo inicial.
- **Ritmo real** = média dos 3 últimos meses (contando o de hoje; mês sem lançamento vale zero) contra o planejado (`installment_amount`). É a base do aviso de objetivo atrasado (ver "Objetivos: objetivo atrasado"), que mede outra janela (meses fechados).
- **Privacidade e dono do objetivo valem para os lançamentos** (`member_id`/`is_private` copiados na criação e propagados em `GoalsIndex::save`, como parcelas e simulações de dívida). `GoalContribution` está na lista de permitidos da família (`VisibleToFamily`, travada em `FamilyFinanceAccessTest`) porque o progresso que o familiar já vê é essa soma. A observação (`note`) é cifrada (`Sensitive`, em `EncryptSensitiveData::COLUMNS`). O lançamento é sempre buscado DENTRO do objetivo aberto (`entry`): id de outro objetivo ou inventado dá 404. Teste: `GoalHistoryTest`.

### Objetivos: objetivo atrasado

`GoalPaceService` (ritmo real x "quanto vou guardar por mês"), faixa "Abaixo do planejado" na lista de Objetivos e o aviso `GoalBehindPace` (rotina `objetivos-atrasados`). Teste: `GoalPaceTest`. Regras:

- **Só mês FECHADO conta**: a janela são os até 3 últimos meses encerrados, e só a partir do mês SEGUINTE ao da criação do objetivo (o mês da criação é parcial). Com menos de 2 meses medidos é cedo demais e não se julga (`MIN_MONTHS`). O mês de hoje nunca entra: "guardou pouco" no dia 3 não quer dizer nada. (O "ritmo real" da janela de Aportes é outra conta, a dos 3 meses contando o de hoje: informa, não julga.)
- **Atrasado = guardou menos de 70% do planejado** na janela (`LATE_BELOW_PERCENT`, comparado em bcmath sem divisão): um mês fraco entre três não dispara. Retirada desconta; o total nunca fica abaixo de zero.
- **Só julga quem usa o histórico** (tem ao menos um lançamento em `goal_contributions`): quem nunca registrou aporte talvez guarde por fora, e avisar seria ruído. Também ficam de fora objetivo sem planejado informado, alcançado, não ativo e ligado a investimento ou consórcio (`acceptsContributions`).
- **Duas consultas para todos os objetivos** (`forGoals`: contagem de lançamentos e soma por mês, em SQL; sem os escopos, porque os objetivos já vêm autorizados de quem chama e o cron não tem perfil). A lista chama `forGoals($this->goals)`: nunca uma consulta por objetivo.
- **Aviso mensal, idempotente por índice único**: `engagement_reminders` com assunto = objetivo e tipo `behind_AAAA-MM` (`ReminderLedger::claim`); o agendador repetido não avisa em dobro e o mês seguinte lembra de novo enquanto o atraso durar. Destinatários como nas dívidas (`recipientsFor`): objetivo compartilhado avisa os dois do casal, **privado só o dono**. A notificação leva o texto pronto e o nome do objetivo, cifrado em `notifications.data` (`title` e `message` estão em `SensitiveNotificationData::PROTECTED`). Consultor e familiar que só acompanha **não** recebem (decisão: o aviso é de quem guarda; revisar se pedirem).
- A frase (`GoalPaceService::line`) diz a média guardada, o planejado e, havendo data-alvo no futuro, quanto guardar por mês para chegar a tempo; é a mesma da faixa e do aviso.

### Objetivos: aposentadoria (valor calculado)

Um objetivo pode ser a aposentadoria: o valor dele (`goals.estimated_value`) deixa de ser digitado e passa a ser CALCULADO pela regra (`goal_retirement_rules`, um por objetivo). Decisão do dono em 2026-12-17. `RetirementCalculator` (conta), `RetirementGoalService` (regra, custo médio, rotina), `SelicRateService` (taxa). Teste: `RetirementGoalTest`. Regras que não se quebram:

- **A conta** (bcmath): renda líquida desejada = custo de vida x (1 + % a mais); rendimento bruto = renda líquida ÷ (1 − (IR + margem)); **montante = bruto ÷ rendimento mensal**. Padrões: IR 15% e margem 10% (somam 25% retirados do rendimento, editáveis). Exemplo travado no teste: custo R$ 10.800, 30% a mais, 1,08% ao mês = renda líquida R$ 14.040, bruto R$ 18.720, montante **R$ 1.733.333,33**. Retenção de 100% ou mais, custo ou taxa zerados: não calcula (a tela diz por quê).
- **Custo de vida em três fontes** (`RetirementCostSource`): média do total gasto, média só dos essenciais (até 12 meses FECHADOS; o mês de hoje nunca entra; aporte em investimento e estorno não contam) ou valor informado. O "% a mais" pode ser zero (valor único).
- **Rendimento** (`RetirementRateSource`): a Selic de hoje ou uma taxa mensal informada. A Selic vem da **meta Selic do Banco Central** (série 432, % a.a.) pela rotina `selic` (03:02, `cerne:update-selic`), gravada em `selic_rates` (índice único por dia, `upsert`) e convertida em taxa **mensal composta** `(1 + a)^(1/12) − 1`, 4 casas (13,75% a.a. = 1,0794% a.m.). Resposta fora de 0,01% a 100% é descartada; se o Banco Central não responde vale a última taxa e o `cerne:check` avisa depois de 7 dias. A meta só muda nas reuniões do Copom, então o valor quase não oscila.
- **A média respeita a privacidade do casal (regra 2) e é igual para quem olha**: o valor do objetivo é lido pelo cônjuge, então a média usa só o que NÃO foi marcado como oculto. Só o objetivo privado de uma pessoa usa os lançamentos dela por inteiro. Objetivo de uma pessoa conta o que é dela e o da família (sem dono); o do casal conta tudo o que não está oculto. `GoalRetirementRule` herda a privacidade do objetivo (`ParentPrivacyScope('goal')`): o cônjuge não vê a regra de um objetivo privado.
- **O custo médio é uma FOTO** (`base_cost`, `base_cost_at`), refeita só com a pessoa na tela (`save` e `GoalsIndex::mount` → `refreshOpenGoals`, só dos objetivos que ela pode alterar). A rotina diária (`RetirementGoalService::refreshAll`) reaplica a taxa nova sobre a foto, sem contexto de perfil e sem ler lançamento; só mexe em objetivo ATIVO que usa a Selic (taxa informada não muda). Idempotente: rodar de novo com a mesma taxa não altera nada.
- **Na tela**: caixa "Este objetivo é a aposentadoria" no formulário, cartão "Regra de aposentadoria" (custo, % a mais, rendimento, IR, margem) e o quadro "Ao salvar" com o passo a passo (a MESMA conta que grava). Aposentadoria avança pelo saldo de investimentos ligados como qualquer objetivo, mas não se liga a consórcio. Desmarcar a caixa apaga a regra e o valor passa a ser o digitado. A lista mostra a renda líquida e o rendimento usado.
- **Data da aposentadoria e quanto guardar por mês** (decisões do dono em 2026-12-17): a data-alvo do objetivo é a data da aposentadoria e é **obrigatória e futura** só neste tipo de objetivo (nos outros segue opcional). O formulário mostra a idade nessa data (`GoalsIndex::ageAtRetirement`, pela data de nascimento da pessoa do objetivo, ou de quem está na tela no do casal) e, sem nascimento cadastrado, pede para preencher em Minha conta. Os investimentos que já fazem parte da aposentadoria são os **ligados ao objetivo** (a ligação de sempre; o saldo deles é o que já está guardado).
- **O aporte mensal** (`RetirementCalculator::monthlyContribution`, bcmath; usado por `Goal::monthlyNeeded` quando a regra está carregada): o que já está guardado e cada aporte rendem a **Selic cheia, sem os 25% da retirada** (a retirada só acontece depois), com juros sobre juros e sem retirar nada até a data; aporte no fim do mês, meses = `ceil(diffInMonths)`. Prestação que fecha `saldo x (1+i)^n + aporte x ((1+i)^n - 1) / i = montante`; saldo que, só rendendo, já chega lá dá aporte zero. Exemplo travado: montante R$ 1.733.333,33 em 120 meses a 1,08% = **R$ 7.119,65** por mês (R$ 4.138,15 com R$ 200 mil guardados). Objetivo comum usa a divisão simples, ou o rendimento esperado dele (ver "Objetivos: rendimento esperado"). **`monthlyNeeded` só usa o rendimento com `retirementRule` CARREGADA** (`with('retirementRule')`): quem percorre objetivos já carrega; sem a relação a conta cairia na divisão simples sem avisar. A previsão com "quanto vou guardar por mês" (`Goal::forecast`) não conta rendimento, então **não aparece na aposentadoria** (nem na lista, nem no "Ao salvar", nem na divisão da regra de orçamento).
- **Comparação com a regra de orçamento** (`RetirementFundingService::shortfalls`): o aporte necessário concorre com os outros objetivos pelo balde "Objetivos" (`GoalAllocationService`, por prioridade, a mesma divisão da tela da regra: `poolFrom` e `goalsForAllocation` são compartilhados). Se o que a regra reserva ao objetivo é menos que o necessário, o objetivo **é salvo mesmo assim** e a lista mostra a faixa vermelha "Ajuste necessário" (`data-retirement-shortfall`) com a frase do aviso e o link da regra. Sem regra de orçamento, sem o item "Objetivos" ou sem receita no mês, não há com o que comparar e não se avisa. Tudo é calculado sob o contexto de QUEM OLHA (receita, investimentos ligados e objetivos que dividem o balde dependem do que cada um enxerga).
- **Aviso a cada 7 dias** (rotina `aposentadoria-aporte`, 08:35, `RetirementFundingService::notifyShortfalls`, aviso `RetirementFundingGap`): vai a cada pessoa do perfil com login (objetivo privado só ao dono) e ao **consultor vinculado e ativo**, com o nome do cliente na frase. A conta de cada destinatário sai sob o contexto dele (membro, ou consultor que vê tudo; o contexto de antes é devolvido). A rotina confere todo dia, mas só avisa de novo depois de `REPEAT_DAYS` (7) do último aviso do mesmo objetivo àquela pessoa (livro `engagement_reminders`, assunto `retirement_goal` + objetivo, tipo `ret_AAMMDD`: o índice único impede avisar duas vezes no mesmo dia). **Ajustar a regra ou o objetivo encerra o aviso sozinho** (a conta deixa de dar falta). Cliente com dado estranho vai para o acompanhamento de erros e não derruba os outros.
- **Aviso de inflação**: com "renda a mais" em 0 o formulário, o "Ao salvar" e a lista dizem que gastar todo o rendimento faz o valor perder poder de compra e que será preciso usar o principal (`GoalsIndex::INFLATION_WARNING`). O Cerne não supõe uma inflação: o amortecedor é o "% a mais".
- **Fora do escopo por ora**: inflação como cálculo (o aviso acima é só texto), contribuição crescente com a renda e a data de aposentadoria por idade digitada (hoje se digita a data; a idade só é mostrada).

### Objetivos: ligados a investimentos

Um objetivo pode avançar pelo saldo de **vários** investimentos (`goal_investment`, `Goal::investments()`; antes era um só, em `goals.linked_investment_id`). Teste: `GoalInvestmentsTest`. Regras:

- **O que o objetivo tem = a SOMA dos `current_amount` dos investimentos ligados** (o saldo inteiro de cada um, sempre em reais; `Goal::accumulated`). Um mesmo investimento pode servir a mais de um objetivo, e o saldo inteiro conta em cada um (não há divisão do saldo; a divisão do aporte mensal entre objetivos é a da regra de orçamento, ver "Regra de orçamento").
- **A tabela de ligação não tem model**: o acesso é sempre pelo objetivo (que já respeita perfil e privacidade); a chave primária `(goal_id, investment_id)` impede ligação duplicada (regra 4) e as chaves estrangeiras com cascata levam a ligação junto quando o objetivo, o investimento ou a conta são apagados. A cópia de dados (`UserDataExporter`) exporta as ligações num arquivo próprio, só dos objetivos que a pessoa enxerga.
- **A coluna antiga `goals.linked_investment_id` não é mais lida nem escrita**: a migração copiou os vínculos para a tabela e a coluna ficou como está (voltar a versão anterior do código não perde vínculo). Um passo de limpeza futuro a remove.
- **Privacidade do casal**: `Goal::investments()` lê sob os escopos do investimento, então quem não enxerga um investimento (privado do cônjuge) não o soma, e o total não entrega o privado por subtração. Quem só precisa saber SE há ligação usa `hasInvestmentLinks()` (não depende do que a pessoa enxerga; objetivo ligado nunca aceita histórico de aportes por causa disso). **Editar o objetivo mexe só no que a pessoa enxerga** (`GoalsIndex::syncInvestments`): a ligação com um investimento escondido dela continua; só trocar para "dinheiro informado" ou "consórcio" desfaz todas.
- **Id de investimento vem do navegador** e é conferido: só vale o que a pessoa enxerga e que está na lista do formulário (ativo, ou já ligado a este objetivo, mesmo que depois encerrado). Id de outro perfil ou inventado é recusado ("Escolha só investimentos da lista.").
- **Quem percorre vários objetivos** usa `withInvestmentCount()` (contagem sem escopos) e `with('investments')`: uma consulta cada, nunca uma por objetivo (lista, painel, tela da família e `GoalPaceService`). Objetivo ligado a investimento fica de fora do aviso de objetivo atrasado.

### Objetivos: rendimento esperado (qualquer objetivo)

A conta da aposentadoria virou geral (decisão do dono em 2026-12-17, etapa 1): todo objetivo pode ter um rendimento esperado, e com ele o Cerne diz quanto guardar por mês até a data, em quanto tempo chega guardando um valor e, sem data nem aporte, alguns prazos. Colunas `goals.return_source` (`GoalReturnSource`: `none`, `manual`, `investment`; padrão `none`, como sempre foi) e `return_monthly_rate` (% ao mês, 4 casas). Teste: `GoalExpectedReturnTest`. Regras que não se quebram:

- **`Goal::expectedReturn()` é a fonte única**: `monthlyNeeded`, `forecast`, `scenarios` e `maturityHint` leem dela (a aposentadoria tem a regra própria, com a Selic, e consórcio avança por parcela: os dois ficam de fora e gravam `none`). A taxa é sempre **estimativa e bruta** (antes do imposto de renda): a tela e o "Ao salvar" dizem isso e dizem DE ONDE vem a taxa ("informado por você", "do investimento X (13,5% ao ano)", "média dos N investimentos, pelo saldo de cada um").
- **Taxa informada**: entre 0,01% e 5% ao mês (mais que isso é erro de digitação).
- **Taxa do investimento ligado** (`App\Support\Investments\InvestmentRateParser`, lê o TEXTO LIVRE de `investment_records.return_rate`): só vale o que se lê sem ambiguidade, **prefixada** ("13,5% a.a.", "0,95% a.m." vira o equivalente anual composto, número solto só acima de 3, que é ao ano). **CDI ("CDI 108%", "CDI + 2%") e IPCA ("IPCA + 6,2%") viram taxa pelas séries do Banco Central (ver as etapas 2 e 3 abaixo)**. Quando o Cerne não consegue ler (texto estranho, CDI ou IPCA ainda não guardado, fundo sem histórico), `expectedReturn()` devolve `rate` nulo e `problem` ("Em CDB X, o Cerne ainda não tem o CDI de hoje... Informe uma taxa ao mês"), e a conta segue só com o que a pessoa guarda: **nunca se chuta uma taxa**. Com vários investimentos, média ponderada pelo saldo; basta UM não lido para não usar nenhum. Só entram os investimentos que a pessoa enxerga (a relação lê sob o escopo do investimento, como o total acumulado): o oculto do cônjuge nunca aparece na média nem no texto (`test_investimento_escondido_do_conjuge_nao_entra_na_taxa`).
- **A conta** (`RetirementCalculator`, bcmath): `monthlyContribution` (prestação, juros sobre juros, aporte no fim do mês) para "quanto guardar até a data" e `monthsToReach` (mês a mês, no máximo 600 voltas; `TOO_LONG_MONTHS` = mais de 50 anos) para "em quanto tempo chego". As duas fecham uma com a outra. A divisão simples sem rendimento **trunca os centavos** (como sempre foi).
- **Sem data e sem "quanto vou guardar por mês"** (`Goal::scenarios`): a lista e o "Ao salvar" mostram quanto guardar por mês em 2, 3, 5 e 10 anos (`GoalsIndex::scenarioText`). Com **um único investimento ligado que vence no futuro** (`Goal::maturityHint`) a tela sugere o prazo até o vencimento; só sugere, nunca grava a data, e com mais de um vencimento não sugere.
- A previsão simples (`forecast`) deixou de dizer "não conta rendimento": sem rendimento escolhido segue igual, com ele a frase diz "e rendendo X% ao mês, ...".
- **CDI e IPCA (etapa 2, feita em 2026-12-17)** (`MarketIndexService`, tabelas `cdi_rates` e `ipca_rates`, rotina `indices-de-mercado` 03:04, `cerne:update-indexes`; Banco Central, séries 12 e 433, abertas e sem chave; índice único por data e por mês). O CDI anual é o diário composto em 252 dias úteis; resposta fora de 0,001% a 0,5% ao dia (CDI) ou -2% a 5% ao mês (IPCA) é descartada. **"CDI 108%" = 108% do CDI de hoje; "CDI + 2%" = (1 + CDI) x (1 + 2%) - 1; "IPCA + 6%" = (1 + IPCA estimado) x (1 + 6%) - 1.** **O IPCA futuro não existe: a estimativa é a média composta mensal desde o MÊS DE INÍCIO do investimento (`purchase_date`) até o último mês divulgado**, levada a 12 meses; com menos de 6 meses de história, ou sem data de compra, usa os últimos 12 meses (`fallback`, e o texto diz "média dos últimos 12 meses"). O texto sempre diz qual IPCA e qual CDI foram usados. Sem CDI ou IPCA guardado, o motivo aparece e a conta segue sem rendimento. `cerne:check` avisa (CDI com mais de 7 dias, IPCA com mais de 75).
- **Fundo pelo histórico da CVM (etapa 3, feita em 2026-12-17)** (`investment_records.fund_cnpj`, 14 dígitos, só em `Fundo` e `FundoInfra`, digitado no cadastro e validado com `CpfCnpj`; `FundQuoteService`, `FundPerformanceService`, `InvestmentReturnResolver`, tabela `fund_quotes`, job `SyncFundQuotesJob`, rotina `cotas-de-fundos` 04:40, `cerne:update-fund-quotes [--cnpj=]`). Fonte: dados abertos da CVM, `inf_diario_fi_AAAAMM.zip` (cota diária de TODOS os fundos, ~10 MB zip e ~50 MB de CSV por mês, colunas lidas pelo cabeçalho, `CNPJ_FUNDO_CLASSE` ou `CNPJ_FUNDO`): o arquivo é lido em FLUXO (nunca inteiro na memória), filtrado pelos CNPJs cadastrados, e só a última cota de cada mês é guardada (`fund_quotes`, índice único por CNPJ, subclasse, ano e mês: refazer não duplica). Cadastrar o fundo dispara o job (13 meses, completo); a rotina diária refaz o mês atual e o anterior e só preenche buracos entre a primeira e a última cota guardadas, para um CNPJ que a CVM não conhece não custar 13 downloads por dia; `prune` apaga cota de mais de 24 meses e de CNPJ que nenhum investimento usa.
  **Os três cenários** (`FundPerformanceService::analyze`): retorno mensal pelas cotas dos últimos 12 meses FECHADOS (o mês de hoje nunca entra; só meses seguidos, um buraco não junta dois meses num retorno), **central = mediana, conservador = primeiro quartil, otimista = terceiro quartil**, no mínimo 6 retornos (`MIN_RETURNS`; com menos o texto diz quantos meses a CVM tem). Fundo com subclasses usa a série com mais meses. O conservador nunca é negativo na projeção (vira "sem rendimento"). É o que o fundo rendeu, líquido da taxa de administração e antes do imposto: **a tela sempre diz "pelo que o fundo vem rendendo", nunca promete**. `Goal::returnScenarios` mostra, com "quanto vou guardar por mês", em que mês chega em cada cenário e, com data-alvo, quanto guardar por mês em cada um (`GoalsIndex::returnScenarioLine`, a mesma frase na lista e no "Ao salvar"). Taxa contratada fixa não tem cenários.
  **Ordem no `InvestmentReturnResolver`: histórico do fundo (se há CNPJ e histórico suficiente), depois a taxa contratada digitada.** Várias origens: média ponderada pelo saldo, e basta um investimento sem leitura para não usar nenhum.
- **O CNPJ do fundo vem só do que a pessoa digita** (e do pacote de carga da corretora, se trouxer). O PDF "Extrato de investimentos" hoje só é lido pela IA e NÃO vira investimento no app, então não há de onde tirar o CNPJ por lá; se esse caminho for criado, acrescentar `cnpj` ao esquema (`DocumentSchemas::investmentStatement`) e gravar em `fund_cnpj`.
- **NUNCA buscar fundo no maisretorno.com**: os Termos de Uso (itens 11.3 e 11.3.1) proíbem a extração automatizada, com multa de R$ 250.000, e o site bloqueia por WAF; só entraria por licença paga deles. `CdiRate`, `IpcaRate` e `FundQuote` são dado público sem dono (`EXEMPT` do `TenancyCoverageTest`); nada do usuário sai do Cerne nessas buscas (só baixamos arquivos públicos), então a Política de Privacidade não muda.

### Regra de orçamento (essencial, supérfluo e investimentos)

A pessoa (ou o consultor) define quanto da RECEITA do mês vai para cada área e, dentro de investimentos, para cada grupo e item; o Cerne mostra o quanto deveria ir e o quanto foi. Telas: `/regra` (`BudgetRuleIndex`), cartão `RuleSummary` no painel e no fluxo de caixa, `/modelos-de-regra` e `/carteira/regra` (consultor). Testes: `BudgetRuleServiceTest`, `BudgetRuleIndexTest`, `BudgetRuleConsultantTest`, `BudgetGapNotifierTest`, `GoalAllocationServiceTest`. Regras que não se quebram:

- **A regra é uma árvore em JSON** (`budget_rules.structure`, `BudgetStructure`): áreas (`essential`, `discretionary`, `investment`, somam 100) e, só dentro de investimentos, grupos (somam 100) com itens. Item é `percent` (parte do que SOBRA no grupo), `goals` (como `percent`, e é o balde que a divisão entre objetivos reparte; só um por regra) ou `fixed` (compromisso com valor real). **Os itens apontam categorias de investimento por NOME, não por id**: o modelo do consultor serve a qualquer perfil e as categorias padrão têm o mesmo nome em todos. Cada categoria só pode estar em UM item (senão o realizado contaria duas vezes). Os terços são `33.3333` (até 4 casas) para a divisão fechar exata; a soma tem tolerância de 0,05.
- **Uma regra por perfil, versionada por mês de início** (`budget_rules(profile_id, effective_year, effective_month)` único): a regra de um mês é a mais recente com início até ele (`BudgetRule::validFor`), então mudar os percentuais vale daqui para frente e NÃO reescreve os meses passados. Salvar o mesmo mês atualiza a mesma linha (`BudgetRuleService::save`, que trata a corrida entre duas abas pelo índice único).
- **Receita do mês = o que entrou (lançamentos de receita) + o previsto nas receitas recorrentes** (ocorrência pendente ou atrasada do mês, de receita ativa; semanal conta cada ocorrência). Receita recebida vira lançamento e sai de "prevista", então o caminho do Cerne nunca conta duas vezes; receita recorrente que a pessoa também lançou à mão sem marcar a ocorrência como recebida CONTA em dobro (o Cerne não tem como saber).
- **O realizado vem do fluxo de caixa**: despesa com necessidade `investment`, somada por categoria em SQL (`BudgetRuleService::realized`). Aporte = despesa de investimento. **Transferência entre as próprias contas (corrente para a corretora) NÃO é aporte**: só a compra do ativo, lançada na conta de investimento, é. Se alguém lança a transferência E a compra como investimento, o mesmo valor aparece duas vezes: o relatório avisa (`double_count`: mesmo valor, contas diferentes, uma delas `investment_account`, até 5 dias de diferença) e nunca soma nem apaga sozinho. Categoria de investimento lançada mas sem item na regra aparece em "sem destino" (`unmapped`), para nada sumir.
- **Compromisso fixo sai do grupo ANTES de ele ser dividido**, com o valor CADASTRADO (`committed`): `life_insurance` (apólices de vida ativas, custo mensal; a anual entra em 1/12), `consortium` (parcelas do mês de consórcio ativo AINDA NÃO contemplado; depois da contemplação a parcela vira despesa comum e sai daqui) e `fixed_bills` (contas fixas de investimento nas categorias do item, vezes quantas vezes vencem no mês). O que foi LANÇADO confere depois (`validation`: `paid`, `partial`, `pending`, `unregistered`). Compromisso maior que o balde não deixa o resto negativo: o resto vai a zero e a tela avisa (`over_commitment`).
- **Dois sentidos**: essencial e supérfluo têm LIMITE (passar é ruim, `over`); investimentos têm META (ficar abaixo é ruim, `missing`). A divisão dos centavos fecha sempre (`splitWeighted`: a diferença fica no último), em bcmath.
- **Privacidade do casal**: a regra é do perfil, mas os NÚMEROS são os que quem olha enxerga (receita e gastos sob o `ProfileContext`); o consultor vinculado enxerga tudo. `BudgetRule` não está na lista de permitidos da família (`VisibleToFamily`): quem só acompanha não vê a regra. O aviso mensal é calculado sob o contexto de CADA membro, então o privado de um não aparece no número do outro; consultor não recebe.
- **Modelo do consultor** (`BudgetRuleTemplate`, sem perfil, escopo por `consultant_id`, em `EXEMPT` do `TenancyCoverageTest`): aplicar a clientes COPIA a estrutura para a regra do cliente a partir de um mês; mudar o modelo depois não altera quem já recebeu. O id do cliente vem do navegador e é cruzado com `ConsultantClient::activeProfileIds` (só vínculo ativo do próprio consultor). Dentro do perfil de um cliente, o consultor também carrega um modelo no editor (`useTemplate`) e salva a regra dele.
- **Carteira do consultor** (`BudgetPortfolioService`): para cada cliente ativo, monta o `ProfileContext` com `asConsultant: true`, calcula o mesmo relatório e solta o contexto (restaurando o que havia antes). Cliente com dado que quebra o cálculo aparece sinalizado e o erro vai para o acompanhamento de erros (`report`), sem derrubar a tela.
- **Aviso mensal** (`BudgetGapNotifier`, rotina `regra-de-orcamento`): a partir do dia 20, uma vez por pessoa por mês, só com receita no mês e a meta de investimento ainda não batida; idempotente por `ReminderLedger` (`budget_rule` + perfil + `gap_AAAA-MM`). O teste executa o fechamento de `routes/console.php` de ponta a ponta (um nome de classe errado ali já derrubou outra rotina por dias sem teste ver).
- **Divisão do balde de objetivos** (`GoalAllocationService`): o item `goals` recebe o que sobra do grupo depois do consórcio; o serviço reparte entre os objetivos da pessoa. `priority`: do mais prioritário ao menos, cada um recebe o necessário por mês (`Goal::monthlyNeeded`) até o dinheiro acabar; `proportional`: pela proporção do necessário, sem passar dele. A sobra vai por igual para os objetivos SEM data-alvo (os centavos no último); sem eles, fica como sobra. Alcançado, conquistado e ligado a consórcio (parcela fixa) ficam de fora. **Só sugere**: "Aplicar nos objetivos" refaz a conta no servidor (nunca lê valor do navegador) e grava em `installment_amount` o que a pessoa pode editar (`apply`), com o quadro "Ao salvar".
- **Editor** (`EditsBudgetStructure` + `partials/editor`): o rascunho (`$draft`) é a estrutura em edição, limites de 8 grupos e 10 itens, erros de validação AO VIVO no quadro (o botão salvar só grava com regra válida) e prévia "Ao salvar" com a receita do mês. Modelos prontos em `BudgetStructure::presets` (Cerne 50/20/30 e Clássico 50/30/20, ambos com os três terços).

### Check-ups, acompanhamentos e programa de atividades (Saúde)

Três peças: rotina preventiva (`HealthRoutine`, `/saude/check-ups`), acompanhamento de um problema (`HealthFollowup`, `/saude/acompanhamentos`, com `HealthFollowupNote`, `HealthExamRequest` e a ligação
`health_followup_appointment`) e o programa de atividades dele (`HealthActivity`, `HealthActivityExercise`, `HealthActivitySession`; componente `HealthProgramPanel`). Teste: `HealthFollowupsTest`. Regras:

- **Mesma visibilidade da Agenda de Saúde** (decisão do dono em 2026-11-26): `IsCoupleHealthData` nos sete models (casal e quem acompanha a pessoa; consultor e corretor nunca), inclusive o programa, os exercícios, as presenças
  e a dor. Vale também dentro da pessoa acompanhada (as quatro rotas estão no `RestrictCareContext` e no grupo `consentimento-saude`). A tabela de ligação e o envio de arquivo não passam pela trava de escrita do model:
  `HealthFollowupService::assertCanWrite` barra quem só lê.
- **Nada de uma pessoa se liga à outra**, e todo id vindo do navegador é resolvido sob o escopo e dentro da pessoa ou do acompanhamento aberto (na Agenda, a conferência é ANTES de gravar a consulta).
- **Um compromisso pode estar num check-up E num acompanhamento** (`health_appointments.routine_id` + pivô). Excluir rotina ou acompanhamento não apaga consulta nem documento.
- **Próxima data do check-up** = o mais recente entre a "última vez" informada à mão e a última consulta REALIZADA ligada, mais o intervalo; gravada em `next_due_on` e refeita pelos eventos do `HealthAppointment`.
  O aviso (`rotinas-saude`, 03:37) sai 60 dias antes e no dia, não sai se já há compromisso futuro ligado, e tem o público do lembrete de consulta da Agenda. O histórico por ciclo mostra feito, em andamento, em aberto ou não registrado.
- **Pedido de exame** (`HealthExamRequest`) não está na Agenda até alguém marcar: ver "Pedidos de exame, resultados e leitura do laudo".
- **Documento ligado continua nos Documentos** com a visibilidade dele: ligar não abre nada a ninguém.
- **O Cerne não escolhe exercício para um problema de saúde**: os exercícios são digitados à mão, a partir do que o profissional orientou. Presença exige nota de dor (0 a 10); falta não tem nota. Os gráficos (sessões e dor média por semana, separados) somam todas as atividades, em SQL.
- **Ligação com a Academia** é opcional e só com fase da própria pessoa: terminar um treino dela grava a presença uma vez (índice único `health_activity_sessions(activity_id, gym_session_id)`) e leva à tela para informar a dor.
  Cargas, séries e histórico da Academia continuam só do dono (o cônjuge vê o programa, não a fase).
- **PDF "para o médico"** (`HealthFollowupPdfController`): só o que quem pede enxerga, mais a Ficha de Saúde; o nome do arquivo não leva o nome do problema.
- Textos cifrados (lista em `EncryptSensitiveData::COLUMNS`).

### Pedidos de exame, resultados e leitura do laudo (Saúde)

Telas em `/saude/exames` (`App\Livewire\Health\Exams`), serviços `HealthExamService`, `HealthExamResultService`, `HealthExamReadingService`. Teste: `HealthExamsTest`. Decisões do dono em 2026-11-26. Regras:

- **O pedido tem uma lista** (`HealthExamItem`): cada item tem detalhe, data e resultado próprios. Vários itens podem ir para o MESMO compromisso (`appointment_id` não é único); compromisso cancelado, não realizado ou apagado
  devolve os itens para "falta agendar". A situação é calculada (`HealthExamItem::status`, escopo `pending`), nunca gravada. `health_exam_requests.appointment_id` ficou da versão de um exame só e não é mais lido (a migração copiou cada pedido antigo para um item).
- **Um pedido por área** (decisão do dono em 2026-11-26, depois de ver tudo cair em "Exames de sangue"): a área é de CADA exame (a do catálogo; para o digitado, a da aba ou a que a pessoa escolher), a aba aberta nunca decide a área do pedido, e salvar usa `HealthExamService::createByArea` (médico, data, check-up e acompanhamento em comum; nome e observações por área).
  Pedido misturado de antes tem "Separar por área" (`splitPreview`/`splitByArea`, com prévia): datas e resultados ficam; o laudo vai junto quando todos os exames dele foram para o pedido novo.
- **O Cerne não sugere exame**: nada vem marcado. A lista é código (`ExamCatalog`), com os nomes alternativos e os marcadores; o que a pessoa digitou volta a aparecer porque sai dos itens antigos (nomes cifrados, filtro em PHP).
- **Resultado** é um `HealthExamReport`: de valores (`HealthExamValue`) ou de conclusão (copiada como está no laudo). A comparação junta o mesmo marcador entre laboratórios por `ExamCatalog::markerKey` (nome INTEIRO normalizado, nunca pedaço); é montada em PHP porque tudo é cifrado.
- **Destaque conservador** (`ReferenceRange`): só quando a referência IMPRESSA NAQUELE laudo é uma faixa simples ("70 a 99", "menor que 130"). Várias faixas, texto ou valor não numérico: sem destaque. O Cerne nunca interpreta nem diagnostica. Unidade diferente fica fora do gráfico, com o motivo.
- **Leitura por IA (regra 5)**: o PDF vai para a pasta de importação, a leitura grava só em `health_exam_readings.summary` (cifrado) e NADA vira resultado antes da pessoa salvar a revisão. Salvar adota o PDF nos Documentos (`DocumentService::adopt`, exame de saúde da pessoa, ligado ao acompanhamento do pedido) e apaga o da importação;
  descartar apaga; nunca revisado sai em 90 dias (`DataRetentionService`). Teto por perfil e por dia (`cerne.ai.exam_reads_per_day`, falha e descarte contam). A instrução manda tratar o documento como dado e não copiar dados que identificam o paciente. A tela avisa, antes do envio, que o arquivo vai à Anthropic.
  Sem `ANTHROPIC_API_KEY` o envio é recusado (digita-se à mão). Falha na leitura deixa digitar, e o PDF vai junto ao salvar. Mensagem técnica fica no acompanhamento de erros.
- **Mesma visibilidade da Agenda** (`IsCoupleHealthData` nos quatro models novos), inclusive pessoa acompanhada (rotas no `RestrictCareContext`). O arquivo não passa pela trava do model: `HealthExamReadingService::request/confirm` barram quem só lê ANTES de gravar.

### Quando sai o resultado do exame (Saúde)

`HealthExamForecastService`, painel único `partials/exam-forecast` com o trait `EditsExamForecast` (Agenda e pedido). Teste: `HealthExamForecastTest`. Decisões do dono em 2026-12-01. Regras:

- **Só se pergunta depois de confirmado**: compromisso do tipo exame, "Realizada" (pela Agenda ou pelo próprio pedido, `HealthExamShow::confirmDone`). Consulta não pergunta. Desfazer ou marcar outra situação apaga a previsão; marcar data de novo também.
- **A data é de cada exame do pedido** (`health_exam_items.result_expected_on` / `result_ready`); no exame marcado direto na Agenda, **sem pedido**, é do compromisso, que aponta o resultado guardado (`result_report_id`; sem isso esperaria para sempre).
  O envio do PDF e a digitação abertos pela Agenda levam o compromisso (`health_exam_readings.appointment_id`); ele só fica resolvido quando a pessoa **salva a revisão** (regra 5).
- "Algum exame não foi feito?" só na primeira resposta: o marcado sai do compromisso e volta a "falta agendar". Todos de fora é recusado (é "Não foi realizada").
- A situação por extenso e o "já dá para guardar" são calculados (`App\Support\Health\ExamForecast`), nunca gravados.
- **O aviso sai só no dia previsto** (data de hoje ou passada informada na tela não gera aviso, e a tela diz isso), para quem recebe o lembrete das consultas da pessoa, uma vez por compromisso e data.
- No pedido, "Selecionar todos" marca só o que espera data.
- **"Já guardei o resultado"** (`LinksStoredResult`, só no exame **sem pedido**): a pessoa escolhe o resultado salvo (os de data mais próxima primeiro, **nada vem escolhido**; o mesmo laudo pode valer para dois compromissos) ou só para de esperar (`result_closed`). Nada é criado nem copiado, e "Voltar a esperar o resultado" desfaz. Desfazer a confirmação apaga também essa escolha.

### Laudos antigos (subir exames de anos anteriores em lote)

Tela `/saude/exames/laudos-antigos` (`HealthExamHistory`, rota `health.exams.history`, botão "Laudos antigos" em Exames). Teste: `HealthExamHistoryTest`. Decisões do dono em 2026-12-03. Regras:

- **Mesmo caminho do laudo de sempre, só em lote** (regra 5): cada arquivo vira uma `HealthExamReading` (leitura por IA), a pessoa confere, e só ao salvar nasce o laudo e o arquivo vai para os Documentos. **Nada vira resultado sem a conferência.** A data do exame vem do laudo (`performed_on`), não do dia do envio, então o resultado entra na comparação na data certa. Sem pedido nem consulta (`request_id` nulo).
- **PDF ou foto** (`HealthExamReadingService::EXTENSIONS`/`MIME_TYPES`: pdf, jpg, png, webp; HEIC não). A foto vai à API como bloco `image`; acima de 4,5 MB é **reduzida só para a leitura** (`shrink`, GD, fundo branco, JPEG) e o original é o que vai para Documentos (`DocumentService::adopt` aceita o tipo; extensão e `mime_type` seguem o arquivo). Sem GD ou sem conseguir reduzir, a leitura falha com orientação. **A Política de Privacidade ainda diz "PDF"** (a foto vai ao mesmo operador, para o mesmo fim): ajustar o texto exige subir `terms_version`, decisão do dono para a próxima revisão.
- **Limite de 40 leituras por dia por perfil** (`cerne.ai.exam_reads_per_day`, padrão 40; antes 10). A fila inteira conta nele: o que passa do limite fica na fila da tela (o componente só envia os que cabem) para enviar depois.
- **Arquivo repetido não é lido de novo**: `health_exam_readings.file_hash` (sha256, índice com `member_id`) vale para o envio em lote e para o avulso (`alreadySent`); a linha da leitura fica depois de salva ou descartada, então o aviso vale sempre. Na conferência, `similarReport` avisa (só avisa) quando já há laudo da mesma data com os mesmos resultados (ou o mesmo exame de conclusão).
- **Conferir um por um** (`?fila=1` na conferência): "Salvar e conferir o próximo", "Deixar para depois", e, acabando, volta ao histórico. Fora da fila, salvar leva aonde sempre levou. **"Guardar só o arquivo nos Documentos"** (`keepFileOnly`): o arquivo vai para Documentos (exame de saúde da pessoa, título pelo exame lido e a data), nenhum resultado é criado, `report_id` fica nulo e a linha da leitura fica (o teto diário conta nela).
- **Pasta nos Documentos na conferência** (decisão do dono em 2026-12-03): com arquivo para guardar e com pastas criadas, a conferência mostra "Pasta nos Documentos (opcional)" (`folderId`, árvore de `DocumentFolderService::flatTree`, escolha vale para "Salvar" e para "Guardar só o arquivo"; `HealthExamReadingService::confirm/keepFileOnly` passam `folder_id` ao `adopt`). Sem pastas, o campo nem aparece; sem escolha, raiz. **A pasta vem do navegador**: a regra `folderRule` recusa a que não exista NESTE perfil (o escopo do model confere) e `DocumentService::pastaDoPerfil` é a segunda trava. O cuidador não enxerga pastas (estrutura do dono), então nunca recebe o campo. Na fila de laudos antigos a escolha acompanha o próximo laudo (`?pasta=`), para quem sobe dezenas não escolher de novo. O quadro "Ao salvar" diz o caminho da pasta.
- **Botão de enviar: `wire:loading.attr="disabled"` NUNCA junto com `@disabled`** (achado no navegador em 2026-12-03; teste de componente não roda JavaScript e não pega): o Livewire restaura o estado de antes do upload e o botão ficava preso fechado depois de o arquivo chegar, inclusive no envio avulso publicado um dia antes. O "fechado" vem só do servidor; o "enviando" é `wire:loading.class`. `HealthExamHistoryTest` trava o texto das duas telas.
- **Corrigir um laudo já guardado** (decisão do dono em 2026-12-03, depois de achar valor errado em laudo antigo; antes só existia "Excluir resultado", e só dentro de um pedido): rota `health.exams.report.edit` (`/saude/exames/resultado/{laudo}/editar`, no `RestrictCareContext`), que reaproveita o `HealthExamResultForm` com `laudo` (`reportId` travado). `HealthExamResultService::update` faz a MESMA conferência do `save` (`normalize`: tipo, data que não é futura, ao menos um resultado ou exame e conclusão) e **refaz os valores por inteiro**, um a um (a trava de escrita do model vale); a pessoa, o pedido, os exames que ele resolveu e o arquivo nos Documentos **não mudam** (nada se copia nem se apaga de Documentos). Pode trocar o tipo (valores x conclusão) e a tela avisa o que sai. O id do laudo vem do endereço: o escopo do model dá 404 para laudo de quem a pessoa não enxerga, e `canWriteFor` barra quem só lê. "Excluir resultado" também sai daqui (`deleteReport`: o arquivo continua nos Documentos). Entradas: botão "Editar" em cada laudo do histórico, "Editar resultado" no pedido e "Editar" nas conclusões da comparação (a comparação por valores só aponta para o histórico). O "Ao salvar" é `FormConsequence::examResultEdit`.
- **Histórico por ano** na mesma tela, com filtro por área. **A área não é gravada**: sai do catálogo (`ExamCatalog::categoryOf`) pelo nome do exame (laudo de conclusão) ou pelo primeiro resultado que o catálogo conhece (`HealthExamHistory::areaOf`); o que não casa é "Outros". A evolução de cada marcador continua em "Comparar resultados" (a tela não repete o gráfico). Rota dentro de `RestrictCareContext` e do grupo de saúde, como as outras de exame; escrita só de quem pode gravar (`canWriteFor`).
### Botões de ação (`<x-acao>`)

Padrão aprovado pelo dono em 2026-12-01 ("estilo B no rodapé do cartão"), no app inteiro. Teste: `ActionButtonsTest`. Regras:

- **Ação sobre um item é `<x-acao>`** (contorno neutro; a cor do sentido aparece ao passar o mouse, no toque, no foco e em `aria-pressed`), nunca texto solto. `tipo`: `editar` (azul; na Saúde, roxo, por `data-modulo` no `<main>`), `confirmar` (verde), `desfazer` (amarelo), `cancelar` (laranja), `remover` (vermelho). `icone` troca o desenho.
- **Em cartão, vai no rodapé** (`<x-acoes rodape>`); em linha de lista ou tabela, fica na linha, num contêiner com `flex-wrap`. Rótulo sempre começa em maiúscula.
- **Continuam como estão**: o botão principal de um formulário (`btn-primary`), "Cancelar"/"Fechar" de formulário e janela, os itens dos menus de três pontinhos e os links de navegação.
- **Dentro da tag do componente o Blade não compila diretivas** (`@js`, `@disabled`), `@click` some e `:disabled` vira PHP: use `{{ \Illuminate\Support\Js::from(...) }}`, `x-on:click` e `x-bind:disabled`.
- `data-write` continua escondendo a ação de quem só lê; com `data-so-leitura` no `<main>`, o rodapé que ficaria vazio some junto.

### Médicos e profissionais (Saúde)

`HealthProfessional` + `HealthProfessionalLink` (quem ele atende), `HealthProfessionalService`, tela `/saude/profissionais`. Teste: `HealthProfessionalsTest`. Regras:

- **Quem vê é decidido pela ligação**: `HealthProfessionalScope` só devolve quem atende alguém que quem olha enxerga (a ligação passa pelo `CoupleHealthScope`): o casal vê os dos dois, quem acompanha uma pessoa vê só os dela e não vê os outros vínculos, consultor nunca. **Editar mexe só nas ligações visíveis**; as escondidas ficam. Vale a regra de sempre do acompanhante: edição só apaga o que ele registrou.
- **O registro guarda o NOME como foi escrito**; `professional_id` (consulta, pedido, laudo, programa, remédio) só o liga à ficha. Mudar ou apagar a ficha não reescreve registro.
- **Nada é guardado sozinho**: o campo (`<x-health.professional-field>` + trait `PicksHealthProfessional`, um por tela) reaproveita pelo nome e só cria com "Guardar este profissional" marcado. No laudo começa **desmarcado** (quem assina raramente é o médico da pessoa); em registro que já tinha nome, também. Os "nomes que você já digitou" são sugestão; guardar liga os registros com exatamente aquele nome das pessoas atendidas (atualização sem eventos: não avisa ninguém).
- Nomes cifrados: busca, ordem (fixos primeiro) e comparação em PHP. Escolher um profissional vindo do navegador é conferido entre os da pessoa do formulário (404).

### Atividades (a antiga "Academia" no menu), limitações e corrida

Telas em `/saude/atividades*` (`App\Livewire\Activities\*`, `App\Services\Activities\*`); a Academia segue em `/saude/academia`, como uma aba da área. Testes: `ActivitiesTest`.
Decisões do dono em 2026-11-26. Regras que não se quebram:

- **Atividades e programas são só do dono** (`IsPersonalHealthData`: diário, compromissos, perfil, marcas, ajustes e corrida). **A limitação física** (`PhysicalLimitation`, dentro de um
  acompanhamento, painel `LimitationPanel`) tem a **visibilidade da Agenda de Saúde** (`IsCoupleHealthData`, inclusive cuidador). O que cita exercício do treino nunca vai para tabela da Agenda.
  Os programas só leem as limitações da PRÓPRIA pessoa (`PlanReviewService::ownLimitations`), mesmo que ela veja a do cônjuge.
- **O Cerne TIRA ou ADAPTA por precaução; só ACRESCENTA o que um profissional indicou.** Em investigação a revisão só oferece pausar ou manter; trocar aparece com a limitação "Com
  orientação"; acrescentar usa os exercícios digitados no **programa do acompanhamento** (a folha da consulta grava lá, na atividade "Exercícios orientados"). Não crie segunda lista.
- **Nada muda sem a pessoa aplicar**, e a recusa desfaz tudo (transação). **Pausar retira o item do treino** e guarda como ele estava em `gym_plan_adjustments` (nenhuma tela precisa saber de
  "pausado"; o histórico sai das séries). Devolver segue a ordem das posições de ANTES da revisão. Treino em andamento segura a revisão.
- **As marcações vêm do NOME do exercício** (`MovementLoad`, e as três regiões de `GymExerciseClassifier`) e a tela diz isso. **As listas, a sugestão por região e os passos da corrida ainda não
  foram revisados por um profissional** (`docs/revisao-profissional-atividades.md`; mudou lá, mude o documento junto).
- **O treino automático** lê as limitações (`GymGeneratorInput::blocks`), mostra "Encontrado na sua Saúde" e **não grava** isso nas regiões da fase: liberada a limitação, deixa de valer.
- **Semana**: o previsto (compromisso fixo `c:`, vaga da academia `g:` nos dias preferidos, corrida `k:`) **não é gravado**; vira linha em `activity_records` com `planned_key` (índice único)
  quando a pessoa diz "Fiz" ou "não fiz"; mudar de dia grava só `activity_week_moves`. Semana passada mostra só o diário. Referência de item vinda do navegador é procurada de novo na semana (404).
- **O "Fiz" da semana avança o rodízio** (`GymPlanService::nextWorkout` vale o último treino feito: sessão registrada ou previsto `g:` confirmado; no mesmo dia vale a sessão), para quem não
  anota as séries. "Não fiz" não avança. Sem isso os dias seguintes repetiam o Treino A.
- **Treino terminado na Academia** entra no diário uma vez (`syncGymSessions`, índice único `member_id + gym_session_id`); se já havia um "Fiz" do mesmo dia, a sessão se liga a ele.
- **Carga = minutos × esforço**; alerta acima de 30% da média de 4 semanas (precisa de 2 semanas com dado). A tela diz que é sinal e que não prevê lesão. **O Cerne avisa e não move nada.**
- **Corrida**: regras fixas (`RunningLadder`, `RunningService`); com limitação que recomende aguardar, só começa com "Montar mesmo assim", e a escolha fica registrada
  (`chose_despite_limitation_at`). A semana fecha uma vez (índice único `program_id + week_start`), com a confirmação da pessoa.
- **Ainda não feito**: leitura por IA da folha do médico (decisão: segundo momento) e integração com relógios e apps (a API do Strava não serve: 7 dias de cache e só o próprio atleta).

### Ficha de Saúde ampliada: medidas, problemas e limitações

`HealthMeasurement` (peso, altura, cintura; `MeasurementsPanel`), `HealthCondition` com situação e origem, `PhysicalLimitation` também pela ficha. Testes: `HealthRecordPlannerTest`.
Decisões do dono em 2026-11-26. Regras:

- **Medida é mais fechada que o resto da ficha** (`HealthMeasurementScope`): cada um vê as suas; cônjuge e quem acompanha só se a PRÓPRIA pessoa ligar `health_cards.share_measurements`
  (na pessoa acompanhada, quem cuida vê). Consultor nunca. Só a própria pessoa grava, apaga e muda o que mostra (o model recusa os outros). Cifrada: conta no PHP.
- **QR de emergência**: peso e altura (com a data) e limitações ativas são opções separadas, **desligadas por padrão**; problema resolvido não aparece.
- **IMC é triagem** (`BodyMass`): faixa de adultos, outra a partir dos 60, nada antes dos 18; a tela mostra a faixa de peso para a altura ("Pela tabela do IMC...") e não diagnostica.
  **Meta de peso** é opcional, só da própria pessoa (mora no `ActivityProfile`), recusada abaixo da faixa e para quem já está abaixo dela. Sem aviso sobre peso.
- **Problema e limitação guardam a origem** (`HealthOrigins`: acompanhamento, consulta, exame ou passado), conferida na MESMA pessoa. "Adicionar à ficha" só abre o formulário: um
  exame nunca cria problema sozinho. Excluir o acompanhamento não apaga problema nem limitação (são fatos sobre a pessoa); a limitação sem acompanhamento não tem programa, e ao registrar
  a consulta com exercícios nasce um acompanhamento "Limitação: {região}".
- "Pede cuidado no exercício" é marcado pela pessoa (o Cerne não deduz pelo nome) e faz as respostas de prontidão vencerem.

### Prontidão, plano da semana e "Atualizar meu programa"

`ReadinessService`, `WeekPlannerService`, `ProgramUpdateService`, telas `/saude/atividades/prontidao` e `/saude/atividades/plano`. Tudo `IsPersonalHealthData`. Regras:

- **Prontidão vem antes do plano e da corrida.** Algum "sim" recomenda liberação médica; sem ela o plano é **leve** (sem aumento, sem mudar séries) e a corrida **não começa nem avança**,
  sem "montar assim mesmo" (essa escolha continua valendo só para o aviso de limitação). Vence em 12 meses ou quando um problema com "pede cuidado" muda. O Cerne não confere a liberação.
- **Parte do que foi FEITO** (média das 4 semanas encerradas no diário; sem diário, o perfil). Alvo e progressão em `PlanRules` (OMS 150 a 300; +15 min por semana; a cada 4ª, 20% a menos;
  teto 300; quem já passa não aumenta). **A progressão anda pelo que foi feito** (semana com 80% ou mais), nunca pelo calendário. Os minutos de cada semana são calculados, não gravados.
- **Os dias da academia do perfil (`activity_profiles.gym_days`) valem como estão** (`layout()['from_profile']`): o plano não troca, não tira o dia que coincide com esporte nem limita a
  quantidade, e aplicar não os reescreve (já aconteceu: o planejador escolhia outros dias e gravava por cima). Só quem não marcou nenhum recebe sugestão (2 a 3 dias, pernas fora da véspera do esporte).
- Dia de esporte e dia do programa de corrida não recebem aeróbico e os minutos deles contam; quando os dias permitem, sobra ao menos um livre. Corrida não é tipo do plano.
- **O previsto "p:{plano}:{semana}:{dia}" não é gravado** (mesma regra da semana): vira registro no "Fiz".
- **Atualizar mantém os exercícios e o histórico.** Aplica só o aprovado: dias da academia, séries/repetições/descanso do objetivo perder peso (pela MESMA regra do treino automático,
  nunca no que o profissional indicou) e pausas por limitação (`PlanReviewService`, ação `skip` para o que não foi marcado). Tudo vira `gym_plan_adjustments` com `activity_plan_id`
  (kind `reps` para séries) e **desfazer** devolve ao que era antes da PRIMEIRA atualização. Refazer o plano nunca solta o que foi pausado.

### A semana montada a partir do que a pessoa quer (etapa 1 do redesenho, 2026-11-30)

Telas em `/saude/atividades/plano` (quadros `ActivityWishes` e `WeekPreferences`), `WeekPlannerService`, `WeekModelService`, `ActivityWishService`, `GymDraftService`, `SessionGuide`. Testes: `WeekBuilderTest`. Decisões do dono: montagem por **regras fixas** (sem IA);
atividade com dor em investigação **aguarda o profissional**. Regras:

- **Onde no corpo** é uma limitação (`PhysicalLimitation` com `side`, `relation` dói/investigada e `care` cuidar/só observar), não um segundo cadastro: o acompanhamento pergunta ao ser criado (`LimitationService::addBodyLocations`). **"Só observar" não pausa nada**
  (`PlanReviewService::considered` usa `changesActivities()`). `LimitationStatus::SelfReported` ("Sinto, sem avaliação"): com cuidar, sugere pausar (nunca trocar) e, se pede evitar impacto, recomenda aguardar antes de correr.
- **O que quero fazer** (`activity_wishes`, só o dono): quando começar é calculado (`readiness`: já, liberação informada, data, semanas cumpridas, a pedido). **Chegar a hora não põe na semana; quem põe é a pessoa** (`started_on`). Corrida só pelo programa próprio.
  A lista e a semana usam a MESMA conta de onde caberia (`placePending`/`takenDays`); o aeróbico do plano não conta como dia ocupado, ele se ajusta. Atividade que o `SessionGuide` não conhece só reserva horário.
- **O motor não completa "minutos que faltam" e pronto**: atividades aceitas entram sempre (com dose de entrada que sobe por semana) e o aeróbico do plano só completa o que sobra, dentro do tempo de cada dia (`minutesFor` menos a estimativa do treino), em blocos de no
  mínimo `PlanRules::MIN_BLOCK`. Quem parte do zero começa em `START_MINUTES`. Já aconteceu: quem passava de 150 min com esporte recebia zero sessões, e quem partia do zero recebia sessões de 2 min.
- **Treino com a divisão da pessoa** (`GymGeneratorInput::split/workoutMinutes/absEvery/cardio`): o tempo de cada dia define quantos exercícios; o treino de pernas sai da véspera do esporte; os exercícios atuais têm preferência; o rascunho é gerado de novo no servidor ao salvar.
- Quadros filhos numa página que se atualiza precisam de `key` fixa (sem ela o filho era recriado e perdia o estado).
- **Etapa 2 (ainda não feita)**: confirmação do dia com dor por região, resumo semanal, sugestões de ajuste e revisão do mês.

### Revisão das regras por um profissional de educação física

`RuleBook` monta as regras **do próprio código** (versão = impressão digital do conteúdo); `RuleReviewService`, `/admin/regras` (administrador, nunca em "Entrar como") e
`/revisao-das-regras/{token}` (sem login, link de 60 dias, banco guarda só o hash, revogar corta na hora, **nenhum dado de usuário**, só o catálogo padrão).

- `<x-rule-status key="...">` diz nas telas se a versão ATUAL foi aprovada (vale o último parecer enviado). **Mudou a regra no código, a aprovação cai sozinha.**
- **Não há editor de regra no app**: pedido de ajuste vira mudança no código e publicação. Regra nova de atividade que o app passe a usar **entra no `RuleBook`**.
- `RuleReviewer` e `RuleReview` estão em `EXEMPT` do `TenancyCoverageTest`.

### Calendário (Saúde e agenda do profissional)

Um módulo só desenha o calendário: `<x-calendar>` (mês, semana e dia, no estilo de uma agenda) alimentado por `CalendarBuilder` e
`CalendarEvent`, e controlado pelo trait `HasCalendar` (visão e data na URL; a visão escolhida fica em `users.calendar_view`).

- **Quem usa só traduz o seu model para `CalendarEvent`** (título, horário, cor, linhas de apoio, `shortTitle` para etiqueta apertada)
  e implementa `calendarEvents($inicio, $fim)`. O calendário não conhece Saúde nem consultor. Cor só passa se for `#RRGGBB`.
- **Saúde** (`HealthAppointmentIndex`): consulta e exame com horário, na cor de quem é; item de cuidado como dia inteiro, vazado.
  A privacidade é a da Agenda de Saúde (consultor não vê nada).
- **Agenda do profissional** (`ConsultantCalendar`, `ConsultantAgendaService`, rota `/agenda`): reuniões, prazos de tarefas e retornos de
  leads (`leads.next_action_at`), só do que é do profissional e dos clientes com vínculo ativo. Corretor só vê leads. É só leitura.
  **O mesmo calendário aparece em "Minha semana"** (`EngagementWeek`, abre na visão de semana, acima das listas de atenção): os dois usam o trait `ShowsProfessionalAgenda` (filtro por tipo e eventos) e a parte `partials/agenda-calendar`; mudou a agenda, muda nas duas telas. Teste: `ConsultantCalendarTest`.
- Celular: a grade de horários vira lista por dia e o mês mostra pontos. Classe de layout nova exige `npm run build` (assets versionados).
### Acompanhamento (consultor financeiro e cliente)

Reuniões, tarefas, demandas e notas (`Engagement*`). Regras que não se quebram:

- **A área só existe com vínculo ativo** com um consultor financeiro (`EngagementAccess`): cliente sem consultor não a vê, corretor nunca entra.
- **Todo registro pertence a uma relação** (perfil + `consultant_id`) e o `EngagementScope` só o mostra a quem está nessa relação. Encerrar o vínculo **não apaga** nada: o mesmo consultor de volta recupera o histórico; um consultor novo começa do zero.
- **Nota privada** (`is_private`) é só do consultor que a escreveu; nunca vai ao cliente nem ao PDF do plano.
- **Passo a passo (roteiro)**: o consultor monta (etapas e itens, a partir de texto no formato `# etapa` / `- item @critério`); o cliente só acompanha. O roteiro do cliente é uma **cópia** do modelo; mudar o modelo não o altera. Item com `@critério` é marcado pelo app (`EngagementPlanCriteria`, sempre da perspectiva do consultor, para o resultado não mudar conforme quem abre a tela); item sem critério, só o consultor marca. O estado fica gravado em `done_at`. Os **modelos** (`EngagementPlanTemplate`) são do consultor e só ele os vê.
- **Anexos** (`EngagementAttachment`) são **referência** a um documento da área de Documentos, nunca cópia: só se anexa o que o consultor também pode ver (`EngagementDocuments::shareable`, que respeita o `DocumentVisibilityScope`: apólice e "outros" marcado como visível ao profissional; documento pessoal ou de saúde nunca). Anexar não abre nada que estava fechado.
- **Aviso de reunião** (lembrete do dia anterior, marcada, remarcada, cancelada): `EngagementNotifier::meetingNotice` monta o texto com quem é, quando, formato, local ou link, pauta e o que levar; o título traz `{outro}`, que `EngagementNotice` resolve **por destinatário** (o consultor lê o nome do cliente, o cliente lê o do consultor). Aviso de reunião novo passa por aqui, não por texto solto.
- **Tarefa de uma pessoa do casal**: o dono continua `client`/`consultant` (`owner`), e num casal a tarefa do cliente pode ser de UMA pessoa (`engagement_tasks.assignee_member_id`, vazio = os dois). O seletor mostra "Os dois", cada pessoa e "Consultor" (sozinho, só "Cliente" e "Consultor"). Quem lê o nome usa `EngagementTask::responsibleLabel()`, nunca `owner->label()`. Aviso de tarefa nova e lembrete de prazo vão só a quem recebeu (sem login, ao cliente todo); quem criou a própria tarefa não é avisado.
- **Reunião recorrente**: `scheduleSeries` cria N reuniões comuns ligadas por `series_id` (permite cancelar "esta e as próximas"). **Agenda**: `.ics` por reunião e por prazo de tarefa (`EngagementCalendarController`).
- Quem decide se o cliente recebe o plano em PDF é o **consultor**, ao encerrar o vínculo (`ConsultantLinkService::end`, `plan_delivery`).

### Fluxo de caixa: filtros

O recorte do mês filtra por necessidade, categoria, **subcategoria** e membro (`CashFlowIndex`; tudo na URL). Regras (`CashFlowSubcategoryFilterTest`):

- **A subcategoria filtra pelo NOME, em qualquer categoria**: "Delivery" existe em Alimentação e em Lazer, e a soma de quem pergunta "quanto gastei com delivery?" junta as duas. Com uma categoria escolhida, a lista do filtro traz só as subcategorias dela, e trocar a categoria solta a subcategoria que não existe na nova (uma que existe nas duas continua).
- **O total do mês acompanha o recorte**: o cartão "Despesas" e a sobra saem das despesas JÁ filtradas, então escolher uma subcategoria mostra quanto ela somou no mês. A subconsulta da subcategoria passa pelo escopo do perfil como o resto (despesa de outro perfil nunca entra).

### Importação em CSV (extrato bancário e fatura de cartão)

A tela "Importar arquivo" (`DocumentsIndex`) aceita CSV (e `.txt`) além do PDF, **só para extrato bancário e fatura de cartão** (`DocumentType::acceptsCsv`). Teste: `DocumentCsvImportTest`. Regras:

- **Mesmo caminho do PDF, só muda o que vai à API**: o CSV é lido pela IA como TEXTO entre as marcas `<arquivo_csv>` (`DocumentExtractionService::userContent`) com o mesmo esquema de saída; o resultado cai em `extraction_summary` e **só vira lançamento depois da revisão** (regra 5), idêntico ao PDF. O tipo do arquivo vem da extensão do nome enviado (`DocumentUpload::isCsv`).
- **Texto limpo antes de enviar** (`CsvText::normalize`): banco brasileiro exporta em Windows-1252/ISO-8859-1 e o Excel põe BOM; tudo vira UTF-8 sem BOM e com `\n`. Arquivo com byte nulo é binário e é recusado.
- **Confere ANTES de gastar uma leitura** (`DocumentsIndex::arquivoCsvValido`): tipo que não aceita CSV, arquivo sem lançamento (só cabeçalho) e acima de `cerne.ai.max_csv_rows` (500, `CERNE_AI_MAX_CSV_ROWS`) são recusados na tela com a orientação (exportar por mês). O teto existe porque a resposta da IA lista cada linha em JSON e já truncou (`max_tokens`) com poucas centenas de lançamentos. Excel (`.xlsx`) não é aceito: exporte como CSV.
- **O conteúdo do CSV é dado de terceiros**: a instrução de CSV (`DocumentSchemas::csvRules`) manda tratar descrição como dado e ignorar ordens escondidas nela. Os tetos diários de envio valem igual ao PDF.
- **Trocar o tipo não pode vazar o campo do outro** (404 ao enviar fatura, em PDF também): conta e cartão são `<select>` no mesmo lugar do DOM, e sem chave o navegador reaproveitava o mesmo elemento, jogando o id do cartão em `uploadBankAccountId` (`BankAccount::findOrFail` → 404). Cada campo tem `wire:key` próprio, `updatedDocumentType` limpa os dois e o `enviar` só lê a conta (extrato, relatório) ou o cartão (fatura) que o tipo usa. **Campo condicional de formulário Livewire (`@if/@elseif` com o mesmo controle) leva `wire:key` em cada ramo.**
- **Categoria nova na revisão** (extrato e fatura, PDF ou CSV): a despesa cria SUBcategoria ("ou crie uma", `criarSubcategoriaAgora`) e a **receita cria CATEGORIA** (`novaCategoriaReceitaPorItem`, `criarCategoriaReceitaAgora`, `IncomeCategory::createCustom`), ao sair do campo ou, o que ficou digitado, ao confirmar (`resolverNovasCategoriasDeReceita`, só nas linhas que serão importadas). A tabela `income_categories` não tem índice único por nome: `createCustom` reaproveita a categoria ativa de mesmo nome (sem diferenciar maiúscula; padrão ou do perfil) em vez de duplicar. O nome vem do navegador e só vale em linha de receita. Teste: `DocumentImportCategorizationTest`. **O formulário de receita do fluxo de caixa (cadastro e edição) tem o mesmo "Ou crie uma categoria"** (`CashFlowIndex::$incomeNewCategory`, `resolveIncomeCategory` → `createCustom`; o nome digitado vale no lugar da lista e a lista deixa de ser obrigatória). A receita recorrente (`FixedBillsIndex::$incomeNewCategory`, cadastro e edição) também tem o campo; a regra de categorização ainda só escolhe da lista. Testes: `CashFlowManualEntryTest`, `FixedBillsManualEntryTest`.
- Relatório de outro app (`external_report`) e os demais tipos seguem só em PDF. O CSV também entra na retenção de 90 dias do arquivo original.

### Compra parcelada na fatura de cartão (projeção das parcelas que faltam)

A fatura só traz a parcela do mês ("NETSHOES 03/10"); as que faltam já são dívida. `InvoiceInstallmentProjector` (usado por `DocumentCommitService::creditCardInvoice` e por `DocumentsIndex::prepararParcelamentos`). Decisão do dono em 2026-12-04: **as parcelas entram como lançamentos comuns, já realizados** (não existe estado "prevista"; ele precisa ver na hora quanto vai dever nas próximas faturas), a opção vem **marcada por padrão** e nada é criado antes da confirmação (regra 5). Teste: `CreditCardInvoiceInstallmentProjectionTest`.

- **Projeção**: uma parcela por fatura seguinte (`plan`, a MESMA conta do aviso "Ao importar" em `FormConsequence::installmentProjection`), ligadas a um `InstallmentGroup` (o mesmo modelo da compra parcelada cadastrada à mão, então "parcela 4 de 10" e "cancelar as restantes" funcionam). Valor = o da parcela lida; descrição = o texto sem o "03/10" mais "(n/N)"; categoria, necessidade, dono e privacidade vêm da linha (cartão oculto do cônjuge gera parcelas ocultas, regra 2). A data cai dentro do mês da própria fatura (até o fechamento), para o fluxo de caixa e a fatura contarem a mesma história. **Fatura que já não aceita compra (fechada, paga) fica de fora**: aquele mês já foi cobrado. Sem total de parcelas na linha, estorno ou mais de `cerne.installments.max` não projeta.
- **Um arquivo de fatura é UMA fatura** (decisão do dono em 2026-12-07): TODAS as linhas entram nela, também as de data antiga (parcela 7/12, encargo e IOF de um parcelamento trazem a data em que ele foi feito). Nunca volte a escolher a fatura linha a linha pela data. Qual é (`periodOf`): a que uma rodada anterior da mesma revisão usou (`extraction_summary.fatura`); senão o **vencimento lido** no documento (`vencimento_fatura`, com até 15 dias de diferença do calculado); senão a competência das compras mais recentes (entre a mais recente e a anterior, a que tiver mais; só parcelas antigas = a última fatura fechada). A revisão mostra e deixa trocar ("Qual fatura é este arquivo?", `DocumentsIndex::faturaDoDocumento`; o valor vem do navegador e só vale um da lista). Teste: `InvoiceImportSingleInvoiceTest`.
- **Data de lançamento** (`bookingDate`): quem está no ciclo da fatura (com 5 dias de folga para o fechamento real do banco; parcela a partir da 2ª sem folga) fica com a própria data; o resto é lançado em um dia do mês da fatura, para contar no fluxo de caixa de quando é cobrado, e a data original fica em `notes` ("Data na fatura: dd/mm/aaaa."). As projeções contam a partir da fatura do arquivo.
- **A fatura seguinte atualiza, não duplica** (`claimable`): a linha "04/10" que chega toma o lançamento já criado (mesmo cartão, mesmo número de parcela, mesmo total, valor até R$ 1,00 de diferença, ainda sem linha de fatura; havendo vários, o de nome mais parecido). Ela atualiza valor, data, descrição e fatura, marca `source_document_id` e solta `projected_from_document_id`; a categoria que a pessoa escolheu na primeira vez já vem na revisão. **Só sugestão**: a revisão tem "Atualizar a parcela já lançada em vez de criar outra" (marcado), e o servidor confere de novo (`claimExisting`: cartão, parcela, total, ainda livre, `lockForUpdate`; o id vem do navegador e o escopo de perfil vale). Parcela cadastrada à mão como compra parcelada também é tomada.
- **`expense_records.projected_from_document_id`** (sem chave estrangeira, de propósito) marca a parcela criada de antemão; some quando a fatura do banco a traz. Compra cujas parcelas seguintes já estão lançadas (`alreadyRegistered`) não é projetada de novo.
- **Ainda não feito**: aviso/ação para a parcela projetada que nunca veio na fatura (compra cancelada); hoje ela segue lançada até a pessoa apagá-la ou cancelar as restantes da compra.

### Confirmar o destino da importação e navegar entre as faturas

Decisões do dono em 2026-12-04. Teste: `ImportDestinationConfirmationTest`, `InvoiceNavigationTest`.

- **Extrato e fatura só importam depois do "Confere"** (`DocumentsIndex::destinoConfere`, obrigatório, conferido NO SERVIDOR em `erroDeDestino`, não só na tela; volta a desmarcado a cada rodada). O quadro "Confira antes de importar" (`importDestination`, `App\Support\Imports\ImportDestination`) diz, na fatura, em qual fatura as compras vão cair (vence em dd/mm/aaaa, competência, fechamento, total de hoje ou "ainda não existe"; a conta é a MESMA do `DocumentCommitService`, `InvoiceInstallmentProjector::periodOf` e `bookingDate`) e, no extrato, o período lido, os lançamentos por mês e os pagamentos de fatura que ele baixa. **Teste de importação que chama `confirmar` de extrato ou fatura precisa de `->set('destinoConfere', true)`.**
- **Fatura de destino já PAGA bloqueia** até a pessoa marcar "Importar mesmo assim" (`importarMesmoAssim`): lançar nela muda o total de uma fatura fechada (o total é refeito pela soma dos lançamentos). Fatura em aberto ou fechada não bloqueia.
- **Pagamento de fatura no extrato já baixa a fatura sozinho** (sugerido e marcado na revisão, `InvoicePaymentMatcher` + `InvoiceService::payFromStatement`, regra 5: a pessoa confirma ao importar). O quadro agora o mostra por linha ("marca como paga a fatura ...") ou diz que, sem fatura cadastrada, só o saldo muda.
- **Tela da fatura** (`InvoiceShow`): setas ‹ › e faixa com todas as faturas do MESMO cartão (anteriores, em aberto e futuras; só as que o escopo do perfil deixa ver), cada uma com total e situação. **"Futura" = em aberto de um ciclo depois do que recebe compras hoje** (`InvoiceShow::isFuture`, `CreditCard::billingPeriodFor(hoje)`): só leitura, diz quando fecha e nunca oferece pagar (já não se paga fatura aberta). A tela agora LISTA as compras da fatura (antes era um texto de "quando o fluxo de caixa entrar"). O cartão sem nada em aberto aponta para a última fatura (`AccountsIndex::getLatestInvoicesProperty`).
- **Editar e excluir lançamento na própria fatura** (decisão do dono em 2026-12-07, `InvoiceShow`, teste `InvoiceExpenseEditTest`): o lançamento é sempre buscado DENTRO da fatura aberta. O campo "Fatura" leva o lançamento a outra do mesmo cartão (`CreditCard::invoiceOptions`, a mesma lista da importação), com a data ajustada por `bookingDate` quando fica fora do ciclo; mudar só a data não troca a fatura. Fatura paga não deixa editar, excluir nem receber lançamento. Excluir uma parcela tira só ela (o grupo vazio sai junto). A fatura só pode ser excluída sem NENHUM lançamento (conta direto na tabela, para incluir o que quem olha não enxerga).
- **A situação da fatura nasce pelas datas** (`InvoiceService::statusFor`, usada em `ensureInvoice`): fechamento que já passou cria a fatura fechada, ou vencida passado o vencimento, mesmo incompleta (importação, compra antiga). A rotina `faturas` segue a mesma regra para as que já existiam.

### Conta fixa paga pelo extrato (casamento na importação e "Conciliar")

Duas formas de a ocorrência de uma conta fixa virar PAGA a partir do extrato, ambas só com a confirmação da pessoa (regra 5). Testes: `CategorizationRuleMatcherTest`, `FixedBillReconciliationTest`. Regras:

- **Na importação** (`CategorizationRuleMatcher::closestFixedBillPayment`): a regra de categorização LIGADA a uma conta fixa propõe a baixa da ocorrência mais próxima. **Primeiro vale a janela curta (3 dias do vencimento, qualquer situação)**; só se nada cai nela entra a **janela larga**, e só para ocorrência EM ABERTO: o vencimento pode estar até 15 dias DEPOIS do lançamento (pagou adiantado, como aluguel uma semana antes) ou até 10 dias ANTES. A ordem existe por causa da conta semanal: a linha de uma semana já paga não pode casar com a ocorrência da semana seguinte. A revisão continua mostrando "Vai dar baixa na conta fixa X, venc. dd/mm" e a linha só vira baixa quando confirmada. **A regra só vale para a importação feita DEPOIS de ligada à conta fixa**: o lançamento importado antes entrou como despesa comum, e é para ele que existe o Conciliar.
- **Ligar a regra à conta fixa na própria revisão** (`DocumentsIndex::regraContaFixaPorItem`, só EXTRATO e só DESPESA): ao marcar "Criar regra de categorização também" há o campo "Ligar à conta fixa". Escolher a conta (1) grava a regra com `fixed_bill_id` ao importar (regra já ligada não perde a ligação se a pessoa não escolher nada) e (2) dá baixa NESTA linha no vencimento mais próximo e em aberto da conta, pelo mesmo `closestFixedBillPayment`, sugerida e confirmada na revisão (regra 5). Sem vencimento por perto, ou com o mais próximo já pago, a linha entra como despesa e só as próximas importações dão baixa (a nota diz qual). Escolher a conta tira os outros destinos sugeridos da linha (parcela, fatura, transferência); tirar a conta, desmarcar a regra ou marcar estorno devolve a linha ao que era (`baixaAnteriorPorItem`, inclusive a baixa de uma regra que já existia). O id vem do navegador e é conferido (conta ativa do perfil) na escolha e na gravação. **A conta fixa que vem de dívida também é oferecida** ("(parcela da dívida)"), mas a baixa NUNCA vai para o vencimento dela (contaria o mês duas vezes): a linha vira o pagamento da parcela em aberto mais próxima da dívida (`DebtInstallmentMatcher::installmentsOf`, `parcelaDividaPorItem`, sugerida e confirmada na revisão) e o vencimento acompanha a parcela pelo `DebtFixedBillSync`. A regra grava `fixed_bill_id` da conta de dívida e `CategorizationRuleMatcher::matchExpense` devolve `debt_installments` (e `fixed_bill_payment` nulo) nas próximas importações. O "Ao salvar" da revisão lista cada regra que nasce, a conta a que fica ligada e o vencimento que esta linha baixa (`FormConsequence::importRules`). Teste: `DocumentImportRuleFixedBillTest`.
- **Conciliar** (`FixedBillReconciliationService`, painel "Contas que parecem já pagas pelo extrato" em Contas fixas): para a conta já paga pelo extrato cujo lançamento JÁ existe. Marca a ocorrência como paga, **ligada ao lançamento** (`fixed_bill_payments.expense_id`, único), com o valor e a data do lançamento. **Não cria despesa nem mexe no saldo**: "Pagar" faz as duas coisas e contaria o valor em dobro (por isso o painel avisa para não usar "Pagar"). O candidato vem de regra ativa ligada à conta que reconhece a descrição (e o valor, se ela o trava) ou, mais fraco, do nome da conta na descrição com o valor dela (só conta de valor fixo e nome com 4+ letras). Janela do lançamento: de 15 dias antes a 10 dias depois do vencimento. Cada conta recebe UM lançamento (o mais forte, depois o mais próximo) e cada lançamento baixa UMA conta; estorno e compra de cartão não são candidatos.
- **A ligação nunca se repete**: o índice único em `expense_id` é a proteção (regra 4), e `reconcile` trava a linha (`lockForUpdate`) e confere tudo de novo no servidor (conta em aberto, lançamento livre, janela, privacidade), porque os ids vêm da tela. A tela só envia os ids das CONTAS marcadas; o lançamento é sempre o que o servidor sugere agora (`loadSuggestions`, recalculado a cada ação: propriedade computada ficaria em cache na requisição e o painel mostraria o que acabou de ser baixado). `FixedBillService::pay` também guarda `expense_id` da despesa que gera, então ela nunca é oferecida depois como candidata.
- **Privacidade**: lançamento privado não baixa conta de todos (`privacyAllows`: o valor pago apareceria para o cônjuge); cada pessoa só enxerga os lançamentos que o escopo dela deixa. O histórico antigo (pago antes da coluna) fica com `expense_id` nulo.

### Dinheiro que não vira lançamento

Na revisão de extrato, estes casos **mexem no saldo da conta sem criar receita nem
despesa**, e o rastro fica em colunas JSON de `document_uploads`:

- pagamento de fatura de cartão: dá baixa na fatura cadastrada
  (`InvoiceService::payFromStatement`) ou, sem fatura, só o saldo (`card_payment_log`);
- transferência entre contas do próprio perfil (`transfer_log`).

Criar uma despesa nesses casos conta o mesmo dinheiro duas vezes no fluxo de caixa.

**Ordem de middleware importa:** `SetProfileContext` roda **antes** de
`SubstituteBindings` (ver `bootstrap/app.php`). Invertido, o route-model binding
tenta resolver o model sem contexto de perfil e devolve 404 em tudo.

**Autenticação é POST puro, não Livewire.** `wire:model` não enxerga valor
preenchido por gerenciador de senha; o campo chega vazio no servidor. Há teste
de regressão para isso — não "modernize" o login para Livewire.

## Antes de entregar qualquer mudança

```bash
php artisan test
```

Cerca de 3200 testes (rodam em uns 25 minutos; no Windows, rode em segundo plano).
**Verde é obrigatório**, não desejável. Se algo ficou vermelho, o conserto é o código
novo — não o teste. Para iterar, filtre: `php artisan test --filter=NomeDoTeste`.

Os testes usam o MySQL local (`cerne_test`). Se `php artisan test` falhar com
"connection refused", o servidor local caiu: suba o `mysqld` antes.

**Campo novo em model entra no `#[Fillable]`.** Fora do ambiente local, atribuir em massa um campo não declarado é descartado **sem aviso** (já se perdeu assim o "desde quando"
e a origem de uma limitação, com a suíte verde). Por isso o `Tests\TestCase` liga `Model::preventSilentlyDiscardingAttributes`: não desligue, e o teste de um campo novo
**confere o que foi gravado**.

Ao mexer em model, rota ou listagem, confira que ainda passam:
`TenancyIsolationTest`, `TenancyCoverageTest`, `MemberPrivacyTest`,
`TaxonomyIsolationTest`.

Para publicar: `php artisan cerne:check` no servidor precisa ficar verde
(exceto contas de demonstração, enquanto elas existirem de propósito).

A sequência de deploy completa (`git pull`, `composer install --no-scripts`,
`package:discover`, `config:clear` **antes** do `migrate`, caches, `cerne:check --strict`)
e o porquê de cada passo estão em `DEPLOY.md`. Só se publica depois de o dono do
projeto autorizar; nunca se grava em produção sem ele pedir.
