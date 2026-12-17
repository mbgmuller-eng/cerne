<?php

namespace App\Models;

use App\Enums\FundingMethod;
use App\Enums\GoalReturnSource;
use App\Enums\GoalStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToProfile;
use App\Models\Concerns\InvalidatesDashboard;
use App\Models\Concerns\RespectsMemberPrivacy;
use App\Services\Investments\InvestmentReturnResolver;
use App\Support\Money;
use App\Support\Retirement\RetirementCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'profile_id', 'member_id', 'name', 'priority', 'estimated_value', 'target_date',
    'funding_method', 'installment_amount', 'return_source', 'return_monthly_rate', 'current_amount', 'linked_debt_id',
    'status', 'notes', 'created_by_user_id', 'is_private',
])]
class Goal extends Model
{
    use Auditable, BelongsToProfile, InvalidatesDashboard, HasFactory, HasUuids, RespectsMemberPrivacy, \App\Models\Concerns\VisibleToFamily;

    protected function casts(): array
    {
        return [
            'funding_method' => FundingMethod::class,
            'status' => GoalStatus::class,
            'priority' => 'integer',
            'estimated_value' => 'decimal:2',
            'installment_amount' => 'decimal:2',
            'return_source' => GoalReturnSource::class,
            'return_monthly_rate' => 'decimal:4',
            'current_amount' => 'decimal:2',
            'target_date' => 'date',
            'is_private' => 'boolean',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(ProfileMember::class, 'member_id');
    }

    /**
     * Os investimentos cujo saldo faz o objetivo avançar (tabela `goal_investment`). Lê sob os escopos do investimento: quem não enxerga um
     * investimento (privado do cônjuge) não o soma, então o total nunca entrega por subtração o que a privacidade esconde. Quem só precisa saber
     * SE há ligação usa `hasInvestmentLinks()`, que não depende do que a pessoa enxerga.
     */
    public function investments(): BelongsToMany
    {
        return $this->belongsToMany(InvestmentRecord::class, 'goal_investment', 'goal_id', 'investment_id');
    }

    /** Traz, numa só consulta, quantos investimentos o objetivo tem ligados (`investments_count`, sem os escopos: é só a existência da ligação). */
    public function scopeWithInvestmentCount(Builder $query): Builder
    {
        return $query->withCount(['investments as investments_count' => fn ($q) => $q->withoutGlobalScopes()]);
    }

    /** O objetivo avança pelo saldo de investimentos? Independe de a pessoa enxergar cada um deles. */
    public function hasInvestmentLinks(): bool
    {
        if (array_key_exists('investments_count', $this->attributes)) {
            return (int) $this->attributes['investments_count'] > 0;
        }

        if ($this->relationLoaded('investments')) {
            return $this->investments->isNotEmpty();
        }

        return $this->exists && DB::table('goal_investment')->where('goal_id', $this->getKey())->exists();
    }

    /** O consórcio que financia este objetivo: o progresso é pelas parcelas pagas, não pelo dinheiro. */
    public function linkedDebt(): BelongsTo
    {
        return $this->belongsTo(Debt::class, 'linked_debt_id');
    }

    /** A regra de aposentadoria, quando o valor do objetivo é calculado por ela (ver RetirementGoalService). Carregue com `with('retirementRule')` em listas. */
    public function retirementRule(): HasOne
    {
        return $this->hasOne(GoalRetirementRule::class);
    }

    /** O objetivo de aposentadoria? (a regra precisa estar carregada ou ser pedida) */
    public function isRetirement(): bool
    {
        return $this->retirementRule !== null;
    }
    /** Aportes e retiradas registrados (só valem para o objetivo sem ligação a investimento ou consórcio). */
    public function contributions(): HasMany
    {
        return $this->hasMany(GoalContribution::class)->orderByDesc('contributed_on')->orderByDesc('created_at');
    }

    /**
     * Traz a soma dos aportes numa só consulta (`contributions_total`): a lista, o painel e a tela da família percorrem vários objetivos, e uma
     * soma por objetivo seria uma consulta a mais para cada um.
     */
    public function scopeWithContributionTotal(Builder $query): Builder
    {
        return $query->withSum('contributions as contributions_total', 'amount');
    }

    /** Este objetivo guarda histórico de aportes? Não quando o avanço vem de investimento ou de consórcio. */
    public function acceptsContributions(): bool
    {
        return ! $this->hasInvestmentLinks() && $this->linked_debt_id === null;
    }

    public function usesInstallments(): bool
    {
        return $this->linked_debt_id !== null && $this->linkedDebt !== null && $this->linkedDebt->term > 0;
    }

    /** @return array{paid: int, total: int} */
    public function installmentProgress(): array
    {
        return ['paid' => $this->linkedDebt->paidCount(), 'total' => (int) $this->linkedDebt->term];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', GoalStatus::Active);
    }

    public function scopeByPriority(Builder $query): Builder
    {
        return $query->orderBy('priority')->orderBy('target_date');
    }

    /**
     * Valor acumulado. Havendo investimento vinculado, a soma dos saldos deles é a fonte da
     * verdade — manter dois números à mão é garantia de divergirem.
     */
    public function accumulated(): string
    {
        // Objetivo ligado a consórcio: o avanço é a fração das parcelas já pagas, aplicada ao valor do objetivo. Não é dinheiro
        // guardado (o que se paga no consórcio não vira patrimônio); serve para o progresso e os totais seguirem coerentes.
        if ($this->usesInstallments()) {
            $p = $this->installmentProgress();

            return $p['total'] > 0 ? Money::parse(bcdiv(bcmul($this->estimated_value, (string) $p['paid'], 4), (string) $p['total'], 4)) : '0.00';
        }

        // Ligado a investimentos: a SOMA dos saldos que a pessoa enxerga (vários investimentos somam; o saldo inteiro de cada um).
        if ($this->hasInvestmentLinks()) {
            return $this->relationLoaded('investments')
                ? Money::sum($this->investments->pluck('current_amount'))
                : Money::parse((string) $this->investments()->sum('investment_records.current_amount'));
        }

        // Sem ligação: o saldo inicial (`current_amount`) mais os aportes registrados, nunca abaixo de zero.
        $aportes = $this->getAttribute('contributions_total') ?? ($this->exists ? $this->contributions()->sum('amount') : 0);
        $total = bcadd((string) $this->current_amount, Money::parse((string) $aportes), 2);

        return bccomp($total, '0', 2) > 0 ? $total : '0.00';
    }

    public function progressPercentage(): float
    {
        return min(100, Money::percentageOf($this->accumulated(), $this->estimated_value));
    }

    public function remaining(): string
    {
        $falta = bcsub($this->estimated_value, $this->accumulated(), 2);

        return bccomp($falta, '0', 2) > 0 ? $falta : '0.00';
    }

    /**
     * Quanto guardar por mês para chegar na data-alvo.
     *
     * Devolve null quando não há data ou o prazo já passou — nesses casos
     * não existe parcela mensal a sugerir, e inventar um número seria
     * pior do que não mostrar nada.
     */
    public function monthlyNeeded(): ?string
    {
        if ($this->target_date === null || $this->target_date->isPast()) {
            return null;
        }

        return $this->neededFor(max(1, (int) ceil(now()->diffInMonths($this->target_date))));
    }

    /**
     * Quanto guardar por mês para chegar ao valor em `$meses`. Com rendimento conhecido, o que já está guardado e cada aporte rendem a taxa
     * (juros sobre juros, aporte no fim do mês); sem ele, é a divisão simples do que falta.
     *
     * Aposentadoria: a taxa é a da regra, e só vale com a regra CARREGADA (`with('retirementRule')`): quem percorre objetivos já a carrega, e sem
     * ela a conta cairia na divisão simples sem avisar. Os outros objetivos usam `expectedReturn()` (taxa informada ou do investimento ligado).
     */
    private function neededFor(int $meses): string
    {
        $taxa = $this->relationLoaded('retirementRule') && $this->retirementRule?->monthly_rate !== null
            ? (string) $this->retirementRule->monthly_rate
            : ($this->expectedReturn()['rate'] ?? null);

        if ($taxa !== null) {
            return RetirementCalculator::monthlyContribution((string) $this->estimated_value, $this->accumulated(), $taxa, $meses);
        }

        return Money::parse(bcdiv($this->remaining(), (string) $meses, 2));
    }

    /**
     * O rendimento que o objetivo considera ao projetar (decisão do dono, 2026-12-17): nenhum, uma taxa informada ou a taxa do investimento ligado.
     * Sempre ESTIMATIVA, bruta (antes do imposto de renda). Nulo quando não há rendimento a considerar: fonte "nenhum", consórcio (avança por
     * parcela) e aposentadoria (tem a regra própria, com a Selic).
     *
     * A taxa do investimento vem do `InvestmentReturnResolver` e só vale quando o Cerne a LÊ: histórico de cotas do fundo na CVM (com CNPJ), ou a
     * taxa contratada digitada (prefixada, % do CDI, CDI mais taxa, IPCA mais taxa). Do contrário `rate` é nulo e `problem` diz o porquê, para a tela
     * pedir uma taxa informada em vez de chutar. Com vários investimentos, média ponderada pelo saldo (só os que a pessoa enxerga, como no total
     * acumulado). `low` e `high` são o cenário conservador e o otimista: diferem da `rate` (a central) só quando a origem é o histórico de um fundo.
     * Precisa de `investments` carregado (nunca consulta sozinho). O resultado é guardado no próprio objeto: a tela pergunta várias vezes por render.
     *
     * @return array{rate: ?string, low: ?string, high: ?string, text: ?string, problem: ?string}|null
     */
    public function expectedReturn(): ?array
    {
        if ($this->usesInstallments() || ($this->relationLoaded('retirementRule') && $this->retirementRule !== null)) {
            return null;
        }

        $fonte = $this->return_source ?? GoalReturnSource::None;

        if ($fonte === GoalReturnSource::Manual) {
            $taxa = $this->return_monthly_rate;

            if ($taxa === null || bccomp((string) $taxa, '0', 4) <= 0) {
                return null;
            }

            return ['rate' => (string) $taxa, 'low' => (string) $taxa, 'high' => (string) $taxa, 'text' => self::percentText((string) $taxa).' ao mês, informado por você, antes do imposto', 'problem' => null];
        }

        if ($fonte !== GoalReturnSource::Investment || ! $this->relationLoaded('investments') || $this->investments->isEmpty()) {
            return null;
        }

        $chave = $this->investments->map(fn ($i) => $i->id.'|'.$i->current_amount.'|'.$i->return_rate.'|'.$i->fund_cnpj.'|'.$i->purchase_date)->implode(';');

        if ($this->returnCache !== null && $this->returnCache['key'] === $chave) {
            return $this->returnCache['value'];
        }

        $resolvedor = app(InvestmentReturnResolver::class);
        $pesos = '0';
        $somas = ['central' => '0', 'low' => '0', 'high' => '0'];
        $origens = [];

        foreach ($this->investments as $investimento) {
            $r = $resolvedor->resolve($investimento);

            if ($r['central'] === null) {
                $valor = ['rate' => null, 'low' => null, 'high' => null, 'text' => null, 'problem' => 'Em '.$investimento->name.', '.$r['problem'].'. Informe uma taxa ao mês ou ajuste o investimento.'];
                $this->returnCache = ['key' => $chave, 'value' => $valor];

                return $valor;
            }

            // Sem saldo não há peso: todos valem igual, em vez de dividir por zero.
            $peso = bccomp((string) $investimento->current_amount, '0', 2) > 0 ? (string) $investimento->current_amount : '0.01';
            $pesos = bcadd($pesos, $peso, 2);

            foreach (['central', 'low', 'high'] as $cenario) {
                $somas[$cenario] = bcadd($somas[$cenario], bcmul($r[$cenario], $peso, 8), 8);
            }

            $origens[] = [$investimento->name, $r['detail']];
        }

        $media = fn (string $soma) => number_format((float) bcdiv($soma, $pesos, 8), 4, '.', '');
        $central = $media($somas['central']);
        $origem = count($origens) === 1
            ? 'do investimento '.$origens[0][0].' ('.$origens[0][1].')'
            : 'média dos '.count($origens).' investimentos ligados, pelo saldo de cada um';

        $valor = [
            'rate' => $central, 'low' => $media($somas['low']), 'high' => $media($somas['high']),
            'text' => self::percentText($central).' ao mês, '.$origem.', antes do imposto', 'problem' => null,
        ];
        $this->returnCache = ['key' => $chave, 'value' => $valor];

        return $valor;
    }

    /** O último resultado de `expectedReturn()` e as entradas dele (se algo mudar, a conta é refeita). @var array{key: string, value: ?array}|null */
    private ?array $returnCache = null;

    /**
     * Os três cenários de um fundo (histórico de cotas da CVM): conservador (mês ruim típico), central (mediana) e otimista (mês bom típico).
     * Com "quanto vou guardar por mês", em quantos meses o objetivo chega em cada um; com data-alvo, quanto guardar por mês em cada um. Nulo quando o
     * rendimento não tem cenários (taxa contratada ou informada) ou não há o que projetar.
     *
     * @return list<array{label: string, rate: string, months: ?int, monthly: ?string}>|null
     */
    public function returnScenarios(): ?array
    {
        $r = $this->expectedReturn();

        if ($r === null || $r['rate'] === null || ($r['low'] === $r['rate'] && $r['high'] === $r['rate']) || $this->isAchieved()) {
            return null;
        }

        $aporte = $this->installment_amount !== null && bccomp((string) $this->installment_amount, '0', 2) > 0 ? (string) $this->installment_amount : null;
        $meses = $this->target_date !== null && $this->target_date->isFuture() ? max(1, (int) ceil(now()->diffInMonths($this->target_date))) : null;

        if ($aporte === null && $meses === null) {
            return null;
        }

        return array_map(function (array $c) use ($aporte, $meses) {
            return [
                'label' => $c[0],
                'rate' => $c[1],
                'months' => $aporte !== null ? RetirementCalculator::monthsToReach((string) $this->estimated_value, $this->accumulated(), $aporte, $c[1]) : null,
                'monthly' => $aporte === null && $meses !== null ? RetirementCalculator::monthlyContribution((string) $this->estimated_value, $this->accumulated(), $c[1], $meses) : null,
            ];
        }, [['Conservador', $r['low']], ['Central', $r['rate']], ['Otimista', $r['high']]]);
    }
    /** "0.9500" -> "0,95%": o percentual como a pessoa o leria. */
    private static function percentText(string $valor): string
    {
        return rtrim(rtrim(number_format((float) $valor, 4, ',', '.'), '0'), ',').'%';
    }

    /**
     * Sem data e sem "quanto vou guardar por mês", o objetivo não tem como ser projetado: em vez de silêncio, mostra quanto guardar por mês em
     * alguns prazos (2, 3, 5 e 10 anos), com o rendimento que o objetivo tiver. Vazio quando há data, aporte informado, consórcio, aposentadoria
     * ou nada a juntar.
     *
     * @return list<array{years: int, months: int, monthly: string}>
     */
    public function scenarios(): array
    {
        $semAporte = $this->installment_amount === null || bccomp((string) $this->installment_amount, '0', 2) <= 0;

        if ($this->target_date !== null || ! $semAporte || $this->usesInstallments() || $this->isAchieved() || bccomp($this->remaining(), '0', 2) <= 0
            || ($this->relationLoaded('retirementRule') && $this->retirementRule !== null)) {
            return [];
        }

        return array_map(fn (int $anos) => ['years' => $anos, 'months' => $anos * 12, 'monthly' => $this->neededFor($anos * 12)], [2, 3, 5, 10]);
    }

    /**
     * Sem data-alvo, mas com UM investimento ligado que ainda vence no futuro: o vencimento é a data natural do objetivo ("até o CDB vencer, guarde
     * X por mês"). Só sugere, nunca grava a data. Com mais de um vencimento a conta seria uma escolha da pessoa, então não sugere.
     *
     * @return array{name: string, date: CarbonImmutable, months: int, monthly: string}|null
     */
    public function maturityHint(): ?array
    {
        if ($this->target_date !== null || ! $this->relationLoaded('investments') || $this->usesInstallments() || $this->isAchieved()
            || ($this->relationLoaded('retirementRule') && $this->retirementRule !== null)) {
            return null;
        }

        $vencendo = $this->investments->filter(fn ($i) => $i->maturity_date !== null && CarbonImmutable::parse($i->maturity_date)->isFuture())->values();

        if ($vencendo->count() !== 1 || bccomp($this->remaining(), '0', 2) <= 0) {
            return null;
        }

        $data = CarbonImmutable::parse($vencendo[0]->maturity_date);
        $meses = max(1, (int) ceil(now()->diffInMonths($data)));

        return ['name' => (string) $vencendo[0]->name, 'date' => $data, 'months' => $meses, 'monthly' => $this->neededFor($meses)];
    }

    public function isAchieved(): bool
    {
        if ($this->usesInstallments() && $this->status !== GoalStatus::Achieved) {
            $p = $this->installmentProgress();

            return $p['total'] > 0 && $p['paid'] >= $p['total'];
        }

        return $this->status === GoalStatus::Achieved
            || bccomp($this->accumulated(), $this->estimated_value, 2) >= 0;
    }

    /**
     * Previsão no ritmo de "quanto vou guardar por mês" (a coluna `installment_amount`, que a tela chama assim): em que mês o objetivo chega
     * guardando esse valor todo mês, se isso é antes ou depois da data-alvo e quanto falta aumentar para chegar a tempo. Só conta rendimento quando o
     * objetivo tem um (`expectedReturn()`: taxa informada ou do investimento ligado); sem ele, é só o que a pessoa guarda.
     *
     * Nulo quando não há o que prever: sem aporte informado, objetivo já alcançado ou ligado a consórcio (aí o avanço é pelas parcelas pagas).
     *
     * @return array{months: int, date: CarbonImmutable, on_track: ?bool, months_late: ?int, extra_needed: ?string, too_long: bool, return_text: ?string}|null
     */
    public function forecast(?CarbonImmutable $hoje = null): ?array
    {
        if ($this->usesInstallments() || $this->isAchieved()) {
            return null;
        }

        $mensal = $this->installment_amount;
        $falta = $this->remaining();

        if ($mensal === null || bccomp((string) $mensal, '0', 2) <= 0 || bccomp($falta, '0', 2) <= 0) {
            return null;
        }

        $hoje ??= CarbonImmutable::now();

        $retorno = $this->expectedReturn();
        $taxa = $retorno['rate'] ?? null;

        if ($taxa !== null) {
            // Com rendimento, o saldo e cada aporte rendem juros sobre juros: a conta é mês a mês.
            $meses = max(1, RetirementCalculator::monthsToReach((string) $this->estimated_value, $this->accumulated(), (string) $mensal, $taxa));
        } else {
            // Quantos aportes cheios cabem no que falta, arredondado para cima (bcmath: é conta de dinheiro).
            $meses = bcdiv($falta, (string) $mensal, 0);

            if (bccomp(bcmul($meses, (string) $mensal, 2), $falta, 2) < 0) {
                $meses = bcadd($meses, '1', 0);
            }

            $meses = max(1, (int) $meses);
        }
        $dataAlvo = $this->target_date !== null ? CarbonImmutable::instance($this->target_date) : null;
        $noRitmo = null;
        $atraso = null;
        $faltaAumentar = null;

        if ($dataAlvo !== null) {
            if ($dataAlvo->isFuture()) {
                // Mesma contagem de monthlyNeeded(): meses inteiros até a data-alvo, no mínimo 1.
                $mesesAteAlvo = max(1, (int) ceil($hoje->diffInMonths($dataAlvo)));
                $noRitmo = $meses <= $mesesAteAlvo;

                if (! $noRitmo) {
                    $atraso = $meses - $mesesAteAlvo;
                    $preciso = $taxa !== null
                        ? RetirementCalculator::monthlyContribution((string) $this->estimated_value, $this->accumulated(), $taxa, $mesesAteAlvo)
                        : Money::parse(bcdiv($falta, (string) $mesesAteAlvo, 2));
                    $extra = bcsub($preciso, (string) $mensal, 2);
                    $faltaAumentar = bccomp($extra, '0', 2) > 0 ? $extra : null;
                }
            } else {
                // Data-alvo que já passou: não há "a tempo" a medir, só a previsão.
                $noRitmo = false;
            }
        }

        return [
            'months' => $meses,
            'date' => $hoje->addMonthsNoOverflow($meses),
            'on_track' => $noRitmo,
            'months_late' => $atraso,
            'extra_needed' => $faltaAumentar,
            'too_long' => $meses > 600,
            'return_text' => $retorno['text'] ?? null,
        ];
    }

    /** A previsão em uma frase para a lista e para o aviso "Ao salvar"; nulo quando não há previsão. */
    public function forecastLine(?CarbonImmutable $hoje = null): ?string
    {
        $f = $this->forecast($hoje);

        if ($f === null) {
            return null;
        }

        $ritmo = 'No ritmo de '.Money::format((string) $this->installment_amount).' por mês'.($f['return_text'] !== null ? ' e rendendo '.$f['return_text'] : '');

        if ($f['too_long']) {
            return $ritmo.', o objetivo levaria mais de 50 anos. Aumente o valor guardado por mês.';
        }

        $linha = $ritmo.', chega em '.$f['date']->format('m/Y');

        if ($f['on_track'] === true) {
            return $linha.', antes da data-alvo.';
        }

        if ($f['months_late'] !== null) {
            $linha .= ', '.$f['months_late'].' '.($f['months_late'] === 1 ? 'mês' : 'meses').' depois da data-alvo.';

            return $f['extra_needed'] !== null ? $linha.' Para chegar a tempo, guarde '.Money::format($f['extra_needed']).' por mês.' : $linha;
        }

        return $linha.($f['on_track'] === false ? ', depois da data-alvo.' : '.');
    }
}
