<?php

use App\Services\FamilyNotifier;
use App\Services\FixedBillService;
use App\Services\HealthAppointmentService;
use App\Services\HealthExamForecastService;
use App\Services\HealthCareItemService;
use App\Services\ImportantDatesService;
use App\Services\InvestmentSnapshotService;
use App\Services\InvoiceService;
use App\Services\AsaasClient;
use App\Services\RecurringIncomeService;
use App\Services\InvoiceSettingsService;
use App\Services\PixAutomaticBillingService;
use App\Services\SubscriptionReminderService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Rotinas agendadas
|
| Na Hostinger tudo isto é disparado por um único cron a cada minuto
| (`php artisan schedule:run`) — ver DEPLOY.md. Por isso cada rotina
| precisa ser idempotente: rodar duas vezes não pode duplicar nada.
*/

/*
| Batimento do agendador.
|
| As rotinas de verdade rodam de madrugada, então não servem para
| responder "o cron está vivo?" no meio da tarde. Este carimbo por minuto
| serve: se ele estiver velho, o cron parou — e as contas fixas vão parar
| de nascer sem ninguém perceber até o cliente reclamar.
|
| Custo: uma escrita em cache por minuto.
*/
Schedule::call(function (): void {
    Cache::put('cerne:scheduler:heartbeat', now()->toIso8601String(), now()->addDays(2));
})->everyMinute()->name('batimento');

// Contas fixas: gera os vencimentos do mês, marca os atrasos e avisa quem
// tem conta vencendo em breve.
Schedule::call(function (): void {
    $service = app(FixedBillService::class);

    // Antes de gerar o mês: as dívidas ganham (ou perdem) a conta fixa delas, para o vencimento já nascer no lugar certo.
    $dividas = app(\App\Services\DebtFixedBillSync::class)->syncAll();

    $resultado = $service->runDailyMaintenance();
    $resultado['dividas'] = $dividas;
    $resultado['notificados'] = $service->notifyUpcomingDueDates();

    logger()->info('Contas fixas', $resultado);
})->dailyAt('03:10')->name('contas-fixas')->withoutOverlapping();

// Resumo da semana para quem acompanha as finanças de alguém (segunda-feira de manhã). Cada familiar recebe o que o acompanhamento dele cobre; o livro
// de lembretes (usuário, perfil, semana) torna a rotina idempotente.
Schedule::call(fn () => app(FamilyNotifier::class)->sendWeeklySummaries())->weeklyOn(1, '08:20')->name('resumo-da-familia')->withoutOverlapping();

// Receitas recorrentes: gera os recebimentos do mês e marca os atrasos.
Schedule::call(function (): void {
    $resultado = app(RecurringIncomeService::class)->runDailyMaintenance();

    logger()->info('Receitas recorrentes', $resultado);
})->dailyAt('03:15')->name('receitas-recorrentes')->withoutOverlapping();

// Faturas de cartão: fecha o que passou do fechamento, marca as vencidas e
// avisa quem tem fatura vencendo em breve (nessa ordem: precisa fechar antes
// de decidir quem está "vencendo em breve").
Schedule::call(function (): void {
    $service = app(InvoiceService::class);
    $resultado = $service->runDailyMaintenance();
    $resultado['notificados'] = $service->notifyUpcomingDueDates();
    // Depois de fechar e marcar as vencidas: conta e fatura em atraso avisam quem acompanha as finanças da casa (uma vez por vencimento).
    $resultado['familia_em_atraso'] = app(FamilyNotifier::class)->notifyOverdue();

    logger()->info('Faturas', $resultado);
})->dailyAt('03:20')->name('faturas')->withoutOverlapping();

// Relatório de erros da plataforma do dia anterior, por e-mail. Também importa o que ficou no arquivo de reserva e limpa o antigo.
// Na hospedagem compartilhada o PHP da linha de comando não abre subprocesso (proc_open desligado): Schedule::command() falha com
// "The Process class relies on proc_open". Por isso as rotinas chamam o comando dentro do mesmo processo (Artisan::call).
// Repete até as 12:10 porque o envio pode falhar; o índice único do dia garante um e-mail só.
Schedule::call(fn () => Artisan::call('cerne:error-report'))->cron('10 8-'.\App\Console\Commands\SendErrorReport::LAST_ATTEMPT_HOUR.' * * *')->name('relatorio-de-erros')->withoutOverlapping();

