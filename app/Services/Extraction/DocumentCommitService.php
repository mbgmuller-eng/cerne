<?php

namespace App\Services\Extraction;

use App\Enums\DebtInstallmentStatus;
use App\Enums\DocumentType;
use App\Enums\Necessity;
use App\Enums\ProcessingStatus;
use App\Models\BankAccount;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\DebtInstallment;
use App\Models\DocumentUpload;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecord;
use App\Models\FixedBillPayment;
use App\Models\IncomeCategory;
use App\Models\IncomeRecord;
use App\Models\RecurringIncomeOccurrence;
use App\Services\DebtService;
use App\Services\FixedBillService;
use App\Services\InvoiceService;
use App\Services\RecurringIncomeService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Confirma a importação: transforma os itens revisados em lançamentos.
 *
 * Só roda depois que uma pessoa conferiu a extração na tela. É a fronteira
 * entre "a IA leu isto" e "isto é um dado financeiro do cliente".
 *
 * Tudo numa transação: metade de um extrato importado é pior que nenhum,
 * porque ninguém percebe que faltou.
 */
class DocumentCommitService
{
    public function __construct(
        private readonly FixedBillService $fixedBillService,
        private readonly RecurringIncomeService $recurringIncomeService,
        private readonly InvoiceService $invoiceService,
        private readonly DebtService $debtService,
        private readonly InvoiceInstallmentProjector $projector,
    ) {}

    /**
     * Importação parcial: só quem passou aqui vira lançamento — o resto
     * fica pendente pra uma próxima revisão, sem perder o que já foi
     * decidido. O documento só vira "Importado" quando TODO item extraído
     * tiver um destino (importado aqui, ou excluído via
     * DocumentUpload::excluded_item_indices) — ver isFullyResolved().
     *
     * @param  list<int>  $indicesAceitos  posições dos itens aprovados nesta rodada de revisão
     * @param  array{categoria?: array<int, string>, subcategoria?: array<int, string>, necessidade?: array<int, string>, estorno?: array<int, bool>, fixedBillPayment?: array<int, string>, recurringIncomeOccurrence?: array<int, string>}  $overrides  escolha da revisão (ver CategorizationRuleMatcher/DocumentsIndex), indexada pela MESMA posição do item na extração — na ausência de uma regra que bateu, cai no comportamento de sempre (categoria_sugerida da IA, necessidade essencial)
     * @return int quantos lançamentos foram criados NESTA chamada
     */
    public function commit(DocumentUpload $documento, array $indicesAceitos, string $userId, array $overrides = []): int
    {
        if (! $documento->isAwaitingReview()) {
            throw new RuntimeException('Este documento não está aguardando revisão.');
        }

        $itens = $documento->extractedItems();
        // Nunca reprocessa o que já tem destino — mesmo que a tela mande de
        // novo por engano (ex.: duplo clique), não duplica lançamento nem
        // briga com um item já excluído.
        $indicesAceitos = array_values(array_diff($indicesAceitos, $documento->resolvedItemIndices()));
        // Preserva o índice original (não usa array_values): é a chave que
        // liga cada item ao seu pré-preenchimento em $overrides.
        $aceitos = array_intersect_key($itens, array_flip($indicesAceitos));

        if ($aceitos === []) {
            throw new RuntimeException('Nenhum item pronto foi selecionado para importar.');
        }

        return DB::transaction(function () use ($documento, $aceitos, $overrides, $userId, $itens): int {
            $criados = match ($documento->document_type) {
                // Relatório de outro app segue o caminho do extrato (receita/despesa numa conta); o que muda é só
                // se o saldo da conta é atualizado e qual conta vale em cada linha (ver bankStatement()).
                DocumentType::BankStatement, DocumentType::ExternalReport => $this->bankStatement($documento, $aceitos, $overrides, $userId),
                DocumentType::CreditCardInvoice => $this->creditCardInvoice($documento, $aceitos, $overrides, $userId),
                default => throw new RuntimeException(
                    'A confirmação automática ainda não cobre '.$documento->document_type->label().'.'
                ),
            };

            $importados = array_values(array_unique(array_merge(
                $documento->imported_item_indices ?? [], array_keys($aceitos),
            )));
            $finalizado = count(array_unique(array_merge($importados, $documento->excluded_item_indices ?? []))) >= count($itens);

            $documento->update([
                'imported_item_indices' => $importados,
                'records_extracted' => count($importados),
                'processing_status' => $finalizado ? ProcessingStatus::Committed : ProcessingStatus::Completed,
                'committed_at' => $finalizado ? now() : null,
            ]);

            return $criados;
        });
    }

