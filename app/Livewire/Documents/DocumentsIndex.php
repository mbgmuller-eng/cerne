<?php

namespace App\Livewire\Documents;

use App\Enums\DocumentType;
use App\Enums\InvoiceStatus;
use App\Enums\Necessity;
use App\Enums\ProcessingStatus;
use App\Jobs\ProcessDocumentJob;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\DebtInstallment;
use App\Models\DocumentUpload;
use App\Models\ExpenseCategorizationRule;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\ExpenseSubcategory;
use App\Models\FixedBill;
use App\Models\FixedBillPayment;
use App\Models\IncomeCategorizationRule;
use App\Models\IncomeCategory;
use App\Models\IncomeRecord;
use App\Services\Extraction\CategorizationRuleMatcher;
use App\Services\Extraction\DocumentCommitService;
use App\Services\Extraction\ExternalReportReview;
use App\Services\Extraction\DebtInstallmentMatcher;
use App\Services\Extraction\InvoiceInstallmentProjector;
use App\Services\Extraction\InvoicePaymentMatcher;
use App\Services\Extraction\OwnTransferMatcher;
use App\Support\Extraction\CsvText;
use App\Support\Forms\FormConsequence;
use App\Support\Imports\ImportDestination;
use App\Support\Money;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Tela 8 — Importar arquivo (PDF; CSV de extrato e fatura).
 *
 * O fluxo tem três passos e o do meio é o que importa: upload →
 * **revisão** → confirmação. Nenhum lançamento nasce sem alguém olhar.
 */
#[Layout('components.layouts.app')]
class DocumentsIndex extends Component
{
    use RequiresActiveProfile;

    use WithFileUploads;

    public $arquivo;

    public string $documentType = 'bank_statement';

    public string $uploadBankAccountId = '';

    public string $uploadCreditCardId = '';

    /**
     * Relatório de outro app: atualizar o saldo da conta com os lançamentos? Desligado por padrão — o que vem de um
     * relatório antigo costuma já estar refletido no saldo de hoje; ligar baixaria o saldo de novo.
     */
    public bool $updateBalance = false;

    /** Relatório de outro app: conta do Cerne para uma linha de OUTRA conta de origem ('' = a conta do envio). */
    public array $contaPorItem = [];

    /** Pistas por linha (parcela, provável recorrente, pagamento de fatura, outra conta) — ver ExternalReportReview::hints(). */
    public array $dicasPorItem = [];

    /** Resumo por categoria de origem: o que aplicar ao grupo inteiro de uma vez (índice = posição do grupo). */
    public array $grupoCategoria = [];

    public array $grupoNecessidade = [];
    /** Documento aberto para revisão. */
    public ?string $revisandoId = null;

    /** Índices dos itens marcados para importar. */
    public array $aceitos = [];

    /** Extrato e fatura: "Confere", a pessoa viu para onde a importação vai (período do extrato, fatura que recebe as compras). */
    public bool $destinoConfere = false;

    /** Fatura: importar mesmo a fatura de destino já estando paga (muda o total de uma fatura fechada). */
    public bool $importarMesmoAssim = false;

    /** A fatura que o arquivo é ("2026-11"): identificada ao abrir a revisão, e a pessoa pode trocar. */
    public string $faturaDoDocumento = '';

    /**
     * Pré-preenchimento por regra de categorização (ver
     * CategorizationRuleMatcher), indexado pela mesma posição de $aceitos —
     * a pessoa pode ajustar antes de confirmar.
     */
    public array $categoriaPorItem = [];

    public array $subcategoriaPorItem = [];

    /** Nome de subcategoria nova, quando a existente não serve — mesmo caminho de CashFlowIndex::resolveSubcategoryId(). */
    public array $novaSubcategoriaPorItem = [];

    /** Nome de categoria de receita nova, quando nenhuma das existentes serve (a receita não tem subcategoria). */
    public array $novaCategoriaReceitaPorItem = [];

    public array $necessidadePorItem = [];

    /**
     * Estorno/cashback: não entra como receita, mas também não é despesa
     * comum — sem necessidade/categoria (ver getItensFaltandoCategoriaProperty()),
     * e o valor vai negativo pro total da fatura/conta abater sozinho
     * (ver DocumentCommitService). Pré-marcado quando a IA já lê o valor
     * negativo (ex.: contestação de compra), a pessoa pode corrigir.
     */
    public array $estornoPorItem = [];

    /** Padrão da regra que pré-preencheu o item (null = ninguém casou, categorização é manual). */
    public array $regraAplicadaPorItem = [];

    /** Ocorrência de conta fixa/receita recorrente casada, por item — ver DocumentCommitService. */
    public array $fixedBillPaymentPorItem = [];

    public array $recurringIncomeOccurrencePorItem = [];

    /** Parcela de dívida (financiamento, empréstimo, consórcio) que a saída paga, por item, e as opções para trocar. */
    public array $parcelaDividaPorItem = [];

    public array $parcelaDividaOpcoesPorItem = [];

    /**
     * Fatura de cartão, compra parcelada ("03/10"): projetar as parcelas que faltam nas próximas faturas. Vem marcado, a pessoa desmarca.
     *
     * @var array<int, bool>
     */
    public array $projetarPorItem = [];

    /** Fatura de cartão: o lançamento já criado dessa parcela (projetado por uma fatura anterior, ou compra parcelada cadastrada) que a linha atualiza em vez de duplicar. */
    public array $parcelaPrevistaPorItem = [];

    /** @var array<int, bool> a pessoa aceita atualizar a parcela já lançada (vem marcado) */
    public array $usarPrevistaPorItem = [];

    /** Texto explicando o casamento com conta fixa/receita recorrente, quando houver. */
    public array $notaPorItem = [];

    /**
     * Linha que é pagamento de fatura de cartão: '' = não é; o id de uma fatura cadastrada = dá baixa nela; 'sem' = fatura
     * não cadastrada (só o saldo da conta mexe, nada vira despesa). Ver InvoicePaymentMatcher.
     */
    public array $faturaPorItem = [];

    /** @var array<int, list<array{id: string, label: string, sugerida: bool}>> faturas oferecidas na linha */
    public array $faturaOpcoesPorItem = [];

    /** Linha que é transferência entre contas do próprio perfil: só o saldo mexe, não vira receita nem despesa. */
    public array $transferenciaPorItem = [];

    /** O que fez o Cerne sugerir a transferência (ou vazio, quando a pessoa apontou à mão). */
    public array $transferenciaMotivoPorItem = [];

    /**
     * Aviso quando já existe um lançamento com a mesma conta, data e valor
     * — sinal forte de reimportação do mesmo extrato (ou de um intervalo
     * de datas sobreposto com outro já confirmado). Indexado igual aos
     * demais arrays; item com aviso começa desmarcado.
     */
    public array $duplicataPorItem = [];

    /**
     * "Criar regra também" — quando marcado num item, além de importar o
     * lançamento, também cadastra (ou atualiza, se o padrão já existir) uma
     * ExpenseCategorizationRule/IncomeCategorizationRule com a mesma
     * categorização escolhida pra ele. Evita ter que ir até a tela de
     * Regras logo depois de revisar um extrato.
     */
    public array $criarRegraPorItem = [];

    /** Padrão da regra a criar — pré-preenchido com a descrição do item ao marcar, mas editável. */
    public array $regraPatternPorItem = [];

    /** Trava a regra pelo valor exato do próprio item (ver ExpenseCategorizationRule::$amount) — caso comum: PIX recorrente de valor fixo pra si mesmo. */
    public array $regraValorExatoPorItem = [];

    /**
     * Conta fixa a ligar à regra que nasce do item (só extrato, só despesa): id da conta, vazio = a regra só categoriza. Escolher uma conta também
     * dá baixa NESTA linha no vencimento mais próximo dela (a regra, sozinha, só valeria nas próximas importações).
     *
     * @var array<int, string>
     */
    public array $regraContaFixaPorItem = [];

    /**
     * O que a linha tinha antes de a escolha da conta fixa mexer nela (baixa de uma regra que já existia): voltar atrás devolve isso.
     *
     * @var array<int, array{pagamento: ?string, nota: ?string, parcela: ?string, opcoes: ?array}>
     */
    public array $baixaAnteriorPorItem = [];

    /** Índice do item com o "confirma?" de exclusão aberto — nulo = nenhum. */
    public ?int $confirmandoExclusaoItem = null;

