<?php

namespace App\Livewire\Investments;

use App\Enums\AllocationAssetClass;
use App\Enums\AssetClass;
use App\Enums\EmploymentType;
use App\Enums\EssentialSource;
use App\Enums\InvestmentSector;
use App\Enums\InvestorType;
use App\Enums\PortfolioDisplayGroup;
use App\Enums\ReserveType;
use App\Enums\TransactionType;
use App\Livewire\Concerns\FiltersInvestmentGrowth;
use App\Livewire\Concerns\HasPrivacyTabs;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Models\FinancialReserve;
use App\Models\InvestmentPerformance;
use App\Models\InvestmentRecord;
use App\Models\InvestmentSnapshot;
use App\Models\InvestmentTransaction;
use App\Models\InvestorProfile;
use App\Models\ProfileMember;
use App\Models\RecommendedAllocation;
use App\Services\CurrencyRateService;
use App\Services\InvestmentPerformanceService;
use App\Services\InvestmentTransactionService;
use App\Support\Forms\FormConsequence;
use App\Support\Money;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tela 5 — Investimentos, em três abas: Portfólio, Performance e
 * Transações (seção 12 da especificação).
 */
#[Layout('components.layouts.app')]
class InvestmentsIndex extends Component
{
    use RequiresActiveProfile;
    use HasPrivacyTabs;
    use FiltersInvestmentGrowth;

    protected function privacyModels(): array
    {
        return [InvestmentRecord::class];
    }

    #[Url]
    public string $tab = 'portfolio';

    /** 'reais' (tudo convertido) ou 'moedas' (dividido em reais, USDT, BTC e ETH): o filtro do resumo do topo. */
    public string $currencyView = 'reais';

    // -----------------------------------------------------------------
    // Evolução do patrimônio (aba Performance) — lente do gráfico
    // -----------------------------------------------------------------

    /** 'total', 'group' ou 'asset' — o que as colunas da Evolução mostram. */
    public string $evolutionLens = 'total';

    /** Ativo escolhido quando $evolutionLens === 'asset'. */
    public string $evolutionAssetId = '';

    /** Grupos que o clique na legenda tirou do gráfico empilhado (lente 'group') — value do PortfolioDisplayGroup. */
    public array $evolutionHiddenGroups = [];

    public function updatedEvolutionLens(): void
    {
        $this->evolutionAssetId = '';
    }

    /** Clique na legenda liga/desliga um grupo no gráfico empilhado — não mexe na escala dos outros. */
    public function toggleEvolutionGroup(string $grupo): void
    {
        $this->evolutionHiddenGroups = in_array($grupo, $this->evolutionHiddenGroups, true)
            ? array_values(array_diff($this->evolutionHiddenGroups, [$grupo]))
            : [...$this->evolutionHiddenGroups, $grupo];
    }

    // -----------------------------------------------------------------
    // Formulário — Perfil do investidor
    // -----------------------------------------------------------------

    public bool $showInvestorProfileForm = false;

    public string $investorProfileMemberId = '';

    public string $investorTypeInput = '';

    public string $employmentTypeInput = '';

    public string $essentialSourceInput = 'auto';

    public string $essentialManualInput = '';

    // -----------------------------------------------------------------
    // Formulário — Novo investimento
    // -----------------------------------------------------------------

    public bool $showInvestmentForm = false;

    /** id do investimento em edição, ou nulo quando o formulário é de cadastro novo. */
    public ?string $editingInvestmentId = null;

    public string $investmentName = '';

    public string $investmentTicker = '';

    public string $investmentAssetClass = '';

    /** '', 'paz' ou 'oportunidade' — vazio é "não conta pra nenhuma reserva". */
    public string $investmentReserveType = '';

    public string $investmentInstitution = '';

    public string $investmentMemberId = '';

    public bool $investmentIsPrivate = false;

    public string $investmentCurrentAmount = '';

    /** Quantidade na moeda de origem (USDT, BTC ou ETH): o valor em reais é essa quantidade vezes a cotação do dia. */
    public string $investmentNativeAmount = '';

    /** A base (quanto foi colocado) na moeda de origem; vazio mantém a que já existe. */
    public string $investmentInvestedNative = '';

    /** Só usado ao editar — o dia em que o valor atual informado foi conferido (atualiza a foto do mês). */
    public string $investmentValueDate = '';

    public string $investmentInvestedAmount = '';

    public string $investmentQuantity = '';

    public string $investmentUnitPrice = '';

    public string $investmentPurchaseDate = '';

    public string $investmentReturnRate = '';

    /** CNPJ do fundo (só em fundo): com ele o Cerne busca o histórico de cotas na CVM. */
    public string $investmentFundCnpj = '';

    /**
     * Ao editar um ativo que já tem cotas, valor atual e investido deixam de ser digitados: vêm da posição
     * (comprar mais, vender, atualizar cotação). Deixá-los editáveis desalinharia o valor do preço médio.
     */
    public bool $investmentHasPosition = false;