    /**
     * Extrato: cada linha vira receita ou despesa, debitando/creditando a
     * conta escolhida no upload — sem isso o saldo da conta nunca
     * refletiria o que o extrato importado já mostra.
     */
    private function bankStatement(DocumentUpload $documento, array $itens, array $overrides, string $userId): int
    {
        $criados = 0;
        $contaDoDocumento = $documento->bankAccount;
        // Extrato sempre atualiza o saldo; relatório de outro app só quando a pessoa pediu no envio.
        $mexeNoSaldo = (bool) $documento->applies_to_balance;

        foreach ($itens as $i => $item) {
            $data = $this->parseDate($item['data'] ?? null);

            if ($data === null) {
                continue;
            }

            $valor = Money::parse($item['valor'] ?? 0);
            // Linha de outra conta de origem pode ter sido apontada para uma conta do Cerne na revisão.
            $conta = $this->contaDaLinha($overrides, $i) ?? $contaDoDocumento;

            // Transferência entre contas do próprio perfil: só o saldo desta conta mexe; não é receita nem despesa. Estorno
            // nunca é transferência.
            if (($overrides['transferencia'][$i] ?? false) === true && ($overrides['estorno'][$i] ?? false) !== true) {
                $this->transferenciaEntreContas($documento, $i, $item, $valor, $data, $conta, $mexeNoSaldo);
                $criados++;

                continue;
            }

            if (($item['tipo'] ?? null) === 'receita') {
                // Confere o status de novo aqui — não confia no que a
                // revisão viu: se mudou nesse meio-tempo (foi recebida por
                // outro caminho), trata como já contabilizada em vez de
                // arriscar creditar duas vezes.
                $ocorrencia = $this->recurringIncomeOccurrenceFor($overrides['recurringIncomeOccurrence'][$i] ?? null);

                if ($ocorrencia !== null && $ocorrencia->status->isOutstanding()) {
                    // Casou com uma ocorrência de receita recorrente ainda em
                    // aberto: dá baixa nela em vez de criar receita solta —
                    // reaproveita RecurringIncomeService::receive(), que já
                    // credita a conta e grava o lançamento sozinho.
                    $this->recurringIncomeService->receive($ocorrencia, $valor, $data, $userId);
                    $criados++;

                    continue;
                }

                // Já contabilizada (a pessoa forçou a marcação mesmo com o
                // aviso de "já dado baixa"): registra pra manter o extrato
                // completo, mas SEM mexer no saldo de novo — o crédito já
                // aconteceu quando a ocorrência foi recebida.
                $jaContabilizada = $ocorrencia !== null;

                IncomeRecord::create([
                    'member_id' => $documento->member_id,
                    'is_private' => $this->hiddenFromPartner($documento->member_id, $conta, null) || ($ocorrencia?->loadMissing('recurringIncome')->recurringIncome?->is_private ?? false),
                    'category_id' => $this->overrideOr($overrides, 'categoria', $i, fn () => $this->incomeCategory($item['categoria_sugerida'] ?? null)),
                    'description' => $item['descricao'] ?? 'Importado',
                    'amount' => $valor,
                    'received_date' => $data,
                    'bank_account_id' => $jaContabilizada ? null : $conta?->id,
                    'affects_balance' => $mexeNoSaldo,
                    'notes' => $this->notaDeOrigem($documento, $item),
                    'source_document_id' => $documento->id,
                    'created_by_user_id' => $userId,
                ]);

                if (! $jaContabilizada && $mexeNoSaldo) {
                    $conta?->applyToBalance($valor);
                }
            } else {
                $estorno = ($overrides['estorno'][$i] ?? false) === true;

                // Pagamento de fatura de cartão: não é um gasto novo (os gastos já estão na fatura), então não vira
                // despesa. Dá baixa na fatura escolhida ou, sem fatura cadastrada, só mexe no saldo da conta.
                $destinoFatura = $estorno ? '' : (string) ($overrides['fatura'][$i] ?? '');

                if ($destinoFatura !== '') {
                    $this->pagamentoDeFatura($documento, $i, $item, $destinoFatura, $valor, $data, $conta, $mexeNoSaldo);
                    $criados++;

                    continue;
                }

                // Pagamento de parcela de dívida: a linha vira a despesa da parcela, ligada a ela (o dinheiro conta uma vez só). Se a
                // parcela mudou de situação desde a revisão, a linha segue o caminho normal, como despesa comum.
                $parcelaDivida = $estorno ? null : $this->debtInstallmentFor($overrides['dividaParcela'][$i] ?? null);

                if ($parcelaDivida !== null) {
                    $this->pagamentoDeParcela($documento, $item, $parcelaDivida, $valor, $data, $conta, $mexeNoSaldo, $userId);
                    $criados++;

                    continue;
                }

                // Estorno não dá baixa em conta fixa — não é um vencimento
                // agendado sendo pago, é um crédito de volta.
                $pagamento = $estorno ? null : $this->fixedBillPaymentFor($overrides['fixedBillPayment'][$i] ?? null);

                if ($pagamento !== null && $pagamento->status->isOutstanding()) {
                    // Mesmo raciocínio do lado receita: casou com uma conta
                    // fixa pendente, dá baixa nela (FixedBillService::pay()
                    // já debita a conta e cria o lançamento) em vez de duplicar.
                    $this->fixedBillService->pay($pagamento, $valor, $data, $userId);
                    $criados++;

                    continue;
                }

                $jaContabilizada = $pagamento !== null;
                // Sinal final vem só da decisão de estorno, não do que a IA
                // leu — mesma magnitude, negada quando marcado (ver
                // creditCardInvoice() e CashFlowIndex).
                $magnitude = ltrim($valor, '-');
                $valorComSinal = $estorno ? '-'.$magnitude : $magnitude;

                ExpenseRecord::create([
                    'member_id' => $documento->member_id,
                    'is_private' => $this->hiddenFromPartner($documento->member_id, $conta, null) || ($pagamento?->loadMissing('fixedBill')->fixedBill?->is_private ?? false),
                    'description' => $item['descricao'] ?? 'Importado',
                    // Sem regra que bateu, necessidade é julgamento humano,
                    // não da IA: o padrão é essencial e o usuário
                    // reclassifica no fluxo de caixa. Estorno não tem
                    // necessidade/categoria — não é um gasto de verdade.
                    'necessity' => $estorno ? null : (isset($overrides['necessidade'][$i]) && $overrides['necessidade'][$i] !== ''
                        ? Necessity::from($overrides['necessidade'][$i])
                        : Necessity::Essential),
                    'is_refund' => $estorno,
                    'category_id' => $estorno ? null : $this->overrideOr($overrides, 'categoria', $i, fn () => $this->expenseCategory($item['categoria_sugerida'] ?? null)),
                    'subcategory_id' => $estorno ? null : $this->overrideOrNull($overrides, 'subcategoria', $i),
                    'amount' => $valorComSinal,
                    'expense_date' => $data,
                    'bank_account_id' => $jaContabilizada ? null : $conta?->id,
                    'affects_balance' => $mexeNoSaldo,
                    'notes' => $this->notaDeOrigem($documento, $item),
                    'source_document_id' => $documento->id,
                    'created_by_user_id' => $userId,
                ]);

                if (! $jaContabilizada && $mexeNoSaldo) {
                    // Delta de saldo: despesa debita, estorno credita de
                    // volta — a negação numérica de $valorComSinal cobre os
                    // dois casos com a mesma fórmula (ver CashFlowIndex).
                    $conta?->applyToBalance(bcmul($valorComSinal, '-1', Money::SCALE));
                }
            }

            $criados++;
        }

        return $criados;
    }