// Cotação de USDT, BTC e ETH em reais e novo valor dos investimentos nessas moedas. Roda antes da foto mensal (03:30), que lê esse valor.
Schedule::call(function (): void {
    $r = app(\App\Services\CurrencyRateService::class)->update();

    logger()->info('Cotações de moedas', $r ?? ['falhou' => true]);
})->dailyAt('03:00')->name('cotacoes-moedas')->withoutOverlapping();

// Meta Selic do dia (Banco Central) e o novo valor dos objetivos de aposentadoria que a usam (ver RetirementGoalService).
Schedule::call(function (): void {
    $r = app(\App\Services\SelicRateService::class)->update();

    logger()->info('Meta Selic', $r ?? ['falhou' => true]);
})->dailyAt('03:02')->name('selic')->withoutOverlapping();

// CDI do dia e IPCA mensal (Banco Central): estimam o rendimento de investimento pós-fixado ligado a um objetivo (MarketIndexService). Idempotente: índice único por data e por mês.
Schedule::call(function () {
    $r = app(\App\Services\Market\MarketIndexService::class)->update();

    logger()->info('Índices de mercado', $r);
})->dailyAt('03:04')->name('indices-de-mercado')->withoutOverlapping();

// Cotas de fechamento dos fundos cadastrados (CVM, dados abertos). Nunca abre subprocesso (proc_open não existe na hospedagem): chama o comando por Artisan::call.
Schedule::call(fn () => Artisan::call('cerne:update-fund-quotes'))->dailyAt('04:40')->name('cotas-de-fundos')->withoutOverlapping();

// Investimentos: foto mensal da carteira, no dia 1.
Schedule::call(function (): void {
    $criadas = app(InvestmentSnapshotService::class)->captureMonth();

    logger()->info('Snapshots de investimento', ['criadas' => $criadas]);
})->monthlyOn(1, '03:30')->name('snapshots')->withoutOverlapping();

// Datas importantes: aniversário de cliente/cônjuge, renovação/vencimento
// de apólice, vencimento de investimento — avisa o(s) profissional(is)
// vinculado(s), nunca o cliente (ver ImportantDatesService).
Schedule::call(function (): void {
    $service = app(ImportantDatesService::class);
    $resultado = [
        'aniversarios' => $service->notifyUpcomingBirthdays(),
        'aniversarios_apolice' => $service->notifyUpcomingPolicyAnniversaries(),
        'vencimentos_apolice' => $service->notifyUpcomingPolicyExpiries(),
        'vencimentos_investimento' => $service->notifyUpcomingInvestmentMaturities(),
    ];

    logger()->info('Datas importantes', $resultado);
})->dailyAt('03:25')->name('datas-importantes')->withoutOverlapping();

// Agenda de saúde: avisa consulta/exame de amanhã — pros donos da conta,
// nunca pro consultor (ver HealthAppointmentService::recipientsFor()).
Schedule::call(function (): void {
    $notificados = app(HealthAppointmentService::class)->notifyUpcoming();
    // No dia previsto para o resultado de um exame, quem recebe o lembrete das consultas é avisado (uma vez por compromisso e data).
    $resultados = app(HealthExamForecastService::class)->notifyExpected();

    logger()->info('Agenda de saúde', ['notificados' => $notificados, 'resultados_previstos' => $resultados]);
})->dailyAt('03:35')->name('agenda-saude')->withoutOverlapping();

// Cuidados e itens de saúde (filtro do aparelho auditivo, palmilha...): avisa no dia
// anterior e no dia da troca. Só os donos da conta, nunca o consultor.
Schedule::call(function (): void {
    $notificados = app(HealthCareItemService::class)->notifyDue();

    logger()->info('Cuidados de saúde', ['notificados' => $notificados]);
})->dailyAt('03:36')->name('cuidados-saude')->withoutOverlapping();

// Check-ups e rotinas preventivas: avisa 60 dias antes e no dia em que a próxima data vence (quem já tem compromisso marcado não recebe).
Schedule::call(function (): void {
    $notificados = app(\App\Services\HealthRoutineService::class)->notifyDue();

    logger()->info('Rotinas de saúde', ['notificados' => $notificados]);
})->dailyAt('03:37')->name('rotinas-saude')->withoutOverlapping();

