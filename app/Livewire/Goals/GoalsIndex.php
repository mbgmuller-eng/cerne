<?php

namespace App\Livewire\Goals;

use App\Enums\DebtKind;
use App\Enums\DebtStatus;
use App\Enums\FundingMethod;
use App\Enums\GoalReturnSource;
use App\Enums\GoalStatus;
use App\Enums\RetirementCostSource;
use App\Enums\RetirementRateSource;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Models\Debt;
use App\Models\Goal;
use App\Models\GoalContribution;
use App\Models\GoalRetirementRule;
use App\Services\GoalPaceService;
use App\Services\RetirementFundingService;
use App\Services\RetirementGoalService;
use App\Models\InvestmentRecord;
use App\Models\ProfileMember;
use App\Support\Money;
use App\Support\ProfileContext;
use App\Support\Retirement\RetirementCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Tela 7 — Sonhos & Objetivos, ordenados por prioridade. Aqui também se cria, edita, marca como conquistado e exclui.
 *
 * Um objetivo avança de um de três jeitos: pelo dinheiro que a pessoa informa, por um investimento ligado (o saldo dele é o
 * acumulado) ou por um consórcio ligado (o avanço é a fração das parcelas pagas; ver Goal::accumulated).
 */
#[Layout('components.layouts.app')]
class GoalsIndex extends Component
{
    use RequiresActiveProfile;

    /** Aviso de quem não deixa renda a mais: a Selic é nominal, então gastar todo o rendimento do mês corrói o poder de compra. Vale no formulário, no "Ao salvar" e na lista. */
    public const INFLATION_WARNING = 'Sem renda a mais, gastar todo o rendimento do mês faz o valor perder poder de compra com a inflação, e com o tempo será preciso usar o principal guardado.';

    public bool $showForm = false;

    public ?string $editingId = null;

    public string $name = '';

    public string $estimatedValue = '';

    public string $targetDate = '';

    public string $fundingMethod = 'lump_sum';

    public string $installmentAmount = '';

    public string $currentAmount = '';

    /** '' (sem ligação), 'investment' ou 'debt' (consórcio). */
    public string $linkType = '';

    /** @var list<string> Investimentos ligados: o que o objetivo tem é a soma dos saldos deles. */
    public array $linkedInvestmentIds = [];

    public string $linkedDebtId = '';

    public string $memberId = '';

    public bool $isPrivate = false;

    public string $priority = '';

    public string $status = 'active';

    public string $notes = '';

    /** De onde vem o rendimento que o objetivo considera: 'none', 'manual' ou 'investment' (ver Goal::expectedReturn). Não vale na aposentadoria, que tem a regra própria. */
    public string $returnSource = 'none';

    /** Rendimento ao mês, em %, quando a fonte é a taxa informada. */
    public string $returnMonthlyRate = '';

    /** O valor do objetivo é CALCULADO pela regra de aposentadoria (ver RetirementGoalService), não digitado. */
    public bool $isRetirement = false;

    public string $retCostSource = 'average_total';

    public string $retManualCost = '';

    public string $retExtraPercent = '0';

    public string $retRateSource = 'selic';

    public string $retManualRate = '';

    public string $retTax = '15';

    public string $retSafety = '10';

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        // Corretor só entra em Seguros — nenhuma outra tela financeira.
        abort_if(auth()->user()?->isBroker(), 403);