    /**
     * A linha do extrato é uma transferência entre contas do próprio perfil: entrada credita a conta, saída debita, e nada
     * vira receita ou despesa. O outro lado da transferência é tratado no extrato da outra conta, que reconhece a sua
     * linha por conta própria; por isso não há ligação entre os dois, nem risco de mexer duas vezes no mesmo saldo.
     *
     * @param  array<string, mixed>  $item
     */
    private function transferenciaEntreContas(DocumentUpload $documento, int $i, array $item, string $valor, CarbonImmutable $data, ?BankAccount $conta, bool $mexeNoSaldo): void
    {
        $magnitude = ltrim($valor, '-');
        $entrada = ($item['tipo'] ?? null) === 'receita';
        $moveu = $mexeNoSaldo && $conta !== null;

        if ($moveu) {
            $conta->applyToBalance($entrada ? $magnitude : bcmul($magnitude, '-1', Money::SCALE));
        }

        $documento->transfer_log = array_merge($documento->transfer_log ?? [], [[
            'item' => $i,
            'tipo' => $entrada ? 'entrada' : 'saida',
            'descricao' => $item['descricao'] ?? null,
            'valor' => $magnitude,
            'data' => $data->toDateString(),
            'conta_id' => $conta?->id,
            'saldo_movido' => $moveu,
        ]]);
        $documento->save();
    }

