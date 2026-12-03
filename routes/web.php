<?php

use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\AsaasWebhookController;
use App\Http\Controllers\Auth\AcceptInviteController;
use App\Http\Controllers\Auth\AcceptPartnerInviteController;
use App\Http\Controllers\Auth\AcceptProfessionalInviteController;
use App\Http\Controllers\Auth\CheckoutController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SelfRegistrationController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\ConsultantLinkController;
use App\Http\Controllers\DocumentFileController;
use App\Http\Controllers\GymExerciseCatalogImageController;
use App\Http\Controllers\GymExerciseImageController;
use App\Http\Controllers\HealthCalendarController;
use App\Http\Controllers\LeadAttachmentController;
use App\Http\Controllers\HealthEmergencyController;
use App\Http\Controllers\HealthQrCodeController;
use App\Http\Controllers\ProfileSwitchController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\ThemePreferenceController;
use App\Livewire\Accounts\AccountsIndex;
use App\Livewire\Admin\AdminBanks;
use App\Livewire\Admin\AdminExercises;
use App\Livewire\Admin\AdminInsurers;
use App\Livewire\Admin\AdminUsers;
use App\Livewire\Accounts\InvoiceShow;
use App\Livewire\CashFlow\CashFlowIndex;
use App\Livewire\CategorizationRules\CategorizationRulesIndex;
use App\Livewire\Consultant\ImportantDates;
use App\Livewire\Consultant\LeadsIndex;
use App\Livewire\Consultant\PortfolioInsurance;
use App\Livewire\Consultant\PortfolioInvestments;
use App\Livewire\Consultant\PortfolioOverview;
use App\Livewire\Dashboard;
use App\Livewire\Documents\DocumentsIndex;
use App\Livewire\Documents\DocumentVaultIndex;
use App\Livewire\FixedBills\FixedBillsIndex;
use App\Livewire\Goals\GoalsIndex;
use App\Livewire\Health\Gym\GymExerciseHistory;
use App\Livewire\Health\Gym\GymHome;
use App\Livewire\Health\Gym\GymPlanEditor;
use App\Livewire\Health\Gym\GymPlanGenerator;
use App\Livewire\Health\Gym\GymProgress;
use App\Livewire\Health\Gym\GymReport;
use App\Livewire\Health\Gym\GymSessionHistory;
use App\Livewire\Health\Gym\GymSessionRun;
use App\Livewire\Health\Gym\GymWorkoutShow;
use App\Livewire\Health\HealthAppointmentIndex;
use App\Livewire\Health\HealthCareItemIndex;
use App\Livewire\Health\HealthCardIndex;
use App\Livewire\Insurance\InsuranceIndex;
use App\Livewire\Investments\InvestmentsIndex;
use App\Livewire\Profile\MyAccount;
use App\Livewire\Subscription\SubscriptionIndex;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');

// Vitrine pública: quem já está logado não precisa ver, cai direto no painel.
// O endereço raiz é SEMPRE o site, logado ou não: quem quer o painel usa o botão "Ir para o painel" (ou /painel). Antes, quem estava logado era
// jogado no painel e não conseguia mais ver o site.
Route::view('/', 'landing')->name('home');

Route::view('/termos', 'legal.terms')->name('legal.terms');
Route::view('/privacidade', 'legal.privacy')->name('legal.privacy');

// Página pública pra consultor, corretor e (em breve) profissional de saúde.
// A landing em / é só pro usuário final.
Route::view('/profissionais', 'professionals')->name('professionals');