// Assinatura por Pix: sem débito automático, avisa 3 dias antes do
// vencimento (fim do teste grátis ou qualquer ciclo seguinte — é o mesmo
// problema se repetindo todo mês).
Schedule::call(function (): void {
    $notificados = app(SubscriptionReminderService::class)->notifyUpcomingPixDueDates(app(AsaasClient::class));

    logger()->info('Lembrete de Pix', ['notificados' => $notificados]);
})->dailyAt('03:40')->name('lembrete-pix')->withoutOverlapping();

// Pix Automático: cria a cobrança do próximo vencimento de quem já autorizou o
// débito (a Asaas pede de 2 a 10 dias úteis de antecedência; o serviço cobra
// 7 dias antes). Idempotente pelo índice único de subscription_charges.
Schedule::call(function (): void {
    $criadas = app(PixAutomaticBillingService::class)->createUpcomingCharges();

    logger()->info('Cobranças do Pix Automático', ['criadas' => $criadas]);
})->dailyAt('03:50')->name('pix-automatico-cobrancas')->withoutOverlapping();

// Pix Automático: pede à Asaas as retentativas das instruções recusadas
// (dias 2, 4 e 6 após o vencimento). De manhã, porque a Asaas rejeita pedido
// feito no próprio dia da data pedida.
Schedule::call(function (): void {
    $pedidas = app(PixAutomaticBillingService::class)->requestPendingRetries();

    logger()->info('Retentativas do Pix Automático', ['pedidas' => $pedidas]);
})->dailyAt('03:55')->name('pix-automatico-retentativas')->withoutOverlapping();

// Nota fiscal: aplica a emissão automática nas assinaturas da Asaas que ficaram
// sem ela (Asaas fora do ar na hora, ou a emissão foi ligada depois). Só age com
// BILLING_ISSUE_INVOICES ligado.
Schedule::call(function (): void {
    $configuradas = app(InvoiceSettingsService::class)->configurePending();

    logger()->info('Nota fiscal nas assinaturas', ['configuradas' => $configuradas]);
})->dailyAt('04:00')->name('nota-fiscal-pendentes')->withoutOverlapping();

// Fim do teste grátis: avisa 3 dias antes (e-mail e sino do Cerne). Depois do
// último dia o acesso trava. Idempotente por índice único (subscription_notices).
Schedule::call(function (): void {
    $avisados = app(SubscriptionReminderService::class)->notifyTrialEnding();

    logger()->info('Aviso de fim do teste', ['avisados' => $avisados]);
})->dailyAt('03:35')->name('lembrete-fim-do-teste')->withoutOverlapping();

// Assinatura em atraso: avisa no último dia da carência que o acesso é
// cortado amanhã. Idempotente por índice único (subscription_notices).
Schedule::call(function (): void {
    $avisados = app(SubscriptionReminderService::class)->notifyAccessEndingTomorrow(app(AsaasClient::class));

    logger()->info('Aviso de acesso encerrando', ['avisados' => $avisados]);
})->dailyAt('03:45')->name('aviso-acesso-encerrando')->withoutOverlapping();

// Leads: apólices que vencem ou fazem aniversário nos próximos dias viram lead de renovação, uma vez por apólice e data
// (chave de automação com índice único em leads). Roda antes do resumo das 8h, que já os conta.
Schedule::call(function (): void {
    $criados = app(\App\Services\LeadAutomationService::class)->createRenewalLeadsForAll();

    logger()->info('Leads de renovação', ['criados' => $criados]);
})->dailyAt('07:30')->name('leads-de-renovacao')->withoutOverlapping();

// Leads: um resumo por dia, por profissional, com cotações vencendo, contatos sem retorno e próximos passos
// atrasados. Idempotente por índice único (lead_alert_digests: profissional + dia).
Schedule::call(function (): void {
    $avisados = app(\App\Services\LeadAlertService::class)->notifyDigests();

    logger()->info('Resumo de leads', ['avisados' => $avisados]);
})->dailyAt('08:00')->name('resumo-de-leads')->withoutOverlapping();