    /**
     * A linha do extrato é o pagamento de uma fatura de cartão.
     *
     * Com fatura escolhida: marca a fatura como paga (e debita a conta, se o saldo deve mexer) por
     * InvoiceService::payFromStatement(), que não paga duas vezes. Sem fatura ('sem'): só o saldo da conta mexe, porque
     * o dinheiro saiu dela, mas nada vira despesa. Em qualquer caso o rastro fica em document_uploads.card_payment_log.
     *
     * @param  array<string, mixed>  $item
     */
    private function pagamentoDeFatura(DocumentUpload $documento, int $i, array $item, string $destino, string $valor, CarbonImmutable $data, ?BankAccount $conta, bool $mexeNoSaldo): void
    {
        $magnitude = ltrim($valor, '-');
        $fatura = null;
        $baixaFeita = false;

        if ($destino !== 'sem') {
            $fatura = CreditCardInvoice::query()->find($destino);

            if ($fatura === null) {
                throw new RuntimeException('A fatura escolhida para a linha "'.($item['descricao'] ?? '').'" não existe mais. Revise a linha e escolha de novo.');
            }

            $baixaFeita = $this->invoiceService->payFromStatement($fatura, $conta, $magnitude, $data, $mexeNoSaldo);
        } elseif ($mexeNoSaldo && $conta !== null) {
            $conta->applyToBalance(bcmul($magnitude, '-1', Money::SCALE));
        }

        $documento->card_payment_log = array_merge($documento->card_payment_log ?? [], [[
            'item' => $i,
            'descricao' => $item['descricao'] ?? null,
            'valor' => $magnitude,
            'data' => $data->toDateString(),
            'conta_id' => $conta?->id,
            'saldo_movido' => $mexeNoSaldo && $conta !== null && ($destino === 'sem' || $baixaFeita),
            'fatura_id' => $fatura?->id,
            // Fatura que já estava paga: a linha é só reconhecida, nada é pago nem debitado de novo.
            'ja_estava_paga' => $fatura !== null && ! $baixaFeita,
        ]]);
        $documento->save();
    }

