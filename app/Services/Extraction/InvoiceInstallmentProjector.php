<?php

namespace App\Services\Extraction;

use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Models\DocumentUpload;
use App\Models\ExpenseRecord;
use App\Models\InstallmentGroup;
use App\Services\InvoiceService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Compra parcelada lida numa fatura de cartão ("NETSHOES 03/10").
 *
 * A fatura só traz a parcela do mês. As restantes já são dívida: este serviço as cria nas faturas seguintes, como
 * lançamentos comuns ligados a um grupo de parcelas (o mesmo modelo de uma compra parcelada cadastrada à mão), e, quando a
 * fatura do mês seguinte chega, devolve o lançamento que ela deve atualizar em vez de criar outro.
 *
 * Nada aqui decide sozinho: a revisão mostra a projeção e o casamento, e só o que a pessoa confirmou chega a gravar (regra 5).
 */
class InvoiceInstallmentProjector
{
    /** Quanto o valor da parcela pode variar entre uma fatura e outra (IOF, arredondamento) para ainda ser "a mesma compra". */
    private const VALUE_TOLERANCE = '1.00';

    /** Folga em torno do ciclo: o fechamento real do banco pode diferir em poucos dias do cadastrado no cartão. */
    private const CLOSING_SLACK_DAYS = 5;

    /** Quanto o vencimento impresso pode diferir do calculado pelo cadastro do cartão (fim de semana, feriado, dia mudado). */
    private const DUE_TOLERANCE_DAYS = 15;

    public function __construct(private readonly InvoiceService $invoices) {}

    /**
     * "3/10" lido pela IA: [3, 10]. Nulo se a linha não indica parcelamento ou se os números não fazem sentido.
     *
     * @param  array<string, mixed>  $item
     * @return array{0: int, 1: int}|null
     */
    public static function parcelaDe(array $item): ?array
    {
        $atual = $item['parcela_atual'] ?? null;
        $total = $item['parcela_total'] ?? null;

        if (! is_numeric($atual) || ! is_numeric($total)) {
            return null;
        }

        $atual = (int) $atual;
        $total = (int) $total;

        if ($atual < 1 || $total < 2 || $atual > $total || $total > (int) config('cerne.installments.max')) {
            return null;
        }

        return [$atual, $total];
    }