// Recebimentos: estende, para cada contrato de honorário ativo, os vencimentos previstos (12 meses à frente).
// Idempotente pelo índice único (contrato, vencimento).
Schedule::call(function (): void {
    $resultado = app(\App\Services\FeeForecastService::class)->runDailyMaintenance();

    logger()->info('Honorários previstos', $resultado);
})->dailyAt('04:05')->name('honorarios-previstos')->withoutOverlapping();

// Recebimentos: vincula as apólices que cada profissional vendeu e refaz a previsão de comissão e agenciamento de seguros.
// Idempotente pela chave `origin_key` (e pelo índice único do vínculo).
Schedule::call(function (): void {
    $resultado = app(\App\Services\InsuranceCommissionService::class)->runDailyMaintenance();

    logger()->info('Comissões de seguros', $resultado);
})->dailyAt('04:07')->name('comissoes-de-seguros')->withoutOverlapping();

// Recebimentos: refaz a previsão do percentual sobre patrimônio de cada consultor (estimativa com o patrimônio de hoje).
// Idempotente pela chave `origin_key`.
Schedule::call(function (): void {
    $resultado = app(\App\Services\AssetFeeService::class)->runDailyMaintenance();

    logger()->info('Percentual sobre patrimônio', $resultado);
})->dailyAt('04:09')->name('percentual-patrimonio')->withoutOverlapping();

// Recebimentos: refaz a previsão da comissão de consórcio dos consultores (percentual da carta nas parcelas combinadas).
// Idempotente pela chave `origin_key`.
Schedule::call(function (): void {
    $resultado = app(\App\Services\ConsortiumCommissionService::class)->runDailyMaintenance();

    logger()->info('Comissões de consórcio', $resultado);
})->dailyAt('04:11')->name('comissoes-de-consorcio')->withoutOverlapping();

// Academia: avisa, uma vez por fase, quem já passou do ponto de trocar o treino (tempo para o objetivo ou exercícios parados).
// Idempotente pelo livro de lembretes (índice único usuário + fase + tipo).
Schedule::call(function (): void {
    $enviados = app(\App\Services\GymPhaseReviewService::class)->notifyDue();

    logger()->info('Revisão de treino', ['avisados' => $enviados]);
})->dailyAt('09:00')->name('academia-revisao-de-treino')->withoutOverlapping();

// Privacidade: exclui as contas cuja carência de 7 dias (pedida em Minha conta) acabou. Idempotente: a conta apagada some da consulta; uma que falhe
// (ex.: a Asaas não cancelou a cobrança) fica para a próxima rodada e vai para o acompanhamento de erros.
Schedule::call(function (): void {
    $apagadas = app(\App\Services\Privacy\DataRetentionService::class)->deleteDueAccounts();

    logger()->info('Exclusão de contas', ['apagadas' => $apagadas]);
})->dailyAt('04:20')->name('exclusao-de-contas')->withoutOverlapping();

// Pessoa acompanhada: alinha o valor que a Asaas cobra ao número de pessoas de cada assinatura direta (R$ 4,90 por pessoa). Idempotente: só age
// quando a contagem mudou desde o último aviso à Asaas (subscriptions.care_seats_billed); falha de um dia é corrigida no seguinte.
Schedule::call(function (): void {
    $corrigidas = app(\App\Services\CareBillingService::class)->reconcile();

    logger()->info('Assentos de pessoas acompanhadas', ['corrigidas' => $corrigidas]);
})->dailyAt('04:15')->name('assentos-de-cuidado')->withoutOverlapping();

// Privacidade: política de retenção (cópias de dados vencidas, registros antigos, arquivos órfãos). Idempotente: só apaga o que já passou do prazo.
Schedule::call(function (): void {
    $resultado = app(\App\Services\Privacy\DataRetentionService::class)->purge();

    logger()->info('Retenção de dados', $resultado);
})->dailyAt('04:30')->name('retencao-de-dados')->withoutOverlapping();

// Leads: anexos de contatos perdidos há mais do prazo de retenção saem do servidor.
// Idempotente: o que já foi apagado não aparece de novo.
Schedule::call(fn () => Artisan::call('cerne:purge-lead-files'))->dailyAt('04:10')->name('anexos-de-leads')->withoutOverlapping();