    /**
     * Fatura: cada linha vira despesa no cartão escolhido no upload (ver
     * DocumentsIndex::enviar()) — sem isso o total da fatura de verdade
     * (CreditCardInvoice::total_amount) nunca refletia o que acabou de ser
     * importado. Sem casamento de conta fixa aqui — este caminho não
     * movimenta conta bancária nenhuma.
     *
     * Estorno (contestação, cashback) entra com o valor negado: a IA já lê
     * o valor negativo nessa linha, e recalculateTotal() soma tudo com
     * SUM(amount) — o negativo abate o total sozinho, sem lógica extra.
     */
    private function creditCardInvoice(DocumentUpload $documento, array $itens, array $overrides, string $userId): int
    {
        $criados = 0;
        $cartao = $documento->credit_card_id !== null ? CreditCard::find($documento->credit_card_id) : null;
        $faturasAfetadas = [];
        // O arquivo é UMA fatura (a escolhida na revisão, ou a identificada no documento): todas as linhas entram nela.
        $competencia = $cartao !== null ? ($overrides['competencia'] ?? $this->projector->periodOf($cartao, $documento)) : null;

        foreach ($itens as $i => $item) {
            $data = $this->parseDate($item['data'] ?? null);

            if ($data === null) {
                continue;
            }

            // A decisão de "é estorno?" já veio pronta da revisão — lá
            // (DocumentsIndex::revisar()) que o sinal negativo da IA
            // pré-marca o item; aqui só respeita o que a pessoa confirmou
            // ou corrigiu, sem tentar adivinhar de novo pelo sinal. O sinal
            // final vem só dessa decisão — a magnitude ignora o sinal que a
            // IA deu, senão desmarcar o estorno herdaria um valor negativo.
            $magnitude = ltrim(Money::parse($item['valor'] ?? 0), '-');
            $estorno = ($overrides['estorno'][$i] ?? false) === true;
            $valorComSinal = $estorno ? '-'.$magnitude : $magnitude;

            $parcela = $estorno ? null : InvoiceInstallmentProjector::parcelaDe($item);
            $fatura = $cartao !== null ? $this->invoiceService->ensureInvoice($cartao, $competencia[0], $competencia[1]) : null;

            // Data fora do ciclo (parcela, encargo antigo): lançada no mês da fatura, com a data original nas observações.
            $lancamento = $cartao !== null ? $this->projector->bookingDate($cartao, $competencia, $data, $parcela) : $data;
            $nota = $lancamento->isSameDay($data) ? null : 'Data na fatura: '.$data->format('d/m/Y').'.';

            if ($fatura !== null) {
                $faturasAfetadas[$fatura->id] = $fatura;
            }

            $necessidade = $estorno ? null : (isset($overrides['necessidade'][$i]) && $overrides['necessidade'][$i] !== ''
                ? Necessity::from($overrides['necessidade'][$i])
                : Necessity::Essential);
            $categoriaId = $estorno ? null : $this->overrideOr($overrides, 'categoria', $i, fn () => $this->expenseCategory($item['categoria_sugerida'] ?? null));
            $subcategoriaId = $estorno ? null : $this->overrideOrNull($overrides, 'subcategoria', $i);

            // A parcela já lançada (projetada por uma fatura anterior ou cadastrada como compra parcelada): a linha da fatura a
            // atualiza com o que o banco cobrou, em vez de criar outra e contar a compra duas vezes.
            $prevista = $parcela !== null && $cartao !== null && $fatura !== null
                ? $this->claimExisting($overrides['parcelaPrevista'][$i] ?? '', $cartao, $parcela)
                : null;

            if ($prevista !== null) {
                $faturaAntiga = $prevista->credit_card_invoice_id;

                $prevista->update([
                    'description' => $item['descricao'] ?? $prevista->description,
                    'amount' => $valorComSinal,
                    'expense_date' => $lancamento,
                    'notes' => filled($prevista->notes) ? $prevista->notes : $nota,
                    'credit_card_invoice_id' => $fatura->id,
                    'necessity' => $necessidade ?? $prevista->necessity,
                    'category_id' => $categoriaId ?? $prevista->category_id,
                    'subcategory_id' => $subcategoriaId ?? $prevista->subcategory_id,
                    'source_document_id' => $documento->id,
                    'projected_from_document_id' => null,
                ]);

                if ($faturaAntiga !== null && $faturaAntiga !== $fatura->id && ($antiga = CreditCardInvoice::find($faturaAntiga)) !== null) {
                    $faturasAfetadas[$antiga->id] = $antiga;
                }

                $criados++;

                continue;
            }

            $grupoId = null;

            // Projeta as parcelas que faltam nas próximas faturas (a pessoa deixou marcado na revisão).
            if ($parcela !== null && $cartao !== null && ($overrides['projetar'][$i] ?? false) === true) {
                $plano = $this->projector->plan($cartao, $lancamento, $competencia, $parcela, $valorComSinal);

                if ($plano !== []) {
                    $projecao = $this->projector->project($cartao, $documento->id, $item['descricao'] ?? 'Importado', $lancamento, $parcela, $plano, $valorComSinal, [
                        'member_id' => $documento->member_id,
                        'is_private' => $this->hiddenFromPartner($documento->member_id, null, $cartao),
                        'necessity' => $necessidade,
                        'category_id' => $categoriaId,
                        'subcategory_id' => $subcategoriaId,
                        'created_by_user_id' => $userId,
                    ]);

                    $grupoId = $projecao['group']->id;

                    foreach ($projecao['faturas'] as $futura) {
                        $faturasAfetadas[$futura->id] = $futura;
                    }
                }
            }

            ExpenseRecord::create([
                'member_id' => $documento->member_id,
                'is_private' => $this->hiddenFromPartner($documento->member_id, null, $cartao),
                'description' => $item['descricao'] ?? 'Importado',
                'necessity' => $necessidade,
                'is_refund' => $estorno,
                'category_id' => $categoriaId,
                'subcategory_id' => $subcategoriaId,
                'amount' => $valorComSinal,
                'expense_date' => $lancamento,
                'notes' => $nota,
                'credit_card_id' => $cartao?->id,
                'credit_card_invoice_id' => $fatura?->id,
                'installment_group_id' => $grupoId,
                'installment_number' => $estorno ? null : ($item['parcela_atual'] ?? null),
                'source_document_id' => $documento->id,
                'created_by_user_id' => $userId,
            ]);

            $criados++;
        }

        foreach ($faturasAfetadas as $fatura) {
            $this->invoiceService->recalculateTotal($fatura);
        }

        // A próxima rodada da mesma revisão continua na mesma fatura.
        if ($competencia !== null) {
            $documento->fill([
                'reference_year' => $competencia[0],
                'reference_month' => $competencia[1],
                'extraction_summary' => [...$documento->extraction_summary, 'fatura' => sprintf('%04d-%02d', ...$competencia)],
            ])->save();
        }

        return $criados;
    }

