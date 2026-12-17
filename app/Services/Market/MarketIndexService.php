<?php

namespace App\Services\Market;

use App\Models\CdiRate;
use App\Models\IpcaRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * CDI do dia (série 12 do Banco Central) e IPCA mensal (série 433), buscados uma vez por dia (rotina `indices-de-mercado`) e guardados.
 * Servem para estimar o rendimento de investimento pós-fixado ligado a um objetivo: "CDI 108%" e "IPCA + 6%" precisam de um CDI e de um IPCA.
 * Se o Banco Central não responder, valem os últimos conhecidos e o `cerne:check` avisa quando passam do prazo.
 *
 * O IPCA do FUTURO não existe: a estimativa é a média composta do IPCA desde a data em que o investimento começou até o último mês divulgado
 * (decisão do dono, 2026-12-17), e sempre aparece rotulada como estimativa.
 */
class MarketIndexService
{
    private const SOURCE = 'bcb';

    /** O CDI é diário: mais velho que isto já não responde "quanto é o CDI hoje". */
    public const CDI_STALE_AFTER_DAYS = 7;

    /** O IPCA sai uma vez por mês, com alguns dias de atraso: dois meses e meio sem novidade é sinal de rotina parada. */
    public const IPCA_STALE_AFTER_DAYS = 75;

    /** Meses mínimos de IPCA desde o início do investimento para a média valer; com menos, usa os últimos 12 meses. */
    public const IPCA_MIN_MONTHS = 6;

    /** Dias úteis do ano na conversão do CDI diário para o anual (convenção do mercado). */
    private const BUSINESS_DAYS = 252;

    /**
     * Busca e grava o CDI do dia e o IPCA mensal. Idempotente: índices únicos pela data e pelo mês, então rodar de novo só atualiza.
     *
     * @return array{cdi: ?string, ipca: int} o CDI anual gravado (nulo se não veio) e quantos meses de IPCA foram gravados
     */
    public function update(?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();

        return ['cdi' => $this->updateCdi(), 'ipca' => $this->updateIpca($hoje)];
    }

    private function updateCdi(): ?string
    {
        $linha = $this->fetch('sgs.12/dados/ultimos/1', [])[0] ?? null;
        $diario = is_array($linha) && isset($linha['valor']) ? (float) $linha['valor'] : 0.0;
        $data = is_array($linha) ? $this->date($linha['data'] ?? '') : null;

        // CDI diário de verdade fica perto de 0,05%: fora de 0,001% a 0,5% é resposta estranha e não vale.
        if ($data === null || $diario < 0.001 || $diario > 0.5) {
            return null;
        }

        $anual = number_format(((1 + $diario / 100) ** self::BUSINESS_DAYS - 1) * 100, 4, '.', '');

        CdiRate::upsert(
            [['rate_date' => $data->toDateString(), 'daily_percent' => number_format($diario, 6, '.', ''), 'annual_percent' => $anual, 'source' => self::SOURCE, 'created_at' => now(), 'updated_at' => now()]],
            ['rate_date'],
            ['daily_percent', 'annual_percent', 'source', 'updated_at'],
        );

        return $anual;
    }

    private function updateIpca(CarbonImmutable $hoje): int
    {
        $linhas = $this->fetch('sgs.433/dados', ['dataInicial' => '01/01/2015', 'dataFinal' => $hoje->format('d/m/Y')]);
        $gravar = [];

        foreach ($linhas as $linha) {
            $data = is_array($linha) ? $this->date($linha['data'] ?? '') : null;
            $valor = is_array($linha) && isset($linha['valor']) && is_numeric($linha['valor']) ? (float) $linha['valor'] : null;

            // IPCA mensal de verdade fica entre -2% e 5%: fora disso é erro da resposta.
            if ($data === null || $valor === null || $valor < -2 || $valor > 5) {
                continue;
            }

            $gravar[] = ['ref_year' => $data->year, 'ref_month' => $data->month, 'monthly_percent' => number_format($valor, 2, '.', ''), 'source' => self::SOURCE, 'created_at' => now(), 'updated_at' => now()];
        }

        foreach (array_chunk($gravar, 200) as $parte) {
            IpcaRate::upsert($parte, ['ref_year', 'ref_month'], ['monthly_percent', 'source', 'updated_at']);
        }

        return count($gravar);
    }