        // Com a pessoa na tela, o custo médio e o valor da aposentadoria acompanham os gastos mais recentes.
        app(RetirementGoalService::class)->refreshOpenGoals();
    }

    // ------------------------------------------------------------------ formulário

    public function openForm(): void
    {
        $this->resetValidation();
        $this->reset('editingId', 'name', 'estimatedValue', 'targetDate', 'installmentAmount', 'currentAmount', 'linkType', 'linkedInvestmentIds', 'linkedDebtId', 'isPrivate', 'notes', 'returnSource', 'returnMonthlyRate');
        $this->reset('isRetirement', 'retCostSource', 'retManualCost', 'retExtraPercent', 'retRateSource', 'retManualRate', 'retTax', 'retSafety');
        $this->fundingMethod = FundingMethod::LumpSum->value;
        $this->status = GoalStatus::Active->value;
        $this->priority = (string) ((int) Goal::query()->max('priority') + 1);
        $this->memberId = (string) app(ProfileContext::class)->memberId();
        $this->showForm = true;
    }

    public function edit(string $id): void
    {
        $objetivo = $this->editable($id);

        $this->resetValidation();
        $this->editingId = $objetivo->id;
        $this->name = $objetivo->name;
        $this->estimatedValue = (string) $objetivo->estimated_value;
        $this->targetDate = (string) $objetivo->target_date?->toDateString();
        $this->fundingMethod = $objetivo->funding_method->value;
        $this->installmentAmount = (string) $objetivo->installment_amount;
        $this->returnSource = $objetivo->return_source->value;
        $this->returnMonthlyRate = $objetivo->return_monthly_rate !== null ? $this->percentText((string) $objetivo->return_monthly_rate) : '';
        $this->currentAmount = (string) $objetivo->current_amount;
        $this->linkedInvestmentIds = $objetivo->investments()->pluck('investment_records.id')->map(fn ($id) => (string) $id)->all();
        $this->linkedDebtId = (string) $objetivo->linked_debt_id;
        $this->linkType = $objetivo->linked_debt_id ? 'debt' : ($objetivo->hasInvestmentLinks() ? 'investment' : '');
        $this->memberId = (string) $objetivo->member_id;
        $this->isPrivate = $objetivo->is_private;
        $this->priority = (string) $objetivo->priority;
        $this->status = $objetivo->status === GoalStatus::Achieved ? GoalStatus::Achieved->value : GoalStatus::Active->value;
        $this->notes = (string) $objetivo->notes;

        $this->reset('isRetirement', 'retCostSource', 'retManualCost', 'retExtraPercent', 'retRateSource', 'retManualRate', 'retTax', 'retSafety');
        $regra = $objetivo->retirementRule;

        if ($regra !== null) {
            $this->isRetirement = true;
            $this->retCostSource = $regra->cost_source->value;
            $this->retManualCost = $regra->manual_cost !== null ? (string) $regra->manual_cost : '';
            $this->retExtraPercent = $this->percentText((string) $regra->extra_percent);
            $this->retRateSource = $regra->rate_source->value;
            $this->retManualRate = $regra->manual_monthly_rate !== null ? $this->percentText((string) $regra->manual_monthly_rate) : '';
            $this->retTax = $this->percentText((string) $regra->tax_percent);
            $this->retSafety = $this->percentText((string) $regra->safety_percent);
        }

        $this->showForm = true;
    }

    /** "30.00" -> "30", "1.0800" -> "1,08": o formulário mostra o percentual como a pessoa o digitaria. */
    private function percentText(string $valor): string
    {
        $limpo = rtrim(rtrim($valor, '0'), '.');

        return str_replace('.', ',', $limpo === '' ? '0' : $limpo);
    }

    /** Sem investimento ligado não há taxa de investimento a usar: a escolha volta para "sem rendimento". */
    public function updatedLinkType(string $valor): void
    {
        if ($valor !== 'investment' && $this->returnSource === GoalReturnSource::Investment->value) {
            $this->returnSource = GoalReturnSource::None->value;
        }
    }

    /** Aposentadoria calcula o valor pelo rendimento dos investimentos: consórcio não se combina com ela. */
    public function updatedIsRetirement(bool $ligado): void
    {
        if ($ligado && $this->linkType === 'debt') {
            $this->linkType = '';
            $this->linkedDebtId = '';
        }
    }

    /** Ligar a um consórcio faz o objetivo avançar pelas parcelas e usar a carta como valor. */
    public function updatedLinkedDebtId(string $valor): void
    {
        $consorcio = $valor !== '' ? $this->consorcios()->firstWhere('id', $valor) : null;

        if ($consorcio !== null) {
            $this->estimatedValue = (string) $consorcio->credit_amount;
            $this->fundingMethod = FundingMethod::Installments->value;
            $this->installmentAmount = (string) $consorcio->installment_amount;

            if ($this->name === '') {
                $this->name = (string) $consorcio->name;
            }
        }
    }

    public function save(): void
    {
        $ligadoADivida = $this->linkType === 'debt';
        $ligadoAInvestimento = $this->linkType === 'investment';
        $dinheiro = ['nullable', 'string', 'max:20', 'regex:/^[0-9.,\s]*$/'];
        $manualRendimento = ! $this->isRetirement && $this->returnSource === GoalReturnSource::Manual->value;

        if ($this->isRetirement && $ligadoADivida) {
            $this->addError('linkType', 'A aposentadoria calcula o valor pelo rendimento: ela não se liga a um consórcio.');

            return;
        }

        $dados = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            // Na aposentadoria o valor é calculado pela regra: não se digita.
            'estimatedValue' => $this->isRetirement ? ['nullable', 'string', 'max:20'] : ['required', 'string', 'max:20', 'regex:/^[0-9.,\s]+$/'],
            // Na aposentadoria a data é o que permite calcular quanto guardar por mês: obrigatória e no futuro.
            'targetDate' => $this->isRetirement ? ['required', 'date_format:Y-m-d', 'after:today'] : ['nullable', 'date_format:Y-m-d'],
            'fundingMethod' => ['required', Rule::enum(FundingMethod::class)],
            // Opcional: é o "quanto vou guardar por mês" que alimenta a previsão (Goal::forecast), qualquer que seja a forma de juntar.
            'installmentAmount' => $dinheiro,
            'currentAmount' => $dinheiro,
            'linkType' => ['nullable', 'in:investment,debt'],
            'returnSource' => ['required', Rule::enum(GoalReturnSource::class)],
            'returnMonthlyRate' => [$manualRendimento ? 'required' : 'nullable', 'string', 'max:8', 'regex:/^\d+([.,]\d{1,4})?$/'],
            'linkedInvestmentIds' => [$ligadoAInvestimento ? 'required' : 'nullable', 'array', 'max:30'],
            'linkedInvestmentIds.*' => ['string'],
            'linkedDebtId' => [$ligadoADivida ? 'required' : 'nullable', 'string'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:999'],
            'status' => ['required', 'in:active,achieved'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ] + $this->retirementRules(), [
            'estimatedValue.regex' => 'Informe o valor só com números (ex.: 100000,00).',
            'targetDate.required' => 'Informe a data da aposentadoria para o Cerne calcular quanto guardar por mês.',
            'targetDate.after' => 'A data da aposentadoria precisa ser futura.',
            'retManualCost.required' => 'Informe o custo de vida por mês.',
            'retManualCost.regex' => 'Informe o custo de vida só com números (ex.: 10800,00).',
            'retExtraPercent.regex' => 'Informe o percentual só com números (ex.: 30).',
            'retManualRate.required' => 'Informe o rendimento ao mês.',
            'retManualRate.regex' => 'Informe o rendimento só com números (ex.: 0,8).',
            'retTax.regex' => 'Informe o percentual só com números (ex.: 15).',
            'retSafety.regex' => 'Informe o percentual só com números (ex.: 10).',
            'installmentAmount.regex' => 'Informe o valor só com números (ex.: 1500,00).',
            'returnMonthlyRate.required' => 'Informe o rendimento ao mês.',
            'returnMonthlyRate.regex' => 'Informe o rendimento só com números (ex.: 0,8).',
            'currentAmount.regex' => 'Informe o valor só com números (ex.: 5000,00).',
            'linkedInvestmentIds.required' => 'Escolha ao menos um investimento da lista.',
            'linkedInvestmentIds.max' => 'Escolha no máximo 30 investimentos.',
        ], [
            'name' => 'nome', 'estimatedValue' => 'valor do objetivo', 'targetDate' => 'data-alvo', 'installmentAmount' => 'quanto guardar por mês',
            'currentAmount' => 'quanto já tem', 'returnMonthlyRate' => 'rendimento ao mês', 'linkedInvestmentIds' => 'investimentos', 'linkedDebtId' => 'consórcio', 'priority' => 'prioridade',
            'retManualCost' => 'custo de vida', 'retExtraPercent' => 'renda a mais', 'retManualRate' => 'rendimento ao mês',
            'retTax' => 'imposto de renda', 'retSafety' => 'margem de segurança',
        ]);

        $membro = $this->memberId !== '' && $this->membros()->contains('id', $this->memberId) ? $this->memberId : null;
        $privado = $membro !== null && $this->isPrivate;

        $rendimento = $this->returnFields($ligadoAInvestimento, $ligadoADivida);

        if ($rendimento === null) {
            return;
        }

        if ($this->isRetirement) {
            $conta = $this->retirementPreview($membro, $privado);

            if ($conta === null) {
                $this->addError('retCostSource', $this->retirementProblem($membro, $privado));

                return;
            }

            $valor = $conta['plan']['amount'];
        } else {
            $valor = Money::parse($dados['estimatedValue']);

            if (bccomp($valor, '0', 2) <= 0) {
                $this->addError('estimatedValue', 'O valor do objetivo precisa ser maior que zero.');

                return;
            }
        }

        $investimentos = collect();
        $consorcio = null;

        if ($ligadoAInvestimento) {
            // O id vem do navegador: só vale o que a pessoa enxerga (os escopos do investimento) e que está na lista do formulário (ativo, ou já ligado a este objetivo).
            $ids = array_values(array_unique($dados['linkedInvestmentIds']));
            $jaLigados = $this->editingId !== null ? $this->editable($this->editingId)->investments()->pluck('investment_records.id')->all() : [];
            $investimentos = $this->candidateInvestments($jaLigados)->whereIn('id', $ids)->get();

            if ($investimentos->count() !== count($ids)) {
                $this->addError('linkedInvestmentIds', 'Escolha só investimentos da lista.');

                return;
            }
        }

        if ($ligadoADivida) {
            $consorcio = $this->consorcios()->firstWhere('id', $dados['linkedDebtId']);

            if ($consorcio === null) {
                $this->addError('linkedDebtId', 'Escolha um consórcio da lista (que ainda não esteja ligado a outro objetivo).');

                return;
            }
        }

        $campos = [
            'name' => $dados['name'],
            'estimated_value' => $valor,
            'target_date' => $dados['targetDate'] ?: null,
            'funding_method' => $ligadoADivida ? FundingMethod::Installments : FundingMethod::from($dados['fundingMethod']),
            'installment_amount' => $ligadoADivida
                ? $consorcio->installment_amount
                : (($dados['installmentAmount'] ?? '') !== '' ? Money::parse($dados['installmentAmount']) : null),
            'current_amount' => ($dados['currentAmount'] ?? '') !== '' && ! $ligadoAInvestimento && ! $ligadoADivida ? Money::parse($dados['currentAmount']) : '0.00',
            'linked_debt_id' => $consorcio?->id,
        ] + $rendimento + [
            'priority' => (int) ($dados['priority'] ?: ((int) Goal::query()->max('priority') + 1)),
            'status' => GoalStatus::from($dados['status']),
            'notes' => $dados['notes'] ?: null,
            'member_id' => $membro,
            'is_private' => $privado,
        ];

        if ($this->editingId !== null) {
            $objetivo = $this->editable($this->editingId);
            $objetivo->update($campos);

            // Dono e privacidade acompanham o objetivo inteiro: os aportes registrados nasceram com a marca de antes (regra 2).
            if ($objetivo->wasChanged(['member_id', 'is_private'])) {
                GoalContribution::withoutProfileScope()->where('goal_id', $objetivo->id)->update(['member_id' => $objetivo->member_id, 'is_private' => $objetivo->is_private]);
            }
        } else {
            $objetivo = Goal::create($campos + ['created_by_user_id' => auth()->id()]);
        }

        $this->syncInvestments($objetivo, $ligadoAInvestimento ? $investimentos->pluck('id')->all() : null);

        if ($this->isRetirement) {
            // O dono e a privacidade já estão no objetivo: o custo médio é refeito com eles (a regra guarda a foto).
            app(RetirementGoalService::class)->saveRule($objetivo->fresh(), $this->retirementFields());
        } else {
            GoalRetirementRule::query()->where('goal_id', $objetivo->id)->delete();
        }

        $this->showForm = false;
    }

    /**
     * Os campos do rendimento esperado, já em formato de banco; nulo (com o erro no campo) se a combinação não vale. Aposentadoria e consórcio não usam
     * (têm a regra e as parcelas próprias): ficam em 'nenhum'. A taxa informada fica entre 0,01% e 5% ao mês (mais que isso é erro de digitação).
     *
     * @return array{return_source: GoalReturnSource, return_monthly_rate: ?string}|null
     */
    private function returnFields(bool $ligadoAInvestimento, bool $ligadoADivida): ?array
    {
        $fonte = GoalReturnSource::from($this->returnSource);

        if ($this->isRetirement || $ligadoADivida || $fonte === GoalReturnSource::None) {
            return ['return_source' => GoalReturnSource::None, 'return_monthly_rate' => null];
        }

        if ($fonte === GoalReturnSource::Investment) {
            if (! $ligadoAInvestimento) {
                $this->addError('returnSource', 'Para usar a taxa do investimento, ligue o objetivo a um investimento.');

                return null;
            }

            return ['return_source' => $fonte, 'return_monthly_rate' => null];
        }

        $taxa = RetirementCalculator::parsePercent($this->returnMonthlyRate);

        if ($taxa === null || bccomp($taxa, '0.01', 4) < 0 || bccomp($taxa, '5', 4) > 0) {
            $this->addError('returnMonthlyRate', 'Informe um rendimento ao mês entre 0,01% e 5% (ex.: 0,8).');

            return null;
        }

        return ['return_source' => $fonte, 'return_monthly_rate' => $taxa];
    }

    // ------------------------------------------------------------------ aposentadoria

    /** @return array<string, array<int, mixed>> */
    private function retirementRules(): array
    {
        if (! $this->isRetirement) {
            return [];
        }

        $manualCusto = $this->retCostSource === RetirementCostSource::Manual->value;
        $manualTaxa = $this->retRateSource === RetirementRateSource::Manual->value;

        return [
            'retCostSource' => ['required', Rule::enum(RetirementCostSource::class)],
            'retManualCost' => [$manualCusto ? 'required' : 'nullable', 'string', 'max:20', 'regex:/^[0-9.,\s]*$/'],
            'retExtraPercent' => ['required', 'string', 'max:8', 'regex:/^\d+([.,]\d{1,2})?$/'],
            'retRateSource' => ['required', Rule::enum(RetirementRateSource::class)],
            'retManualRate' => [$manualTaxa ? 'required' : 'nullable', 'string', 'max:8', 'regex:/^\d+([.,]\d{1,4})?$/'],
            'retTax' => ['required', 'string', 'max:6', 'regex:/^\d+([.,]\d{1,2})?$/'],
            'retSafety' => ['required', 'string', 'max:6', 'regex:/^\d+([.,]\d{1,2})?$/'],
        ];
    }

    /**
     * Os campos da regra, já em formato de banco. Só chame depois de validar (ou com `retirementInputs`, que confere sozinho).
     *
     * @return array<string, mixed>
     */
    private function retirementFields(): array
    {
        $custo = RetirementCostSource::from($this->retCostSource);
        $taxa = RetirementRateSource::from($this->retRateSource);

        return [
            'cost_source' => $custo,
            'manual_cost' => $custo === RetirementCostSource::Manual ? Money::parse($this->retManualCost) : null,
            'extra_percent' => RetirementCalculator::parsePercent($this->retExtraPercent),
            'rate_source' => $taxa,
            'manual_monthly_rate' => $taxa === RetirementRateSource::Manual ? RetirementCalculator::parsePercent($this->retManualRate) : null,
            'tax_percent' => RetirementCalculator::parsePercent($this->retTax),
            'safety_percent' => RetirementCalculator::parsePercent($this->retSafety),
        ];
    }

    /**
     * Confere o que está no formulário da aposentadoria sem lançar erro (o aviso "Ao salvar" roda a cada tecla) e devolve os campos prontos,
     * ou nulo se algum valor ainda não é número.
     *
     * @return array<string, mixed>|null
     */
    private function retirementInputs(): ?array
    {
        $custo = RetirementCostSource::tryFrom($this->retCostSource);
        $taxa = RetirementRateSource::tryFrom($this->retRateSource);

        if ($custo === null || $taxa === null) {
            return null;
        }

        if ($custo === RetirementCostSource::Manual && ($this->retManualCost === '' || preg_match('/^[0-9.,\s]+$/', $this->retManualCost) !== 1)) {
            return null;
        }

        $extra = RetirementCalculator::parsePercent($this->retExtraPercent);
        $ir = RetirementCalculator::parsePercent($this->retTax);
        $margem = RetirementCalculator::parsePercent($this->retSafety);
        $manual = $taxa === RetirementRateSource::Manual ? RetirementCalculator::parsePercent($this->retManualRate) : null;

        if ($extra === null || $ir === null || $margem === null || ($taxa === RetirementRateSource::Manual && $manual === null)) {
            return null;
        }

        return ['custo' => $custo, 'taxa' => $taxa, 'extra' => $extra, 'ir' => $ir, 'margem' => $margem, 'manual' => $manual];
    }

    /** A conta da aposentadoria com o que está no formulário (a mesma do serviço que grava), ou nulo se não dá para calcular. */
    private function retirementPreview(?string $membro, bool $privado): ?array
    {
        $in = $this->retirementInputs();

        if ($in === null) {
            return null;
        }

        return app(RetirementGoalService::class)->preview(
            $in['custo'],
            $in['custo'] === RetirementCostSource::Manual ? Money::parse($this->retManualCost) : null,
            $in['extra'],
            $in['taxa'],
            $in['manual'],
            $in['ir'],
            $in['margem'],
            $membro,
            $privado,
        );
    }

    /** Por que a conta não saiu, em linguagem de quem preenche. */
    private function retirementProblem(?string $membro, bool $privado): string
    {
        $in = $this->retirementInputs();

        if ($in === null) {
            return 'Confira os números da aposentadoria: todos precisam ser valores válidos.';
        }

        if (bccomp(bcadd($in['ir'], $in['margem'], 2), '100', 2) >= 0) {
            return 'O imposto de renda e a margem de segurança, somados, precisam ficar abaixo de 100%.';
        }

        $service = app(RetirementGoalService::class);

        if ($service->monthlyRate($in['taxa'], $in['manual']) === null) {
            return $in['taxa'] === RetirementRateSource::Selic
                ? 'A Selic de hoje ainda não está disponível. Informe uma taxa ou tente de novo mais tarde.'
                : 'Informe um rendimento ao mês maior que zero.';
        }

        if ($in['custo']->isAverage() && bccomp($service->averageCost($in['custo'], $membro, $privado), '0', 2) <= 0) {
            return 'Ainda não há gastos nos meses fechados para calcular a média. Informe o custo de vida à mão.';
        }

        return 'O custo de vida precisa ser maior que zero.';
    }

    /** @return list<string> o passo a passo do valor calculado, para o quadro "Ao salvar" */
    private function retirementLines(array $conta): array
    {
        $plano = $conta['plan'];
        $custo = RetirementCostSource::from($this->retCostSource);
        $extra = (float) $plano['extra_percent'];
        $origem = $custo === RetirementCostSource::Manual
            ? 'valor informado'
            : ($custo === RetirementCostSource::AverageEssential ? 'média dos gastos essenciais dos meses fechados' : 'média de tudo o que foi gasto nos meses fechados, sem aportes');

        $linhas = [];
        $linhas[] = 'Custo de vida de '.Money::format($plano['base_cost']).' por mês ('.$origem.')'
            .($extra > 0 ? ', mais '.$this->pct($plano['extra_percent'], 2).'%' : '')
            .': renda líquida desejada de '.Money::format($plano['desired_net']).' por mês.';

        $linhas[] = 'Rendimento considerado: '.$this->pct($plano['monthly_rate_percent'], 4).'% ao mês'
            .($conta['annual_selic'] !== null ? ' (Selic de hoje, '.$this->pct($conta['annual_selic'], 2).'% ao ano)' : ' (taxa informada)')
            .'. Tirando '.$this->pct($plano['haircut_percent'], 2).'% do rendimento (imposto de renda e margem de segurança), sobram '.$this->pct($plano['net_rate_percent'], 4).'% ao mês.';

        $linhas[] = 'Montante necessário: '.Money::format($plano['amount']).'. Ele rende '.Money::format($plano['gross_needed']).' por mês; '
            .Money::format($plano['deductions']).' ficam com o imposto e a margem, e '.Money::format($plano['desired_net']).' chegam líquidos.';

        if ($conta['annual_selic'] !== null) {
            $linhas[] = 'O valor acompanha a Selic: quando a taxa mudar, o Cerne refaz o valor do objetivo sozinho.';
        }

        if ($extra <= 0) {
            $linhas[] = self::INFLATION_WARNING;
        }

        return $linhas;
    }

    /**
     * Quanto guardar por mês até a aposentadoria (a MESMA conta da lista: Goal::monthlyNeeded) e o que acontece se a regra de orçamento não comportar.
     *
     * @return list<string>
     */
    private function retirementContributionLines(Goal $objetivo, ?string $mensal, string $taxa): array
    {
        if ($objetivo->target_date === null) {
            return ['Sem a data da aposentadoria o Cerne não calcula quanto guardar por mês. Informe a data para salvar.'];
        }

        if ($mensal === null) {
            return ['A data da aposentadoria já passou: informe uma data futura para o Cerne calcular quanto guardar por mês.'];
        }

        if (bccomp($mensal, '0', 2) <= 0) {
            return ['O que já está guardado ('.Money::format($objetivo->accumulated()).'), só rendendo, chega ao montante até '.$objetivo->target_date->format('m/Y').': não é preciso guardar mais por mês.'];
        }

        return [
            'Para chegar a '.Money::format($objetivo->estimated_value).' em '.$objetivo->target_date->format('m/Y').', é preciso guardar cerca de '.Money::format($mensal).' por mês. A conta considera o que já está guardado ('
                .Money::format($objetivo->accumulated()).') e cada aporte rendendo '.$this->pct($taxa, 4).'% ao mês, com juros sobre juros e sem retirar nada até lá.',
            'Esse aporte concorre com seus outros objetivos pelo que a regra de orçamento reserva a Objetivos. Se não couber, o objetivo é salvo mesmo assim, o Cerne mostra o aviso de ajuste e repete o aviso a cada 7 dias para você e para o seu consultor, até a regra ou o objetivo ser ajustado.',
        ];
    }

    private function pct(string $valor, int $casas): string
    {
        return number_format((float) $valor, $casas, ',', '.');
    }

    /**
     * Grava as ligações do objetivo com investimentos. Mexe só no que a pessoa enxerga: um investimento privado do cônjuge, ligado a um objetivo
     * do casal, continua ligado quando o outro edita (senão salvar apagaria, sem aviso, o que ele nem vê). Trocar para "dinheiro informado" ou
     * "consórcio" (`$ids` nulo) desfaz todas as ligações, inclusive as que a pessoa não enxerga: o objetivo deixou de avançar por investimento.
     *
     * @param  list<string>|null  $ids
     */
    private function syncInvestments(Goal $objetivo, ?array $ids): void
    {
        if ($ids === null) {
            DB::table('goal_investment')->where('goal_id', $objetivo->id)->delete();

            return;
        }

        $visiveis = $objetivo->investments()->pluck('investment_records.id')->all();

        $objetivo->investments()->detach(array_values(array_diff($visiveis, $ids)));
        $objetivo->investments()->syncWithoutDetaching(array_values(array_diff($ids, $visiveis)));
    }

    /** Os investimentos que o formulário oferece: os ativos e os que já estão ligados ao objetivo (mesmo que depois tenham sido encerrados). */
    private function candidateInvestments(array $jaLigados)
    {
        return InvestmentRecord::query()->where(fn ($q) => $q->active()->orWhereIn('id', $jaLigados));
    }

    // ------------------------------------------------------------------ ações

    public function delete(string $id): void
    {
        $this->editable($id)->delete();

        $this->showForm = false;
    }

    public function markAchieved(string $id): void
    {
        $this->editable($id)->update(['status' => GoalStatus::Achieved]);
    }

    public function reopen(string $id): void
    {
        $this->editable($id)->update(['status' => GoalStatus::Active]);
    }

    /** O objetivo, só se a pessoa pode mexer nele (o de outro membro, privado, nem aparece). */
    private function editable(string $id): Goal
    {
        $objetivo = Goal::query()->findOrFail($id);

        abort_unless($objetivo->isEditableByCurrentMember(), 403);

        return $objetivo;
    }

    /** @return Collection<int, ProfileMember> */
    private function membros(): Collection
    {
        return ProfileMember::query()
            ->where('profile_id', app(ProfileContext::class)->profileId())
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /** Consórcios ativos que ainda não têm objetivo (um consórcio, um objetivo), mais o deste objetivo, quando se edita. */
    private function consorcios(): Collection
    {
        $ocupados = Goal::query()->whereNotNull('linked_debt_id')
            ->when($this->editingId, fn ($q) => $q->where('id', '!=', $this->editingId))
            ->pluck('linked_debt_id');

        return Debt::query()
            ->where('kind', DebtKind::Consortium->value)
            ->where('status', DebtStatus::Active->value)
            ->whereNotIn('id', $ocupados)
            ->orderBy('name')
            ->get();
    }

    /**
     * O que "Salvar" vai deixar na tela de objetivos, com o que a pessoa digitou. Monta um Goal sem gravar e usa os mesmos métodos que a lista
     * (`accumulated`, `progressPercentage`, `monthlyNeeded`), então o número do aviso é o que a lista vai mostrar depois de salvar.
     *
     * @return list<string>
     */
    private function goalConsequence(): array
    {
        if (! $this->showForm) {
            return [];
        }

        $linhasAposentadoria = [];
        $conta = null;

        if ($this->isRetirement) {
            $membroDaConta = $this->memberId !== '' && $this->membros()->contains('id', $this->memberId) ? $this->memberId : null;
            $conta = $this->retirementPreview($membroDaConta, $membroDaConta !== null && $this->isPrivate);

            if ($conta === null) {
                return [$this->retirementProblem($membroDaConta, $membroDaConta !== null && $this->isPrivate)];
            }

            $valor = $conta['plan']['amount'];
            $linhasAposentadoria = $this->retirementLines($conta);
        } else {
            $valor = Money::parse($this->estimatedValue);

            if (bccomp($valor, '0', 2) <= 0 || preg_match('/^[0-9.,\s]+$/', $this->estimatedValue) !== 1) {
                return [];
            }
        }

        $investimentos = $this->linkType === 'investment' && $this->linkedInvestmentIds !== [] ? InvestmentRecord::query()->whereIn('id', $this->linkedInvestmentIds)->get() : collect();
        $consorcio = $this->linkType === 'debt' && $this->linkedDebtId !== '' ? $this->consorcios()->firstWhere('id', $this->linkedDebtId) : null;
        $semLigacao = $investimentos->isEmpty() && $consorcio === null;

        $objetivo = (new Goal)->forceFill([
            'estimated_value' => $valor,
            'target_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->targetDate) === 1 ? $this->targetDate : null,
            'current_amount' => $semLigacao && preg_match('/^[0-9.,\s]+$/', $this->currentAmount) === 1 ? Money::parse($this->currentAmount) : '0.00',
            'installment_amount' => $consorcio === null && preg_match('/^[0-9.,\s]+$/', $this->installmentAmount) === 1 && $this->installmentAmount !== '' ? Money::parse($this->installmentAmount) : null,
            'linked_debt_id' => $consorcio?->id,
            'return_source' => GoalReturnSource::tryFrom($this->returnSource) ?? GoalReturnSource::None,
            'return_monthly_rate' => RetirementCalculator::parsePercent($this->returnMonthlyRate),
        ]);
        $objetivo->setRelation('investments', $investimentos);
        $objetivo->setRelation('linkedDebt', $consorcio);

        if ($conta !== null) {
            // A taxa do aviso é a que vai ser gravada: o aporte sai da mesma conta que a lista usa (Goal::monthlyNeeded).
            $objetivo->setRelation('retirementRule', new GoalRetirementRule(['monthly_rate' => $conta['rate_percent']]));
        }

        $linhas = $linhasAposentadoria;
        $pct = number_format($objetivo->progressPercentage(), 1, ',', '.').'%';

        if ($investimentos->isNotEmpty()) {
            $origem = $investimentos->count() === 1
                ? 'do saldo de '.$investimentos->first()->displayName()
                : 'da soma dos saldos de '.$investimentos->count().' investimentos ('.$investimentos->map->displayName()->implode(', ').')';
            $linhas[] = 'O avanço vem '.$origem.': '.Money::format($objetivo->accumulated()).' de '.Money::format($valor).' ('.$pct.'). Você não precisa informar quanto já tem.';
        } elseif ($consorcio !== null) {
            $progresso = $objetivo->installmentProgress();
            $linhas[] = 'O avanço vem das parcelas pagas do consórcio: '.$progresso['paid'].' de '.$progresso['total'].' ('.$pct.' de '.Money::format($valor).').';
        } else {
            $linhas[] = 'Com '.Money::format($objetivo->accumulated()).' de '.Money::format($valor).', o objetivo fica em '.$pct.'.';
        }

        $falta = $objetivo->remaining();

        if (bccomp($falta, '0', 2) > 0) {
            $mensal = $objetivo->monthlyNeeded();

            if ($conta !== null) {
                array_push($linhas, ...$this->retirementContributionLines($objetivo, $mensal, $conta['rate_percent']));
            } elseif ($mensal !== null) {
                $linhas[] = 'Faltam '.Money::format($falta).' até '.$objetivo->target_date->format('d/m/Y').': cerca de '.Money::format($mensal).' por mês.';
            } elseif ($objetivo->target_date !== null) {
                $linhas[] = 'A data-alvo já passou, então o Cerne não calcula quanto guardar por mês.';
            } elseif (($vencimento = $objetivo->maturityHint()) !== null) {
                $linhas[] = 'O investimento '.$vencimento['name'].' vence em '.$vencimento['date']->format('d/m/Y').'. Para chegar lá até o vencimento, guarde cerca de '.Money::format($vencimento['monthly']).' por mês.';
            } elseif (($cenarios = $objetivo->scenarios()) !== []) {
                $linhas[] = 'Sem data-alvo nem valor por mês, o Cerne mostra o que seria preciso guardar por mês: '.self::scenarioText($cenarios).'.';
            } else {
                $linhas[] = 'Sem data-alvo, o Cerne não calcula quanto guardar por mês.';
            }

            $linhas = array_merge($linhas, $this->returnLines($objetivo));
        }

        // A previsão com o aporte informado: a MESMA conta da lista (Goal::forecastLine). Na aposentadoria ela não vale: não conta rendimento.
        $previsao = $conta !== null ? null : $objetivo->forecastLine();

        if ($previsao !== null) {
            $linhas[] = $previsao;
        }

        if ($this->editingId !== null) {
            $antes = Goal::query()->find($this->editingId);

            if (! $semLigacao && $antes !== null && ! $antes->hasInvestmentLinks() && $antes->linked_debt_id === null && bccomp((string) $antes->current_amount, '0', 2) > 0) {
                $linhas[] = 'O valor que estava em "Quanto já tem" ('.Money::format($antes->current_amount).') deixa de valer: o avanço passa a vir da ligação escolhida.';
            }

            if ($this->status === GoalStatus::Achieved->value && $antes?->status !== GoalStatus::Achieved) {
                $linhas[] = 'Conquistado: o objetivo sai da lista em andamento e deixa de entrar nos totais do topo. Você pode reabrir depois.';
            }
        }

        if ($this->memberId !== '' && $this->isPrivate) {
            $nome = $this->membros()->firstWhere('id', $this->memberId)?->name ?? 'a pessoa escolhida';
            $linhas[] = 'Só '.$nome.' e o consultor verão este objetivo.';
        }

        return $linhas;
    }

    /** "em 2 anos, R$ 20.000,00 por mês; em 3 anos, ...": os cenários de Goal::scenarios em uma frase (a mesma na lista e no "Ao salvar"). */
    public static function scenarioText(array $cenarios): string
    {
        return collect($cenarios)->map(fn (array $c) => 'em '.$c['years'].' anos, '.Money::format($c['monthly']).' por mês')->implode('; ');
    }

    /**
     * As linhas do "Ao salvar" sobre o rendimento: o que está sendo considerado (estimativa, antes do imposto) ou por que não foi possível usar a
     * taxa do investimento. Vazio quando o objetivo não usa rendimento.
     *
     * @return list<string>
     */
    private function returnLines(Goal $objetivo): array
    {
        $retorno = $objetivo->expectedReturn();

        if ($retorno === null) {
            return [];
        }

        if ($retorno['rate'] === null) {
            return [$retorno['problem']];
        }

        $linhas = ['Rendimento considerado: '.$retorno['text'].'. É uma estimativa: o rendimento real pode ser diferente, e o imposto de renda não está descontado.'];

        if (($cenarios = $objetivo->returnScenarios()) !== null) {
            $linhas[] = self::returnScenarioLine($objetivo, $cenarios);
        }

        return $linhas;
    }

    /**
     * Os três cenários de um fundo em uma frase (a mesma na lista e no "Ao salvar"): em que mês chega guardando o valor combinado ou quanto guardar por
     * mês até a data. É o que o fundo vem rendendo, não uma promessa.
     *
     * @param  list<array{label: string, rate: string, months: ?int, monthly: ?string}>  $cenarios
     */
    public static function returnScenarioLine(Goal $objetivo, array $cenarios): string
    {
        if ($cenarios[0]['months'] !== null) {
            $partes = collect($cenarios)->map(function (array $c) {
                $chegada = $c['months'] >= \App\Support\Retirement\RetirementCalculator::TOO_LONG_MONTHS ? 'só depois de 50 anos' : ($c['months'] === 0 ? 'já chega' : 'chega em '.now()->addMonthsNoOverflow($c['months'])->format('m/Y'));

                return mb_strtolower($c['label']).' ('.rtrim(rtrim(number_format((float) $c['rate'], 4, ',', '.'), '0'), ',').'% ao mês), '.$chegada;
            })->implode('; ');

            return 'Guardando '.Money::format((string) $objetivo->installment_amount).' por mês, pelo que o fundo vem rendendo: '.$partes.'.';
        }

        $partes = collect($cenarios)->map(fn (array $c) => mb_strtolower($c['label']).' ('.rtrim(rtrim(number_format((float) $c['rate'], 4, ',', '.'), '0'), ',').'% ao mês), '.Money::format((string) $c['monthly']).' por mês')->implode('; ');

        return 'Para chegar até '.$objetivo->target_date->format('d/m/Y').', pelo que o fundo vem rendendo: '.$partes.'.';
    }

    // ------------------------------------------------------------------ leitura

    /** @return Collection<int, Goal> */
    public function getGoalsProperty(): Collection
    {
        return Goal::query()
            ->active()
            ->byPriority()
            ->withContributionTotal()
            ->withInvestmentCount()
            ->with('member', 'investments', 'linkedDebt', 'retirementRule')
            ->get();
    }

    /**
     * A conta de cada objetivo de aposentadoria da lista, pela foto guardada na regra (mesma conta do serviço): renda líquida desejada,
     * rendimento e montante. Sem consulta a lançamentos.
     *
     * @return array<string, array<string, string>>
     */
    public function getRetirementPlansProperty(): array
    {
        return $this->goals->filter(fn (Goal $g) => $g->retirementRule !== null)->mapWithKeys(function (Goal $g) {
            $regra = $g->retirementRule;
            $base = $regra->cost_source === RetirementCostSource::Manual ? (string) $regra->manual_cost : (string) $regra->base_cost;
            $plano = $regra->monthly_rate === null ? null : RetirementCalculator::plan($base, (string) $regra->extra_percent, (string) $regra->monthly_rate, (string) $regra->tax_percent, (string) $regra->safety_percent);

            return $plano === null ? [] : [$g->id => $plano + ['selic' => $regra->rate_source === RetirementRateSource::Selic ? '1' : '0']];
        })->all();
    }

    /**
     * Os objetivos de aposentadoria cujo aporte mensal não cabe no que a regra de orçamento reserva a Objetivos (RetirementFundingService), pelo id do
     * objetivo. Calculado sob o contexto de quem olha. Falha na conta não derruba a tela (anotada).
     *
     * @return array<string, array{goal: Goal, needed: string, reserved: string, missing: string}>
     */
    public function getRetirementShortfallsProperty(): array
    {
        if ($this->goals->filter(fn (Goal $g) => $g->retirementRule !== null && $g->target_date !== null)->isEmpty()) {
            return [];
        }

        try {
            return app(RetirementFundingService::class)->shortfalls();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * A idade na data da aposentadoria, pela data de nascimento de quem é o objetivo (a pessoa escolhida; no objetivo do casal, quem está na tela).
     * `age` é nulo sem data de nascimento ou sem data da aposentadoria; `hasBirthdate` diz se falta pedir o cadastro em Minha conta.
     *
     * @return array{name: ?string, hasBirthdate: bool, age: ?int}
     */
    private function ageAtRetirement(): array
    {
        $membro = $this->memberId !== '' ? $this->membros()->firstWhere('id', $this->memberId) : $this->membros()->firstWhere('id', app(ProfileContext::class)->memberId());
        $nascimento = $membro?->birthdate;
        $data = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->targetDate) === 1 ? \Carbon\CarbonImmutable::parse($this->targetDate) : null;

        return [
            'name' => $membro?->name,
            'hasBirthdate' => $nascimento !== null,
            'age' => $nascimento !== null && $data !== null && $data->greaterThan($nascimento) ? (int) floor($nascimento->diffInYears($data)) : null,
        ];
    }

    /** @return Collection<int, Goal> */
    public function getAchievedProperty(): Collection
    {
        return Goal::query()
            ->where('status', GoalStatus::Achieved)
            ->withContributionTotal()
            ->withInvestmentCount()
            ->with('member', 'investments', 'retirementRule')
            ->get();
    }

    public function getTotalTargetProperty(): string
    {
        return Money::sum($this->goals->pluck('estimated_value'));
    }

    public function getTotalAccumulatedProperty(): string
    {
        return Money::sum($this->goals->map(fn (Goal $g) => $g->accumulated()));
    }

    /** Soma do que precisa ser guardado por mês para cumprir os prazos. */
    public function getTotalMonthlyNeededProperty(): string
    {
        return Money::sum(
            $this->goals->map(fn (Goal $g) => $g->monthlyNeeded())->filter()
        );
    }

    /** O histórico de aportes (outro componente) gravou ou excluiu: os totais e a previsão precisam ler de novo. */
    #[\Livewire\Attributes\On('goals-changed')]
    public function refreshList(): void {}

    public function render()
    {
        return view('livewire.goals.goals-index', [
            'goals' => $this->goals,
            'achieved' => $this->achieved,
            'totalTarget' => $this->totalTarget,
            'totalAccumulated' => $this->totalAccumulated,
            'totalMonthlyNeeded' => $this->totalMonthlyNeeded,
            'membros' => $this->membros(),
            'investimentos' => $this->showForm ? $this->candidateInvestments($this->linkedInvestmentIds)->orderBy('institution')->orderBy('name')->get() : collect(),
            'consorcios' => $this->showForm ? $this->consorcios() : collect(),
            'metodos' => FundingMethod::options(),
            'goalConsequence' => $this->goalConsequence(),
            'retirementPlans' => $this->retirementPlans,
            'retirementShortfalls' => $this->retirementShortfalls,
            'retirementAge' => $this->showForm && $this->isRetirement ? $this->ageAtRetirement() : null,
            'costSources' => RetirementCostSource::options(),
            'selicAnnual' => app(\App\Services\SelicRateService::class)->latestAnnual(),
            'selicMonthly' => app(\App\Services\SelicRateService::class)->monthlyPercent(),
            // Ritmo real x planejado, medido em uma consulta para a lista toda (GoalPaceService::forGoals); só os atrasados trazem a faixa.
            'ritmos' => app(GoalPaceService::class)->forGoals($this->goals),
            'paceService' => app(GoalPaceService::class),
        ]);
    }
}