    /**
     * O lançamento que a linha da fatura vai atualizar, conferido de novo na hora de gravar (o id vem da revisão): do mesmo cartão,
     * ainda sem linha de fatura, na mesma parcela da mesma compra. Travado na leitura: duas revisões abertas não tomam o mesmo.
     *
     * @param  array{0: int, 1: int}  $parcela
     */
    private function claimExisting(string $id, CreditCard $cartao, array $parcela): ?ExpenseRecord
    {
        if ($id === '') {
            return null;
        }

        $registro = ExpenseRecord::query()->lockForUpdate()->with('installmentGroup')->find($id);

        if ($registro === null
            || $registro->credit_card_id !== $cartao->id
            || $registro->source_document_id !== null
            || (int) $registro->installment_number !== $parcela[0]
            || (int) $registro->installmentGroup?->total_installments !== $parcela[1]) {
            return null;
        }

        return $registro;
    }

    /** Busca de novo em vez de confiar no que a revisão viu — status pode ter mudado nesse meio-tempo. */
    /** A parcela escolhida na revisão, só se ainda estiver em aberto: dado de revisão velho não baixa parcela já paga. */
    /**
     * O lançamento importado herda a privacidade da conta ou do cartão: conta que não é conjunta e não é visível ao cônjuge esconde o que vem dela
     * (regra 2: lançamento gerado a partir de algo oculto nasce oculto). Sem dono (`member_id` nulo) não há de quem esconder.
     */
    public static function hiddenFromPartner(?string $memberId, ?BankAccount $conta, ?CreditCard $cartao): bool
    {
        if ($memberId === null) {
            return false;
        }

        foreach ([$conta, $cartao] as $origem) {
            if ($origem !== null && ! $origem->is_joint && ! $origem->visible_to_partner) {
                return true;
            }
        }

        return false;
    }

    private function debtInstallmentFor(?string $id): ?DebtInstallment
    {
        if (blank($id)) {
            return null;
        }

        $parcela = DebtInstallment::query()->with('debt')->find($id);

        return $parcela !== null && $parcela->status === DebtInstallmentStatus::Open ? $parcela : null;
    }