    /** Trocar o tipo troca o campo (conta ou cartão): o que estava escolhido no outro não vale mais. */
    public function updatedDocumentType(): void
    {
        $this->reset('uploadBankAccountId', 'uploadCreditCardId');
    }

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        // Corretor só entra em Seguros — nenhuma outra tela financeira.
        abort_if(auth()->user()?->isBroker(), 403);
    }

    public function rules(): array
    {
        return [
            'arquivo' => [
                'required',
                'file',
                // CSV e texto só para extrato e fatura (conferido em enviar()): o banco exporta uma linha por lançamento.
                'mimes:pdf,csv,txt',
                'extensions:pdf,csv,txt',
                'max:'.(config('cerne.ai.max_upload_mb') * 1024),
            ],
            'documentType' => ['required', 'string', Rule::in(array_keys($this->tiposDisponiveis()))],
            // Sem isso, confirmar a importação não tem como debitar/creditar
            // o saldo certo — extrato sem conta é exatamente o bug que
            // deixava o saldo do BTG parado depois de importar.
            'uploadBankAccountId' => ['required_if:documentType,bank_statement,external_report'],
            'updateBalance' => ['boolean'],
            // Sem isto, uma fatura importada não tinha como saber qual
            // cartão vincular — o total da fatura de verdade nunca batia
            // com o que acabou de ser importado.
            'uploadCreditCardId' => ['required_if:documentType,credit_card_invoice'],
        ];
    }

    public function enviar(): void
    {
        $data = $this->validate();

        if (! $this->arquivoCsvValido()) {
            return;
        }

        $externo = $this->documentType === DocumentType::ExternalReport->value;

        // Cada leitura é uma chamada paga à API: teto por perfil e por dia (descartar não devolve a leitura).
        if ($externo && $this->limiteDiarioAtingido()) {
            $this->addError('arquivo', 'Limite de '.config('cerne.ai.external_imports_per_day').' leituras de relatório por dia atingido neste perfil. Tente amanhã.');

            return;
        }

        // Teto geral por perfil e por dia, para todo tipo de leitura (extrato e fatura não tinham): cada envio é uma chamada
        // paga à API, e um laço de envios repetidos viraria conta alta em minutos.
        if ($this->totalDiarioAtingido()) {
            $this->addError('arquivo', 'Limite de '.config('cerne.ai.document_imports_per_day').' documentos enviados por dia atingido neste perfil. Tente amanhã.');

            return;
        }

        $context = app(ProfileContext::class);

        // Disco privado: extrato bancário não pode ficar em pasta pública.
        $caminho = $this->arquivo->store(
            config('cerne.documents.path').'/'.$context->profileId(),
            config('cerne.documents.disk'),
        );

        // Só a conta ou o cartão que o TIPO usa: o campo do outro pode chegar com sobra (era o id do cartão dentro da conta, o que dava 404).
        $usaConta = in_array($this->documentType, [DocumentType::BankStatement->value, DocumentType::ExternalReport->value], true);
        $usaCartao = $this->documentType === DocumentType::CreditCardInvoice->value;

        $conta = $usaConta && $data['uploadBankAccountId'] !== ''
            ? BankAccount::query()->findOrFail($data['uploadBankAccountId'])
            : null;

        $cartao = $usaCartao && $data['uploadCreditCardId'] !== ''
            ? CreditCard::query()->findOrFail($data['uploadCreditCardId'])
            : null;

        $documento = DocumentUpload::create([
            'uploaded_by_user_id' => auth()->id(),
            'member_id' => $context->memberId(),
            'bank_account_id' => $conta?->id,
            'credit_card_id' => $cartao?->id,
            // Extrato sempre atualiza o saldo; relatório de outro app só se a pessoa marcou.
            'applies_to_balance' => $externo ? $this->updateBalance : true,
            'document_type' => $this->documentType,
            'original_filename' => $this->arquivo->getClientOriginalName(),
            'storage_path' => $caminho,
            'size_bytes' => $this->arquivo->getSize(),
            'processing_status' => ProcessingStatus::Pending,
        ]);

        // Sem chave configurada, despachar agora só produziria uma falha
        // imediata — o documento fica "Na fila" de verdade e a rotina
        // agendada (routes/console.php) o pega assim que a chave existir.
        if (filled(config('cerne.ai.api_key'))) {
            ProcessDocumentJob::dispatch($documento->id);
        }

        $this->reset('arquivo', 'uploadBankAccountId', 'uploadCreditCardId', 'updateBalance');
        session()->flash('status', 'Documento enviado. A leitura acontece em segundo plano.');
    }

    /**
     * CSV e texto: só extrato bancário e fatura de cartão, e só com lançamentos e dentro do teto de linhas. Confere ANTES de gravar o envio
     * e de chamar a API (cada leitura é paga): arquivo que não vai dar certo é recusado aqui, com a orientação do que fazer.
     */
    private function arquivoCsvValido(): bool
    {
        $extensao = strtolower((string) pathinfo($this->arquivo->getClientOriginalName(), PATHINFO_EXTENSION));

        if (! in_array($extensao, ['csv', 'txt'], true)) {
            return true;
        }

        if (! DocumentType::from($this->documentType)->acceptsCsv()) {
            $this->addError('arquivo', 'CSV só vale para extrato bancário e fatura de cartão. Para este tipo, envie o PDF.');

            return false;
        }

        $texto = CsvText::normalize($this->arquivo->get());

        if ($texto === null) {
            $this->addError('arquivo', 'O arquivo não parece um CSV de texto. Exporte de novo pelo banco ou envie o PDF.');

            return false;
        }

        $linhas = CsvText::dataRows($texto);

        if ($linhas < 1) {
            $this->addError('arquivo', 'O arquivo não tem nenhum lançamento: confira se é o CSV certo, com o cabeçalho e as linhas.');

            return false;
        }

        $teto = (int) config('cerne.ai.max_csv_rows');

        if ($linhas > $teto) {
            $this->addError('arquivo', "O arquivo tem {$linhas} lançamentos e o limite é {$teto} por envio. Exporte em períodos menores, por exemplo um mês de cada vez.");

            return false;
        }

        return true;
    }

    public function revisar(string $id, CategorizationRuleMatcher $matcher): void
    {
        $documento = DocumentUpload::findOrFail($id);
        $itens = $documento->extractedItems();

        $this->revisandoId = $id;
        // Todo item ainda PENDENTE marcado por padrão — o usuário desmarca
        // o que estiver errado, que é mais rápido do que marcar dezenas de
        // linhas certas. Item já importado ou excluído numa rodada
        // anterior nunca volta a ser oferecido (ver
        // DocumentUpload::resolvedItemIndices()).
        $this->aceitos = $documento->pendingItemIndices();
        $this->categoriaPorItem = [];
        $this->subcategoriaPorItem = [];
        $this->novaSubcategoriaPorItem = [];
        $this->novaCategoriaReceitaPorItem = [];
        $this->necessidadePorItem = [];
        $this->estornoPorItem = [];
        $this->regraAplicadaPorItem = [];
        $this->fixedBillPaymentPorItem = [];
        $this->recurringIncomeOccurrencePorItem = [];
        $this->parcelaDividaPorItem = [];
        $this->parcelaDividaOpcoesPorItem = [];
        $this->projetarPorItem = [];
        $this->parcelaPrevistaPorItem = [];
        $this->usarPrevistaPorItem = [];
        $this->notaPorItem = [];
        $this->faturaPorItem = [];
        $this->faturaOpcoesPorItem = [];
        $this->transferenciaPorItem = [];
        $this->transferenciaMotivoPorItem = [];
        $this->duplicataPorItem = [];
        $this->criarRegraPorItem = [];
        $this->regraPatternPorItem = [];
        $this->regraValorExatoPorItem = [];
        $this->regraContaFixaPorItem = [];
        $this->baixaAnteriorPorItem = [];
        $this->contaPorItem = [];
        $this->dicasPorItem = [];
        $this->grupoCategoria = [];
        $this->grupoNecessidade = [];
        $this->confirmandoExclusaoItem = null;
        $this->destinoConfere = false;
        $this->importarMesmoAssim = false;
        $this->faturaDoDocumento = '';

        // Casamento com conta fixa (ver Parte B do plano) só faz sentido
        // pra extrato bancário — fatura de cartão não debita conta nenhuma
        // por este caminho hoje.
        $casaContaFixa = $documento->document_type === DocumentType::BankStatement;

        if (! in_array($documento->document_type, [DocumentType::BankStatement, DocumentType::CreditCardInvoice, DocumentType::ExternalReport], true)) {
            return;
        }

        foreach ($itens as $i => $item) {
            $data = $this->parseItemDate($item['data'] ?? null);

            if ($data === null) {
                continue;
            }

            $ehReceita = ($item['tipo'] ?? null) === 'receita';

            if ($ehReceita) {
                $this->preencherReceita($i, $item, $data, $matcher, $casaContaFixa);
            } else {
                $this->preencherDespesa($i, $item, $data, $matcher, $casaContaFixa);

                // A IA já lê o valor negativo numa linha de estorno/contestação
                // (ex.: "-209,90") — pré-marca, a pessoa confirma ou desmarca.
                if ((float) Money::parse($item['valor'] ?? 0) < 0) {
                    $this->estornoPorItem[$i] = true;
                }
            }

            // Independe de ter casado com regra — duplicata é contra
            // TUDO que já existe na conta, venha de onde vier (extrato
            // reimportado, intervalo sobreposto, ou lançamento digitado
            // à mão).
            $this->checarDuplicata($i, $item, $data, $documento, $ehReceita);
        }

        if ($documento->document_type === DocumentType::ExternalReport) {
            $this->prepararRelatorioExterno($documento);
        }

        if ($documento->document_type === DocumentType::CreditCardInvoice) {
            $this->prepararParcelamentos($documento, $itens);
        }

        // Por último: a baixa reconhecida volta a marcar a linha que o relatório de outro app tinha desmarcado.
        if ($documento->document_type !== DocumentType::CreditCardInvoice) {
            $this->casarPagamentosDeFatura($documento, $itens);
            $this->casarTransferencias($documento, $itens);
        }

        // Só extrato bancário: é a conta de onde a parcela foi debitada. A baixa de conta fixa, fatura e transferência têm prioridade.
        if ($documento->document_type === DocumentType::BankStatement) {
            $this->casarParcelasDeDividas($itens);
        }
    }

    /**
     * Fatura de cartão, compra parcelada: a linha só traz a parcela do mês. Quando a parcela já está lançada (uma fatura anterior a
     * projetou, ou a compra foi cadastrada como parcelada), a linha a atualiza em vez de duplicar e traz a categoria que a pessoa já
     * escolheu. Quando as parcelas seguintes já existem, não projeta de novo. Senão, vem marcada a projeção das que faltam.
     * Tudo sugestão: nada é gravado antes de a pessoa confirmar (regra 5).
     *
     * @param  array<int, array<string, mixed>>  $itens
     */
    private function prepararParcelamentos(DocumentUpload $documento, array $itens): void
    {
        $cartao = $documento->credit_card_id !== null ? CreditCard::query()->find($documento->credit_card_id) : null;

        if ($cartao === null) {
            return;
        }

        $projetor = app(InvoiceInstallmentProjector::class);
        $competencia = $this->competenciaDaRevisao($cartao, $documento);
        $this->faturaDoDocumento = sprintf('%04d-%02d', ...$competencia);

        foreach ($documento->pendingItemIndices() as $i) {
            $item = $itens[$i] ?? null;
            $parcela = $item !== null ? InvoiceInstallmentProjector::parcelaDe($item) : null;
            $data = $item !== null ? $this->parseItemDate($item['data'] ?? null) : null;

            if ($parcela === null || $data === null || (float) Money::parse($item['valor'] ?? 0) < 0) {
                continue;
            }

            $valor = Money::parse($item['valor'] ?? 0);
            $descricao = (string) ($item['descricao'] ?? '');
            $prevista = $projetor->claimable($cartao, $descricao, $parcela, $valor);

            if ($prevista !== null) {
                $this->parcelaPrevistaPorItem[$i] = $prevista->id;
                $this->usarPrevistaPorItem[$i] = true;

                // A compra já foi categorizada na primeira vez: ninguém categoriza de novo a mesma compra.
                if (($this->categoriaPorItem[$i] ?? '') === '') {
                    $this->categoriaPorItem[$i] = (string) $prevista->category_id;
                    $this->subcategoriaPorItem[$i] = (string) $prevista->subcategory_id;
                    $this->necessidadePorItem[$i] = $prevista->necessity?->value ?? '';
                }

                $this->notaPorItem[$i] = 'Parcela '.$parcela[0].'/'.$parcela[1].' já lançada ('.Money::format($prevista->amount).', '
                    .$prevista->expense_date->format('m/Y').'): esta linha a atualiza, sem criar outra.';

                continue;
            }

            if ($projetor->alreadyRegistered($cartao, $descricao, $parcela, $valor)) {
                $this->notaPorItem[$i] = 'As parcelas seguintes desta compra já estão lançadas: nada a projetar.';

                continue;
            }

            $lancamento = $projetor->bookingDate($cartao, $competencia, $data, $parcela);

            if ($projetor->plan($cartao, $lancamento, $competencia, $parcela, $valor) !== []) {
                $this->projetarPorItem[$i] = true;
            }
        }
    }

    /** A fatura escolhida na revisão (vem do navegador: só vale uma da lista) ou a identificada no documento. */
    private function competenciaDaRevisao(CreditCard $cartao, DocumentUpload $documento): array
    {
        if (array_key_exists($this->faturaDoDocumento, $this->faturasParaEscolher($cartao, $documento))) {
            return [(int) substr($this->faturaDoDocumento, 0, 4), (int) substr($this->faturaDoDocumento, 5, 2)];
        }

        return app(InvoiceInstallmentProjector::class)->periodOf($cartao, $documento);
    }

    /** @return array<string, string> "2026-11" => "Vence em 10/12/2026 (competência 11/2026)", da mais nova para a mais antiga */
    private function faturasParaEscolher(CreditCard $cartao, DocumentUpload $documento): array
    {
        [$ano, $mes] = app(InvoiceInstallmentProjector::class)->periodOf($cartao, $documento);
        [$anoHoje, $mesHoje] = $cartao->billingPeriodFor(CarbonImmutable::today());
        $identificada = CarbonImmutable::create($ano, $mes, 1);
        $atual = CarbonImmutable::create($anoHoje, $mesHoje, 1);

        $de = $identificada->min($atual)->subMonths(12);
        $opcoes = [];

        for ($m = $identificada->max($atual)->addMonths(2); $m->greaterThanOrEqualTo($de); $m = $m->subMonth()) {
            $opcoes[$m->format('Y-m')] = 'Vence em '.$cartao->dueDateFor($m->year, $m->month)->format('d/m/Y').' (competência '.$m->format('m/Y').')';
        }

        return $opcoes;
    }

    /** Trocar a fatura muda onde tudo cai: a pessoa confere de novo e a projeção das parcelas é refeita. */
    public function updatedFaturaDoDocumento(): void
    {
        $this->destinoConfere = false;
        $this->importarMesmoAssim = false;

        $documento = DocumentUpload::find($this->revisandoId);

        if ($documento === null || $documento->document_type !== DocumentType::CreditCardInvoice) {
            return;
        }

        $recusadas = array_keys($this->projetarPorItem, false, true);
        $this->projetarPorItem = [];
        $this->prepararParcelamentos($documento, $documento->extractedItems());

        foreach ($recusadas as $i) {
            if (array_key_exists($i, $this->projetarPorItem)) {
                $this->projetarPorItem[$i] = false;
            }
        }
    }

    /**
     * Relatório de outro app: a categoria de origem vira sugestão de categoria (quando existe equivalente no Cerne e
     * nenhuma regra da pessoa já decidiu), e as linhas com pista forte são tratadas já na abertura:
     * pagamento de fatura de cartão começa desmarcado (contaria em dobro com as compras da fatura).
     */
    private function prepararRelatorioExterno(DocumentUpload $documento): void
    {
        $this->dicasPorItem = ExternalReportReview::hints($documento);
        $categorias = ExpenseCategory::available()->whereNull('necessity')->get();

        foreach (ExternalReportReview::groups($documento) as $gi => $grupo) {
            $sugerida = ExternalReportReview::suggestCategoryId($grupo['origem'], $categorias);
            $this->grupoCategoria[$gi] = $sugerida ?? '';
            $this->grupoNecessidade[$gi] = '';

            if ($sugerida === null) {
                continue;
            }

            foreach ($grupo['indices'] as $i) {
                if (($this->regraAplicadaPorItem[$i] ?? null) === null && ($this->categoriaPorItem[$i] ?? '') === '') {
                    $this->categoriaPorItem[$i] = $sugerida;
                }
            }
        }

        foreach ($this->dicasPorItem as $i => $dica) {
            // Pagamento de fatura e compra no cartão não viram saída da conta de graça: a pessoa decide marcando de novo.
            if ($dica['fatura'] || $dica['cartao'] !== null) {
                $this->aceitos = array_values(array_diff($this->aceitos, [$i]));
            }

            if ($dica['outra_conta'] !== null) {
                $this->contaPorItem[$i] = '';
            }
        }
    }

    /**
     * Aplica categoria e necessidade escolhidas no resumo a todas as linhas daquela categoria de origem de uma vez.
     * Linha que uma regra da pessoa já categorizou, e estorno, ficam como estão.
     */
    public function aplicarGrupo(int $grupo): void
    {
        $documento = DocumentUpload::findOrFail($this->revisandoId);
        $alvo = ExternalReportReview::groups($documento)->get($grupo);

        if ($alvo === null) {
            return;
        }

        $categoria = $this->grupoCategoria[$grupo] ?? '';
        $necessidade = $this->grupoNecessidade[$grupo] ?? '';

        foreach ($alvo['indices'] as $i) {
            if (($this->estornoPorItem[$i] ?? false) || ($this->regraAplicadaPorItem[$i] ?? null) !== null) {
                continue;
            }

            if ($categoria !== '') {
                $this->categoriaPorItem[$i] = $categoria;
                $this->subcategoriaPorItem[$i] = '';
            }

            if ($necessidade !== '') {
                $this->necessidadePorItem[$i] = $necessidade;
            }
        }
    }

    /**
     * Mesma conta + mesma data + mesmo valor já lançado é sinal forte de
     * reimportação — não é o mesmo caso de "já dado baixa"
     * (FixedBillPayment/RecurringIncomeOccurrence, que é sobre um
     * vencimento agendado): aqui é duplicata de LANÇAMENTO. Só roda pra
     * extrato bancário — fatura de cartão não tem bank_account_id pra
     * comparar. Desmarca por padrão, igual ao "já dado baixa"; a pessoa
     * pode forçar marcando de novo se não for duplicata de verdade.
     */
    private function checarDuplicata(int $i, array $item, CarbonImmutable $data, DocumentUpload $documento, bool $ehReceita): void
    {
        if ($documento->bank_account_id === null) {
            return;
        }

        $valor = Money::parse($item['valor'] ?? 0);

        $existente = $ehReceita
            ? IncomeRecord::query()
                ->where('bank_account_id', $documento->bank_account_id)
                ->where('received_date', $data->toDateString())
                ->where('amount', $valor)
                ->first()
            : ExpenseRecord::query()
                ->where('bank_account_id', $documento->bank_account_id)
                ->where('expense_date', $data->toDateString())
                ->where('amount', $valor)
                ->first();

        if ($existente === null) {
            return;
        }

        $this->duplicataPorItem[$i] = 'Possível duplicata — já existe "'.$existente->description.'" de '
            .Money::format($valor).' em '.$data->format('d/m/Y').' nesta conta.';
        $this->aceitos = array_values(array_diff($this->aceitos, [$i]));
    }

    private function preencherDespesa(int $i, array $item, CarbonImmutable $data, CategorizationRuleMatcher $matcher, bool $casaContaFixa): void
    {
        $match = $matcher->matchExpense($item['descricao'] ?? '', $data, Money::parse($item['valor'] ?? 0));

        if ($match === null) {
            return;
        }

        $this->categoriaPorItem[$i] = $match['category_id'];
        $this->subcategoriaPorItem[$i] = (string) $match['subcategory_id'];
        $this->necessidadePorItem[$i] = $match['necessity']->value;
        $this->regraAplicadaPorItem[$i] = $match['rule']->pattern;

        // Regra ligada a conta fixa de dívida: a baixa é da parcela, sugerida e confirmada na revisão como as outras.
        if ($casaContaFixa && $match['debt_installments']->isNotEmpty()) {
            $this->sugerirParcelaDeDivida($i, $match['debt_installments']);

            return;
        }

        $pagamento = $casaContaFixa ? $match['fixed_bill_payment'] : null;

        if ($pagamento === null) {
            return;
        }

        $this->fixedBillPaymentPorItem[$i] = $pagamento->id;

        if ($pagamento->status->isOutstanding()) {
            $this->notaPorItem[$i] = "Vai dar baixa na conta fixa \"{$pagamento->fixedBill->name}\", venc. {$pagamento->due_date->format('d/m')}.";
        } else {
            $this->notaPorItem[$i] = 'Já dado baixa'.($pagamento->paid_at ? " em {$pagamento->paid_at->format('d/m')}" : '').' — não importa de novo.';
            $this->aceitos = array_values(array_diff($this->aceitos, [$i]));
        }
    }

    /**
     * A linha vira o pagamento da parcela mais próxima (a primeira da lista), com as outras da mesma dívida para trocar.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\DebtInstallment>  $parcelas  a mais próxima primeiro (DebtInstallmentMatcher::installmentsOf)
     */
    private function sugerirParcelaDeDivida(int $i, \Illuminate\Support\Collection $parcelas): void
    {
        $sugerida = $parcelas->first();

        $this->parcelaDividaOpcoesPorItem[$i] = $parcelas->map(fn ($p) => [
            'id' => $p->id, 'label' => DebtInstallmentMatcher::label($p), 'sugerida' => $p->id === $sugerida->id,
        ])->all();
        $this->parcelaDividaPorItem[$i] = $sugerida->id;
        $this->notaPorItem[$i] = 'Vai dar baixa na parcela '.$sugerida->number.' de "'.$sugerida->debt->name.'" (venc. '.$sugerida->due_date->format('d/m').').';
    }

    private function preencherReceita(int $i, array $item, CarbonImmutable $data, CategorizationRuleMatcher $matcher, bool $casaContaFixa): void
    {
        $match = $matcher->matchIncome($item['descricao'] ?? '', $data, Money::parse($item['valor'] ?? 0));

        if ($match === null) {
            return;
        }

        $this->categoriaPorItem[$i] = $match['category_id'];
        $this->regraAplicadaPorItem[$i] = $match['rule']->pattern;

        $ocorrencia = $casaContaFixa ? $match['recurring_income_occurrence'] : null;

        if ($ocorrencia === null) {
            return;
        }

        $this->recurringIncomeOccurrencePorItem[$i] = $ocorrencia->id;

        if ($ocorrencia->status->isOutstanding()) {
            $this->notaPorItem[$i] = "Vai dar baixa na receita recorrente \"{$ocorrencia->recurringIncome->name}\", venc. {$ocorrencia->due_date->format('d/m')}.";
        } else {
            $this->notaPorItem[$i] = 'Já dado baixa'.($ocorrencia->received_at ? " em {$ocorrencia->received_at->format('d/m')}" : '').' — não importa de novo.';
            $this->aceitos = array_values(array_diff($this->aceitos, [$i]));
        }
    }

    /** Mesma leitura tolerante de data do DocumentCommitService::parseDate() — item ilegível não derruba a revisão inteira. */
    private function parseItemDate(?string $valor): ?CarbonImmutable
    {
        if (blank($valor)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($valor);
        } catch (\Throwable) {
            return null;
        }
    }

    public function fecharRevisao(): void
    {
        $this->reset(
            'revisandoId', 'aceitos', 'categoriaPorItem', 'subcategoriaPorItem', 'novaSubcategoriaPorItem', 'novaCategoriaReceitaPorItem',
            'necessidadePorItem', 'estornoPorItem', 'regraAplicadaPorItem', 'fixedBillPaymentPorItem',
            'recurringIncomeOccurrencePorItem', 'parcelaDividaPorItem', 'parcelaDividaOpcoesPorItem', 'notaPorItem', 'duplicataPorItem',
            'projetarPorItem', 'parcelaPrevistaPorItem', 'usarPrevistaPorItem',
            'criarRegraPorItem', 'regraPatternPorItem', 'regraValorExatoPorItem', 'regraContaFixaPorItem', 'baixaAnteriorPorItem',
            'contaPorItem', 'dicasPorItem', 'grupoCategoria', 'grupoNecessidade',
            'confirmandoExclusaoItem', 'destinoConfere', 'importarMesmoAssim',
        );
    }

    /**
     * Trocar a necessidade de um item pode invalidar a categoria já
     * escolhida (ex.: categoria de Investimento com a necessidade trocada
     * pra Essencial) — mesmo raciocínio de
     * CashFlowIndex::updatedExpenseNecessity(), só que por item da tabela.
     */
    public function updated(string $name): void
    {
        // A lista inteira de uma vez (a primeira marcação, com a lista ainda vazia): cada item passa pelo mesmo caminho.
        if ($name === 'criarRegraPorItem') {
            foreach (array_keys($this->criarRegraPorItem) as $k) {
                $this->prefillRegraPattern((int) $k);

                if (($this->criarRegraPorItem[$k] ?? false) !== true) {
                    $this->limparContaFixaDaRegra((int) $k);
                }
            }

            return;
        }

        if (str_starts_with($name, 'criarRegraPorItem.')) {
            $i = (int) substr($name, strlen('criarRegraPorItem.'));
            $this->prefillRegraPattern($i);

            // Sem regra, não há a que ligar a conta fixa: a baixa que veio desta escolha sai junto.
            if (($this->criarRegraPorItem[$i] ?? false) !== true) {
                $this->limparContaFixaDaRegra($i);
            }

            return;
        }

        if (str_starts_with($name, 'estornoPorItem.')) {
            $i = (int) substr($name, strlen('estornoPorItem.'));

            if ($this->estornoPorItem[$i] ?? false) {
                unset($this->necessidadePorItem[$i], $this->categoriaPorItem[$i], $this->subcategoriaPorItem[$i], $this->novaSubcategoriaPorItem[$i]);
                $this->criarRegraPorItem[$i] = false;
                $this->limparContaFixaDaRegra($i);
            }

            return;
        }

        if (! str_starts_with($name, 'necessidadePorItem.')) {
            return;
        }

        $i = (int) substr($name, strlen('necessidadePorItem.'));
        $necessidade = $this->necessidadePorItem[$i] ?? '';

        if ($necessidade === Necessity::Investment->value) {
            $this->subcategoriaPorItem[$i] = '';
            $this->novaSubcategoriaPorItem[$i] = '';
        }

        $categoriaId = $this->categoriaPorItem[$i] ?? '';

        if ($categoriaId === '' || $this->expenseCategoriesForNecessity($necessidade)->contains('id', $categoriaId)) {
            return;
        }

        $this->categoriaPorItem[$i] = '';
        $this->subcategoriaPorItem[$i] = '';
    }

    /**
     * Escolheu (ou tirou) a conta fixa da regra que nasce deste item. Escolher dá baixa nesta linha no vencimento mais próximo da conta, como faria uma
     * regra que já estivesse ligada a ela (CategorizationRuleMatcher::closestFixedBillPayment): a linha vem sugerida e a pessoa confirma ao importar.
     * Só vale em extrato e em despesa; o id vem do navegador e é conferido (conta ativa do perfil, que não seja de dívida: essa quem baixa é a parcela).
     */
    public function updatedRegraContaFixaPorItem(mixed $valor, mixed $chave = null): void
    {
        // O navegador manda o campo de um item (valor, chave) ou, na primeira escolha de uma lista ainda vazia, a lista inteira (array, sem chave):
        // os dois caminhos chegam ao mesmo lugar. Sem isto a primeira escolha dava erro 500 no navegador (o teste do Livewire manda só o campo).
        if ($chave === null && is_array($valor)) {
            foreach ($valor as $k => $v) {
                $this->aplicarContaFixaDaRegra((int) $k, $v);
            }

            return;
        }

        $this->aplicarContaFixaDaRegra((int) $chave, $valor);
    }

    private function aplicarContaFixaDaRegra(int $i, mixed $valor): void
    {
        $this->desfazerBaixaEscolhida($i);

        $id = is_string($valor) ? trim($valor) : '';
        $item = ($this->revisando?->extractedItems() ?? [])[$i] ?? null;
        $extrato = $this->revisando?->document_type === DocumentType::BankStatement;

        if ($id === '' || $item === null || ! $extrato || ($item['tipo'] ?? null) === 'receita' || ($this->estornoPorItem[$i] ?? false)) {
            $this->regraContaFixaPorItem[$i] = '';

            return;
        }

        $conta = FixedBill::query()->active()->find($id);

        if ($conta === null) {
            $this->regraContaFixaPorItem[$i] = '';

            return;
        }

        // Guarda o que a linha tinha (uma baixa de regra que já existia, uma parcela sugerida, uma nota): trocar ou tirar a conta devolve isso.
        $this->baixaAnteriorPorItem[$i] = [
            'pagamento' => $this->fixedBillPaymentPorItem[$i] ?? null,
            'nota' => $this->notaPorItem[$i] ?? null,
            'parcela' => ($this->parcelaDividaPorItem[$i] ?? '') !== '' ? $this->parcelaDividaPorItem[$i] : null,
            'opcoes' => $this->parcelaDividaOpcoesPorItem[$i] ?? null,
        ];

        $data = $this->parseItemDate($item['data'] ?? null);

        // Conta fixa que espelha uma dívida: o dinheiro sai uma vez só, pela parcela. A linha vira o pagamento dela (sugerido, a pessoa confirma).
        if ($conta->debt_id !== null) {
            $parcelas = $data !== null ? app(DebtInstallmentMatcher::class)->installmentsOf($conta->debt_id, $data) : collect();

            if ($parcelas->isEmpty()) {
                $this->notaPorItem[$i] = "A conta fixa \"{$conta->name}\" é parcela de dívida e não tem parcela em aberto perto desta data: a regra a liga e as próximas importações dão baixa na parcela.";

                return;
            }

            unset($this->fixedBillPaymentPorItem[$i]);
            $this->sugerirParcelaDeDivida($i, $parcelas);
            $this->faturaPorItem[$i] = '';
            $this->transferenciaPorItem[$i] = false;

            return;
        }

        $pagamento = $data !== null ? app(CategorizationRuleMatcher::class)->closestFixedBillPayment($conta->id, $data) : null;

        if ($pagamento === null) {
            $this->notaPorItem[$i] = "A conta fixa \"{$conta->name}\" não tem vencimento perto desta data: a regra a liga e as próximas importações dão baixa.";

            return;
        }

        if (! $pagamento->status->isOutstanding()) {
            $this->notaPorItem[$i] = "O vencimento mais próximo de \"{$conta->name}\" já está pago ({$pagamento->due_date->format('d/m')}): esta linha entra como despesa e a regra vale nas próximas importações.";

            return;
        }

        $this->fixedBillPaymentPorItem[$i] = $pagamento->id;
        $this->notaPorItem[$i] = "Vai dar baixa na conta fixa \"{$conta->name}\", venc. {$pagamento->due_date->format('d/m')}.";

        // Escolher a conta fixa é escolher o destino da linha: os outros destinos sugeridos saem.
        $this->parcelaDividaPorItem[$i] = '';
        $this->faturaPorItem[$i] = '';
        $this->transferenciaPorItem[$i] = false;
    }

    /** A linha volta ao que era antes da escolha (a baixa de uma regra que já existia, se havia). */
    private function desfazerBaixaEscolhida(int $i): void
    {
        if (! array_key_exists($i, $this->baixaAnteriorPorItem)) {
            return;
        }

        $antes = $this->baixaAnteriorPorItem[$i];
        unset($this->baixaAnteriorPorItem[$i]);

        if ($antes['pagamento'] !== null) {
            $this->fixedBillPaymentPorItem[$i] = $antes['pagamento'];
        } else {
            unset($this->fixedBillPaymentPorItem[$i]);
        }

        if ($antes['nota'] !== null) {
            $this->notaPorItem[$i] = $antes['nota'];
        } else {
            unset($this->notaPorItem[$i]);
        }

        // A parcela de dívida que o casamento tinha sugerido (ou nenhuma) volta, com as opções dela.
        $this->parcelaDividaPorItem[$i] = $antes['parcela'] ?? '';

        if ($antes['opcoes'] !== null) {
            $this->parcelaDividaOpcoesPorItem[$i] = $antes['opcoes'];
        } else {
            unset($this->parcelaDividaOpcoesPorItem[$i]);
        }
    }

    /** A conta fixa escolhida para a regra do item, conferida de novo na hora de gravar (ativa e do perfil; a de dívida vale, e a baixa é da parcela). */
    private function contaFixaDaRegra(int $i): ?string
    {
        $id = (string) ($this->regraContaFixaPorItem[$i] ?? '');

        if ($id === '' || $this->revisando?->document_type !== DocumentType::BankStatement) {
            return null;
        }

        return FixedBill::query()->active()->whereKey($id)->value('id');
    }

    private function limparContaFixaDaRegra(int $i): void
    {
        $this->regraContaFixaPorItem[$i] = '';
        $this->desfazerBaixaEscolhida($i);
    }

    /** Padrão sugerido = a própria descrição do item, editável — só na primeira vez que a pessoa marca "criar regra" pra esse item. */
    private function prefillRegraPattern(int $i): void
    {
        if (($this->criarRegraPorItem[$i] ?? false) !== true || trim($this->regraPatternPorItem[$i] ?? '') !== '') {
            return;
        }

        $itens = $this->revisando?->extractedItems() ?? [];
        $this->regraPatternPorItem[$i] = trim($itens[$i]['descricao'] ?? '');
    }

    /** @return Collection<int, ExpenseCategory> */
    private function expenseCategoriesForNecessity(string $necessity): Collection
    {
        return ExpenseCategory::available()
            ->when(
                $necessity === Necessity::Investment->value,
                fn ($query) => $query->where('necessity', Necessity::Investment->value),
                fn ($query) => $query->whereNull('necessity'),
            )
            ->get();
    }

    /**
     * Índice do item (despesa aceita) => falta necessidade, categoria ou
     * subcategoria. Sem regra que bateu, a IA não decide isso sozinha —
     * vira revisão humana obrigatória, não um lembrete que dá pra ignorar.
     *
     * @return array<int, bool>
     */
    public function getItensFaltandoCategoriaProperty(): array
    {
        if ($this->revisando === null) {
            return [];
        }

        $faltando = [];
        // A subcategoria de outro app quase sempre é "Outros": exigir uma do Cerne por linha travaria a importação.
        $exigeSubcategoria = $this->revisando->document_type !== DocumentType::ExternalReport;

        foreach ($this->revisando->extractedItems() as $i => $item) {
            if (($item['tipo'] ?? null) === 'receita') {
                continue;
            }

            // Estorno e pagamento de fatura de cartão não são gasto novo: não pedem categoria.
            if (($this->estornoPorItem[$i] ?? false) || ($this->faturaPorItem[$i] ?? '') !== '' || ($this->transferenciaPorItem[$i] ?? false) || ($this->parcelaDividaPorItem[$i] ?? '') !== '') {
                $faltando[$i] = false;

                continue;
            }

            $necessidade = $this->necessidadePorItem[$i] ?? '';
            $categoria = $this->categoriaPorItem[$i] ?? '';
            $subcategoria = $this->subcategoriaPorItem[$i] ?? '';
            $novaSubcategoria = trim($this->novaSubcategoriaPorItem[$i] ?? '');

            $faltando[$i] = $necessidade === ''
                || $categoria === ''
                || ($exigeSubcategoria && $necessidade !== Necessity::Investment->value && $subcategoria === '' && $novaSubcategoria === '');
        }

        return $faltando;
    }

    /**
     * Procura, entre as linhas de saída do extrato (ou do relatório de outro app), as que são pagamento de uma fatura de
     * cartão. Com fatura em aberto que bate em valor e data, a linha já vem com a baixa sugerida. Sem fatura, mas com
     * texto que diz "cartão de crédito", vem como pagamento de fatura não cadastrada (só saldo, fora das despesas). Fatura
     * já paga vem desmarcada. Tudo continua editável: a pessoa troca a fatura, ou diz que não é pagamento de fatura.
     *
     * @param  array<int, array<string, mixed>>  $itens
     */
    private function casarPagamentosDeFatura(DocumentUpload $documento, array $itens): void
    {
        $matcher = app(InvoicePaymentMatcher::class);
        $faturas = $matcher->invoices();
        foreach ($itens as $i => $item) {
            $data = $this->parseItemDate($item['data'] ?? null);

            if ($data === null || ($item['tipo'] ?? null) === 'receita' || ($this->estornoPorItem[$i] ?? false)) {
                continue;
            }

            // A baixa de uma conta fixa que já casou tem prioridade: é outro destino para a mesma linha.
            if (($this->fixedBillPaymentPorItem[$i] ?? null) !== null) {
                continue;
            }

            $res = $matcher->match($faturas, (string) ($item['descricao'] ?? ''), $item['valor'] ?? 0, $data);

            if (! $res['texto'] && $res['sugeridas']->isEmpty() && $res['ja_paga'] === null) {
                continue;
            }

            $this->faturaOpcoesPorItem[$i] = $this->opcoesDeFatura($res);
            $duplicata = isset($this->duplicataPorItem[$i]);

            if ($res['sugeridas']->isNotEmpty()) {
                $this->faturaPorItem[$i] = $res['sugeridas']->first()->id;

                if (! $duplicata && ! in_array($i, $this->aceitos, true)) {
                    $this->aceitos[] = $i;
                }
            } elseif ($res['ja_paga'] !== null) {
                $this->faturaPorItem[$i] = $res['ja_paga']->id;
                $this->notaPorItem[$i] = 'A fatura '.$res['ja_paga']->creditCard->displayName().' de '.$res['ja_paga']->competenceLabel()
                    .' já está marcada como paga'.($res['ja_paga']->paid_at ? ' em '.$res['ja_paga']->paid_at->format('d/m') : '').'. Não importa de novo.';
                $this->aceitos = array_values(array_diff($this->aceitos, [$i]));
            } elseif ($res['forte']) {
                // Texto claro de cartão de crédito, sem fatura cadastrada que case: o dinheiro saiu da conta, mas o gasto
                // está (ou estará) nas compras da fatura. A pessoa pode desfazer na linha. Em relatório de outro app a linha
                // segue desmarcada, como já vinha (ver prepararRelatorioExterno).
                $this->faturaPorItem[$i] = 'sem';
            }
        }
    }

    /**
     * @param  array{sugeridas: Collection, abertas: Collection}  $res
     * @return list<array{id: string, label: string, sugerida: bool}>
     */
    private function opcoesDeFatura(array $res): array
    {
        return $res['sugeridas']->map(fn ($f) => ['id' => $f->id, 'label' => InvoicePaymentMatcher::label($f), 'sugerida' => true])
            ->concat($res['abertas']->take(12)->map(fn ($f) => ['id' => $f->id, 'label' => InvoicePaymentMatcher::label($f), 'sugerida' => false]))
            ->values()
            ->all();
    }

    /** "É pagamento de fatura de cartão": a pessoa aponta na linha, quando nada foi reconhecido sozinho. */
    public function marcarPagamentoFatura(int $i): void
    {
        $documento = DocumentUpload::findOrFail($this->revisandoId);

        // Fatura de cartão em PDF já lança as compras no cartão: o pagamento dela não aparece ali.
        if ($documento->document_type === DocumentType::CreditCardInvoice) {
            return;
        }

        $item = $documento->extractedItems()[$i] ?? null;
        $data = $item === null ? null : $this->parseItemDate($item['data'] ?? null);

        if ($item === null || $data === null || ($item['tipo'] ?? null) === 'receita') {
            return;
        }

        $matcher = app(InvoicePaymentMatcher::class);
        $res = $matcher->match($matcher->invoices(), (string) ($item['descricao'] ?? ''), $item['valor'] ?? 0, $data);

        $this->faturaOpcoesPorItem[$i] = $this->opcoesDeFatura($res);
        $this->faturaPorItem[$i] = $res['sugeridas']->first()?->id ?? 'sem';
        $this->parcelaDividaPorItem[$i] = '';
        $this->estornoPorItem[$i] = false;
        $this->transferenciaPorItem[$i] = false;
    }

    /**
     * Linhas que são transferência entre contas do próprio perfil (entrada ou saída): a evidência forte já vem marcada, a
     * fraca só mostra a caixa. Pagamento de fatura e baixa de conta fixa ou receita recorrente têm prioridade: são outro
     * destino para a mesma linha.
     *
     * @param  array<int, array<string, mixed>>  $itens
     */
    private function casarTransferencias(DocumentUpload $documento, array $itens): void
    {
        $matcher = app(OwnTransferMatcher::class)->prepare($documento->bank_account_id, $itens);

        foreach ($itens as $i => $item) {
            if (($this->faturaPorItem[$i] ?? '') !== ''
                || ($this->fixedBillPaymentPorItem[$i] ?? null) !== null
                || ($this->recurringIncomeOccurrencePorItem[$i] ?? null) !== null
                || ($this->estornoPorItem[$i] ?? false)
                || $this->parseItemDate($item['data'] ?? null) === null) {
                continue;
            }

            $res = $matcher->match($item);

            if (! $res['sugerir']) {
                continue;
            }

            $this->transferenciaMotivoPorItem[$i] = $res['motivo'];
            $this->transferenciaPorItem[$i] = $res['selecionar'];
        }
    }

    /** "É transferência entre minhas contas": a pessoa aponta na linha, quando nada foi reconhecido sozinho. */
    public function marcarTransferencia(int $i): void
    {
        $documento = DocumentUpload::findOrFail($this->revisandoId);

        if ($documento->document_type === DocumentType::CreditCardInvoice || ! isset($documento->extractedItems()[$i])) {
            return;
        }

        $this->transferenciaPorItem[$i] = true;
        $this->transferenciaMotivoPorItem[$i] ??= '';
        $this->faturaPorItem[$i] = '';
        $this->parcelaDividaPorItem[$i] = '';
        $this->estornoPorItem[$i] = false;
    }

    /** Quantas linhas pendentes parecem transferência entre contas e ainda não foram marcadas. */
    public function getTransferenciasSugeridasPendentesProperty(): int
    {
        if ($this->revisando === null) {
            return 0;
        }

        $pendentes = $this->revisando->pendingItemIndices();

        return collect(array_keys($this->transferenciaMotivoPorItem))
            ->filter(fn ($i) => in_array($i, $pendentes, true) && ! ($this->transferenciaPorItem[$i] ?? false))
            ->count();
    }

    /** "Marcar todas": uma extrato de conta investimento pode ter dezenas de linhas assim, e a pessoa já conferiu o motivo de cada uma. */
    public function marcarTransferenciasSugeridas(): void
    {
        $pendentes = $this->revisando?->pendingItemIndices() ?? [];

        foreach (array_keys($this->transferenciaMotivoPorItem) as $i) {
            if (in_array($i, $pendentes, true) && ! ($this->transferenciaPorItem[$i] ?? false) && ($this->faturaPorItem[$i] ?? '') === '') {
                $this->transferenciaPorItem[$i] = true;
                $this->estornoPorItem[$i] = false;
            }
        }
    }

    /**
     * Saídas do extrato que parecem o pagamento de uma parcela de dívida em aberto (valor e data perto, ou o nome do credor na
     * descrição). A linha vem sugerida, com as outras parcelas próximas para trocar, e a pessoa confirma ao importar (regra 5 do
     * CLAUDE.md). Linhas que já têm outro destino (conta fixa, fatura, transferência, estorno) ficam como estão.
     *
     * @param  array<int, array<string, mixed>>  $itens
     */
    private function casarParcelasDeDividas(array $itens): void
    {
        $datas = collect($itens)->map(fn (array $item) => $this->parseItemDate($item['data'] ?? null))->filter()->sortBy(fn (CarbonImmutable $d) => $d->getTimestamp())->values();

        if ($datas->isEmpty()) {
            return;
        }

        $matcher = app(DebtInstallmentMatcher::class);
        $parcelas = $matcher->candidates($datas->first(), $datas->last());

        if ($parcelas->isEmpty()) {
            return;
        }

        foreach ($itens as $i => $item) {
            $data = $this->parseItemDate($item['data'] ?? null);

            if ($data === null
                || ($item['tipo'] ?? null) === 'receita'
                || ($this->estornoPorItem[$i] ?? false)
                || ($this->faturaPorItem[$i] ?? '') !== ''
                || ($this->transferenciaPorItem[$i] ?? false)
                || ($this->fixedBillPaymentPorItem[$i] ?? null) !== null
                || ($this->parcelaDividaPorItem[$i] ?? '') !== '') {
                continue;
            }

            $res = $matcher->match($parcelas, (string) ($item['descricao'] ?? ''), $item['valor'] ?? 0, $data);

            if ($res['sugerida'] === null) {
                continue;
            }

            $this->parcelaDividaOpcoesPorItem[$i] = $res['opcoes']->map(fn ($p) => [
                'id' => $p->id, 'label' => DebtInstallmentMatcher::label($p), 'sugerida' => $p->id === $res['sugerida']->id,
            ])->all();
            $this->parcelaDividaPorItem[$i] = $res['sugerida']->id;
            $this->notaPorItem[$i] = 'Vai dar baixa na parcela '.$res['sugerida']->number.' de "'.$res['sugerida']->debt->name.'" (venc. '.$res['sugerida']->due_date->format('d/m').').';
        }
    }

    /** Escolher uma parcela de dívida desfaz os outros destinos da mesma linha. */
    public function updatedParcelaDividaPorItem(mixed $valor, string $chave): void
    {
        if ($valor !== '' && $valor !== null) {
            $this->faturaPorItem[(int) $chave] = '';
            $this->transferenciaPorItem[(int) $chave] = false;
            $this->estornoPorItem[(int) $chave] = false;
        }
    }

    /** Uma linha é pagamento de fatura OU transferência, nunca as duas. */
    public function updatedTransferenciaPorItem(mixed $valor, string $chave): void
    {
        if ($valor) {
            $this->faturaPorItem[(int) $chave] = '';
            $this->parcelaDividaPorItem[(int) $chave] = '';
            $this->estornoPorItem[(int) $chave] = false;
        }
    }

    public function updatedFaturaPorItem(mixed $valor, string $chave): void
    {
        if ($valor !== '' && $valor !== null) {
            $this->transferenciaPorItem[(int) $chave] = false;
            $this->parcelaDividaPorItem[(int) $chave] = '';
        }
    }

    /**
     * Importação parcial de propósito: só quem já está com a
     * categorização completa entra nesta rodada — o resto (ainda em
     * revisão) fica pendente, e o documento continua "Aguardando revisão"
     * até TODO item ter um destino (importado ou excluído — ver
     * DocumentUpload::isFullyResolved()). Evita perder o trabalho já
     * feito só porque falta categorizar algumas linhas.
     */
    public function confirmar(DocumentCommitService $commit): void
    {
        if ($this->aceitos === []) {
            $this->addError('confirmar', 'Nenhum item selecionado para importar.');

            return;
        }

        $prontos = array_values(array_filter(
            $this->aceitos,
            fn (int $i) => ! ($this->itensFaltandoCategoria[$i] ?? false),
        ));

        if ($prontos === []) {
            $this->addError('confirmar', 'Nenhum item selecionado está com a categorização completa ainda — pode continuar depois, o documento fica aberto.');

            return;
        }

        $semPatternDeRegra = array_filter(
            $prontos,
            fn (int $i) => ($this->criarRegraPorItem[$i] ?? false) && trim($this->regraPatternPorItem[$i] ?? '') === '',
        );

        if ($semPatternDeRegra !== []) {
            $this->addError('confirmar', 'Preencha o padrão da regra para os itens marcados para "criar regra também".');

            return;
        }

        $documento = DocumentUpload::findOrFail($this->revisandoId);
        $itens = $documento->extractedItems();

        if (($erro = $this->erroDeDestino($documento, $itens, $prontos)) !== null) {
            $this->addError('confirmar', $erro);

            return;
        }

        $this->resolverNovasSubcategorias();
        $this->resolverNovasCategoriasDeReceita();

        $cartao = $documento->document_type === DocumentType::CreditCardInvoice && $documento->credit_card_id !== null
            ? CreditCard::query()->find($documento->credit_card_id)
            : null;

        try {
            $criados = $commit->commit($documento, array_map('intval', $prontos), auth()->id(), [
                'categoria' => $this->categoriaPorItem,
                'subcategoria' => $this->subcategoriaPorItem,
                'necessidade' => $this->necessidadePorItem,
                'estorno' => $this->estornoPorItem,
                'fixedBillPayment' => $this->fixedBillPaymentPorItem,
                'fatura' => $this->faturaPorItem,
                'dividaParcela' => $this->parcelaDividaPorItem,
                'transferencia' => $this->transferenciaPorItem,
                'recurringIncomeOccurrence' => $this->recurringIncomeOccurrencePorItem,
                'conta' => $this->contaPorItem,
                // Só vale o que a pessoa deixou marcado; o servidor confere tudo de novo (cartão, parcela, linha ainda livre).
                'parcelaPrevista' => array_filter(
                    $this->parcelaPrevistaPorItem,
                    fn ($id, $i) => ($this->usarPrevistaPorItem[$i] ?? false) === true && $id !== '',
                    ARRAY_FILTER_USE_BOTH,
                ),
                'projetar' => $this->projetarPorItem,
            ] + ($cartao !== null ? ['competencia' => $this->competenciaDaRevisao($cartao, $documento)] : []));

            $regrasCriadas = $this->criarRegrasMarcadas($itens, $prontos);

            // A próxima rodada (itens que ficaram pendentes) confere o destino de novo.
            $this->destinoConfere = false;
            $this->importarMesmoAssim = false;

            $documento->refresh();
            // $this->revisando é computed property — Livewire memoiza o
            // resultado por request, então sem isso a tela renderia com o
            // documento de ANTES do commit() (é por causa disso que o
            // painel parecia não fechar / os contadores ficavam errados
            // depois de importar).
            unset($this->revisando);

            $mensagem = "{$criados} lançamentos importados.";
            if ($regrasCriadas > 0) {
                $mensagem .= " {$regrasCriadas} regra(s) de categorização criada(s)/atualizada(s).";
            }

            if ($documento->isFullyResolved()) {
                session()->flash('status', $mensagem);
                $this->fecharRevisao();

                return;
            }

            $pendentes = count($documento->pendingItemIndices());
            $mensagem .= ' '.$pendentes.' '.($pendentes === 1 ? 'item ainda falta categorizar' : 'itens ainda faltam categorizar').' — o documento continua aberto para revisão.';
            session()->flash('status', $mensagem);
            // Só tira do "selecionado" quem acabou de ser importado — o
            // resto (ainda pendente) mantém o que a pessoa já digitou,
            // não reseta o formulário dela à toa.
            $this->aceitos = array_values(array_diff($this->aceitos, $prontos));
        } catch (\Throwable $e) {
            $this->addError('confirmar', $e->getMessage());
        }
    }

    /**
     * Marca o item pra NUNCA ser importado — diferente de só desmarcar o
     * checkbox (que dura só a sessão de revisão): fica gravado no
     * documento, então numa próxima rodada esse item não volta a ser
     * oferecido. Só faz sentido pra item ainda pendente.
     */
    public function excluirItem(int $i): void
    {
        $documento = DocumentUpload::findOrFail($this->revisandoId);

        if (! $documento->isAwaitingReview() || in_array($i, $documento->resolvedItemIndices(), true)) {
            $this->confirmandoExclusaoItem = null;

            return;
        }

        $excluidos = array_values(array_unique([...($documento->excluded_item_indices ?? []), $i]));
        $finalizado = count(array_unique(array_merge($documento->imported_item_indices ?? [], $excluidos))) >= count($documento->extractedItems());

        $documento->update([
            'excluded_item_indices' => $excluidos,
            'processing_status' => $finalizado ? ProcessingStatus::Committed : ProcessingStatus::Completed,
            'committed_at' => $finalizado ? now() : null,
        ]);
        // Mesmo raciocínio de confirmar() — sem isso a tela ainda mostraria
        // o item como pendente depois de excluído.
        unset($this->revisando);

        $this->aceitos = array_values(array_diff($this->aceitos, [$i]));
        $this->confirmandoExclusaoItem = null;

        if ($finalizado) {
            session()->flash('status', 'Item marcado para não importar — documento totalmente resolvido e finalizado.');
            $this->fecharRevisao();

            return;
        }

        session()->flash('status', 'Item marcado para não ser importado.');
    }

    public function confirmarExclusaoItem(int $i): void
    {
        $this->confirmandoExclusaoItem = $i;
    }

    public function cancelarExclusaoItem(): void
    {
        $this->confirmandoExclusaoItem = null;
    }

    /**
     * Roda só depois que o commit deu certo — regra não nasce de um
     * lançamento que não chegou a ser importado. `updateOrCreate` por
     * padrão: se já existir uma regra com esse texto (mesmo padrão), ela é
     * atualizada com a categorização de agora em vez de duplicar (o
     * padrão é único por perfil — ver migration de
     * expense_categorization_rules).
     *
     * @param  array<int, array<string, mixed>>  $itens
     * @param  list<int>  $indices  só os itens que acabaram de ser importados nesta rodada
     */
    private function criarRegrasMarcadas(array $itens, array $indices): int
    {
        $criadas = 0;

        foreach ($indices as $i) {
            if (($this->criarRegraPorItem[$i] ?? false) !== true) {
                continue;
            }

            // Regra de categorização não existe sem categoria — estorno não tem uma.
            if ($this->estornoPorItem[$i] ?? false) {
                continue;
            }

            $pattern = trim($this->regraPatternPorItem[$i] ?? '');

            if ($pattern === '') {
                continue;
            }

            $item = $itens[$i] ?? [];
            $ehReceita = ($item['tipo'] ?? null) === 'receita';
            $valorExato = ($this->regraValorExatoPorItem[$i] ?? false) ? Money::parse($item['valor'] ?? 0) : null;

            if ($ehReceita) {
                IncomeCategorizationRule::query()->updateOrCreate(
                    ['pattern' => $pattern],
                    [
                        'amount' => $valorExato,
                        'category_id' => $this->categoriaPorItem[$i] ?? null,
                        'is_active' => true,
                    ],
                );
            } else {
                $atributos = [
                    'amount' => $valorExato,
                    'category_id' => $this->categoriaPorItem[$i] ?? null,
                    'subcategory_id' => ($this->subcategoriaPorItem[$i] ?? '') !== '' ? $this->subcategoriaPorItem[$i] : null,
                    'necessity' => $this->necessidadePorItem[$i] ?? null,
                    'is_active' => true,
                ];

                // Só liga quando a pessoa escolheu uma conta: regra que já estava ligada não perde a ligação por uma reimportação sem escolha.
                $contaFixaId = $this->contaFixaDaRegra($i);

                if ($contaFixaId !== null) {
                    $atributos['fixed_bill_id'] = $contaFixaId;
                }

                ExpenseCategorizationRule::query()->updateOrCreate(['pattern' => $pattern], $atributos);
            }

            $criadas++;
        }

        return $criadas;
    }

    /**
     * Mesmo caminho de CashFlowIndex::resolveSubcategoryId(): texto livre
     * vira subcategoria de verdade antes do commit, só pros itens que vão
     * ser importados de fato.
     */
    private function resolverNovasSubcategorias(): void
    {
        foreach ($this->aceitos as $i) {
            $novoNome = trim($this->novaSubcategoriaPorItem[$i] ?? '');
            $categoriaId = $this->categoriaPorItem[$i] ?? '';

            if ($novoNome === '' || $categoriaId === '') {
                continue;
            }

            $categoria = ExpenseCategory::query()->find($categoriaId);

            if ($categoria === null) {
                continue;
            }

            $this->subcategoriaPorItem[$i] = ExpenseSubcategory::createCustom($categoria, $novoNome)->id;
        }
    }

    /**
     * Cria a subcategoria assim que a pessoa sai do campo (wire:blur), em
     * vez de só no confirmar() — motivado por um caso real: extrato com
     * mais de um gasto pra uma subcategoria que ainda não existe. Sem
     * isso, a pessoa tinha que esperar confirmar a importação inteira pra
     * a subcategoria existir e poder escolhê-la nos outros itens; criando
     * na hora, ela já aparece no <select> de qualquer linha da mesma
     * categoria no próximo render.
     */
    public function criarSubcategoriaAgora(int $i): void
    {
        $novoNome = trim($this->novaSubcategoriaPorItem[$i] ?? '');
        $categoriaId = $this->categoriaPorItem[$i] ?? '';

        if ($novoNome === '' || $categoriaId === '') {
            return;
        }

        $categoria = ExpenseCategory::query()->find($categoriaId);

        if ($categoria === null) {
            return;
        }

        $this->subcategoriaPorItem[$i] = ExpenseSubcategory::createCustom($categoria, $novoNome)->id;
        $this->novaSubcategoriaPorItem[$i] = '';
    }

    /** Só linha de receita ganha categoria nova por aqui: o nome vem do navegador e a despesa tem o caminho da subcategoria. */
    private function itemEhReceita(int $i): bool
    {
        return (($this->revisando?->extractedItems() ?? [])[$i]['tipo'] ?? null) === 'receita';
    }

    /** Cria a categoria de receita digitada (ou reaproveita a de mesmo nome) e a escolhe na linha. Devolve se criou algo. */
    private function resolverCategoriaDeReceita(int $i): bool
    {
        $nome = trim($this->novaCategoriaReceitaPorItem[$i] ?? '');

        if ($nome === '' || ! $this->itemEhReceita($i)) {
            return false;
        }

        $this->categoriaPorItem[$i] = IncomeCategory::createCustom($nome)->id;
        $this->novaCategoriaReceitaPorItem[$i] = '';

        return true;
    }

    /** Antes do commit: o que foi digitado e ainda não saiu do campo vira categoria de verdade, só nas linhas que vão ser importadas. */
    private function resolverNovasCategoriasDeReceita(): void
    {
        foreach ($this->aceitos as $i) {
            $this->resolverCategoriaDeReceita((int) $i);
        }
    }

    /**
     * Cria a categoria de receita assim que a pessoa sai do campo (como a subcategoria da despesa): ela passa a valer nas outras linhas
     * de receita da mesma revisão, que já a enxergam no seletor.
     */
    public function criarCategoriaReceitaAgora(int $i): void
    {
        $this->resolverCategoriaDeReceita($i);
    }

    public function descartar(string $id): void
    {
        $documento = DocumentUpload::findOrFail($id);
        $documento->deleteFile();

        // O registro de um relatório de outro app fica (escondido): apagá-lo deixaria descartar e reenviar à vontade,
        // e cada leitura já custou uma chamada à API.
        $documento->document_type === DocumentType::ExternalReport
            ? $documento->update(['dismissed_at' => now()])
            : $documento->delete();

        if ($this->revisandoId === $id) {
            $this->fecharRevisao();
        }

        session()->flash('status', 'Documento descartado.');
    }

    /**
     * Manda pra fila de novo — falha comum é a chave da API ficar sem
     * crédito no meio de um lote; o arquivo já está salvo, não precisa
     * reenviar. Só faz sentido pra quem falhou (Pending/Processing já
     * estão em andamento, Completed/Committed não têm erro pra corrigir).
     */
    public function reprocessar(string $id): void
    {
        $documento = DocumentUpload::findOrFail($id);

        if ($documento->processing_status !== ProcessingStatus::Failed) {
            return;
        }

        $documento->update([
            'processing_status' => ProcessingStatus::Pending,
            'error_message' => null,
        ]);

        if (filled(config('cerne.ai.api_key'))) {
            ProcessDocumentJob::dispatch($documento->id);
        }

        session()->flash('status', 'Documento na fila para nova tentativa.');
    }

    /** @return array<string, string> valor => rótulo dos tipos que esta tela importa */
    private function tiposDisponiveis(): array
    {
        return collect(DocumentType::cases())
            ->filter(fn (DocumentType $t) => $t->availableInImportScreen())
            ->mapWithKeys(fn (DocumentType $t) => [$t->value => $t->label()])
            ->all();
    }

    /** @return Collection<int, DocumentUpload> */
    public function getDocumentsProperty(): Collection
    {
        return DocumentUpload::query()
            ->whereNotIn('document_type', [DocumentType::InsurancePolicy->value, DocumentType::ConsortiumStatement->value])
            ->whereNull('dismissed_at')
            ->with('uploadedBy', 'member')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();
    }

    private function totalDiarioAtingido(): bool
    {
        return DocumentUpload::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->count() >= config('cerne.ai.document_imports_per_day');
    }

    private function limiteDiarioAtingido(): bool
    {
        return DocumentUpload::query()
            ->where('document_type', DocumentType::ExternalReport->value)
            ->where('created_at', '>=', now()->startOfDay())
            ->count() >= config('cerne.ai.external_imports_per_day');
    }

    public function getRevisandoProperty(): ?DocumentUpload
    {
        return $this->revisandoId === null
            ? null
            : DocumentUpload::find($this->revisandoId);
    }

    /** @return list<int> as linhas selecionadas que já têm categorização completa (as que "Importar selecionados" grava agora) */
    private function linhasProntas(array $itens): array
    {
        return array_values(array_filter(
            array_map('intval', $this->aceitos),
            fn (int $i) => isset($itens[$i]) && ! ($this->itensFaltandoCategoria[$i] ?? false),
        ));
    }

    /**
     * A fatura de destino de um arquivo de fatura de cartão, ou nulo para qualquer outro tipo (ou sem linha pronta).
     *
     * @return array<string, mixed>|null
     */
    private function alvoDaFatura(DocumentUpload $documento, array $itens, array $prontos): ?array
    {
        if ($documento->document_type !== DocumentType::CreditCardInvoice || $documento->credit_card_id === null || $prontos === []) {
            return null;
        }

        $cartao = CreditCard::query()->find($documento->credit_card_id);

        return $cartao === null ? null : ImportDestination::invoiceTarget($cartao, $this->competenciaDaRevisao($cartao, $documento), $itens, $prontos, $this->estornoPorItem);
    }

    /**
     * Extrato e fatura só importam depois de a pessoa conferir para onde vai (o servidor confere de novo, não só a tela):
     * fatura que vence em tal dia, ou o período do extrato. Fatura de destino já paga pede, além disso, o "importar mesmo
     * assim": lançar nela muda o total de uma fatura que já foi paga.
     */
    private function erroDeDestino(DocumentUpload $documento, array $itens, array $prontos): ?string
    {
        if (! in_array($documento->document_type, [DocumentType::BankStatement, DocumentType::CreditCardInvoice], true)) {
            return null;
        }

        if (! $this->destinoConfere) {
            return 'Confirme o destino da importação: marque "Confere" acima do botão.';
        }

        $alvo = $this->alvoDaFatura($documento, $itens, $prontos);

        if ($alvo !== null && $alvo['paid'] && ! $this->importarMesmoAssim) {
            return 'A fatura que vence em '.$alvo['due']->format('d/m/Y').' já está paga. Marque "Importar mesmo assim" para lançar nela.';
        }

        return null;
    }

    /**
     * O quadro "Confira antes de importar": o que será importado e para onde. Nulo fora de extrato e fatura, ou sem linha pronta.
     *
     * @return array{tipo: string, linhas: list<string>, avisos: list<string>, pagamentos: list<string>, bloqueios: list<string>, opcoes?: array<string, string>, rotulo: string}|null
     */
    private function importDestination(?DocumentUpload $documento): ?array
    {
        if ($documento === null || ! in_array($documento->document_type, [DocumentType::BankStatement, DocumentType::CreditCardInvoice], true)) {
            return null;
        }

        $itens = $documento->extractedItems();
        $prontos = $this->linhasProntas($itens);

        if ($prontos === []) {
            return null;
        }

        if ($documento->document_type === DocumentType::CreditCardInvoice) {
            $alvo = $this->alvoDaFatura($documento, $itens, $prontos);

            if ($alvo === null || $alvo['count'] === 0) {
                return null;
            }

            $cartao = CreditCard::query()->find($documento->credit_card_id);
            $situacao = $alvo['existing'] !== null
                ? 'hoje com '.ImportDestination::money($alvo['existing']->total_amount).' ('.mb_strtolower($alvo['existing']->status->label()).')'
                : 'ainda não existe e será criada';
            $competencia = str_pad((string) $alvo['month'], 2, '0', STR_PAD_LEFT).'/'.$alvo['year'];
            $avisos = [];

            if ($alvo['moved'] > 0) {
                $avisos[] = ($alvo['moved'] === 1
                    ? '1 lançamento tem data fora do período desta fatura (parcelamento ou encargo): entra nela e conta'
                    : $alvo['moved'].' lançamentos têm data fora do período desta fatura (parcelamentos ou encargos): entram nela e contam')
                    .' no fluxo de caixa de '.$competencia.'. A data original fica nas observações.';
            }

            return [
                'tipo' => 'fatura',
                'linhas' => [
                    'Cartão '.$cartao?->displayName().'.',
                    ($alvo['count'] === 1 ? 'A compra selecionada será lançada' : 'As '.$alvo['count'].' compras selecionadas serão lançadas')
                        .' na fatura que vence em '.$alvo['due']->format('d/m/Y')
                        .' (competência '.$competencia.', fecha em '.$alvo['closing']->format('d/m/Y').'), '.$situacao.'.',
                ],
                'avisos' => $avisos,
                'pagamentos' => [],
                'bloqueios' => $alvo['paid']
                    ? ['A fatura que vence em '.$alvo['due']->format('d/m/Y').' já está paga. Lançar nela muda o total de uma fatura fechada.']
                    : [],
                'opcoes' => $this->faturasParaEscolher($cartao, $documento),
                'rotulo' => 'Confere: é a fatura que vence em '.$alvo['due']->format('d/m/Y'),
            ];
        }

        $periodo = ImportDestination::statementPeriod($itens, $prontos);

        if ($periodo === null) {
            return null;
        }

        $conta = $documento->loadMissing('bankAccount')->bankAccount;
        $de = $periodo['from']->format('d/m/Y');
        $ate = $periodo['to']->format('d/m/Y');
        $linhas = [
            ($conta !== null ? 'Conta '.$conta->displayName().'. ' : '').'O extrato cobre '.$de.' a '.$ate.', com '.count($itens).' '.(count($itens) === 1 ? 'lançamento' : 'lançamentos')
                .'; '.count($prontos).' '.(count($prontos) === 1 ? 'selecionado' : 'selecionados').' para importar agora.',
        ];
        $avisos = [];

        if (count($periodo['months']) > 1) {
            $partes = [];

            foreach ($periodo['months'] as $anoMes => $n) {
                $partes[] = ImportDestination::monthLabel($anoMes).' ('.$n.')';
            }

            $avisos[] = 'Lançamentos por mês: '.implode(', ', $partes).'. Cada lançamento entra no mês da própria data.';
        }

        // O pagamento de fatura que o extrato traz marca a fatura do cartão como paga (a baixa vai junto com a importação).
        $ids = collect($prontos)->map(fn (int $i) => $this->faturaPorItem[$i] ?? '')->filter(fn ($id) => $id !== '' && $id !== 'sem')->unique()->values();
        $faturas = $ids->isEmpty() ? collect() : CreditCardInvoice::query()->with('creditCard')->whereIn('id', $ids)->get()->keyBy('id');
        $pagamentos = [];
        $semFatura = 0;

        foreach ($prontos as $i) {
            $id = $this->faturaPorItem[$i] ?? '';

            if ($id === '' || ($this->estornoPorItem[$i] ?? false) === true) {
                continue;
            }

            if ($id === 'sem') {
                $semFatura++;

                continue;
            }

            $fatura = $faturas->get($id);

            if ($fatura !== null && $fatura->status !== InvoiceStatus::Paid) {
                $data = $this->parseItemDate($itens[$i]['data'] ?? null);
                $pagamentos[] = 'O pagamento de '.ImportDestination::money($itens[$i]['valor'] ?? 0).($data !== null ? ' em '.$data->format('d/m') : '')
                    .' marca como paga a fatura '.InvoicePaymentMatcher::label($fatura).'.';
            }
        }

        if ($semFatura > 0) {
            $pagamentos[] = $semFatura === 1
                ? '1 pagamento de fatura sem fatura cadastrada: só o saldo da conta muda.'
                : $semFatura.' pagamentos de fatura sem fatura cadastrada: só o saldo da conta muda.';
        }

        return [
            'tipo' => 'extrato',
            'linhas' => $linhas,
            'avisos' => $avisos,
            'pagamentos' => $pagamentos,
            'bloqueios' => [],
            'rotulo' => 'Confere: é o extrato de '.$de.' a '.$ate,
        ];
    }

    /**
     * O que "Importar selecionados" cria, contado pelo caminho de cada linha pronta (mesma ordem de decisão do DocumentCommitService::bankStatement).
     * Só extrato e fatura: os outros tipos têm revisão própria.
     *
     * @return list<string>
     */
    private function importConsequence(?DocumentUpload $documento): array
    {
        if ($documento === null || ! in_array($documento->document_type, [DocumentType::BankStatement, DocumentType::CreditCardInvoice], true)) {
            return [];
        }

        $itens = $documento->extractedItems();
        $fatura = $documento->document_type === DocumentType::CreditCardInvoice;
        $c = array_fill_keys(['despesa', 'estorno', 'receita', 'contaFixa', 'receitaRecorrente', 'parcela', 'fatura', 'transferencia', 'parcelaAtualizada'], 0);
        $regras = [];
        $cartao = $documento->credit_card_id !== null ? CreditCard::query()->find($documento->credit_card_id) : null;
        $projetor = app(InvoiceInstallmentProjector::class);
        $competencia = $fatura && $cartao !== null ? $this->competenciaDaRevisao($cartao, $documento) : null;
        $projecao = ['n' => 0, 'total' => '0.00', 'de' => null, 'ate' => null];

        foreach ($this->aceitos as $i) {
            $item = $itens[$i] ?? null;

            if ($item === null || ($this->itensFaltandoCategoria[$i] ?? false)) {
                continue;
            }

            $estorno = ($this->estornoPorItem[$i] ?? false) === true;

            // A regra que nasce junto (a mesma condição de criarRegrasMarcadas): padrão preenchido e linha que não é estorno.
            if (! $estorno && ($this->criarRegraPorItem[$i] ?? false) === true && trim($this->regraPatternPorItem[$i] ?? '') !== '') {
                $contaFixaId = $this->contaFixaDaRegra($i);
                $vencimento = $contaFixaId !== null && ($this->fixedBillPaymentPorItem[$i] ?? '') !== ''
                    ? FixedBillPayment::query()->whereKey($this->fixedBillPaymentPorItem[$i])->first()?->due_date?->format('d/m')
                    : null;

                $contaDeDivida = $contaFixaId !== null && FixedBill::query()->whereKey($contaFixaId)->whereNotNull('debt_id')->exists();
                $parcela = $contaDeDivida && ($this->parcelaDividaPorItem[$i] ?? '') !== ''
                    ? DebtInstallment::query()->whereKey($this->parcelaDividaPorItem[$i])->first()?->number
                    : null;

                $regras[] = [
                    'padrao' => trim($this->regraPatternPorItem[$i]),
                    'contaFixa' => $contaFixaId !== null ? FixedBill::query()->whereKey($contaFixaId)->value('name') : null,
                    'vencimento' => $vencimento,
                    'parcela' => $parcela !== null ? (string) $parcela : null,
                ];
            }

            if ($fatura) {
                $atualiza = ! $estorno && ($this->usarPrevistaPorItem[$i] ?? false) === true && ($this->parcelaPrevistaPorItem[$i] ?? '') !== '';
                $c[$atualiza ? 'parcelaAtualizada' : ($estorno ? 'estorno' : 'despesa')]++;

                $parcela = InvoiceInstallmentProjector::parcelaDe($item);
                $data = $this->parseItemDate($item['data'] ?? null);

                // A mesma conta que grava (InvoiceInstallmentProjector::plan): o aviso nunca destoa do que será criado.
                if (! $estorno && ! $atualiza && ($this->projetarPorItem[$i] ?? false) === true && $cartao !== null && $parcela !== null && $data !== null) {
                    $lancamento = $projetor->bookingDate($cartao, $competencia, $data, $parcela);

                    foreach ($projetor->plan($cartao, $lancamento, $competencia, $parcela, Money::parse($item['valor'] ?? 0)) as $linha) {
                        $chave = $linha['ano'] * 12 + $linha['mes'];
                        $projecao['n']++;
                        $projecao['total'] = bcadd($projecao['total'], $linha['valor'], 2);
                        $projecao['de'] = $projecao['de'] === null ? $chave : min($projecao['de'], $chave);
                        $projecao['ate'] = $projecao['ate'] === null ? $chave : max($projecao['ate'], $chave);
                    }
                }

                continue;
            }

            $chave = match (true) {
                ($this->transferenciaPorItem[$i] ?? false) === true && ! $estorno => 'transferencia',
                ($item['tipo'] ?? null) === 'receita' => ($this->recurringIncomeOccurrencePorItem[$i] ?? '') !== '' ? 'receitaRecorrente' : 'receita',
                ! $estorno && ($this->faturaPorItem[$i] ?? '') !== '' => 'fatura',
                ! $estorno && ($this->parcelaDividaPorItem[$i] ?? '') !== '' => 'parcela',
                ! $estorno && ($this->fixedBillPaymentPorItem[$i] ?? '') !== '' => 'contaFixa',
                $estorno => 'estorno',
                default => 'despesa',
            };
            $c[$chave]++;
        }

        $conta = $documento->loadMissing('bankAccount')->bankAccount;
        $origem = $fatura ? $cartao?->displayName() : $conta?->displayName();

        return FormConsequence::importReview(
            $c,
            $fatura,
            $origem,
            (bool) $documento->applies_to_balance,
            DocumentCommitService::hiddenFromPartner($documento->member_id, $fatura ? null : $conta, $fatura ? $cartao : null),
            $regras,
            $projecao,
        );
    }

    public function render()
    {
        return view('livewire.documents.documents-index', [
            'documents' => $this->documents,
            'revisando' => $this->revisando,
            'importConsequence' => $this->importConsequence($this->revisando),
            'importDestino' => $this->importDestination($this->revisando),
            'tipos' => $this->tiposDisponiveis(),
            'iaConfigurada' => filled(config('cerne.ai.api_key')),
            'bankAccounts' => BankAccount::query()->active()->orderBy('bank_name')->get(),
            'creditCards' => CreditCard::query()->active()->orderBy('card_name')->get(),
            // Contas fixas que uma regra pode ligar, as de dívida também (nelas a baixa vai para a parcela, nunca para o vencimento).
            'contasFixas' => $this->revisando?->document_type === DocumentType::BankStatement
                ? FixedBill::query()->active()->orderBy('name')->get(['id', 'name', 'debt_id'])
                : collect(),
            'expenseCategories' => ExpenseCategory::query()->available()->get(),
            'expenseSubcategories' => ExpenseSubcategory::query()->available()->get(),
            'incomeCategories' => IncomeCategory::query()->available()->get(),
            'itensFaltandoCategoria' => $this->itensFaltandoCategoria,
            'externo' => $this->revisando?->document_type === DocumentType::ExternalReport,
            'gruposExterno' => $this->revisando?->document_type === DocumentType::ExternalReport
                ? ExternalReportReview::groups($this->revisando)
                : collect(),
            'reconciliacao' => $this->revisando?->document_type === DocumentType::ExternalReport
                ? ExternalReportReview::reconciliation($this->revisando)
                : null,
            'restantesHoje' => max(0, config('cerne.ai.external_imports_per_day') - DocumentUpload::query()
                ->where('document_type', DocumentType::ExternalReport->value)
                ->where('created_at', '>=', now()->startOfDay())->count()),
        ]);
    }
}