    /** O que o filho PositionActions avisa depois de gravar: só precisa re-renderizar a lista. */
    #[On('position-saved')]
    public function refreshAfterPositionChange(): void {}

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        // Corretor só entra em Seguros — nenhuma outra tela financeira.
        abort_if(auth()->user()?->isBroker(), 403);
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['portfolio', 'performance', 'transactions'], true)
            ? $tab
            : 'portfolio';
    }

    /**
     * SEMPRE os investimentos dos dois — Reservas, Perfil do investidor e
     * os totais no topo da tela têm lógica própria de cruzar dado dos
     * dois membros (ver InvestorProfile) e não devem variar com a aba
     * de privacidade. Só a listagem "Carteira por setor" respeita a aba
     * — ver getSectorInvestmentsProperty().
     *
     * @return Collection<int, InvestmentRecord>
     */
    public function getInvestmentsProperty(): Collection
    {
        return InvestmentRecord::query()
            ->active()
            ->with('member')
            ->withCount('transactions')
            ->orderBy('sector')
            ->orderByDesc('current_amount')
            ->get();
    }

    /**
     * Os mesmos investimentos, mas filtrados pela aba de privacidade
     * (Casal/membro) quando ela estiver visível — é o que a listagem
     * "Carteira por setor" usa. InvestmentRecord sempre tem member_id
     * preenchido (sem conceito de "conjunto" como conta/cartão), então
     * a aba "Casal" aqui legitimamente não lista nada — nenhum
     * investimento pertence aos dois ao mesmo tempo.
     *
     * @return Collection<int, InvestmentRecord>
     */
    public function getSectorInvestmentsProperty(): Collection
    {
        if (! $this->showPrivacyTabs) {
            return $this->investments;
        }

        $membroId = $this->viewAs === '' ? null : $this->viewAs;

        return $this->investments->where('member_id', $membroId)->values();
    }

    /**
     * Carteira agrupada como a tela apresenta — não pelo `sector` bruto
     * (só 5 valores, empilha quase tudo em renda fixa/variável), pelo
     * PortfolioDisplayGroup de cada investimento (ver InvestmentRecord::
     * displayGroup()), na ordem fixa de PortfolioDisplayGroup::cases()
     * — reserva primeiro, depois as classes com meta recomendada,
     * previdência e internacional por último. Só entram grupos com pelo
     * menos um investimento.
     *
     * @return Collection<string, Collection<int, InvestmentRecord>>
     */
    public function getByGroupProperty(): Collection
    {
        $agrupado = $this->sectorInvestments->groupBy(fn (InvestmentRecord $i) => $i->displayGroup()->value);

        return collect(PortfolioDisplayGroup::cases())
            ->mapWithKeys(fn (PortfolioDisplayGroup $grupo) => [$grupo->value => $agrupado->get($grupo->value, collect())])
            ->filter(fn (Collection $ativos) => $ativos->isNotEmpty());
    }

    public function getTotalProperty(): string
    {
        return Money::sum($this->investments->pluck('current_amount'));
    }

    public function getTotalInvestedProperty(): string
    {
        return Money::sum($this->investments->pluck('invested_amount'));
    }

    /** O que já foi resgatado de investimentos que registram isso (a carteira da Onil): conta no ganho, não no patrimônio. */
    public function getTotalRealizedProperty(): string
    {
        return Money::sum($this->investments->pluck('realized_amount'));
    }

    public function getTotalGainProperty(): string
    {
        return bcsub(bcadd($this->total, $this->totalRealized, 2), $this->totalInvested, 2);
    }

    /**
     * "Ganho" (%) de cada ativo conforme o período escolhido no filtro
     * (ver FiltersInvestmentGrowth) — substitui a chamada direta a
     * InvestmentRecord::gainPercentage() na view quando o período não é
     * "desde o início".
     *
     * @return array<string, ?float> investment_id => percentual
     */
    public function getGrowthPercentagesProperty(): array
    {
        return $this->computeGrowthPercentages($this->investments);
    }

    /**
     * Crescimento da carteira INTEIRA no período escolhido — o card
     * "Ganho não realizado" continua mostrando o valor de sempre (custo
     * de aquisição vs. atual, sem depender do filtro); isto é só o
     * percentual complementar, mostrado do lado quando o período
     * escolhido não é "desde o início" (ver computeGrowthTotal()).
     *
     * @return array{pct: ?float, ganho: ?string}
     */
    public function getGrowthTotalProperty(): array
    {
        return $this->computeGrowthTotal($this->investments);
    }

    /**
     * A do casal (member_id nulo — visível aos dois, ver
     * InvestorProfile::sharedPeaceReserveTarget()) vem primeiro; depois,
     * agrupada por membro e, dentro do membro, paz antes de oportunidade
     * — é a ordem em que elas fazem sentido conceitualmente (primeiro a
     * base, depois o excedente), e no grid de 2 colunas deixa as duas
     * reservas do mesmo membro lado a lado.
     */
    public function getReservesProperty(): Collection
    {
        return FinancialReserve::query()
            ->with('member')
            ->get()
            ->sortBy([
                fn (FinancialReserve $a, FinancialReserve $b) => ($a->member->name ?? '') <=> ($b->member->name ?? ''),
                fn (FinancialReserve $a, FinancialReserve $b) => ($a->reserve_type === ReserveType::Paz ? 0 : 1)
                    <=> ($b->reserve_type === ReserveType::Paz ? 0 : 1),
            ])
            ->values();
    }

    /**
     * Histórico mensal (mais antigo primeiro) dos ativos de previdência —
     * é o que desenha o gráfico do "card de contrato". Só busca pra
     * quem tem `sector = retirement`; os demais setores não usam gráfico.
     *
     * @return array<string, list<float>> investment_id => valores cronológicos
     */
    public function getSnapshotHistoryProperty(): array
    {
        $idsAposentadoria = $this->investments
            ->where('sector', InvestmentSector::Retirement)
            ->pluck('id');

        if ($idsAposentadoria->isEmpty()) {
            return [];
        }

        return InvestmentSnapshot::query()
            ->whereIn('investment_id', $idsAposentadoria)
            ->orderBy('year')->orderBy('month')
            ->get(['investment_id', 'amount'])
            ->groupBy('investment_id')
            ->map(fn (Collection $grupo) => $grupo->pluck('amount')->map(fn ($v) => (float) $v)->all())
            ->all();
    }

    /**
     * Perfil de investidor por membro: tipo, tipo de atuação, e a
     * alocação real da carteira (por AllocationAssetClass) comparada à
     * recomendada pelo consultor. Todo membro ativo aparece — quem
     * ainda não tem perfil cadastrado entra com `perfil: null`, pra a
     * tela oferecer o cadastro em vez de simplesmente sumir da lista.
     * Só entram na comparação de alocação os investimentos que mapeiam
     * para uma classe de alocação (ver AssetClass::allocationClass())
     * E que não estão marcados como reserva (reserve_type) — um CDB que
     * é a reserva de paz de alguém não conta como "renda fixa
     * alocável", mesmo sendo um CDB de verdade.
     *
     * Progresso da reserva de paz NÃO entra aqui — já tem card próprio
     * na seção "Reservas" (ver getReservesProperty()), repetir o mesmo
     * número aqui era só duplicação.
     *
     * @return Collection<int, array{
     *     membro: ProfileMember,
     *     perfil: ?InvestorProfile,
     *     totalAlocavel: string,
     *     categorias: Collection<int, array{classe: AllocationAssetClass, valor: string, atualPct: float, recomendadoPct: float, investimentos: Collection<int, InvestmentRecord>}>,
     * }>
     */
    public function getInvestorAllocationsProperty(): Collection
    {
        $profileId = app(ProfileContext::class)->profileId();

        $membros = ProfileMember::query()
            ->where('profile_id', $profileId)
            ->where('is_active', true)
            ->with(['investorProfile.allocations'])
            ->orderBy('name')
            ->get();

        $investimentosPorMembro = $this->investments->groupBy('member_id');

        return $membros->map(function (ProfileMember $membro) use ($investimentosPorMembro) {
            $perfil = $membro->investorProfile;

            $categorias = collect();
            $totalAlocavel = '0.00';

            if ($perfil !== null) {
                $alocaveis = $investimentosPorMembro->get($membro->id, collect())
                    ->filter(fn (InvestmentRecord $i) => $i->reserve_type === null && $i->asset_class->allocationClass() !== null);
                $totalAlocavel = Money::sum($alocaveis->pluck('current_amount'));
                $porCategoria = $alocaveis->groupBy(fn (InvestmentRecord $i) => $i->asset_class->allocationClass()->value);

                $categorias = collect(AllocationAssetClass::cases())
                    ->map(function (AllocationAssetClass $classe) use ($porCategoria, $totalAlocavel, $perfil) {
                        $investimentosCategoria = $porCategoria->get($classe->value, collect())->values();
                        $valor = Money::sum($investimentosCategoria->pluck('current_amount'));

                        return [
                            'classe' => $classe,
                            'valor' => $valor,
                            'atualPct' => Money::percentageOf($valor, $totalAlocavel),
                            'recomendadoPct' => (float) ($perfil->allocations->firstWhere('asset_class', $classe)?->target_percentage ?? 0),
                            'investimentos' => $investimentosCategoria,
                        ];
                    })
                    ->filter(fn (array $c) => $c['atualPct'] > 0 || $c['recomendadoPct'] > 0)
                    ->values();
            }

            return [
                'membro' => $membro,
                'perfil' => $perfil,
                'totalAlocavel' => $totalAlocavel,
                'categorias' => $categorias,
            ];
        })->values();
    }

    // -----------------------------------------------------------------
    // Perfil do investidor — cadastrar / editar
    // -----------------------------------------------------------------

    public function toggleInvestorProfileForm(string $memberId): void
    {
        if ($this->showInvestorProfileForm && $this->investorProfileMemberId === $memberId) {
            $this->showInvestorProfileForm = false;
            $this->resetInvestorProfileForm();

            return;
        }

        $membro = ProfileMember::query()
            ->where('profile_id', app(ProfileContext::class)->profileId())
            ->where('id', $memberId)
            ->firstOrFail();

        $perfil = InvestorProfile::query()->where('member_id', $membro->id)->first();

        $this->investorProfileMemberId = $membro->id;
        $this->investorTypeInput = $perfil?->investor_type?->value ?? '';
        $this->employmentTypeInput = $perfil?->employment_type?->value ?? '';
        $this->essentialSourceInput = $perfil?->essential_source?->value ?? EssentialSource::Auto->value;
        $this->essentialManualInput = $this->canManageEssential($membro->id) && $perfil?->essential_monthly_manual !== null ? (string) $perfil->essential_monthly_manual : '';
        $this->showInvestorProfileForm = true;
        $this->resetErrorBag();
    }

    /**
     * Cria ou atualiza o perfil, sincroniza a carteira recomendada com a
     * regra padrão do tipo de investidor (InvestorType::
     * recommendedAllocations() — mesma regra pra todo cliente, sem ajuste
     * manual por enquanto) e garante as duas reservas do membro (paz e
     * oportunidade) — todo membro com perfil de investidor tem as duas,
     * mesmo que ainda com saldo zero. `updateOrCreate`/`firstOrCreate` são
     * seguros de repetir: o índice único evita duplicata, e trocar o tipo
     * de investidor depois atualiza a carteira recomendada pro novo tipo.
     *
     * Se o casal tem gasto essencial oculto entre si E os dois já são
     * provedores (cada um com tipo de atuação definido), garante também
     * a reserva de paz/oportunidade DO CASAL (member_id nulo) — ela só
     * faz sentido quando existe uma fatia genuinamente compartilhada pra
     * calcular (ver InvestorProfile::sharedPeaceReserveTarget()).
     */
    public function saveInvestorProfile(): void
    {
        // O gasto essencial informado à mão é da própria pessoa (e do consultor): quem edita o perfil de outra pessoa não o altera nem o lê.
        $podeEssencial = $this->canManageEssential($this->investorProfileMemberId);
        $manual = $podeEssencial && $this->essentialSourceInput === EssentialSource::Manual->value;

        $data = $this->validate([
            'investorProfileMemberId' => ['required'],
            'investorTypeInput' => ['required', Rule::enum(InvestorType::class)],
            'employmentTypeInput' => ['required', Rule::enum(EmploymentType::class)],
            'essentialSourceInput' => $podeEssencial ? ['required', Rule::enum(EssentialSource::class)] : ['nullable'],
            'essentialManualInput' => $manual ? ['required', 'numeric', 'gt:0', 'max:9999999999999'] : ['nullable'],
        ], [
            'essentialManualInput.required' => 'Informe o gasto essencial mensal.',
            'essentialManualInput.numeric' => 'Informe um valor em reais, por exemplo 4500 ou 4500,50.',
            'essentialManualInput.gt' => 'O gasto essencial deve ser maior que zero.',
        ], attributes: [
            'investorTypeInput' => 'perfil de investidor',
            'employmentTypeInput' => 'tipo de atuação',
            'essentialSourceInput' => 'origem do gasto essencial',
        ]);

        $membro = ProfileMember::query()
            ->where('profile_id', app(ProfileContext::class)->profileId())
            ->where('id', $data['investorProfileMemberId'])
            ->firstOrFail();

        $campos = [
            'investor_type' => $data['investorTypeInput'],
            'employment_type' => $data['employmentTypeInput'],
        ];

        if ($podeEssencial) {
            $anterior = InvestorProfile::query()->where('member_id', $membro->id)->first();
            $campos['essential_source'] = $data['essentialSourceInput'];

            if ($manual) {
                $valor = Money::parse($data['essentialManualInput']);
                $campos['essential_monthly_manual'] = $valor;

                // A data só anda quando a pessoa passou a informar ou mudou o valor: é ela que diz se o número está velho.
                if ($anterior === null || ! $anterior->usesManualEssential() || bccomp((string) $anterior->essential_monthly_manual, $valor, 2) !== 0) {
                    $campos['essential_manual_updated_at'] = now();
                }
            }
        }

        $perfil = InvestorProfile::query()->updateOrCreate(['member_id' => $membro->id], $campos);

        foreach ($perfil->investor_type->recommendedAllocations() as $classe => $percentual) {
            RecommendedAllocation::query()->updateOrCreate(
                ['investor_profile_id' => $perfil->id, 'asset_class' => $classe],
                ['target_percentage' => $percentual],
            );
        }

        foreach (ReserveType::cases() as $tipo) {
            FinancialReserve::query()->firstOrCreate(
                ['member_id' => $membro->id, 'reserve_type' => $tipo],
                ['target_amount' => '0.00', 'current_amount' => '0.00'],
            );
        }

        if (bccomp($perfil->sharedPeaceReserveTarget(), '0.00', 2) > 0) {
            foreach (ReserveType::cases() as $tipo) {
                FinancialReserve::query()->firstOrCreate(
                    ['member_id' => null, 'reserve_type' => $tipo],
                    ['target_amount' => '0.00', 'current_amount' => '0.00'],
                );
            }
        }

        session()->flash('status', 'Perfil de investidor salvo.');
        $this->showInvestorProfileForm = false;
        $this->resetInvestorProfileForm();
    }

    /**
     * Pode ver e mudar o gasto essencial informado à mão deste membro: ele mesmo, ou o consultor vinculado. O cônjuge não (o valor
     * é a base da reserva, que fica só de quem digitou).
     */
    public function canManageEssential(string $memberId): bool
    {
        $contexto = app(ProfileContext::class);

        return $contexto->isConsultant() || $contexto->memberId() === $memberId;
    }

    private function resetInvestorProfileForm(): void
    {
        $this->reset('investorProfileMemberId', 'investorTypeInput', 'employmentTypeInput', 'essentialSourceInput', 'essentialManualInput');
        $this->resetErrorBag();
    }

    // -----------------------------------------------------------------
    // Novo investimento
    // -----------------------------------------------------------------

    public function toggleInvestmentForm(): void
    {
        $this->showInvestmentForm = ! $this->showInvestmentForm;

        if ($this->showInvestmentForm) {
            $this->resetInvestmentForm();
        }
    }

    /**
     * Carrega um investimento já cadastrado pro formulário — mesmo
     * formulário do cadastro novo, só que salvar atualiza em vez de
     * criar (ver saveInvestment()). Quantidade/preço médio nunca entram
     * aqui: pertencem à transação de compra que originou o ativo, editar
     * não pode corrigir isso por fora dela (senão o preço médio
     * dessincroniza da transação que devia explicá-lo).
     */
    public function editInvestment(string $investmentId): void
    {
        $investimento = InvestmentRecord::findOrFail($investmentId);

        $this->editingInvestmentId = $investimento->id;
        $this->investmentName = $investimento->name;
        $this->investmentTicker = (string) $investimento->ticker;
        $this->investmentAssetClass = $investimento->asset_class->value;
        $this->investmentReserveType = $investimento->reserve_type?->value ?? '';
        $this->investmentInstitution = (string) $investimento->institution;
        $this->investmentMemberId = $investimento->member_id;
        $this->investmentIsPrivate = $investimento->is_private;
        $this->investmentHasPosition = $investimento->hasPosition();
        $this->investmentCurrentAmount = $investimento->current_amount;
        $this->investmentNativeAmount = (string) $investimento->native_amount;
        $this->investmentInvestedNative = (string) $investimento->invested_native;
        $this->investmentValueDate = CarbonImmutable::now()->toDateString();
        $this->investmentInvestedAmount = (string) $investimento->invested_amount;
        $this->investmentPurchaseDate = $investimento->purchase_date?->toDateString() ?? '';
        $this->investmentReturnRate = (string) $investimento->return_rate;
        $this->investmentFundCnpj = $investimento->fund_cnpj !== null ? $this->formatCnpj((string) $investimento->fund_cnpj) : '';
        $this->showInvestmentForm = true;
        $this->resetErrorBag();
    }

    /**
     * Ativo com cota (ação, FII, ETF, cripto...) nasce de uma
     * transação de compra de verdade, passando pelo mesmo
     * InvestmentTransactionService que recalcula preço médio — não é
     * digitar `invested_amount`/`average_price` à mão (mesmo raciocínio
     * do InvestmentsDemoSeeder). Ativo sem cota (CDB, Tesouro,
     * Previdência...) não tem preço médio pra calcular: entra direto
     * com o valor atual e o investido informados.
     *
     * Editar nunca passa pelo caminho de cotas, mesmo pra um ativo que
     * nasceu com elas — o formulário de edição não mexe em
     * quantidade/preço médio (ver editInvestment()), só corrige os
     * outros campos e o valor atual de mercado.
     */
    public function saveInvestment(InvestmentTransactionService $service): void
    {
        $editando = $this->editingInvestmentId !== null;
        $comCotas = ! $editando && $this->investmentAssetClass !== '' && (AssetClass::tryFrom($this->investmentAssetClass)?->hasQuantity() ?? false);
        $estrangeira = AssetClass::tryFrom($this->investmentAssetClass)?->isForeignCurrency() ?? false;

        $data = $this->validate([
            'investmentName' => ['required', 'string', 'max:255'],
            'investmentAssetClass' => ['required', Rule::enum(AssetClass::class)],
            // '' é "não conta pra reserva nenhuma" — Rule::in já cobre os
            // dois casos sozinho; 'required' rejeitaria '' (não é isso
            // que "obrigatório" devia significar aqui), e 'nullable' não
            // trata '' como vazio (só null), então nenhum dos dois serve.
            'investmentReserveType' => [Rule::in(['', ...array_column(ReserveType::cases(), 'value')])],
            'investmentMemberId' => ['required'],
            'investmentTicker' => ['nullable', 'string', 'max:20'],
            'investmentInstitution' => ['nullable', 'string', 'max:255'],
            'investmentQuantity' => [$comCotas ? 'required' : 'nullable', 'numeric', 'gt:0'],
            'investmentUnitPrice' => [$comCotas ? 'required' : 'nullable', 'numeric', 'gt:0'],
            'investmentCurrentAmount' => [$comCotas || $estrangeira ? 'nullable' : 'required', 'numeric', 'gte:0'],
            'investmentNativeAmount' => [$estrangeira ? 'required' : 'nullable', 'numeric', 'gte:0'],
            'investmentInvestedNative' => ['nullable', 'numeric', 'gte:0'],
            'investmentValueDate' => [$editando ? 'required' : 'nullable', 'date', 'before_or_equal:today'],
            'investmentInvestedAmount' => ['nullable', 'numeric', 'gte:0'],
            'investmentPurchaseDate' => ['nullable', 'date'],
            'investmentReturnRate' => ['nullable', 'string', 'max:50'],
            'investmentFundCnpj' => ['nullable', 'string', 'max:20', new \App\Rules\CpfCnpj],
        ], messages: [
            'investmentFundCnpj.*' => 'Informe um CNPJ de fundo válido, com 14 dígitos (ex.: 00.017.024/0001-53).',
        ], attributes: [
            'investmentName' => 'nome',
            'investmentAssetClass' => 'classe do ativo',
            'investmentMemberId' => 'membro',
            'investmentQuantity' => 'quantidade',
            'investmentUnitPrice' => 'preço unitário',
            'investmentCurrentAmount' => 'valor atual',
            'investmentNativeAmount' => 'quantidade',
            'investmentInvestedNative' => 'base',
            'investmentValueDate' => 'data deste valor',
            'investmentInvestedAmount' => 'valor investido',
            'investmentPurchaseDate' => 'data da compra',
            'investmentReturnRate' => 'taxa contratada',
            'investmentFundCnpj' => 'CNPJ do fundo',
            'investmentReserveType' => 'conta como reserva',
            'investmentTicker' => 'ticker',
            'investmentInstitution' => 'instituição',
        ]);

        $membroId = $this->resolveMembro($this->investmentMemberId);
        $classe = AssetClass::from($data['investmentAssetClass']);
        $dataCompra = $data['investmentPurchaseDate'] !== null && $data['investmentPurchaseDate'] !== ''
            ? CarbonImmutable::parse($data['investmentPurchaseDate'])
            : null;

        // O CNPJ só vale em fundo (de ações ou de renda fixa não há cota na CVM) e se guarda só com os 14 dígitos.
        $digitos = preg_replace('/\D/', '', (string) ($data['investmentFundCnpj'] ?? ''));
        $cnpjDoFundo = in_array($classe, [AssetClass::Fundo, AssetClass::FundoInfra], true) && strlen($digitos) === 14 ? $digitos : null;

        $base = [
            'member_id' => $membroId,
            'sector' => $classe->sector(),
            'asset_class' => $classe,
            'reserve_type' => $data['investmentReserveType'] !== '' ? $data['investmentReserveType'] : null,
            'ticker' => $data['investmentTicker'] !== '' ? $data['investmentTicker'] : null,
            'name' => $data['investmentName'],
            'institution' => $data['investmentInstitution'] !== '' ? $data['investmentInstitution'] : null,
            'purchase_date' => $dataCompra,
            'return_rate' => $data['investmentReturnRate'] !== '' ? $data['investmentReturnRate'] : null,
            'fund_cnpj' => $cnpjDoFundo,
            'is_private' => $this->investmentIsPrivate,
        ];

        // USDT, BTC e ETH: o que se digita é a quantidade; o valor em reais sai da cotação do dia.
        $nativo = $estrangeira ? bcadd((string) $data['investmentNativeAmount'], '0', 10) : null;
        $valorEmReais = $estrangeira ? $this->valorEmReais($nativo, $classe) : null;
        // A base na moeda: o que a pessoa informou; sem informar, ao criar vale a própria quantidade (sem ganho) e ao editar fica a que já existe.
        $baseNativa = $estrangeira && ($data['investmentInvestedNative'] ?? '') !== '' ? bcadd((string) $data['investmentInvestedNative'], '0', 10) : null;

        if ($editando) {
            $valorAtual = $valorEmReais ?? Money::parse($data['investmentCurrentAmount']);
            $registro = InvestmentRecord::findOrFail($this->editingInvestmentId);
            $dataValor = CarbonImmutable::parse($data['investmentValueDate']);
            $temPosicao = $registro->hasPosition();

            $registro->update($base + ['current_amount' => $valorAtual] + (
                $estrangeira
                    ? ['native_amount' => $nativo] + ($baseNativa !== null ? ['invested_native' => $baseNativa, 'invested_amount' => $this->valorEmReais($baseNativa, $classe)] : [])
                    : ($temPosicao
                    // Ativo com cotas: o custo vem das compras (não se digita) e a cotação passa a ser o valor
                    // digitado dividido pelas cotas, para o valor e a cotação nunca discordarem.
                    ? ['current_price' => bcdiv($valorAtual, (string) $registro->quantity, 6), 'price_date' => $dataValor->toDateString()]
                    : ['invested_amount' => $data['investmentInvestedAmount'] !== null && $data['investmentInvestedAmount'] !== ''
                        ? Money::parse($data['investmentInvestedAmount'])
                        : $valorAtual])
            ));

            // Mesma "foto mensal" que InvestmentSnapshotService::captureMonth()
            // grava sozinho todo dia 1 — atualizar o valor à mão precisa
            // manter o histórico coerente com o que a tela de Evolução do
            // patrimônio mostra, senão a curva só refletiria a mudança no
            // próximo mês. Uma foto por mês: editar de novo no mesmo mês
            // corrige a mesma foto, não cria outra.
            InvestmentSnapshot::updateOrCreate(
                ['investment_id' => $this->editingInvestmentId, 'year' => $dataValor->year, 'month' => $dataValor->month],
                ['amount' => $valorAtual] + ($temPosicao ? ['quantity' => $registro->quantity] : []),
            );
        } elseif ($comCotas) {
            $custoTotal = bcmul((string) $data['investmentQuantity'], (string) $data['investmentUnitPrice'], 2);
            $valorAtual = $data['investmentCurrentAmount'] !== null && $data['investmentCurrentAmount'] !== ''
                ? Money::parse($data['investmentCurrentAmount'])
                : $custoTotal;

            $investimento = InvestmentRecord::create($base + ['current_amount' => $valorAtual, 'created_by_user_id' => auth()->id()]);

            $service->record($investimento, [
                'type' => TransactionType::Buy,
                'quantity' => (string) $data['investmentQuantity'],
                'unit_price' => (string) $data['investmentUnitPrice'],
                'total_amount' => $custoTotal,
                'operation_date' => $dataCompra ?? CarbonImmutable::now(),
            ], auth()->id());

            // Cotação inicial: o valor de mercado informado dividido pelas cotas ou, sem ele, o preço pago.
            $informouValor = $data['investmentCurrentAmount'] !== null && $data['investmentCurrentAmount'] !== '';
            $service->seedQuote(
                $investimento->refresh(),
                $informouValor ? bcdiv($valorAtual, (string) $data['investmentQuantity'], 6) : (string) $data['investmentUnitPrice'],
                $informouValor ? CarbonImmutable::today() : ($dataCompra ?? CarbonImmutable::today()),
            );
        } elseif ($estrangeira) {
            InvestmentRecord::create($base + [
                'native_amount' => $nativo,
                'invested_native' => $baseNativa ?? $nativo,
                'invested_amount' => $baseNativa !== null ? $this->valorEmReais($baseNativa, $classe) : $valorEmReais,
                'current_amount' => $valorEmReais,
                'created_by_user_id' => auth()->id(),
            ]);
        } else {
            InvestmentRecord::create($base + [
                'current_amount' => Money::parse($data['investmentCurrentAmount']),
                'invested_amount' => $data['investmentInvestedAmount'] !== null && $data['investmentInvestedAmount'] !== ''
                    ? Money::parse($data['investmentInvestedAmount'])
                    : Money::parse($data['investmentCurrentAmount']),
                'created_by_user_id' => auth()->id(),
            ]);
        }

        // Fundo novo (ou CNPJ novo): busca o histórico de cotas na CVM em segundo plano. Falhar aqui nunca desfaz o cadastro.
        if ($cnpjDoFundo !== null && ! \App\Models\FundQuote::query()->where('fund_cnpj', $cnpjDoFundo)->exists()) {
            try {
                \App\Jobs\SyncFundQuotesJob::dispatch($cnpjDoFundo);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        session()->flash('status', $editando ? 'Investimento atualizado.' : 'Investimento cadastrado.');
        $this->showInvestmentForm = false;
        $this->resetInvestmentForm();
    }

    /** O valor em reais de uma quantidade em USDT, BTC ou ETH, pela cotação mais recente. */
    private function valorEmReais(string $quantidade, AssetClass $classe): string
    {
        $valor = app(CurrencyRateService::class)->toBrl($quantidade, $classe->currency());

        if ($valor === null) {
            throw ValidationException::withMessages(['investmentNativeAmount' => 'Ainda não há cotação de '.$classe->currency().'. Tente de novo em alguns instantes.']);
        }

        return $valor;
    }

    private function resetInvestmentForm(): void
    {
        $this->reset(
            'editingInvestmentId', 'investmentName', 'investmentTicker', 'investmentAssetClass', 'investmentReserveType', 'investmentInstitution',
            'investmentMemberId', 'investmentIsPrivate', 'investmentCurrentAmount', 'investmentNativeAmount', 'investmentInvestedNative', 'investmentValueDate', 'investmentInvestedAmount',
            'investmentQuantity', 'investmentUnitPrice', 'investmentPurchaseDate', 'investmentReturnRate', 'investmentFundCnpj', 'investmentHasPosition',
        );
        $this->resetErrorBag();
    }

    /**
     * ProfileMember não é BelongsToProfile — sem essa checagem manual, um
     * member_id de outro perfil passaria direto (mesmo raciocínio de
     * CashFlowIndex::validarMembro / AccountsIndex::resolveMembro).
     */
    /** "00017024000153" -> "00.017.024/0001-53". */
    private function formatCnpj(string $digitos): string
    {
        return preg_match('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', $digitos, $m) === 1 ? "{$m[1]}.{$m[2]}.{$m[3]}/{$m[4]}-{$m[5]}" : $digitos;
    }

    private function resolveMembro(string $memberId): string
    {
        $membro = ProfileMember::query()
            ->where('profile_id', app(ProfileContext::class)->profileId())
            ->where('id', $memberId)
            ->first();

        if ($membro === null) {
            throw ValidationException::withMessages(['investmentMemberId' => 'Selecione um membro.']);
        }

        return $membro->id;
    }

    /**
     * Base compartilhada pelo resumo (Total) e pelo gráfico de colunas
     * (Total/Grupo/Ativo) da Evolução do patrimônio: o intervalo de
     * meses comum a toda a carteira filtrada (do primeiro ao último mês
     * com QUALQUER foto — foto = InvestmentSnapshot) e, dentro dele, o
     * valor de CADA ativo mês a mês.
     *
     * O carry-forward é por ATIVO, não pela soma do mês — um mês em que
     * só parte da carteira tirou foto não pode fazer o total do mês
     * cair (ver teste de regressão: um CDB parado num mês, ao lado de um
     * Tesouro que fotografou todo mês, não pode "sumir" da soma). Sem
     * pelo menos 2 meses de foto no total não há curva pra desenhar
     * (cliente novo, sem histórico importado nem um mês fechado ainda)
     * — nesse caso, null.
     *
     * @return ?array{meses: list<CarbonImmutable>, porAtivo: array<string, list<float>>}
     */
    private function evolutionSeries(): ?array
    {
        $ids = $this->sectorInvestments->pluck('id');

        if ($ids->isEmpty()) {
            return null;
        }

        $porAtivoBruto = InvestmentSnapshot::query()
            ->whereIn('investment_id', $ids)
            ->orderBy('year')->orderBy('month')
            ->get(['investment_id', 'year', 'month', 'amount'])
            ->groupBy('investment_id');

        if ($porAtivoBruto->sum(fn (Collection $linhas) => $linhas->count()) < 2) {
            return null;
        }

        $primeiroMes = null;
        $ultimoMes = null;
        $seriesBrutas = [];

        foreach ($porAtivoBruto as $investmentId => $linhas) {
            $seriesBrutas[$investmentId] = $linhas->mapWithKeys(fn ($l) => [$l->year.'-'.$l->month => (float) $l->amount]);

            $primeira = CarbonImmutable::create($linhas->first()->year, $linhas->first()->month, 1);
            $ultima = CarbonImmutable::create($linhas->last()->year, $linhas->last()->month, 1);
            $primeiroMes = $primeiroMes === null ? $primeira : $primeiroMes->min($primeira);
            $ultimoMes = $ultimoMes === null ? $ultima : $ultimoMes->max($ultima);
        }

        if ($primeiroMes->equalTo($ultimoMes)) {
            return null; // um único mês de história no total — sem curva.
        }

        $meses = [];
        for ($mes = $primeiroMes; $mes->lte($ultimoMes); $mes = $mes->addMonth()) {
            $meses[] = $mes;
        }

        $porAtivo = [];
        foreach ($seriesBrutas as $investmentId => $porMes) {
            $pontos = [];
            $anterior = 0.0;
            foreach ($meses as $mes) {
                $anterior = $porMes[$mes->year.'-'.$mes->month] ?? $anterior;
                $pontos[] = $anterior;
            }
            $porAtivo[$investmentId] = $pontos;
        }

        return ['meses' => $meses, 'porAtivo' => $porAtivo];
    }

    /** Soma, índice a índice, as séries mensais dos ativos informados. */
    private function somarSeries(array $porAtivo, array $ids): array
    {
        $n = $porAtivo === [] ? 0 : count(reset($porAtivo));
        $totais = array_fill(0, $n, 0.0);

        foreach ($ids as $id) {
            foreach ($porAtivo[$id] ?? [] as $i => $valor) {
                $totais[$i] += $valor;
            }
        }

        return $totais;
    }

    /**
     * Resumo da Evolução do patrimônio (card de cima, sempre o TOTAL da
     * carteira filtrada, independente da lente escolhida pro gráfico
     * abaixo) — desde quando há histórico, valor atual e crescimento em
     * R$ e % desde o primeiro mês.
     *
     * @return ?array{desde: string, valorAtual: string, crescimentoValor: string, crescimentoPct: ?float}
     */
    public function getPortfolioEvolutionProperty(): ?array
    {
        $series = $this->evolutionSeries();

        if ($series === null) {
            return null;
        }

        $total = $this->somarSeries($series['porAtivo'], array_keys($series['porAtivo']));
        $primeiroValor = $total[0];
        $ultimoValor = end($total);
        $crescimentoValor = $ultimoValor - $primeiroValor;

        return [
            'desde' => $series['meses'][0]->translatedFormat('M/Y'),
            'valorAtual' => Money::parse($ultimoValor),
            'crescimentoValor' => Money::parse($crescimentoValor),
            'crescimentoPct' => $primeiroValor > 0 ? ($crescimentoValor / $primeiroValor) * 100 : null,
        ];
    }

    /**
     * Dado pro gráfico de colunas da Evolução — conforme $evolutionLens:
     * 'total' (uma série só, a carteira inteira), 'group' (uma série
     * empilhada por PortfolioDisplayGroup, cor fixa por grupo) ou
     * 'asset' (uma série só, o ativo escolhido em $evolutionAssetId).
     * `maximo` já vem calculado pra escala do eixo Y bater com o que
     * está sendo mostrado (soma empilhada do mês, não o maior grupo
     * isolado).
     *
     * `porGrupo` sempre traz TODOS os grupos com dado (mesmo os escondidos
     * pela legenda, marcados `visivel: false`) — é o que alimenta os
     * botões de filtro, que precisam continuar clicáveis pra religar um
     * grupo. Só os `visivel: true` entram no empilhado de verdade e na
     * escala do eixo Y (esconder um grupo reaproveita a régua pros que
     * sobraram, não deixa um espaço vazio no topo do gráfico).
     *
     * @return ?array{
     *     meses: list<string>,
     *     total: ?list<float>,
     *     porGrupo: ?list<array{grupo: PortfolioDisplayGroup, cor: string, valores: list<float>, visivel: bool}>,
     *     ativo: ?array{nome: string, valores: list<float>},
     *     ativosDisponiveis: list<array{id: string, nome: string}>,
     *     maximo: float,
     * }
     */
    public function getEvolutionChartProperty(): ?array
    {
        $series = $this->evolutionSeries();

        if ($series === null) {
            return null;
        }

        $porAtivo = $series['porAtivo'];
        $investimentosPorId = $this->sectorInvestments->keyBy('id');

        $ativosDisponiveis = collect($porAtivo)->keys()
            ->map(fn ($id) => $investimentosPorId->get($id))
            ->filter()
            ->sortBy(fn (InvestmentRecord $i) => $i->displayName())
            ->map(fn (InvestmentRecord $i) => ['id' => $i->id, 'nome' => $i->displayName()])
            ->values()->all();

        $resultado = [
            'meses' => collect($series['meses'])->map(fn (CarbonImmutable $m) => $m->translatedFormat('M/y'))->all(),
            'total' => null,
            'porGrupo' => null,
            'ativo' => null,
            'ativosDisponiveis' => $ativosDisponiveis,
        ];

        $seriesParaEscala = [];

        if ($this->evolutionLens === 'group') {
            $idsPorGrupo = collect(array_keys($porAtivo))
                ->groupBy(fn ($id) => $investimentosPorId->get($id)?->displayGroup()->value ?? PortfolioDisplayGroup::Other->value);

            $resultado['porGrupo'] = collect(PortfolioDisplayGroup::cases())
                ->filter(fn (PortfolioDisplayGroup $grupo) => $idsPorGrupo->has($grupo->value))
                ->map(fn (PortfolioDisplayGroup $grupo) => [
                    'grupo' => $grupo,
                    'cor' => $grupo->color(),
                    'valores' => $this->somarSeries($porAtivo, $idsPorGrupo[$grupo->value]->all()),
                    'visivel' => ! in_array($grupo->value, $this->evolutionHiddenGroups, true),
                ])
                ->values()->all();

            $seriesParaEscala = collect($resultado['porGrupo'])
                ->filter(fn (array $g) => $g['visivel'])
                ->pluck('valores')->all();
        } elseif ($this->evolutionLens === 'asset' && isset($porAtivo[$this->evolutionAssetId])) {
            $investimento = $investimentosPorId->get($this->evolutionAssetId);
            $resultado['ativo'] = [
                'nome' => $investimento?->displayName() ?? '',
                'valores' => $porAtivo[$this->evolutionAssetId],
            ];

            $seriesParaEscala = [$resultado['ativo']['valores']];
        } else {
            $resultado['total'] = $this->somarSeries($porAtivo, array_keys($porAtivo));
            $seriesParaEscala = [$resultado['total']];
        }

        $somasPorMes = $this->somarSeries($seriesParaEscala, array_keys($seriesParaEscala));
        $resultado['maximo'] = $somasPorMes === [] ? 1.0 : max(max($somasPorMes), 1.0);

        return $resultado;
    }

    /**
     * O que mexeu no valor dos ativos em cotas mês a mês: dinheiro que entrou ou saiu (compras menos
     * vendas) e o que foi só a cotação subindo ou caindo (o restante). Só entram ativos que têm
     * movimentações; renda fixa e afins não separam as duas coisas. Mais recente primeiro, até 6 meses.
     *
     * @return ?list<array{mes: string, valor: string, variacao: string, aportes: string, cotacao: string}>
     */
    public function getQuotaMovementProperty(): ?array
    {
        $series = $this->evolutionSeries();

        if ($series === null) {
            return null;
        }

        $idsComCotas = $this->sectorInvestments
            ->filter(fn (InvestmentRecord $i) => $i->asset_class->hasQuantity() && (int) $i->getAttribute('transactions_count') > 0)
            ->pluck('id')
            ->all();
        $ids = array_values(array_intersect(array_keys($series['porAtivo']), $idsComCotas));

        if ($ids === []) {
            return null;
        }

        $meses = $series['meses'];
        $totais = $this->somarSeries($series['porAtivo'], $ids);

        $fluxos = InvestmentTransaction::query()
            ->whereIn('investment_id', $ids)
            ->whereIn('transaction_type', [TransactionType::Buy->value, TransactionType::Subscription->value, TransactionType::Sell->value])
            ->whereBetween('operation_date', [$meses[0]->startOfMonth()->toDateString(), end($meses)->endOfMonth()->toDateString()])
            ->selectRaw("YEAR(operation_date) as ano, MONTH(operation_date) as mes, SUM(CASE WHEN transaction_type = 'sell' THEN -net_amount ELSE net_amount END) as fluxo")
            ->groupByRaw('YEAR(operation_date), MONTH(operation_date)')
            ->get()
            ->mapWithKeys(fn ($linha) => [$linha->ano.'-'.$linha->mes => Money::parse($linha->fluxo)]);

        $linhas = [];

        foreach ($meses as $i => $mes) {
            if ($i === 0) {
                continue; // sem mês anterior para comparar
            }

            $variacao = bcsub(Money::parse($totais[$i]), Money::parse($totais[$i - 1]), 2);
            $aportes = $fluxos->get($mes->year.'-'.$mes->month, '0.00');

            $linhas[] = [
                'mes' => $mes->translatedFormat('M/y'),
                'valor' => Money::parse($totais[$i]),
                'variacao' => $variacao,
                'aportes' => $aportes,
                'cotacao' => bcsub($variacao, $aportes, 2),
            ];
        }

        return $linhas === [] ? null : array_slice(array_reverse($linhas), 0, 6);
    }

    /**
     * Gráficos de desempenho da aba Performance (últimos 12 meses), com o que a corretora informa mês a mês. Com a aba de
     * privacidade visível, acompanha a pessoa escolhida.
     *
     * @return array<string, mixed>
     */
    public function getPerformanceChartsProperty(): array
    {
        $membro = $this->showPrivacyTabs && $this->viewAs !== '' ? $this->viewAs : null;

        return app(InvestmentPerformanceService::class)->forPeriod($membro, 12);
    }

    /** @return Collection<int, InvestmentPerformance> */
    public function getPerformanceProperty(): Collection
    {
        $query = InvestmentPerformance::query()
            ->with('investment')
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->limit(24);

        $this->applyPrivacyTabFilter($query);

        return $query->get();
    }

    /** @return Collection<int, InvestmentTransaction> */
    public function getTransactionsProperty(): Collection
    {
        $query = InvestmentTransaction::query()
            ->with('investment', 'member')
            ->orderByDesc('operation_date')
            ->limit(50);

        $this->applyPrivacyTabFilter($query);

        return $query->get();
    }

    /**
     * Casal (não existe — investimento sempre tem dono) ou um membro
     * específico, quando a aba de privacidade está visível.
     */
    private function applyPrivacyTabFilter(Builder $query): void
    {
        if (! $this->showPrivacyTabs) {
            return;
        }

        $query->where('member_id', $this->viewAs === '' ? null : $this->viewAs);
    }

    /**
     * "O que vai acontecer ao salvar" do investimento (ver FormConsequence): a compra que um ativo com cotas registra (sem mexer em conta nenhuma), a
     * data do valor que vai para o histórico do mês e a reserva a que o ativo passa a pertencer.
     *
     * @return list<string>
     */
    private function investmentConsequence(): array
    {
        if (! $this->showInvestmentForm) {
            return [];
        }

        $linhas = [];
        $classe = AssetClass::tryFrom($this->investmentAssetClass);
        $editando = $this->editingInvestmentId !== null;

        if (! $editando && $classe?->hasQuantity()) {
            $quantidade = $this->investmentQuantity;
            $preco = Money::parse($this->investmentUnitPrice);

            if (is_numeric($quantidade) && bccomp($quantidade, '0', 6) > 0 && bccomp($preco, '0', 2) > 0) {
                $custo = bcmul($quantidade, $preco, 2);
                $linhas[] = 'Será registrada uma compra de '.str_replace('.', ',', rtrim(rtrim(bcadd($quantidade, '0', 6), '0'), '.')).' cotas a '.Money::format($preco)
                    .', com custo de '.Money::format($custo).'. Nenhuma conta é debitada.';
            }
        }

        if ($editando && $this->investmentValueDate !== '' && ! $this->investmentHasPosition && ! ($classe?->isForeignCurrency() ?? false)) {
            try {
                $data = CarbonImmutable::parse($this->investmentValueDate);
                $linhas[] = 'O valor de '.$data->format('d/m/Y').' será gravado no histórico de '.FormConsequence::monthYear($data->year, $data->month).'.';
            } catch (\Throwable) {
                // Data ainda incompleta: sem aviso.
            }
        }

        $reserva = ReserveType::tryFrom($this->investmentReserveType);

        if ($reserva !== null) {
            $linhas[] = 'Este ativo passa a compor a '.mb_strtolower($reserva->label()).' e sai da comparação com a alocação recomendada.';
        }

        return $linhas;
    }

    public function render()
    {
        return view('livewire.investments.investments-index', [
            'investmentConsequence' => $this->investmentConsequence(),
            'members' => ProfileMember::query()
                ->where('profile_id', app(ProfileContext::class)->profileId())
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'showPrivacyTabs' => $this->showPrivacyTabs,
            'privacyMembers' => $this->privacyMembers,
            'byGroup' => $this->byGroup,
            'total' => $this->total,
            'totalInvested' => $this->totalInvested,
            'totalGain' => $this->totalGain,
            'reserves' => $this->reserves,
            'performance' => $this->performance,
            'performanceCharts' => $this->tab === 'performance' ? $this->performanceCharts : null,
            'portfolioEvolution' => $this->portfolioEvolution,
            'evolutionChart' => $this->evolutionChart,
            'quotaMovement' => $this->tab === 'performance' ? $this->quotaMovement : null,
            'transactions' => $this->transactions,
            'snapshotHistory' => $this->snapshotHistory,
            'investorAllocations' => $this->investorAllocations,
            'growthPercentages' => $this->growthPercentages,
            'growthTotal' => $this->growthTotal,
            'growthPeriod' => $this->growthPeriod,
            'growthPeriodOptions' => $this->growthPeriodOptions(),
        ]);
    }
}