    /**
     * Cria a despesa da parcela (na categoria da dívida, que é a do momento), debita a conta como em qualquer despesa do extrato
     * e liga a parcela a ela.
     *
     * @param  array<string, mixed>  $item
     */
    private function pagamentoDeParcela(DocumentUpload $documento, array $item, DebtInstallment $parcela, string $valor, CarbonImmutable $data, ?BankAccount $conta, bool $mexeNoSaldo, string $userId): void
    {
        $divida = $parcela->debt;
        $pago = ltrim($valor, '-');

        $despesa = ExpenseRecord::create([
            'member_id' => $documento->member_id,
            // Oculta se a dívida é oculta ou se a conta de onde saiu é (mesma regra de DebtService::pay para a dívida).
            'is_private' => $divida->is_private || $this->hiddenFromPartner($documento->member_id, $conta, null),
            'description' => $item['descricao'] ?? 'Importado',
            'necessity' => $divida->necessity,
            'category_id' => $divida->category_id,
            'subcategory_id' => $divida->subcategory_id,
            'amount' => $pago,
            'expense_date' => $data,
            'bank_account_id' => $conta?->id,
            'affects_balance' => $mexeNoSaldo,
            'notes' => $this->notaDeOrigem($documento, $item),
            'source_document_id' => $documento->id,
            'created_by_user_id' => $userId,
        ]);

        if ($mexeNoSaldo) {
            $conta?->applyToBalance(bcmul($pago, '-1', Money::SCALE));
        }

        $this->debtService->linkExpense($parcela, $despesa, false);
    }

    private function fixedBillPaymentFor(?string $id): ?FixedBillPayment
    {
        return $id !== null ? FixedBillPayment::query()->find($id) : null;
    }

    /** Espelho de fixedBillPaymentFor() do lado receita. */
    private function recurringIncomeOccurrenceFor(?string $id): ?RecurringIncomeOccurrence
    {
        return $id !== null ? RecurringIncomeOccurrence::query()->find($id) : null;
    }

    /** @param array<string, array<int, string>> $overrides */
    /** Conta escolhida na revisão para esta linha, quando difere da do envio (só relatório de outro app). */
    private function contaDaLinha(array $overrides, int $i): ?BankAccount
    {
        $id = $overrides['conta'][$i] ?? '';

        return $id !== '' ? BankAccount::query()->find($id) : null;
    }

    /** De onde veio o lançamento, para a pessoa saber depois (só relatório de outro app). */
    private function notaDeOrigem(DocumentUpload $documento, array $item): ?string
    {
        if ($documento->document_type !== DocumentType::ExternalReport) {
            return null;
        }

        $categoria = implode(' / ', array_filter([trim((string) ($item['categoria_origem'] ?? '')), trim((string) ($item['subcategoria_origem'] ?? ''))]));

        return implode(' · ', array_filter([
            'Importado de '.($documento->institution_name ?: 'outro aplicativo'),
            $categoria !== '' ? 'categoria de origem: '.$categoria : null,
            isset($item['parcela_atual'], $item['parcela_total']) ? 'parcela '.$item['parcela_atual'].'/'.$item['parcela_total'] : null,
        ]));
    }

    private function overrideOr(array $overrides, string $chave, int $i, \Closure $default): string
    {
        $valor = $overrides[$chave][$i] ?? '';

        return $valor !== '' ? $valor : $default();
    }

    /** @param array<string, array<int, string>> $overrides */
    private function overrideOrNull(array $overrides, string $chave, int $i): ?string
    {
        $valor = $overrides[$chave][$i] ?? '';

        return $valor !== '' ? $valor : null;
    }

    /**
     * Casa a sugestão da IA com a taxonomia existente.
     *
     * Não cria categoria nova: a IA sugerindo "Mercado" quando já existe
     * "Alimentação" encheria o cadastro de sinônimos. Sem correspondência,
     * cai numa categoria neutra e o usuário reclassifica.
     */
    private function expenseCategory(?string $sugestao): string
    {
        if (filled($sugestao)) {
            $achada = ExpenseCategory::available()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($sugestao))])
                ->first();

            if ($achada !== null) {
                return $achada->id;
            }
        }

        return ExpenseCategory::available()->firstOrFail()->id;
    }

    private function incomeCategory(?string $sugestao): string
    {
        if (filled($sugestao)) {
            $achada = IncomeCategory::available()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($sugestao))])
                ->first();

            if ($achada !== null) {
                return $achada->id;
            }
        }

        return IncomeCategory::available()->firstOrFail()->id;
    }

    /** Data ilegível derruba o item, não a importação inteira. */
    private function parseDate(?string $valor): ?CarbonImmutable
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
}
