<?php

namespace App\Livewire\CashFlow;

use App\Enums\InvoiceStatus;
use App\Enums\Necessity;
use App\Livewire\Concerns\HasPrivacyTabs;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\IncomeCategory;
use App\Models\IncomeRecord;
use App\Models\ProfileMember;
use App\Services\Extraction\VoiceExpenseExtractionService;
use App\Services\InstallmentService;
use App\Services\InvoiceService;
use App\Support\Forms\FormConsequence;
use App\Support\Money;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tela 3 — Fluxo de Caixa.
 *
 * Lançamentos do mês com filtros por categoria, necessidade e membro, e
 * cadastro manual de despesa/receita.
 *
 * O filtro por membro NÃO substitui a privacidade: os escopos globais já
 * removeram o que o usuário não pode ver antes de qualquer filtro chegar
 * aqui. Este é um recorte de leitura, não um controle de acesso.
 *
 * `member_id` é o único campo aceito do formulário que NÃO tem escopo de
 * perfil automático (ProfileMember não usa BelongsToProfile — ver o
 * comentário em validarMembro()); os demais (categoria, subcategoria,
 * conta, cartão) já falham fechado sozinhos porque os models são
 * BelongsToProfile/BelongsToProfileOrShared e um find() fora do perfil
 * ativo simplesmente não encontra nada.
 */
#[Layout('components.layouts.app')]
class CashFlowIndex extends Component
{
    use RequiresActiveProfile;
    use HasPrivacyTabs;

    protected function privacyModels(): array
    {
        return [ExpenseRecord::class, IncomeRecord::class];
    }

    /** Estado na URL: o mês visto sobrevive ao recarregar e é linkável. */
    #[Url]
    public ?int $year = null;

    #[Url]
    public ?int $month = null;

    #[Url]
    public string $necessity = '';

    #[Url]
    public string $categoryId = '';

    /**
     * Filtro por NOME de subcategoria (ex.: "Delivery"). O nome vale em qualquer categoria: "Delivery" existe em
     * Alimentação e em Lazer, e quem pergunta "quanto gastei com delivery?" quer a soma dos dois.
     */
    #[Url]
    public string $subcategory = '';

    #[Url]
    public string $memberId = '';

    /**
     * Depois de editar um lançamento, outros com a mesma descrição e valor
     * que ainda não têm a mesma categorização — oferta de aplicar em bloco.
     * Nulo = nada pendente.
     *
     * @var array{tipo: 'despesa'|'receita', ids: list<string>, quantidade: int, categoria_id: ?string, subcategoria_id: ?string, necessidade: ?string, estorno: bool}|null
     */
    public ?array $duplicatas = null;

    // -----------------------------------------------------------------
    // Formulário — Despesa
    // -----------------------------------------------------------------

    public bool $showExpenseForm = false;

    /** Nulo = criando; preenchido = editando esta despesa. */
    public ?string $editingExpenseId = null;

    public ?string $confirmingDeleteExpenseId = null;

    public string $expenseDescription = '';

    public string $expenseAmount = '';

    public ?string $expenseDate = null;

    public string $expenseNecessity = '';

    /**
     * Estorno/cashback: entra negativo pra abater o total (fatura ou mês)
     * em vez de somar. Sem necessidade/categoria — às vezes é cashback,
     * às vezes a pessoa nem lembra do que se tratava a compra original.
     */
    public bool $expenseIsRefund = false;

    public string $expenseCategoryId = '';

    public string $expenseSubcategoryId = '';

    public string $expenseNewSubcategory = '';

    public string $expenseMemberId = '';

    public bool $expenseIsPrivate = false;

    /** 'outro' (conta bancária opcional) ou 'cartao' (via InstallmentService). */
    public string $expensePaymentMethod = 'outro';

    public string $expenseBankAccountId = '';

    public string $expenseCreditCardId = '';

    public int $expenseInstallments = 1;

    public string $expenseNotes = '';

    // -----------------------------------------------------------------
    // Edição em massa — Despesa
    // -----------------------------------------------------------------

    /** Ids marcados na lista de despesas pra edição em conjunto. */
    public array $selecionadas = [];

    public bool $showBulkEditForm = false;

    public string $bulkNecessity = '';

    public string $bulkCategoryId = '';

    public string $bulkSubcategoryId = '';

    public string $bulkNewSubcategory = '';

    // -----------------------------------------------------------------
    // Formulário — Receita
    // -----------------------------------------------------------------

    public bool $showIncomeForm = false;

    /** Nulo = criando; preenchido = editando esta receita. */
    public ?string $editingIncomeId = null;

    public ?string $confirmingDeleteIncomeId = null;

    public string $incomeDescription = '';

    public string $incomeAmount = '';

    public ?string $incomeDate = null;

    public string $incomeCategoryId = '';

    // Nome de uma categoria de receita nova: se preenchido, vale no lugar da lista.
    public string $incomeNewCategory = '';

    public string $incomeMemberId = '';

    public bool $incomeIsPrivate = false;

    public string $incomeBankAccountId = '';

    public bool $incomeRecurring = false;

    public string $incomeNotes = '';

    /** Chegou por "Falar despesa" do botão "+": destaca o botão de voz até a pessoa usá-lo. */
    public bool $realcarVoz = false;

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        // Corretor só entra em Seguros — nenhuma outra tela financeira.
        abort_if(auth()->user()?->isBroker(), 403);

        $hoje = CarbonImmutable::now();
        $this->year ??= $hoje->year;
        $this->month ??= $hoje->month;