    /** O CDI mais recente, em % ao ano; nulo se nunca houve (antes da primeira rodada). */
    public function latestCdiAnnual(): ?string
    {
        $valor = CdiRate::query()->orderByDesc('rate_date')->value('annual_percent');

        return $valor === null ? null : (string) $valor;
    }

    /**
     * O IPCA estimado para daqui para frente, em % ao ano: a média composta mensal desde o mês de `$desde` (o início do investimento) até o último mês
     * divulgado, levada a 12 meses. Com menos de IPCA_MIN_MONTHS de história (ou sem a data de início), usa os últimos 12 meses.
     *
     * @return array{annual: string, months: int, from: string, to: string, fallback: bool}|null nulo sem nenhum IPCA guardado
     */
    public function ipcaAnnualEstimate(?CarbonImmutable $desde): ?array
    {
        $ultimo = IpcaRate::query()->orderByDesc('ref_year')->orderByDesc('ref_month')->first(['ref_year', 'ref_month']);

        if ($ultimo === null) {
            return null;
        }

        $fim = CarbonImmutable::create($ultimo->ref_year, $ultimo->ref_month, 1);
        $inicio = $desde !== null ? $desde->startOfMonth() : null;
        $fallback = $inicio === null || $inicio->greaterThan($fim) || (int) $inicio->diffInMonths($fim) + 1 < self::IPCA_MIN_MONTHS;

        if ($fallback) {
            $inicio = $fim->subMonths(11);
        }

        $meses = IpcaRate::query()
            ->whereRaw('(ref_year * 12 + ref_month) >= ?', [$inicio->year * 12 + $inicio->month])
            ->whereRaw('(ref_year * 12 + ref_month) <= ?', [$fim->year * 12 + $fim->month])
            ->get(['monthly_percent']);

        if ($meses->isEmpty()) {
            return null;
        }

        $fator = 1.0;

        foreach ($meses as $mes) {
            $fator *= 1 + (float) $mes->monthly_percent / 100;
        }

        $anual = ($fator ** (12 / $meses->count()) - 1) * 100;

        return [
            'annual' => number_format($anual, 4, '.', ''),
            'months' => $meses->count(),
            'from' => $inicio->format('Y-m'),
            'to' => $fim->format('Y-m'),
            'fallback' => $fallback,
        ];
    }

    /** O CDI e o IPCA estão em dia? Para o `cerne:check`. */
    public function isFresh(?CarbonImmutable $hoje = null): bool
    {
        $hoje ??= CarbonImmutable::today();
        $cdi = CdiRate::query()->max('rate_date');
        $ipca = IpcaRate::query()->orderByDesc('ref_year')->orderByDesc('ref_month')->first(['ref_year', 'ref_month']);

        return $cdi !== null && $ipca !== null
            && CarbonImmutable::parse($cdi)->diffInDays($hoje) <= self::CDI_STALE_AFTER_DAYS
            && CarbonImmutable::create($ipca->ref_year, $ipca->ref_month, 1)->endOfMonth()->diffInDays($hoje) <= self::IPCA_STALE_AFTER_DAYS;
    }

    /** @return list<mixed> */
    private function fetch(string $caminho, array $consulta): array
    {
        try {
            $resposta = Http::timeout(20)->acceptJson()
                ->get('https://api.bcb.gov.br/dados/serie/bcdata.'.$caminho, ['formato' => 'json'] + $consulta)->throw()->json();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        return is_array($resposta) ? array_values($resposta) : [];
    }

    private function date(string $texto): ?CarbonImmutable
    {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $texto, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1])->startOfDay();
    }
}