    /**
     * A fatura que o documento é, [ano, mês]. Um arquivo de fatura é UMA fatura: tudo o que está nele é cobrado nela, mesmo a
     * linha com data antiga (parcela, encargo ou IOF de um parcelamento trazem a data em que ele foi feito).
     *
     * Vale a que a pessoa já usou numa rodada anterior da mesma revisão; senão, o vencimento lido no documento; senão, as compras.
     *
     * @return array{0: int, 1: int}
     */
    public function periodOf(CreditCard $cartao, DocumentUpload $documento): array
    {
        $salva = (string) ($documento->extraction_summary['fatura'] ?? '');

        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $salva, $partes) === 1) {
            return [(int) $partes[1], (int) $partes[2]];
        }

        $vencimento = self::parseDate($documento->extraction_summary['vencimento_fatura'] ?? null);

        return ($vencimento !== null ? $this->periodByDueDate($cartao, $vencimento) : null)
            ?? $this->periodByPurchases($cartao, $documento->extractedItems());
    }

    /**
     * A data em que a linha é lançada: a dela, se está no ciclo da fatura; senão, um dia do mês da fatura, para o gasto contar no
     * fluxo de caixa de quando é cobrado. Parcela a partir da 2ª não tem folga: a data dela é a da compra original.
     *
     * @param  array{0: int, 1: int}  $competencia
     * @param  array{0: int, 1: int}|null  $parcela
     */
    public function bookingDate(CreditCard $cartao, array $competencia, CarbonImmutable $data, ?array $parcela): CarbonImmutable
    {
        [$ano, $mes] = $competencia;
        $anterior = CarbonImmutable::create($ano, $mes, 1)->subMonth();
        $inicio = $cartao->closingDateFor($anterior->year, $anterior->month)->addDay();
        $fim = $cartao->closingDateFor($ano, $mes);
        $folga = $parcela !== null && $parcela[0] > 1 ? 0 : self::CLOSING_SLACK_DAYS;

        if ($data->betweenIncluded($inicio->subDays($folga), $fim->addDays($folga))) {
            return $data;
        }

        return $this->dateInInvoice($cartao, $ano, $mes, $data->day);
    }

    /** @return array{0: int, 1: int}|null a competência cujo vencimento é o impresso (ou o mais próximo dele) */
    private function periodByDueDate(CreditCard $cartao, CarbonImmutable $vencimento): ?array
    {
        $existente = CreditCardInvoice::query()
            ->where('credit_card_id', $cartao->id)
            ->whereDate('due_date', $vencimento->toDateString())
            ->first();

        if ($existente !== null) {
            return [$existente->year, $existente->month];
        }

        $melhor = null;
        $distancia = self::DUE_TOLERANCE_DAYS + 1;

        // O vencimento cai no mês da competência ou no seguinte.
        foreach ([0, 1, 2] as $atras) {
            $mes = $vencimento->startOfMonth()->subMonths($atras);
            $dias = (int) abs($cartao->dueDateFor($mes->year, $mes->month)->diffInDays($vencimento->startOfDay()));

            if ($dias < $distancia) {
                $distancia = $dias;
                $melhor = [$mes->year, $mes->month];
            }
        }

        return $melhor;
    }

    /**
     * Sem vencimento lido: a competência das compras mais recentes. Entre a mais recente e a anterior vale a que tem mais compras
     * (fechamento do banco um pouco depois do cadastrado). Linhas antigas ficam para trás sem pesar na escolha.
     *
     * @param  array<int, array<string, mixed>>  $itens
     * @return array{0: int, 1: int}
     */
    private function periodByPurchases(CreditCard $cartao, array $itens): array
    {
        $contagem = [];

        foreach ($itens as $item) {
            $data = self::parseDate($item['data'] ?? null);
            $parcela = self::parcelaDe($item);

            // Estorno não diz em que fatura está; parcela antiga traz a data da compra original.
            if ($data === null || (float) Money::parse($item['valor'] ?? 0) < 0 || ($parcela !== null && $parcela[0] > 1)) {
                continue;
            }

            [$ano, $mes] = $cartao->billingPeriodFor($data);
            $chave = $ano * 12 + $mes - 1;
            $contagem[$chave] = ($contagem[$chave] ?? 0) + 1;
        }

        if ($contagem === []) {
            // Só parcelas antigas e estornos: a última fatura que já fechou.
            [$ano, $mes] = $cartao->billingPeriodFor(CarbonImmutable::today());
            $fechada = CarbonImmutable::create($ano, $mes, 1)->subMonth();

            return [$fechada->year, $fechada->month];
        }

        $ultima = max(array_keys($contagem));
        $chave = ($contagem[$ultima - 1] ?? 0) > $contagem[$ultima] ? $ultima - 1 : $ultima;

        return [intdiv($chave, 12), $chave % 12 + 1];
    }

    /**
     * As parcelas que faltam depois da desta linha, uma por fatura seguinte. É a MESMA conta que grava (`project`) e que o
     * aviso "Ao importar" mostra. Fatura que já não aceita compra (fechada ou paga) fica de fora: aquele mês já foi cobrado.
     *
     * @param  array{0: int, 1: int}  $competencia  a fatura desta linha
     * @param  array{0: int, 1: int}  $parcela  [atual, total]
     * @return list<array{numero: int, ano: int, mes: int, data: CarbonImmutable, valor: string}>
     */
    public function plan(CreditCard $cartao, CarbonImmutable $data, array $competencia, array $parcela, string $valor): array
    {
        [$atual, $total] = $parcela;
        $valor = ltrim(Money::parse($valor), '-');
        $base = CarbonImmutable::create($competencia[0], $competencia[1], 1);
        $linhas = [];

        for ($j = 1; $j <= $total - $atual; $j++) {
            $alvo = $base->addMonthsNoOverflow($j);
            $fatura = CreditCardInvoice::query()
                ->where('credit_card_id', $cartao->id)->where('year', $alvo->year)->where('month', $alvo->month)->first();

            if ($fatura !== null && ! $fatura->status->acceptsNewExpenses()) {
                continue;
            }

            $linhas[] = [
                'numero' => $atual + $j,
                'ano' => $alvo->year,
                'mes' => $alvo->month,
                // Dentro do mês da fatura e até o fechamento: assim a data e a fatura contam a mesma história.
                'data' => $this->dateInInvoice($cartao, $alvo->year, $alvo->month, $data->day),
                'valor' => $valor,
            ];
        }

        return $linhas;
    }

    /**
     * Cria o grupo da compra e as parcelas restantes. Chamado de dentro da transação da importação.
     *
     * @param  array{0: int, 1: int}  $parcela
     * @param  list<array{numero: int, ano: int, mes: int, data: CarbonImmutable, valor: string}>  $plano
     * @param  array<string, mixed>  $base  member_id, is_private, necessity, category_id, subcategory_id, created_by_user_id
     * @return array{group: InstallmentGroup, faturas: list<CreditCardInvoice>}
     */
    public function project(CreditCard $cartao, string $documentoId, string $descricao, CarbonImmutable $data, array $parcela, array $plano, string $valor, array $base): array
    {
        [$atual, $total] = $parcela;
        $valor = ltrim(Money::parse($valor), '-');
        $limpa = self::cleanDescription($descricao);

        $grupo = InstallmentGroup::create([
            'description' => $limpa,
            'total_amount' => bcmul($valor, (string) $total, 2),
            'total_installments' => $total,
            'installment_amount' => $valor,
            'first_installment_date' => $data->subMonthsNoOverflow($atual - 1),
            'credit_card_id' => $cartao->id,
            'created_by_user_id' => $base['created_by_user_id'] ?? null,
        ]);

        $faturas = [];

        foreach ($plano as $linha) {
            $fatura = $this->invoices->ensureInvoice($cartao, $linha['ano'], $linha['mes']);
            $faturas[$fatura->id] = $fatura;

            ExpenseRecord::create([
                ...$base,
                'description' => $limpa.' ('.$linha['numero'].'/'.$total.')',
                'amount' => $linha['valor'],
                'expense_date' => $linha['data'],
                'credit_card_id' => $cartao->id,
                'credit_card_invoice_id' => $fatura->id,
                'installment_group_id' => $grupo->id,
                'installment_number' => $linha['numero'],
                'projected_from_document_id' => $documentoId,
            ]);
        }

        return ['group' => $grupo, 'faturas' => array_values($faturas)];
    }

    /**
     * O lançamento já criado (por uma importação anterior ou cadastrado à mão como compra parcelada) que esta linha da fatura
     * deve atualizar em vez de duplicar: mesmo cartão, mesma parcela, mesmo total de parcelas, valor próximo e ainda sem
     * linha de fatura. Havendo mais de um, o de nome mais parecido. Só sugestão: a revisão deixa a pessoa recusar.
     *
     * @param  array{0: int, 1: int}  $parcela
     */
    public function claimable(CreditCard $cartao, string $descricao, array $parcela, string $valor): ?ExpenseRecord
    {
        [$atual, $total] = $parcela;
        $valor = ltrim(Money::parse($valor), '-');

        $candidatos = ExpenseRecord::query()
            ->where('credit_card_id', $cartao->id)
            ->where('installment_number', $atual)
            ->whereNull('source_document_id')
            ->whereHas('installmentGroup', fn ($q) => $q->where('total_installments', $total))
            ->with('installmentGroup')
            ->get()
            ->filter(fn (ExpenseRecord $e) => $this->closeValue((string) $e->amount, $valor))
            ->map(fn (ExpenseRecord $e) => ['registro' => $e, 'nome' => self::similarity($e->installmentGroup->description, $descricao)]);

        // Valor igual e total igual já é pista forte; com mais de um, o nome decide.
        $melhor = $candidatos->sortByDesc('nome')->first();

        return $melhor['registro'] ?? null;
    }

    /**
     * A compra já tem as parcelas seguintes lançadas (cadastrada à mão, ou projetada por outra importação)? Então não se projeta
     * de novo. Mesma compra = mesmo cartão, mesmo total de parcelas, valor da parcela próximo e nome parecido.
     *
     * @param  array{0: int, 1: int}  $parcela
     */
    public function alreadyRegistered(CreditCard $cartao, string $descricao, array $parcela, string $valor): bool
    {
        [$atual, $total] = $parcela;
        $valor = ltrim(Money::parse($valor), '-');

        return InstallmentGroup::query()
            ->where('credit_card_id', $cartao->id)
            ->where('total_installments', $total)
            ->whereHas('installments', fn ($q) => $q->where('installment_number', '>', $atual))
            ->get()
            ->contains(fn (InstallmentGroup $g) => $this->closeValue((string) $g->installment_amount, $valor)
                && self::similarity($g->description, $descricao) >= 50);
    }

    private function closeValue(string $a, string $b): bool
    {
        return bccomp(ltrim(bcsub($a, $b, 2), '-'), self::VALUE_TOLERANCE, 2) <= 0;
    }

    private function dateInInvoice(CreditCard $cartao, int $ano, int $mes, int $dia): CarbonImmutable
    {
        $primeiro = CarbonImmutable::create($ano, $mes, 1);
        $limite = min($dia, $cartao->closing_day, $primeiro->daysInMonth);

        return $primeiro->setDay(max(1, $limite))->startOfDay();
    }

    /** O texto da linha sem o "03/10" / "PARC 3/10", para o nome da compra no grupo e nas parcelas. */
    public static function cleanDescription(string $descricao): string
    {
        $limpa = preg_replace('/\b(?:parc(?:ela)?\.?\s*)?\d{1,2}\s*(?:\/|de)\s*\d{1,2}\b/iu', ' ', $descricao) ?? $descricao;
        $limpa = trim(preg_replace('/\s+/u', ' ', $limpa) ?? $limpa, " \t-*.");

        return $limpa !== '' ? mb_substr($limpa, 0, 200) : mb_substr(trim($descricao), 0, 200);
    }

    /** 0 a 100: quanto dois nomes de compra se parecem (sem acento, sem "parcela 3/10", por palavras e por trechos). */
    public static function similarity(string $a, string $b): int
    {
        $a = self::normalize($a);
        $b = self::normalize($b);

        if ($a === '' || $b === '') {
            return 0;
        }

        similar_text($a, $b, $percentual);

        $pa = array_filter(explode(' ', $a), fn (string $p) => mb_strlen($p) >= 3);
        $pb = array_filter(explode(' ', $b), fn (string $p) => mb_strlen($p) >= 3);
        $comuns = count(array_intersect($pa, $pb));
        $porPalavra = $pa !== [] && $pb !== [] ? 100 * $comuns / min(count($pa), count($pb)) : 0;
        $contem = str_contains($a, $b) || str_contains($b, $a) ? 100 : 0;

        return (int) round(max($percentual, $porPalavra, $contem));
    }

    private static function normalize(string $texto): string
    {
        $texto = Str::of(self::cleanDescription($texto))->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->toString();

        return $texto;
    }

    public static function parseDate(?string $valor): ?CarbonImmutable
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