/*
| Visitantes
|
| Cadastro próprio (sem convite) também entra aqui — cliente ou
| profissional, ver SelfRegistrationController.
|
| Estas telas usam POST HTML puro, sem Livewire — ver LoginController.
*/
Route::middleware('guest')->group(function (): void {
    Route::get('/entrar', [LoginController::class, 'show'])->name('login');
    Route::post('/entrar', [LoginController::class, 'store'])->middleware('throttle:login-ip')->name('login.store');

    // Segunda etapa do login (verificação em dois passos): a sessão só abre depois do código.
    Route::get('/entrar/verificacao', [\App\Http\Controllers\Auth\TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/entrar/verificacao', [\App\Http\Controllers\Auth\TwoFactorChallengeController::class, 'store'])->middleware('throttle:login-ip')->name('two-factor.store');

    // Redefinição de senha: o pedido e a troca têm teto por IP e por e-mail (ver AppServiceProvider::configureRateLimiting).
    Route::get('/esqueci-a-senha', [\App\Http\Controllers\Auth\PasswordResetController::class, 'showRequest'])->name('password.request');
    Route::post('/esqueci-a-senha', [\App\Http\Controllers\Auth\PasswordResetController::class, 'sendLink'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('/redefinir-senha/{token}', [\App\Http\Controllers\Auth\PasswordResetController::class, 'showReset'])->middleware('throttle:invite-token')->name('password.reset');
    Route::post('/redefinir-senha', [\App\Http\Controllers\Auth\PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.update');

    // Compra: resumo do pedido + criação de conta. A rota fixa de profissional
    // vem antes de /comprar/{pacote} pra "profissional" não ser lido como pacote.
    Route::get('/comprar/profissional', [CheckoutController::class, 'showProfessional'])->name('checkout.professional');
    Route::get('/comprar/{pacote}', [CheckoutController::class, 'show'])->name('checkout.show');
    Route::post('/comprar', [CheckoutController::class, 'store'])->middleware('throttle:registration')->name('checkout.store');

    Route::get('/cadastro', [SelfRegistrationController::class, 'show'])->name('register');
    Route::post('/cadastro', [SelfRegistrationController::class, 'store'])->middleware('throttle:registration')->name('register.store');

    Route::get('/convite/{token}', [AcceptInviteController::class, 'show'])->middleware('throttle:invite-token')->name('invite.accept');
    Route::post('/convite/{token}', [AcceptInviteController::class, 'store'])->middleware('throttle:invite-token')->name('invite.store');

    Route::get('/convite-conjuge/{token}', [AcceptPartnerInviteController::class, 'show'])->middleware('throttle:invite-token')->name('partner-invite.accept');
    Route::post('/convite-conjuge/{token}', [AcceptPartnerInviteController::class, 'store'])->middleware('throttle:invite-token')->name('partner-invite.store');

    Route::get('/convite-profissional/{token}', [AcceptProfessionalInviteController::class, 'show'])->middleware('throttle:invite-token')->name('professional-invite.accept');
    Route::post('/convite-profissional/{token}', [AcceptProfessionalInviteController::class, 'store'])->middleware('throttle:invite-token')->name('professional-invite.store');
});

// Convite para acompanhar uma pessoa: fora do grupo de visitantes de propósito. Quem já tem conta pode estar logado ao abrir o link, e o
// controlador decide o que mostrar conforme o e-mail convidado.
Route::get('/convite-cuidador/{token}', [\App\Http\Controllers\Auth\AcceptCaregiverInviteController::class, 'show'])->middleware('throttle:invite-token')->name('caregiver-invite.accept');
Route::post('/convite-cuidador/{token}', [\App\Http\Controllers\Auth\AcceptCaregiverInviteController::class, 'store'])->middleware('throttle:invite-token')->name('caregiver-invite.store');
// Convite para a PRÓPRIA pessoa acompanhada ter login e ver o espaço dela.
Route::get('/convite-pessoa/{token}', [\App\Http\Controllers\Auth\AcceptCarePersonInviteController::class, 'show'])->middleware('throttle:invite-token')->name('care-person-invite.accept');
Route::post('/convite-pessoa/{token}', [\App\Http\Controllers\Auth\AcceptCarePersonInviteController::class, 'store'])->middleware('throttle:invite-token')->name('care-person-invite.store');

// QR Code de emergência: pública de propósito (quem escaneia é um
// socorrista ou familiar sem conta) — token opaco no lugar de login, ver
// HealthCardService::emergencyPayload().
Route::get('/saude/emergencia/{token}', [HealthEmergencyController::class, 'show'])->middleware('throttle:30,1')->name('health.emergency.show');

// Revisão das regras de atividade física por um profissional convidado: sem login, por um link que expira e se revoga, sem dado de pessoa.
Route::get('/revisao-das-regras/{token}', \App\Livewire\Rules\RuleReviewPage::class)->middleware('throttle:30,1')->name('rules.review');

// Relato do navegador sobre a política de conteúdo em observação (ver SecurityHeaders): o navegador chama sem login nem CSRF.
Route::post('/csp-report', [\App\Http\Controllers\CspReportController::class, 'store'])->middleware('throttle:60,1')->name('csp.report');

// Contato para quem achar uma falha (RFC 9116). Sai do e-mail do encarregado configurado; sem ele, a rota não existe.
Route::get('/.well-known/security.txt', function () {
    $contato = config('cerne.legal.dpo_email');
    abort_if(blank($contato), 404);

    $linhas = [
        'Contact: mailto:'.$contato,
        'Expires: '.now()->addYear()->startOfDay()->toIso8601ZuluString(),
        'Preferred-Languages: pt, en',
        'Canonical: '.url('/.well-known/security.txt'),
    ];

    return response(implode("\n", $linhas)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
})->name('security.txt');

// Webhook da Asaas: pública de propósito (é a Asaas chamando, não uma
// pessoa logada) — autenticação é o header asaas-access-token, conferido
// dentro do controller, não aqui.
Route::post('/webhooks/asaas', [AsaasWebhookController::class, 'handle'])->name('webhooks.asaas');

/*
| Confirmação de e-mail — fora do grupo "verified" abaixo de propósito,
| senão vira loop: o middleware redireciona pra cá justamente quando a
| conta ainda não está verificada.
*/
Route::middleware('auth')->group(function (): void {
    Route::get('/verificar-email', fn () => view('auth.verify-email'))->name('verification.notice');

    Route::get('/verificar-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('/verificar-email/reenviar', function (Request $request): RedirectResponse {
        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', 'Link reenviado — confira seu e-mail.');
    })->middleware('throttle:6,1')->name('verification.send');

    // Sair precisa estar alcançável mesmo sem e-mail verificado — senão
    // quem se cadastrou e ainda não confirmou fica preso sem conseguir
    // nem deslogar (o "verified" do grupo abaixo bloquearia isto também).
    Route::post('/sair', [LoginController::class, 'destroy'])->name('logout');

    // Configuração obrigatória do segundo passo (ver RequiresTwoFactor): fora do grupo que exige a configuração, senão vira loop.
    Route::view('/seguranca/dois-passos', 'auth.two-factor-setup')->name('two-factor.setup');

    // Aceite da versão atual dos Termos e da Política (ver RequiresCurrentTerms) e consentimento específico de saúde (RequiresHealthConsent).
    Route::get('/aceite-dos-termos', [\App\Http\Controllers\LegalAcceptanceController::class, 'showTerms'])->name('legal.accept');
    Route::post('/aceite-dos-termos', [\App\Http\Controllers\LegalAcceptanceController::class, 'storeTerms'])->name('legal.accept.store');
    Route::get('/saude/consentimento', [\App\Http\Controllers\LegalAcceptanceController::class, 'showHealth'])->name('health.consent');
    Route::post('/saude/consentimento', [\App\Http\Controllers\LegalAcceptanceController::class, 'storeHealth'])->name('health.consent.store');
    Route::post('/saude/consentimento/revogar', [\App\Http\Controllers\LegalAcceptanceController::class, 'revokeHealth'])->name('health.consent.revoke');
});

/*
| Autenticados
|
| "verified" barra quem se cadastrou sozinho e ainda não confirmou o
| e-mail — conta vinda de convite já nasce com email_verified_at
| carimbado (ClientOnboardingService/ProfessionalOnboardingService), não
| muda de comportamento pra ela.
*/
Route::middleware(['auth', 'verified', 'termos', 'dois-passos', 'cuidado'])->group(function (): void {
    // Fora do bloqueio por assinatura: o necessário para pagar e para sair
    // (ver RequiresActiveSubscription).
    Route::get('/minha-conta', MyAccount::class)->name('my-account');
    Route::get('/minha-conta/dados/{export}', [\App\Http\Controllers\PrivacyExportController::class, 'download'])->middleware('signed')->name('privacy.export.download');
    Route::get('/assinatura', SubscriptionIndex::class)->name('subscription.index');
    Route::post('/preferencias/tema', [ThemePreferenceController::class, 'store'])->name('theme.update');
    Route::post('/preferencias/push', [PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::delete('/preferencias/push', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
    Route::post('/preferencias/push/teste', [PushSubscriptionController::class, 'test'])->middleware('throttle:6,1')->name('push.test');

    // "Entrar como" começa dentro do componente Livewire (AdminUsers::
    // entrarComo, Auth::login direto); só o "voltar" precisa de rota —
    // o banner fica em todo canto do app enquanto a personificação dura.
    Route::post('/admin/sair-da-personificacao', [ImpersonationController::class, 'stop'])->name('admin.impersonate.stop');

    // Vínculo consultor↔cliente quando o e-mail convidado já tem conta —
    // ver ConsultantLinkService. Só "show" carrega assinatura (vem do
    // e-mail/link mostrado na tela); accept/decline são POST comuns
    // dentro da própria página, protegidos pela policy.
    Route::get('/vinculo/{consultantClient}', [ConsultantLinkController::class, 'show'])->name('link.show')->middleware('signed');
    Route::post('/vinculo/{consultantClient}/autorizar', [ConsultantLinkController::class, 'accept'])->name('link.accept');
    Route::post('/vinculo/{consultantClient}/recusar', [ConsultantLinkController::class, 'decline'])->name('link.decline');

    // Pessoas que acompanho: fora do bloqueio por assinatura (quem só cuida, como o irmão, pode não ter plano) e sem perfil ativo.
    Route::get('/pessoas', \App\Livewire\Care\CareIndex::class)->name('care.index');
    Route::get('/familia', \App\Livewire\Family\FamilyFinance::class)->name('family.index');
    Route::post('/pessoas/sair', [\App\Http\Controllers\CareSwitchController::class, 'leave'])->name('care.exit');
    Route::post('/pessoas/{profile}/abrir', [\App\Http\Controllers\CareSwitchController::class, 'open'])->name('care.open');
    // Link dos avisos (e-mail e push): escolhe a pessoa e vai direto à agenda ou aos cuidados dela. Só escolhe o contexto, depois de autorizar.
    Route::get('/pessoas/{profile}/ir/{destino}', [\App\Http\Controllers\CareSwitchController::class, 'goto'])->whereIn('destino', ['agenda', 'cuidados', 'financas', 'rotinas', 'exames'])->name('care.goto');

    Route::middleware('assinatura')->group(function (): void {
        Route::get('/painel', Dashboard::class)->name('dashboard');

        Route::get('/fluxo-de-caixa', CashFlowIndex::class)->name('cashflow.index');
        Route::get('/fluxo-de-caixa/analises', \App\Livewire\CashFlow\CashFlowAnalysis::class)->name('cashflow.analytics');
        Route::get('/contas-fixas', FixedBillsIndex::class)->name('fixedbills.index');
        Route::get('/dividas', \App\Livewire\Debts\DebtsIndex::class)->name('debts.index');
        Route::get('/dividas/imposto-de-renda', \App\Livewire\Debts\DebtTaxReport::class)->name('debts.tax');
        Route::get('/dividas/analises', \App\Livewire\Debts\DebtAnalysis::class)->name('debts.analytics');
        Route::get('/dividas/{debt}', \App\Livewire\Debts\DebtShow::class)->name('debts.show');
        Route::get('/investimentos', InvestmentsIndex::class)->name('investments.index');
        Route::get('/investimentos/imposto-de-renda', \App\Livewire\Investments\InvestmentTaxReport::class)->name('investments.tax');
        Route::get('/investimentos/analises', \App\Livewire\Investments\InvestmentAnalysis::class)->name('investments.analytics');
        Route::get('/investimentos/desempenho', \App\Livewire\Investments\InvestmentPerformance::class)->name('investments.performance');
        Route::get('/seguros', InsuranceIndex::class)->name('insurance.index');
        // Acompanhamento do consultor financeiro com o cliente: só existe com vínculo ativo (ver EngagementAccess).
        Route::get('/acompanhamento', \App\Livewire\Engagement\EngagementHome::class)->name('engagement.index');
        Route::get('/acompanhamento/reunioes/{meeting}/evento.ics', [\App\Http\Controllers\EngagementCalendarController::class, 'meeting'])->name('engagement.meeting.ics');
        Route::get('/acompanhamento/tarefas/{task}/evento.ics', [\App\Http\Controllers\EngagementCalendarController::class, 'task'])->name('engagement.task.ics');
        Route::get('/objetivos', GoalsIndex::class)->name('goals.index');
        Route::get('/busca', \App\Livewire\GlobalSearch::class)->name('search.index');
        Route::get('/pergunte', \App\Livewire\Assistant\AskCerne::class)->name('assistant.index');
        Route::get('/regra', \App\Livewire\Budget\BudgetRuleIndex::class)->name('budget.index');

        // Documentos: visível ao consultor/corretor também (ao contrário de
        // Saúde) — só que filtrado por categoria (DocumentVisibilityScope).
        Route::get('/documentos', DocumentVaultIndex::class)->name('documents.vault.index');
        Route::get('/documentos/{document}/arquivo', [DocumentFileController::class, 'show'])->name('documents.vault.file');

        // Catálogo compartilhado: não é dado pessoal, não passa por RequiresPersonalHealth nem pede consentimento — qualquer autenticado pode ver.
        Route::get('/saude/academia/catalogo/{exercise}/imagem', [GymExerciseCatalogImageController::class, 'show'])->name('health.gym.catalog-image');

        // Saúde pessoal: só o dono abre (RequiresPersonalHealth) — consultor
        // e corretor levam 403 mesmo com o cliente aberto — e só depois do consentimento específico (RequiresHealthConsent).
        Route::middleware('consentimento-saude')->group(function (): void {
        // Atividades: a semana, o diário, a revisão do treino por limitação e a corrida. Só do dono, como a Academia.
        Route::get('/saude/atividades', \App\Livewire\Activities\ActivityWeek::class)->name('health.activities.index');
        Route::get('/saude/atividades/registrar', \App\Livewire\Activities\ActivityLog::class)->name('health.activities.log');
        Route::get('/saude/atividades/perfil', \App\Livewire\Activities\ActivityProfilePage::class)->name('health.activities.profile');
        Route::get('/saude/atividades/revisar', \App\Livewire\Activities\ActivityReview::class)->name('health.activities.review');
        Route::get('/saude/atividades/folha', \App\Livewire\Activities\ActivityConsultation::class)->name('health.activities.consultation');
        Route::get('/saude/atividades/folha.pdf', \App\Http\Controllers\ActivitySheetPdfController::class)->name('health.activities.sheet');
        Route::get('/saude/atividades/corrida', \App\Livewire\Activities\ActivityRunning::class)->name('health.activities.running');
        Route::get('/saude/atividades/evolucao', \App\Livewire\Activities\ActivityProgress::class)->name('health.activities.progress');
        Route::get('/saude/atividades/prontidao', \App\Livewire\Activities\ActivityReadinessPage::class)->name('health.activities.readiness');
        Route::get('/saude/atividades/plano', \App\Livewire\Activities\ActivityPlanPage::class)->name('health.activities.plan');
        Route::get('/saude/academia', GymHome::class)->name('health.gym.index');
        Route::get('/saude/academia/plano', GymPlanEditor::class)->name('health.gym.plan');
        Route::get('/saude/academia/treino-automatico', GymPlanGenerator::class)->name('health.gym.generate');
        // Plural de propósito: "treino/{session}" (abaixo) é a SESSÃO em andamento;
        // "treinos/{workout}" é o treino do PLANO, só pra consultar antes de começar.
        Route::get('/saude/academia/treinos/{workout}', GymWorkoutShow::class)->name('health.gym.workout');
        Route::get('/saude/academia/treino/{session}', GymSessionRun::class)->name('health.gym.session');
        Route::get('/saude/academia/historico', GymSessionHistory::class)->name('health.gym.history');
        Route::get('/saude/academia/progresso', GymProgress::class)->name('health.gym.progress');
        Route::get('/saude/academia/relatorio', GymReport::class)->name('health.gym.report');
        Route::get('/saude/academia/exercicio/{exercise}', GymExerciseHistory::class)->name('health.gym.exercise');
        Route::get('/saude/academia/exercicios/{exercise}/imagem', [GymExerciseImageController::class, 'show'])->name('health.gym.exercise-image');
        // Ficha de saúde: visível aos DOIS do casal (CoupleHealthScope) —
        // diferente da Academia, mas com o mesmo bloqueio a consultor/corretor.
        Route::get('/saude/ficha', HealthCardIndex::class)->name('health.card.index');
        Route::get('/saude/ficha/{memberId}/qrcode', [HealthQrCodeController::class, 'show'])->name('health.qrcode.show');
        Route::get('/saude/agenda', HealthAppointmentIndex::class)->name('health.appointments.index');
        Route::get('/saude/cuidados', HealthCareItemIndex::class)->name('health.care.index');
        // Check-ups, acompanhamentos e programa de atividades: mesma visibilidade da Agenda de Saúde.
        Route::get('/saude/check-ups', \App\Livewire\Health\HealthRoutineIndex::class)->name('health.routines.index');
        Route::get('/saude/acompanhamentos', \App\Livewire\Health\HealthFollowupIndex::class)->name('health.followups.index');
        Route::get('/saude/acompanhamentos/{followup}', \App\Livewire\Health\HealthFollowupShow::class)->name('health.followups.show');
        Route::get('/saude/acompanhamentos/{followup}/resumo.pdf', \App\Http\Controllers\HealthFollowupPdfController::class)->name('health.followups.pdf');
        Route::get('/saude/profissionais', \App\Livewire\Health\HealthProfessionalIndex::class)->name('health.professionals.index');
        // Pedidos de exame e resultados. Os caminhos fixos vêm antes de {pedido}.
        Route::get('/saude/exames', \App\Livewire\Health\Exams\HealthExamIndex::class)->name('health.exams.index');
        Route::get('/saude/exames/novo', \App\Livewire\Health\Exams\HealthExamBuilder::class)->name('health.exams.create');
        Route::get('/saude/exames/resultados', \App\Livewire\Health\Exams\HealthExamResults::class)->name('health.exams.results');
        Route::get('/saude/exames/laudos-antigos', \App\Livewire\Health\Exams\HealthExamHistory::class)->name('health.exams.history');
        Route::get('/saude/exames/resultado', \App\Livewire\Health\Exams\HealthExamResultForm::class)->name('health.exams.manual');
        Route::get('/saude/exames/resultado/{laudo}/editar', \App\Livewire\Health\Exams\HealthExamResultForm::class)->name('health.exams.report.edit');
        Route::get('/saude/exames/laudos/{leitura}',\App\Livewire\Health\Exams\HealthExamResultForm::class)->name('health.exams.reading');
        Route::get('/saude/exames/{pedido}', \App\Livewire\Health\Exams\HealthExamShow::class)->name('health.exams.show');
        // Evento para a agenda da pessoa (.ics); mesma restrição das telas de onde sai.
        Route::get('/saude/agenda/{appointment}/evento.ics', [HealthCalendarController::class, 'appointment'])->name('health.appointments.ics');
        Route::get('/saude/cuidados/{item}/evento.ics', [HealthCalendarController::class, 'careItem'])->name('health.care.ics');
        });
        Route::get('/importar', DocumentsIndex::class)->name('documents.index');
        Route::get('/regras-de-categorizacao', CategorizationRulesIndex::class)->name('categorization-rules.index');
        Route::get('/contas', AccountsIndex::class)->name('accounts.index');
        Route::get('/contas/{account}/extrato', \App\Livewire\Accounts\AccountStatement::class)->name('accounts.statement');
        Route::get('/faturas/{invoice}', InvoiceShow::class)->name('invoices.show');

        Route::get('/carteira', PortfolioOverview::class)->name('consultant.portfolio');
        Route::get('/carteira/seguros', PortfolioInsurance::class)->name('consultant.portfolio.insurance');
        Route::get('/carteira/investimentos', PortfolioInvestments::class)->name('consultant.portfolio.investments');
        Route::get('/carteira/dividas', \App\Livewire\Consultant\PortfolioDebts::class)->name('consultant.portfolio.debts');
        Route::get('/carteira/datas-importantes', ImportantDates::class)->name('consultant.portfolio.important-dates');
        Route::get('/semana', \App\Livewire\Consultant\EngagementWeek::class)->name('consultant.week');
        // Convite assistido (consultor): fora do prefixo family.* de propósito, que é o das telas de leitura de quem acompanha as finanças.
        Route::get('/agenda', \App\Livewire\Consultant\ConsultantCalendar::class)->name('consultant.calendar');
        Route::get('/recebimentos', \App\Livewire\Consultant\ProfessionalIncome::class)->name('consultant.income');
        Route::get('/modelos-de-roteiro', \App\Livewire\Consultant\EngagementTemplates::class)->name('consultant.plan-templates');
        Route::get('/modelos-de-regra', \App\Livewire\Consultant\BudgetTemplates::class)->name('consultant.budget-templates');
        Route::get('/carteira/regra', \App\Livewire\Consultant\PortfolioBudget::class)->name('consultant.portfolio.budget');
        Route::get('/leads', LeadsIndex::class)->name('consultant.leads');
        Route::get('/leads/metricas', \App\Livewire\Consultant\LeadMetrics::class)->name('consultant.leads.metrics');
        // Anexo de lead (simulação em PDF etc.): só o dono do lead abre — a checagem é no controlador.
        Route::get('/leads/anexos/{attachment}', [LeadAttachmentController::class, 'show'])->name('consultant.leads.attachment');
        Route::post('/clientes/{profile}/abrir', [ProfileSwitchController::class, 'store'])->name('profile.switch');

        // Gestão de toda a plataforma — gate é isPlatformAdmin() dentro do
        // mount() do componente, mesmo padrão de PortfolioOverview::mount().
        Route::get('/admin', AdminUsers::class)->name('admin.users');
        Route::get('/admin/bancos', AdminBanks::class)->name('admin.banks');
        Route::get('/admin/seguradoras', AdminInsurers::class)->name('admin.insurers');
        Route::get('/admin/exercicios', AdminExercises::class)->name('admin.exercises');
        Route::get('/admin/erros', \App\Livewire\Admin\AdminErrors::class)->name('admin.errors');
        Route::get('/admin/avisos', \App\Livewire\Admin\AdminPush::class)->name('admin.push');
        Route::get('/admin/acessos', \App\Livewire\Admin\AdminAccessLog::class)->name('admin.access-log');
        Route::get('/admin/incidentes', \App\Livewire\Admin\AdminIncidents::class)->name('admin.incidents');
        Route::get('/admin/regras', \App\Livewire\Admin\AdminRules::class)->name('admin.rules');
    });
});