// Documentos: os que ficaram "Na fila" porque a ANTHROPIC_API_KEY ainda
// não estava configurada no envio. Idempotente pelo próprio estado — um
// documento sai de Pending assim que o job o pega, então despachar de
// novo antes disso não duplica nada de errado.
Schedule::call(function (): void {
    if (blank(config('cerne.ai.api_key'))) {
        return;
    }

    \App\Models\DocumentUpload::withoutProfileScope()
        ->where('processing_status', \App\Enums\ProcessingStatus::Pending)
        ->pluck('id')
        ->each(fn (string $id) => \App\Jobs\ProcessDocumentJob::dispatch($id));
})->everyFiveMinutes()->name('documentos-pendentes')->withoutOverlapping();

// Acompanhamento: lembrete de reunião no dia seguinte e de tarefa que vence ou venceu. Idempotente por índice único
// (engagement_reminders: usuário + assunto + tipo).
Schedule::call(function (): void {
    $enviados = app(\App\Services\EngagementReminderService::class)->run();

    logger()->info('Lembretes do acompanhamento', ['enviados' => $enviados]);
})->dailyAt('07:45')->name('acompanhamento-lembretes')->withoutOverlapping();

// Acompanhamento: reavalia os itens automáticos do passo a passo (o que o cliente cadastrou no app) e grava o que mudou. Idempotente:
// só grava quando o estado de um item muda.
Schedule::call(function (): void {
    $mudaram = app(\App\Services\EngagementPlanService::class)->syncAll();

    logger()->info('Roteiros do acompanhamento', ['itens_alterados' => $mudaram]);
})->dailyAt('06:30')->name('acompanhamento-roteiro')->withoutOverlapping();

// Regra de orçamento: a partir do dia 20, avisa uma vez por mês cada pessoa quando falta para a meta de investimentos (o valor sai do contexto dela).
// Idempotente pelo livro de lembretes (engagement_reminders: usuário + perfil + tipo com o mês).
Schedule::call(function (): void {
    $enviados = app(\App\Services\BudgetGapNotifier::class)->notifyShortfalls();

    logger()->info('Regra de orçamento', ['avisados' => $enviados]);
})->dailyAt('08:30')->name('regra-de-orcamento')->withoutOverlapping();

// Objetivos: avisa (no máximo uma vez por mês por objetivo) quem guardou menos de 70% do planejado nos últimos meses fechados. Idempotente pelo livro
// de lembretes (engagement_reminders: usuário + objetivo + tipo com o mês). Objetivo privado só avisa o dono.
Schedule::call(function (): void {
    $enviados = app(\App\Services\GoalPaceService::class)->notifyBehind();

    logger()->info('Objetivos abaixo do planejado', ['avisados' => $enviados]);
})->dailyAt('08:15')->name('objetivos-atrasados')->withoutOverlapping();

// Aposentadoria: avisa a pessoa e o consultor vinculado, a cada 7 dias, enquanto o aporte mensal necessário não couber na regra de orçamento. A conta de cada
// destinatário sai sob o contexto dele (privacidade do casal); idempotente pelo livro de lembretes (engagement_reminders, tipo com o dia).
Schedule::call(function (): void {
    $enviados = app(\App\Services\RetirementFundingService::class)->notifyShortfalls();

    logger()->info('Aposentadoria acima da regra de orçamento', ['avisados' => $enviados]);
})->dailyAt('08:35')->name('aposentadoria-aporte')->withoutOverlapping();

// Dívidas: aviso de parcela de financiamento ou empréstimo a vencer (mesma antecedência das contas fixas). Idempotente pelo livro de
// lembretes (engagement_reminders: usuário + parcela + tipo).
Schedule::call(function (): void {
    $lembretes = app(\App\Services\DebtReminderService::class);
    $avisos = $lembretes->notifyUpcoming();
    $reajustes = $lembretes->notifyAdjustments();
    $atrasadas = $lembretes->notifyOverdue();

    logger()->info('Parcelas de dívidas', ['avisos' => $avisos, 'reajustes' => $reajustes, 'atrasadas' => $atrasadas]);
})->dailyAt('03:45')->name('parcelas-de-dividas')->withoutOverlapping();