        // Atalho "+" de outras telas (x-quick-add): chega como ?acao=...
        $this->quickAdd((string) request()->query('acao', ''));
    }

    /**
     * Atalho do botão "+" fixo (x-quick-add). Abre o formulário pedido — sempre
     * abre, nunca alterna: quem chega pelo atalho com um formulário já aberto
     * não pode vê-lo fechar. "voz" não grava nada sozinho: o navegador só
     * libera o microfone com um toque da pessoa, então a tela apenas destaca
     * o botão "Falar despesa".
     */
    #[On('quick-add')]
    public function quickAdd(string $tipo): void
    {
        match ($tipo) {
            'despesa' => $this->abrirDespesa(),
            'receita' => $this->abrirReceita(),
            'voz' => $this->realcarVoz = true,
            default => null,
        };
    }

    private function abrirDespesa(): void
    {
        $this->showExpenseForm = false;
        $this->toggleExpenseForm();
    }

    private function abrirReceita(): void
    {
        $this->showIncomeForm = false;
        $this->toggleIncomeForm();
    }

    // -----------------------------------------------------------------
    // Navegação de período
    // -----------------------------------------------------------------

    public function previousMonth(): void
    {
        $anterior = $this->periodStart()->subMonth();
        $this->year = $anterior->year;
        $this->month = $anterior->month;
        $this->selecionadas = [];
    }

    public function nextMonth(): void
    {
        $proximo = $this->periodStart()->addMonth();
        $this->year = $proximo->year;
        $this->month = $proximo->month;
        $this->selecionadas = [];
    }

    public function clearFilters(): void
    {
        $this->reset('necessity', 'categoryId', 'subcategory', 'memberId');
        $this->selecionadas = [];
    }

    /** Trocar o recorte (necessidade/categoria/subcategoria/membro) pode deixar de mostrar itens marcados — evita "N selecionadas" fantasma. */
    public function updated(string $name): void
    {
        if (in_array($name, ['necessity', 'categoryId', 'subcategory', 'memberId'], true)) {
            $this->selecionadas = [];
        }

        // Ao trocar a categoria, uma subcategoria escolhida antes que não existe nela deixaria a lista vazia sem motivo à vista.
        if ($name === 'categoryId' && $this->subcategory !== '' && ! $this->filterSubcategories()->contains($this->subcategory)) {
            $this->subcategory = '';
        }
    }

    /**
     * Nomes de subcategoria oferecidos no filtro: todas as que a pessoa enxerga ou, com uma categoria escolhida, só as dela.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function filterSubcategories(): \Illuminate\Support\Collection
    {
        return ExpenseSubcategory::available()
            ->when($this->categoryId !== '', fn (Builder $q) => $q->where('category_id', $this->categoryId))
            ->orderBy('name')
            ->pluck('name')
            ->unique()
            ->values();
    }

    private function periodStart(): CarbonImmutable
    {
        return CarbonImmutable::create($this->year, $this->month, 1);
    }

    // -----------------------------------------------------------------
    // Formulário — Despesa
    // -----------------------------------------------------------------

    public function toggleExpenseForm(): void
    {
        $this->showExpenseForm = ! $this->showExpenseForm;
        $this->showIncomeForm = false;
        $this->showBulkEditForm = false;

        if ($this->showExpenseForm) {
            $this->resetExpenseForm();
        }
    }

    /**
     * "Falar despesa" — o navegador transcreve a fala (Web Speech API,
     * ver o x-data em cash-flow-index.blade.php) e manda o texto aqui.
     * A IA só SUGERE valores pro formulário de sempre; nada é gravado
     * até a pessoa revisar e clicar em salvar (regra 5 do CLAUDE.md —
     * mesmo princípio da importação de PDF, só que com uma IA bem mais
     * simples porque é sempre uma frase, um gasto só).
     */
    /**
     * Devolve bool (não void) de propósito: quem chama é o Alpine em
     * cash-flow-index.blade.php, via `$wire.call(...)` — o valor de
     * retorno vira o resultado da Promise no JS. session()->flash('status')
     * não serve aqui porque o banner de status mora no layout (fora da
     * árvore que o Livewire re-renderiza numa chamada de ação), então
     * ficaria escondido até a próxima navegação de página inteira — o
     * Alpine usa este retorno pra mostrar o erro na hora, ao lado do
     * próprio botão.
     */
    public function processVoiceExpense(string $transcricao, VoiceExpenseExtractionService $service): bool
    {
        $transcricao = trim($transcricao);
        $this->realcarVoz = false;

        if ($transcricao === '') {
            return false;
        }

        $categorias = ExpenseCategory::available()->pluck('name')->all();

        try {
            $dados = $service->extract($transcricao, $categorias);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        $necessidade = Necessity::tryFrom($dados['necessidade_sugerida'] ?? '') ?? Necessity::Discretionary;

        // Mesmo filtro de getExpenseFormCategoriesProperty(): categoria de
        // Investimento só é válida se a necessidade sugerida também for —
        // senão a categoria escolhida pela IA nem apareceria no select.
        $categoriaSugerida = $dados['categoria_sugerida'] ?? null;
        $categoria = $categoriaSugerida !== null
            ? ExpenseCategory::available()
                ->when(
                    $necessidade === Necessity::Investment,
                    fn (Builder $q) => $q->where('necessity', Necessity::Investment->value),
                    fn (Builder $q) => $q->whereNull('necessity'),
                )
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($categoriaSugerida))])
                ->first()
            : null;

        $data = null;
        if (filled($dados['data'] ?? null)) {
            try {
                $data = CarbonImmutable::parse($dados['data']);
            } catch (\Throwable) {
                $data = null;
            }
        }

        $this->resetExpenseForm();
        $this->expenseDescription = $dados['descricao'] ?? '';
        $this->expenseAmount = $dados['valor'] !== null ? (string) $dados['valor'] : '';
        $this->expenseDate = ($data ?? CarbonImmutable::now())->toDateString();
        $this->expenseNecessity = $necessidade->value;
        $this->expenseCategoryId = $categoria?->id ?? '';
        $this->showIncomeForm = false;
        $this->showBulkEditForm = false;
        $this->showExpenseForm = true;

        return true;
    }

    /**
     * Só limpa a categoria se ela deixou de valer pra nova necessidade
     * (ex.: categoria de Investimento com necessidade trocada pra
     * Essencial) — senão um simples "confirmar de novo" a mesma
     * necessidade (como o formulário de editar faz ao carregar) apagaria
     * uma categoria que continua perfeitamente válida.
     */
    public function updatedExpenseNecessity(): void
    {
        if ($this->expenseNecessity === Necessity::Investment->value) {
            $this->expenseSubcategoryId = '';
            $this->expenseNewSubcategory = '';
        }

        if ($this->expenseCategoryId === '' || $this->expenseFormCategories->contains('id', $this->expenseCategoryId)) {
            return;
        }

        $this->expenseCategoryId = '';
        $this->expenseSubcategoryId = '';
    }

    /** Marcar estorno esvazia necessidade/categoria/parcelas — não se aplica a um crédito de volta. */
    public function updatedExpenseIsRefund(): void
    {
        if (! $this->expenseIsRefund) {
            return;
        }

        $this->expenseNecessity = '';
        $this->expenseCategoryId = '';
        $this->expenseSubcategoryId = '';
        $this->expenseNewSubcategory = '';
        $this->expenseInstallments = 1;
    }

    /**
     * Categoria sem necessidade fixa (a maioria) aparece pra Essencial e
     * Supérfluo; categorias de Investimento (Aporte, Previdência etc.) são
     * de outra natureza (não são "gastos" no sentido de casa/transporte) e
     * só aparecem pra quem escolheu Investimento — nem elas se misturam com
     * as demais, nem as demais aparecem pra Investimento (ver TaxonomySeeder).
     *
     * @return Collection<int, ExpenseCategory>
     */
    public function getExpenseFormCategoriesProperty(): Collection
    {
        return ExpenseCategory::available()
            ->when(
                $this->expenseNecessity === Necessity::Investment->value,
                fn (Builder $query) => $query->where('necessity', Necessity::Investment->value),
                fn (Builder $query) => $query->whereNull('necessity'),
            )
            ->get();
    }

    /** @return Collection<int, ExpenseSubcategory> */
    public function getExpenseSubcategoriesProperty(): Collection
    {
        if ($this->expenseCategoryId === '') {
            return collect();
        }

        return ExpenseSubcategory::query()
            ->where('category_id', $this->expenseCategoryId)
            ->available()
            ->get();
    }

    public function editExpense(string $id): void
    {
        $despesa = ExpenseRecord::query()->findOrFail($id);

        if ($this->isLockedByPaidInvoice($despesa)) {
            session()->flash('status', 'Essa despesa está em uma fatura já paga — estorne o pagamento da fatura antes de editar.');

            return;
        }

        $this->editingExpenseId = $despesa->id;
        $this->expenseDescription = $despesa->description;
        $this->expenseIsRefund = $despesa->is_refund;
        // O formulário sempre trabalha com valor positivo — o sinal
        // negativo do estorno é implementação interna (ver saveExpense()).
        $this->expenseAmount = $despesa->is_refund ? ltrim($despesa->amount, '-') : $despesa->amount;
        $this->expenseDate = $despesa->expense_date->toDateString();
        $this->expenseNecessity = $despesa->necessity?->value ?? '';
        $this->expenseCategoryId = $despesa->category_id ?? '';
        $this->expenseSubcategoryId = $despesa->subcategory_id ?? '';
        $this->expenseMemberId = $despesa->member_id ?? '';
        $this->expenseIsPrivate = $despesa->is_private;
        $this->expensePaymentMethod = $despesa->credit_card_id !== null ? 'cartao' : 'outro';
        $this->expenseBankAccountId = $despesa->bank_account_id ?? '';
        $this->expenseNotes = $despesa->notes ?? '';
        $this->showExpenseForm = true;
        $this->showIncomeForm = false;
    }

    public function confirmDeleteExpense(string $id): void
    {
        $this->confirmingDeleteExpenseId = $id;
    }

    public function cancelDeleteExpense(): void
    {
        $this->confirmingDeleteExpenseId = null;
    }

    public function deleteExpense(string $id): void
    {
        $despesa = ExpenseRecord::query()->findOrFail($id);

        if ($this->isLockedByPaidInvoice($despesa)) {
            $this->confirmingDeleteExpenseId = null;
            session()->flash('status', 'Essa despesa está em uma fatura já paga — estorne o pagamento da fatura antes de excluir.');

            return;
        }

        DB::transaction(function () use ($despesa): void {
            // Lançamento importado "sem mexer no saldo" também não devolve nada ao apagar.
            if ($despesa->bank_account_id !== null && $despesa->affects_balance) {
                BankAccount::withoutProfileScope()->find($despesa->bank_account_id)?->applyToBalance($despesa->amount);
            }

            $invoice = $despesa->invoice;
            $despesa->delete();

            if ($invoice !== null) {
                app(InvoiceService::class)->recalculateTotal($invoice);
            }
        });

        $this->confirmingDeleteExpenseId = null;
        session()->flash('status', 'Despesa excluída.');
    }

    /** Despesa de cartão numa fatura já paga: mexer no valor descombinaria o que já foi debitado. */
    private function isLockedByPaidInvoice(ExpenseRecord $despesa): bool
    {
        return $despesa->credit_card_id !== null && $despesa->invoice?->status === InvoiceStatus::Paid;
    }

    public function saveExpense(InstallmentService $installments): void
    {
        if ($this->editingExpenseId !== null) {
            $this->updateExpense();

            return;
        }

        $rules = [
            'expenseDescription' => ['required', 'string', 'max:255'],
            'expenseAmount' => ['required', 'numeric', 'gt:0'],
            'expenseDate' => ['required', 'date'],
            'expenseNecessity' => $this->expenseIsRefund ? ['nullable'] : ['required', Rule::enum(Necessity::class)],
            'expenseCategoryId' => $this->expenseIsRefund ? ['nullable'] : ['required'],
            'expenseSubcategoryId' => ['nullable'],
            'expenseNewSubcategory' => ['nullable', 'string', 'max:255'],
            'expenseMemberId' => ['nullable'],
            'expensePaymentMethod' => ['required', Rule::in(['outro', 'cartao'])],
            'expenseBankAccountId' => ['nullable'],
            'expenseCreditCardId' => ['required_if:expensePaymentMethod,cartao'],
            'expenseInstallments' => ['required_if:expensePaymentMethod,cartao', 'integer', 'min:1', 'max:'.config('cerne.installments.max')],
            'expenseNotes' => ['nullable', 'string'],
        ];

        // O required_if cru diria "quando expense payment method for cartao": mensagens próprias para o que a pessoa vê.
        $data = $this->validate($rules, messages: [
            'expenseCreditCardId.required_if' => 'Escolha o cartão da compra.',
            'expenseInstallments.required_if' => 'Informe o número de parcelas (1 para à vista).',
        ], attributes: [
            'expenseDescription' => 'descrição',
            'expenseAmount' => 'valor',
            'expenseDate' => 'data',
            'expenseNecessity' => 'necessidade',
            'expenseCategoryId' => 'categoria',
            'expensePaymentMethod' => 'forma de pagamento',
            'expenseCreditCardId' => 'cartão',
            'expenseInstallments' => 'parcelas',
        ]);

        if (! $this->expenseIsRefund) {
            $this->validarSubcategoriaObrigatoria();
        }

        // find() dentro do escopo do perfil ativo: se o category_id veio
        // adulterado (outro perfil), simplesmente não existe aqui — falha
        // fechado por conta do BelongsToProfileOrShared, não por checagem
        // manual.
        $categoria = $this->expenseIsRefund ? null : ExpenseCategory::query()->findOrFail($data['expenseCategoryId']);
        $subcategoriaId = $categoria !== null ? $this->resolveSubcategoryId($categoria) : null;
        $memberId = $this->validarMembro($this->expenseMemberId);
        $data_compra = CarbonImmutable::parse($data['expenseDate']);
        $necessidade = $this->expenseIsRefund ? null : $data['expenseNecessity'];

        // O formulário só aceita valor positivo — o sinal negativo do
        // estorno é o que faz InvoiceService::recalculateTotal() e os
        // totais do mês abaterem o valor sozinhos, via SUM(amount).
        $valorComSinal = $this->expenseIsRefund ? '-'.$data['expenseAmount'] : $data['expenseAmount'];

        if ($data['expensePaymentMethod'] === 'cartao') {
            $cartao = CreditCard::query()->findOrFail($data['expenseCreditCardId']);

            if ($this->expenseIsRefund) {
                // Estorno é sempre lançamento único — parcelar um crédito de volta não faz sentido.
                $fatura = app(InvoiceService::class)->invoiceForPurchase($cartao, $data_compra);

                ExpenseRecord::create([
                    'member_id' => $memberId,
                    'description' => $data['expenseDescription'],
                    'necessity' => null,
                    'is_refund' => true,
                    'category_id' => null,
                    'subcategory_id' => null,
                    'amount' => $valorComSinal,
                    'expense_date' => $data_compra,
                    'credit_card_id' => $cartao->id,
                    'credit_card_invoice_id' => $fatura->id,
                    'notes' => $this->expenseNotes !== '' ? $this->expenseNotes : null,
                    'created_by_user_id' => auth()->id(),
                    'is_private' => $memberId !== null && $this->expenseIsPrivate,
                ]);

                app(InvoiceService::class)->recalculateTotal($fatura);
            } else {
                $installments->create($cartao, [
                    'description' => $data['expenseDescription'],
                    'total_amount' => $data['expenseAmount'],
                    'installments' => (int) $data['expenseInstallments'],
                    'purchase_date' => $data_compra,
                    'necessity' => Necessity::from($necessidade),
                    'category_id' => $categoria->id,
                    'subcategory_id' => $subcategoriaId,
                    'member_id' => $memberId,
                    'notes' => $this->expenseNotes !== '' ? $this->expenseNotes : null,
                    'is_private' => $memberId !== null && $this->expenseIsPrivate,
                ], auth()->id());
            }
        } else {
            $conta = $this->expenseBankAccountId !== ''
                ? BankAccount::query()->findOrFail($this->expenseBankAccountId)
                : null;

            ExpenseRecord::create([
                'member_id' => $memberId,
                'description' => $data['expenseDescription'],
                'necessity' => $necessidade,
                'is_refund' => $this->expenseIsRefund,
                'category_id' => $categoria?->id,
                'subcategory_id' => $subcategoriaId,
                'amount' => $valorComSinal,
                'expense_date' => $data_compra,
                'bank_account_id' => $conta?->id,
                'notes' => $this->expenseNotes !== '' ? $this->expenseNotes : null,
                'created_by_user_id' => auth()->id(),
                'is_private' => $memberId !== null && $this->expenseIsPrivate,
            ]);

            // Delta de saldo: despesa debita, estorno credita de volta —
            // por isso a negação numérica de $valorComSinal (que já vem
            // negativo pro estorno) em vez do "-" fixo de antes.
            $conta?->applyToBalance(bcmul($valorComSinal, '-1', 2));
        }

        session()->flash('status', $this->expenseIsRefund ? 'Estorno adicionado.' : 'Despesa adicionada.');
        $this->resetExpenseForm();
        $this->showExpenseForm = false;
    }

    /**
     * Não troca a despesa entre cartão e conta bancária — é uma mudança
     * estrutural (fatura, parcelamento) que este formulário não cobre.
     * Só os demais campos mudam; conta bancária pode ser reatribuída
     * quando a despesa não é de cartão.
     */
    private function updateExpense(): void
    {
        $despesa = ExpenseRecord::query()->findOrFail($this->editingExpenseId);

        if ($this->isLockedByPaidInvoice($despesa)) {
            $this->addError('expenseAmount', 'Essa despesa está em uma fatura já paga — estorne o pagamento da fatura antes de editar.');

            return;
        }

        $rules = [
            'expenseDescription' => ['required', 'string', 'max:255'],
            'expenseAmount' => ['required', 'numeric', 'gt:0'],
            'expenseDate' => ['required', 'date'],
            'expenseNecessity' => $this->expenseIsRefund ? ['nullable'] : ['required', Rule::enum(Necessity::class)],
            'expenseCategoryId' => $this->expenseIsRefund ? ['nullable'] : ['required'],
            'expenseSubcategoryId' => ['nullable'],
            'expenseNewSubcategory' => ['nullable', 'string', 'max:255'],
            'expenseMemberId' => ['nullable'],
            'expenseBankAccountId' => ['nullable'],
            'expenseNotes' => ['nullable', 'string'],
        ];

        $data = $this->validate($rules, attributes: [
            'expenseDescription' => 'descrição',
            'expenseAmount' => 'valor',
            'expenseDate' => 'data',
            'expenseNecessity' => 'necessidade',
            'expenseCategoryId' => 'categoria',
        ]);

        if (! $this->expenseIsRefund) {
            $this->validarSubcategoriaObrigatoria();
        }

        $categoria = $this->expenseIsRefund ? null : ExpenseCategory::query()->findOrFail($data['expenseCategoryId']);
        $subcategoriaId = $categoria !== null ? $this->resolveSubcategoryId($categoria) : null;
        $memberId = $this->validarMembro($this->expenseMemberId);
        $data_compra = CarbonImmutable::parse($data['expenseDate']);
        $necessidade = $this->expenseIsRefund ? null : $data['expenseNecessity'];
        $valorComSinal = $this->expenseIsRefund ? '-'.$data['expenseAmount'] : $data['expenseAmount'];

        DB::transaction(function () use ($despesa, $data, $categoria, $subcategoriaId, $memberId, $data_compra, $necessidade, $valorComSinal): void {
            $camposComuns = [
                'description' => $data['expenseDescription'],
                'necessity' => $necessidade,
                'is_refund' => $this->expenseIsRefund,
                'category_id' => $categoria?->id,
                'subcategory_id' => $subcategoriaId,
                'amount' => $valorComSinal,
                'expense_date' => $data_compra,
                'member_id' => $memberId,
                'notes' => $this->expenseNotes !== '' ? $this->expenseNotes : null,
                'is_private' => $memberId !== null && $this->expenseIsPrivate,
            ];

            if ($despesa->credit_card_id !== null) {
                $despesa->update($camposComuns);

                if ($despesa->invoice !== null) {
                    app(InvoiceService::class)->recalculateTotal($despesa->invoice);
                }

                return;
            }

            // Desfaz o efeito de saldo antigo ANTES de gravar o novo valor —
            // o valor antigo já carrega o sinal certo pra desfazer (débito
            // positivo, estorno negativo), então somar ele de volta reverte
            // os dois casos sem precisar saber qual era antes.
            $mexeNoSaldo = $despesa->affects_balance;

            if ($despesa->bank_account_id !== null && $mexeNoSaldo) {
                BankAccount::withoutProfileScope()->find($despesa->bank_account_id)?->applyToBalance($despesa->amount);
            }

            $contaNova = $this->expenseBankAccountId !== ''
                ? BankAccount::query()->findOrFail($this->expenseBankAccountId)
                : null;

            $despesa->update($camposComuns + ['bank_account_id' => $contaNova?->id]);

            if ($mexeNoSaldo) {
                $contaNova?->applyToBalance(bcmul($valorComSinal, '-1', 2));
            }
        });

        $this->detectarDuplicatas('despesa', $despesa);

        session()->flash('status', $this->expenseIsRefund ? 'Estorno atualizado.' : 'Despesa atualizada.');
        $this->resetExpenseForm();
        $this->showExpenseForm = false;
    }

    /**
     * Subcategoria é obrigatória pra despesa — só não existe pra
     * necessidade Investimento, que nem mostra o campo. `$validate()` não
     * dá pra expressar "um destes dois campos" sozinho (select existente
     * OU nome novo), por isso a checagem manual aqui.
     */
    private function validarSubcategoriaObrigatoria(): void
    {
        if ($this->expenseNecessity === Necessity::Investment->value) {
            return;
        }

        if ($this->expenseSubcategoryId !== '' || trim($this->expenseNewSubcategory) !== '') {
            return;
        }

        throw ValidationException::withMessages([
            'expenseSubcategoryId' => 'Selecione uma subcategoria (ou crie uma nova).',
        ]);
    }

    private function resolveSubcategoryId(ExpenseCategory $categoria): ?string
    {
        if (trim($this->expenseNewSubcategory) !== '') {
            return ExpenseSubcategory::createCustom($categoria, $this->expenseNewSubcategory)->id;
        }

        if ($this->expenseSubcategoryId === '') {
            return null;
        }

        // Mesmo raciocínio de falha fechada: subcategoria também é
        // BelongsToProfileOrShared.
        return ExpenseSubcategory::query()->findOrFail($this->expenseSubcategoryId)->id;
    }

    private function resetExpenseForm(): void
    {
        $this->reset(
            'expenseDescription', 'expenseAmount', 'expenseNecessity', 'expenseIsRefund', 'expenseCategoryId',
            'expenseSubcategoryId', 'expenseNewSubcategory', 'expenseMemberId', 'expenseIsPrivate',
            'expensePaymentMethod', 'expenseBankAccountId', 'expenseCreditCardId', 'expenseInstallments',
            'expenseNotes', 'editingExpenseId',
        );
        $this->expenseDate = CarbonImmutable::now()->toDateString();
        $this->expensePaymentMethod = 'outro';
        $this->expenseInstallments = 1;
        $this->resetErrorBag();
    }

    // -----------------------------------------------------------------
    // Edição em massa — Despesa
    // -----------------------------------------------------------------

    public function limparSelecao(): void
    {
        $this->selecionadas = [];
    }

    /**
     * Motivado por um caso real: várias parcelas de previdência privada
     * com valores diferentes (R$ 330, R$ 340...) — a oferta de "aplicar
     * aos duplicados" (ver detectarDuplicatas()) só casa por descrição +
     * valor EXATOS, então não pegava esse caso. Aqui a pessoa escolhe à
     * mão quais linhas entram, não importa o valor de cada uma.
     */
    public function toggleBulkEditForm(): void
    {
        $this->showBulkEditForm = ! $this->showBulkEditForm;
        $this->showExpenseForm = false;
        $this->showIncomeForm = false;

        if ($this->showBulkEditForm) {
            $this->bulkNecessity = '';
            $this->bulkCategoryId = '';
            $this->bulkSubcategoryId = '';
            $this->bulkNewSubcategory = '';
            $this->resetErrorBag();
        }
    }

    /** Mesmo raciocínio de updatedExpenseNecessity(), pro formulário de edição em massa. */
    public function updatedBulkNecessity(): void
    {
        if ($this->bulkNecessity === Necessity::Investment->value) {
            $this->bulkSubcategoryId = '';
            $this->bulkNewSubcategory = '';
        }

        if ($this->bulkCategoryId === '' || $this->bulkFormCategories->contains('id', $this->bulkCategoryId)) {
            return;
        }

        $this->bulkCategoryId = '';
        $this->bulkSubcategoryId = '';
    }

    /** @return Collection<int, ExpenseCategory> */
    public function getBulkFormCategoriesProperty(): Collection
    {
        return ExpenseCategory::available()
            ->when(
                $this->bulkNecessity === Necessity::Investment->value,
                fn (Builder $query) => $query->where('necessity', Necessity::Investment->value),
                fn (Builder $query) => $query->whereNull('necessity'),
            )
            ->get();
    }

    /** @return Collection<int, ExpenseSubcategory> */
    public function getBulkSubcategoriesProperty(): Collection
    {
        if ($this->bulkCategoryId === '') {
            return collect();
        }

        return ExpenseSubcategory::query()
            ->where('category_id', $this->bulkCategoryId)
            ->available()
            ->get();
    }

    public function aplicarEdicaoEmMassa(): void
    {
        if ($this->selecionadas === []) {
            return;
        }

        $data = $this->validate([
            'bulkNecessity' => ['required', Rule::enum(Necessity::class)],
            'bulkCategoryId' => ['required'],
            'bulkSubcategoryId' => ['nullable'],
            'bulkNewSubcategory' => ['nullable', 'string', 'max:255'],
        ], attributes: [
            'bulkNecessity' => 'necessidade',
            'bulkCategoryId' => 'categoria',
            'bulkSubcategoryId' => 'subcategoria',
        ]);

        $this->validarSubcategoriaObrigatoriaBulk();

        $categoria = ExpenseCategory::query()->findOrFail($data['bulkCategoryId']);
        $subcategoriaId = $this->resolveBulkSubcategoryId($categoria);
        $atualizadas = 0;

        // Um a um, não whereIn()->update() em massa — mesmo raciocínio de
        // aplicarCategoriaAosDuplicados(): só o update() por instância
        // dispara Auditable/InvalidatesDashboard.
        DB::transaction(function () use ($data, $categoria, $subcategoriaId, &$atualizadas): void {
            foreach (ExpenseRecord::query()->whereIn('id', $this->selecionadas)->get() as $despesa) {
                if ($this->isLockedByPaidInvoice($despesa)) {
                    continue;
                }

                $despesa->update([
                    'necessity' => $data['bulkNecessity'],
                    'category_id' => $categoria->id,
                    'subcategory_id' => $subcategoriaId,
                ]);
                $atualizadas++;
            }
        });

        session()->flash('status', "{$atualizadas} despesa(s) atualizada(s).");
        $this->selecionadas = [];
        $this->showBulkEditForm = false;
    }

    private function validarSubcategoriaObrigatoriaBulk(): void
    {
        if ($this->bulkNecessity === Necessity::Investment->value) {
            return;
        }

        if ($this->bulkSubcategoryId !== '' || trim($this->bulkNewSubcategory) !== '') {
            return;
        }

        throw ValidationException::withMessages([
            'bulkSubcategoryId' => 'Selecione uma subcategoria (ou crie uma nova).',
        ]);
    }

    private function resolveBulkSubcategoryId(ExpenseCategory $categoria): ?string
    {
        if (trim($this->bulkNewSubcategory) !== '') {
            return ExpenseSubcategory::createCustom($categoria, $this->bulkNewSubcategory)->id;
        }

        if ($this->bulkSubcategoryId === '') {
            return null;
        }

        return ExpenseSubcategory::query()->findOrFail($this->bulkSubcategoryId)->id;
    }

    // -----------------------------------------------------------------
    // Formulário — Receita
    // -----------------------------------------------------------------

    public function toggleIncomeForm(): void
    {
        $this->showIncomeForm = ! $this->showIncomeForm;
        $this->showExpenseForm = false;
        $this->showBulkEditForm = false;

        if ($this->showIncomeForm) {
            $this->resetIncomeForm();
        }
    }

    public function editIncome(string $id): void
    {
        $receita = IncomeRecord::query()->findOrFail($id);

        $this->editingIncomeId = $receita->id;
        $this->incomeDescription = $receita->description ?? '';
        $this->incomeAmount = $receita->amount;
        $this->incomeDate = $receita->received_date->toDateString();
        $this->incomeCategoryId = $receita->category_id;
        $this->incomeMemberId = $receita->member_id ?? '';
        $this->incomeIsPrivate = $receita->is_private;
        $this->incomeBankAccountId = $receita->bank_account_id ?? '';
        $this->incomeRecurring = $receita->is_recurring;
        $this->incomeNotes = $receita->notes ?? '';
        $this->showIncomeForm = true;
        $this->showExpenseForm = false;
    }

    public function confirmDeleteIncome(string $id): void
    {
        $this->confirmingDeleteIncomeId = $id;
    }

    public function cancelDeleteIncome(): void
    {
        $this->confirmingDeleteIncomeId = null;
    }

    public function deleteIncome(string $id): void
    {
        $receita = IncomeRecord::query()->findOrFail($id);

        DB::transaction(function () use ($receita): void {
            if ($receita->bank_account_id !== null && $receita->affects_balance) {
                BankAccount::withoutProfileScope()->find($receita->bank_account_id)?->applyToBalance('-'.$receita->amount);
            }

            $receita->delete();
        });

        $this->confirmingDeleteIncomeId = null;
        session()->flash('status', 'Receita excluída.');
    }

    public function saveIncome(): void
    {
        if ($this->editingIncomeId !== null) {
            $this->updateIncome();

            return;
        }

        $data = $this->validate([
            'incomeDescription' => ['nullable', 'string', 'max:255'],
            'incomeAmount' => ['required', 'numeric', 'gt:0'],
            'incomeDate' => ['required', 'date'],
            'incomeCategoryId' => trim($this->incomeNewCategory) === '' ? ['required'] : ['nullable'],
            'incomeNewCategory' => ['nullable', 'string', 'max:100'],
            'incomeMemberId' => ['nullable'],
            'incomeBankAccountId' => ['nullable'],
            'incomeNotes' => ['nullable', 'string'],
        ], attributes: [
            'incomeAmount' => 'valor',
            'incomeDate' => 'data',
            'incomeCategoryId' => 'categoria',
            'incomeNewCategory' => 'nova categoria',
        ]);

        $categoria = $this->resolveIncomeCategory($data);
        $memberId = $this->validarMembro($this->incomeMemberId);
        $conta =$this->incomeBankAccountId !== ''
            ? BankAccount::query()->findOrFail($this->incomeBankAccountId)
            : null;

        IncomeRecord::create([
            'member_id' => $memberId,
            'category_id' => $categoria->id,
            'description' => $data['incomeDescription'] !== '' ? $data['incomeDescription'] : null,
            'amount' => $data['incomeAmount'],
            'received_date' => CarbonImmutable::parse($data['incomeDate']),
            'bank_account_id' => $conta?->id,
            'is_recurring' => $this->incomeRecurring,
            'notes' => $this->incomeNotes !== '' ? $this->incomeNotes : null,
            'created_by_user_id' => auth()->id(),
            'is_private' => $memberId !== null && $this->incomeIsPrivate,
        ]);

        $conta?->applyToBalance($data['incomeAmount']);

        session()->flash('status', 'Receita adicionada.');
        $this->resetIncomeForm();
        $this->showIncomeForm = false;
    }

    private function updateIncome(): void
    {
        $data = $this->validate([
            'incomeDescription' => ['nullable', 'string', 'max:255'],
            'incomeAmount' => ['required', 'numeric', 'gt:0'],
            'incomeDate' => ['required', 'date'],
            'incomeCategoryId' => trim($this->incomeNewCategory) === '' ? ['required'] : ['nullable'],
            'incomeNewCategory' => ['nullable', 'string', 'max:100'],
            'incomeMemberId' => ['nullable'],
            'incomeBankAccountId' => ['nullable'],
            'incomeNotes' => ['nullable', 'string'],
        ], attributes: [
            'incomeAmount' => 'valor',
            'incomeDate' => 'data',
            'incomeCategoryId' => 'categoria',
            'incomeNewCategory' => 'nova categoria',
        ]);

        $receita = IncomeRecord::query()->findOrFail($this->editingIncomeId);
        $categoria = $this->resolveIncomeCategory($data);
        $memberId = $this->validarMembro($this->incomeMemberId);

        DB::transaction(function () use ($receita, $data, $categoria, $memberId): void {
            // Mesma ordem do updateExpense: desfaz o crédito antigo antes
            // de aplicar o novo, senão a mesma conta recebe o delta errado.
            $mexeNoSaldo = $receita->affects_balance;

            if ($receita->bank_account_id !== null && $mexeNoSaldo) {
                BankAccount::withoutProfileScope()->find($receita->bank_account_id)?->applyToBalance('-'.$receita->amount);
            }

            $contaNova = $this->incomeBankAccountId !== ''
                ? BankAccount::query()->findOrFail($this->incomeBankAccountId)
                : null;

            $receita->update([
                'member_id' => $memberId,
                'category_id' => $categoria->id,
                'description' => $data['incomeDescription'] !== '' ? $data['incomeDescription'] : null,
                'amount' => $data['incomeAmount'],
                'received_date' => CarbonImmutable::parse($data['incomeDate']),
                'bank_account_id' => $contaNova?->id,
                'is_recurring' => $this->incomeRecurring,
                'notes' => $this->incomeNotes !== '' ? $this->incomeNotes : null,
                'is_private' => $memberId !== null && $this->incomeIsPrivate,
            ]);

            if ($mexeNoSaldo) {
                $contaNova?->applyToBalance($data['incomeAmount']);
            }
        });

        $this->detectarDuplicatas('receita', $receita);

        session()->flash('status', 'Receita atualizada.');
        $this->resetIncomeForm();
        $this->showIncomeForm = false;
    }

    /**
     * A categoria nova digitada vale no lugar da lista; o nome é reaproveitado se já existir
     * (a tabela não tem índice único por nome, então a regra mora em createCustom).
     */
    private function resolveIncomeCategory(array $data): IncomeCategory
    {
        $nova = trim($this->incomeNewCategory);

        return $nova !== ''
            ? IncomeCategory::createCustom($nova)
            : IncomeCategory::query()->findOrFail($data['incomeCategoryId']);
    }

    private function resetIncomeForm(): void
    {
        $this->reset(
            'incomeDescription', 'incomeAmount', 'incomeCategoryId', 'incomeMemberId', 'incomeIsPrivate',
            'incomeBankAccountId', 'incomeRecurring', 'incomeNotes', 'editingIncomeId', 'incomeNewCategory',
        );
        $this->incomeDate = CarbonImmutable::now()->toDateString();
        $this->resetErrorBag();
    }

    // -----------------------------------------------------------------
    // Aplicar categoria a lançamentos com a mesma descrição e valor
    // -----------------------------------------------------------------

    /**
     * Depois de editar, verifica se existem outros lançamentos com a
     * mesma descrição e valor — oferece aplicar a categorização em bloco,
     * mas nunca sozinho: descrição igual não garante que seja a mesma
     * coisa de verdade (ex.: "Uber" pode ser corrida ou Uber Eats), então
     * a pessoa confirma antes de qualquer coisa mudar.
     */
    private function detectarDuplicatas(string $tipo, ExpenseRecord|IncomeRecord $registro): void
    {
        if (blank($registro->description)) {
            return;
        }

        $modelo = $tipo === 'despesa' ? ExpenseRecord::class : IncomeRecord::class;

        $ids = $modelo::query()
            ->where('description', $registro->description)
            ->where('amount', $registro->amount)
            ->where('id', '!=', $registro->id)
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return;
        }

        $this->duplicatas = [
            'tipo' => $tipo,
            'ids' => $ids,
            'quantidade' => count($ids),
            'categoria_id' => $registro->category_id,
            'subcategoria_id' => $tipo === 'despesa' ? $registro->subcategory_id : null,
            'necessidade' => $tipo === 'despesa' ? $registro->necessity?->value : null,
            'estorno' => $tipo === 'despesa' && $registro instanceof ExpenseRecord ? $registro->is_refund : false,
        ];
    }

    public function aplicarCategoriaAosDuplicados(): void
    {
        if ($this->duplicatas === null) {
            return;
        }

        $d = $this->duplicatas;
        $modelo = $d['tipo'] === 'despesa' ? ExpenseRecord::class : IncomeRecord::class;

        $payload = ['category_id' => $d['categoria_id']];

        if ($d['tipo'] === 'despesa') {
            $payload['subcategory_id'] = $d['subcategoria_id'];
            $payload['necessity'] = $d['necessidade'];
            $payload['is_refund'] = $d['estorno'];
        }

        // Um a um, não whereIn()->update() em massa: é o update() por
        // instância que dispara Auditable/InvalidatesDashboard — update em
        // massa do query builder não passa pelos eventos do model.
        DB::transaction(function () use ($modelo, $d, $payload): void {
            foreach ($modelo::query()->whereIn('id', $d['ids'])->get() as $registro) {
                $registro->update($payload);
            }
        });

        session()->flash('status', "{$d['quantidade']} lançamento(s) atualizado(s) também.");
        $this->duplicatas = null;
    }

    public function descartarDuplicatas(): void
    {
        $this->duplicatas = null;
    }

    /**
     * ProfileMember não é BelongsToProfile (ver comentário no model) — sem
     * essa checagem manual, um member_id de outro perfil passaria direto e
     * o lançamento nasceria atribuído a um membro que não é deste cliente.
     */
    private function validarMembro(string $memberId): ?string
    {
        if ($memberId === '') {
            return null;
        }

        $membro = ProfileMember::query()
            ->where('profile_id', app(ProfileContext::class)->profileId())
            ->where('id', $memberId)
            ->first();

        return $membro?->id;
    }

    // -----------------------------------------------------------------
    // Dados
    // -----------------------------------------------------------------

    /** @return Collection<int, ExpenseRecord> */
    public function getExpensesProperty(): Collection
    {
        $query = ExpenseRecord::query()
            ->forPeriod($this->year, $this->month)
            ->with(['category', 'subcategory', 'member', 'creditCard', 'installmentGroup', 'invoice'])
            ->orderByDesc('expense_date');

        if ($this->necessity !== '') {
            $query->where('necessity', $this->necessity);
        }

        if ($this->categoryId !== '') {
            $query->where('category_id', $this->categoryId);
        }

        if ($this->subcategory !== '') {
            // Por nome, e dentro do que o escopo da subcategoria deixa a pessoa ver (compartilhadas e as do próprio perfil).
            $query->whereIn('subcategory_id', ExpenseSubcategory::query()->where('is_active', true)->where('name', $this->subcategory)->select('id'));
        }

        if ($this->memberId !== '') {
            $query->where('member_id', $this->memberId);
        }

        $this->applyPrivacyTabFilter($query);

        return $query->get();
    }

    /** @return Collection<int, IncomeRecord> */
    public function getIncomesProperty(): Collection
    {
        $query = IncomeRecord::query()
            ->forPeriod($this->year, $this->month)
            ->with(['category', 'member'])
            ->orderByDesc('received_date');

        if ($this->memberId !== '') {
            $query->where('member_id', $this->memberId);
        }

        $this->applyPrivacyTabFilter($query);

        return $query->get();
    }

    /**
     * Casal (member_id nulo) ou um membro específico — a aba de
     * privacidade, quando visível (ver HasPrivacyTabs). ExpenseRecord e
     * IncomeRecord têm member_id na própria linha, filtro direto.
     */
    private function applyPrivacyTabFilter(Builder $query): void
    {
        if (! $this->showPrivacyTabs) {
            return;
        }

        if ($this->viewAs === '') {
            $query->whereNull('member_id');
        } else {
            $query->where('member_id', $this->viewAs);
        }
    }

    public function getTotalIncomeProperty(): string
    {
        return Money::sum($this->incomes->pluck('amount'));
    }

    public function getTotalExpenseProperty(): string
    {
        return Money::sum($this->expenses->pluck('amount'));
    }

    /** Sobra do mês: o número que o cliente realmente quer ver. */
    public function getBalanceProperty(): string
    {
        return bcsub($this->totalIncome, $this->totalExpense, 2);
    }

    /** @return array<string, string> necessidade => total */
    public function getByNecessityProperty(): array
    {
        $totais = [];

        foreach (Necessity::cases() as $caso) {
            $totais[$caso->value] = Money::sum(
                $this->expenses->where('necessity', $caso)->pluck('amount')
            );
        }

        return $totais;
    }

    /**
     * "O que vai acontecer ao salvar" de uma despesa nova (ver FormConsequence). Só ao cadastrar: ao editar, o efeito depende do que já estava gravado.
     *
     * @param  Collection<int, BankAccount>  $contas
     * @param  Collection<int, CreditCard>  $cartoes
     * @return list<string>
     */
    private function expenseConsequence(Collection $contas, Collection $cartoes): array
    {
        if (! $this->showExpenseForm) {
            return [];
        }

        if ($this->editingExpenseId !== null) {
            return $this->editedExpenseConsequence($contas);
        }

        $valor = Money::parse($this->expenseAmount);

        if (bccomp($valor, '0', 2) <= 0) {
            return [];
        }

        $data = $this->dateOrNull($this->expenseDate);
        $linhas = [];
        $outroMes = $data !== null && $this->year !== null && $this->month !== null
            ? FormConsequence::otherMonth($data, $this->year, $this->month)
            : null;

        if ($outroMes !== null) {
            $linhas[] = $outroMes;
        }

        if ($this->expensePaymentMethod === 'cartao') {
            $cartao = $cartoes->firstWhere('id', $this->expenseCreditCardId);

            if ($cartao !== null && $data !== null) {
                $parcelas = $this->expenseIsRefund ? 1 : max(1, $this->expenseInstallments);
                $linhas = [...$linhas, ...FormConsequence::cardPurchase($cartao, $data, $valor, $parcelas, $this->expenseIsRefund)];

                [$ano, $mes] = $cartao->billingPeriodFor($data);
                $jaPaga = CreditCardInvoice::query()
                    ->where('credit_card_id', $cartao->id)->where('year', $ano)->where('month', $mes)
                    ->where('status', InvoiceStatus::Paid->value)->exists();

                if ($jaPaga) {
                    // O pagamento guarda o valor pago à parte: o lançamento novo soma no total da fatura e o valor pago não muda.
                    $linhas[] = 'A fatura de '.FormConsequence::monthYear($ano, $mes).' já está paga. Este lançamento será somado ao total dela, e o valor pago continua o mesmo.';
                }
            }

            return $linhas;
        }

        $conta = $contas->firstWhere('id', $this->expenseBankAccountId);

        if ($conta !== null) {
            $linhas[] = FormConsequence::accountBalance($conta->displayName(), (string) $conta->current_balance, $valor, debito: ! $this->expenseIsRefund);
        }

        return $linhas;
    }

    /**
     * "O que vai acontecer ao salvar" de uma receita nova: o mês em que ela aparece e o saldo da conta, que sobe na hora.
     *
     * @param  Collection<int, BankAccount>  $contas
     * @return list<string>
     */
    private function incomeConsequence(Collection $contas): array
    {
        if (! $this->showIncomeForm) {
            return [];
        }

        if ($this->editingIncomeId !== null) {
            return $this->editedIncomeConsequence($contas);
        }

        $valor = Money::parse($this->incomeAmount);

        if (bccomp($valor, '0', 2) <= 0) {
            return [];
        }

        $data = $this->dateOrNull($this->incomeDate);
        $linhas = [];
        $outroMes = $data !== null && $this->year !== null && $this->month !== null
            ? FormConsequence::otherMonth($data, $this->year, $this->month)
            : null;

        if ($outroMes !== null) {
            $linhas[] = $outroMes;
        }

        $conta = $contas->firstWhere('id', $this->incomeBankAccountId);

        if ($conta !== null) {
            $linhas[] = FormConsequence::accountBalance($conta->displayName(), (string) $conta->current_balance, $valor, debito: false);
        }

        return $linhas;
    }

    /**
     * Edição de despesa: a fatura em que a compra fica (a data não a muda de fatura), o que acontece com o saldo (desfaz o efeito antigo e aplica o novo)
     * e o mês em que ela passa a aparecer. Despesa em fatura paga nem abre a edição (`editExpense`), por isso não há caso para ela aqui.
     *
     * @param  Collection<int, BankAccount>  $contas
     * @return list<string>
     */
    private function editedExpenseConsequence(Collection $contas): array
    {
        $despesa = ExpenseRecord::query()->with('invoice')->find($this->editingExpenseId);

        if ($despesa === null) {
            return [];
        }

        $linhas = [];
        $data = $this->dateOrNull($this->expenseDate);
        $outroMes = $data !== null && $this->year !== null && $this->month !== null ? FormConsequence::otherMonth($data, $this->year, $this->month) : null;

        if ($outroMes !== null) {
            $linhas[] = $outroMes;
        }

        if ($despesa->credit_card_id !== null) {
            if ($despesa->invoice !== null) {
                $linhas[] = 'Esta compra continua na fatura de '.FormConsequence::monthYear($despesa->invoice->year, $despesa->invoice->month).', mesmo que você mude a data. O total da fatura é recalculado.';
            }

            return $linhas;
        }

        if (! $despesa->affects_balance) {
            $linhas[] = 'Esta despesa não mexe no saldo de nenhuma conta, então editar não muda nenhum saldo.';

            return $linhas;
        }

        $valor = Money::parse($this->expenseAmount);

        if (bccomp($valor, '0', 2) <= 0) {
            return $linhas;
        }

        return [...$linhas, ...FormConsequence::editedBalance(
            $this->accountRef($despesa->bank_account_id),
            bcmul((string) $despesa->amount, '-1', 2),
            $this->accountRef($this->expenseBankAccountId !== '' ? $this->expenseBankAccountId : null, $contas),
            $this->expenseIsRefund ? $valor : bcmul($valor, '-1', 2),
        )];
    }

    /**
     * Edição de receita: o saldo (desfaz o crédito antigo e aplica o novo) e o mês em que ela passa a aparecer.
     *
     * @param  Collection<int, BankAccount>  $contas
     * @return list<string>
     */
    private function editedIncomeConsequence(Collection $contas): array
    {
        $receita = IncomeRecord::query()->find($this->editingIncomeId);

        if ($receita === null) {
            return [];
        }

        $linhas = [];
        $data = $this->dateOrNull($this->incomeDate);
        $outroMes = $data !== null && $this->year !== null && $this->month !== null ? FormConsequence::otherMonth($data, $this->year, $this->month) : null;

        if ($outroMes !== null) {
            $linhas[] = $outroMes;
        }

        if (! $receita->affects_balance) {
            $linhas[] = 'Esta receita não mexe no saldo de nenhuma conta, então editar não muda nenhum saldo.';

            return $linhas;
        }

        $valor = Money::parse($this->incomeAmount);

        if (bccomp($valor, '0', 2) <= 0) {
            return $linhas;
        }

        return [...$linhas, ...FormConsequence::editedBalance(
            $this->accountRef($receita->bank_account_id),
            (string) $receita->amount,
            $this->accountRef($this->incomeBankAccountId !== '' ? $this->incomeBankAccountId : null, $contas),
            $valor,
        )];
    }

    /**
     * A conta (id, nome e saldo de hoje) para o aviso de saldo. Conta inativa não está na lista da tela, por isso a busca cai no banco.
     *
     * @param  Collection<int, BankAccount>|null  $contas
     * @return array{id: string, nome: string, saldo: string}|null
     */
    private function accountRef(?string $id, ?Collection $contas = null): ?array
    {
        if ($id === null) {
            return null;
        }

        $conta = $contas?->firstWhere('id', $id) ?? BankAccount::query()->find($id);

        return $conta === null ? null : ['id' => $conta->id, 'nome' => $conta->displayName(), 'saldo' => (string) $conta->current_balance];
    }

    private function dateOrNull(?string $valor): ?CarbonImmutable
    {
        try {
            return $valor ? CarbonImmutable::parse($valor) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function render()
    {
        $profileId = app(ProfileContext::class)->profileId();
        $bankAccounts = BankAccount::query()->active()->orderBy('bank_name')->get();
        $creditCards = CreditCard::query()->active()->orderBy('card_name')->get();

        return view('livewire.cash-flow.cash-flow-index', [
            'expenseConsequence' => $this->expenseConsequence($bankAccounts, $creditCards),
            'incomeConsequence' => $this->incomeConsequence($bankAccounts),
            'showPrivacyTabs' => $this->showPrivacyTabs,
            'privacyMembers' => $this->privacyMembers,
            'expenses' => $this->expenses,
            'incomes' => $this->incomes,
            'totalIncome' => $this->totalIncome,
            'totalExpense' => $this->totalExpense,
            'balance' => $this->balance,
            'byNecessity' => $this->byNecessity,
            'categories' => ExpenseCategory::available()->get(),
            'filterSubcategories' => $this->filterSubcategories(),
            'expenseFormCategories' => $this->expenseFormCategories,
            'incomeCategories' => IncomeCategory::available()->get(),
            'expenseSubcategories' => $this->expenseSubcategories,
            'bulkFormCategories' => $this->bulkFormCategories,
            'bulkSubcategories' => $this->bulkSubcategories,
            'bankAccounts' => $bankAccounts,
            'creditCards' => $creditCards,
            'members' => ProfileMember::query()
                ->where('profile_id', $profileId)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'maxInstallments' => config('cerne.installments.max'),
            'periodLabel' => $this->periodStart()->translatedFormat('F \d\e Y'),
        ]);
    }
}
