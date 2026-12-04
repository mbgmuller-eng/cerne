<?php

namespace App\Support\Imports;

use App\Enums\InvoiceStatus;
use App\Models\CreditCard;
use App\Models\CreditCardInvoice;
use App\Services\Extraction\InvoiceInstallmentProjector;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Para onde a importação vai levar o que a pessoa selecionou: a fatura (ou as faturas) que recebe as compras de uma
 * fatura de cartão, o período que um extrato cobre e as faturas que o extrato marca como pagas.
 *
 * Só calcula e descreve: a tela mostra o resultado antes do botão "Importar" e o servidor confere de novo na hora de
 * gravar. A conta de competência é a MESMA do DocumentCommitService (InvoiceInstallmentProjector::competenceOf), para o
 * aviso nunca dizer uma fatura e a importação gravar em outra.
 */
final class ImportDestination
{
    private const MESES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    /**
     * As faturas que as linhas selecionadas de uma fatura de cartão alimentam, da que recebe mais compras para a que recebe menos.
     *
     * @param  array<int, array<string, mixed>>  $itens  todas as linhas lidas do documento (a âncora das parcelas antigas sai delas)
     * @param  list<int>  $indices  as linhas selecionadas
     * @param  array<int, bool>  $estornos  decisão da revisão: estorno não tem parcela
     * @return list<array{year: int, month: int, closing: CarbonImmutable, due: CarbonImmutable, count: int, existing: ?CreditCardInvoice, paid: bool}>
     */
    public static function invoiceTargets(CreditCard $cartao, array $itens, array $indices, array $estornos = []): array
    {
        $projetor = app(InvoiceInstallmentProjector::class);
        $ancora = $projetor->anchor($cartao, $itens);
        $contagem = [];

        foreach ($indices as $i) {
            $data = InvoiceInstallmentProjector::parseDate($itens[$i]['data'] ?? null);

            if ($data === null) {
                continue;
            }

            $parcela = ($estornos[$i] ?? false) === true ? null : InvoiceInstallmentProjector::parcelaDe($itens[$i]);
            [$ano, $mes] = $projetor->competenceOf($cartao, $data, $parcela, $ancora);
            $chave = sprintf('%04d-%02d', $ano, $mes);
            $contagem[$chave] = ($contagem[$chave] ?? 0) + 1;
        }

        uksort($contagem, fn (string $a, string $b): int => $contagem[$b] <=> $contagem[$a] ?: strcmp($b, $a));

        $alvos = [];

        foreach ($contagem as $chave => $n) {
            $ano = (int) substr($chave, 0, 4);
            $mes = (int) substr($chave, 5, 2);
            $existente = CreditCardInvoice::query()->where('credit_card_id', $cartao->id)->where('year', $ano)->where('month', $mes)->first();

            $alvos[] = [
                'year' => $ano,
                'month' => $mes,
                'closing' => $existente !== null ? CarbonImmutable::instance($existente->closing_date) : $cartao->closingDateFor($ano, $mes),
                'due' => $existente !== null ? CarbonImmutable::instance($existente->due_date) : $cartao->dueDateFor($ano, $mes),
                'count' => $n,
                'existing' => $existente,
                'paid' => $existente?->status === InvoiceStatus::Paid,
            ];
        }

        return $alvos;
    }

    /**
     * O período de um extrato: do primeiro ao último lançamento lido, e quantos lançamentos selecionados caem em cada mês.
     *
     * @param  array<int, array<string, mixed>>  $itens
     * @param  list<int>  $indices
     * @return array{from: CarbonImmutable, to: CarbonImmutable, months: array<string, int>}|null  meses do mais frequente ao menos
     */
    public static function statementPeriod(array $itens, array $indices): ?array
    {
        $datas = [];

        foreach ($itens as $item) {
            $data = InvoiceInstallmentProjector::parseDate($item['data'] ?? null);

            if ($data !== null) {
                $datas[] = $data;
            }
        }

        if ($datas === []) {
            return null;
        }

        $meses = [];

        foreach ($indices as $i) {
            $data = InvoiceInstallmentProjector::parseDate($itens[$i]['data'] ?? null);

            if ($data !== null) {
                $chave = $data->format('Y-m');
                $meses[$chave] = ($meses[$chave] ?? 0) + 1;
            }
        }

        uksort($meses, fn (string $a, string $b): int => $meses[$b] <=> $meses[$a] ?: strcmp($b, $a));

        return [
            'from' => min($datas),
            'to' => max($datas),
            'months' => $meses,
        ];
    }

    /** "jan/2026" a partir de "2026-01". */
    public static function monthLabel(string $anoMes): string
    {
        return self::MESES[(int) substr($anoMes, 5, 2) - 1].'/'.substr($anoMes, 0, 4);
    }

    /** "R$ 2.340,00" para o texto do aviso (a mesma formatação do resto do app). */
    public static function money(string|int|float|null $valor): string
    {
        return Money::format(Money::parse($valor));
    }
}
