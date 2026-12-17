<?php

namespace App\Services\Market;

use App\Models\FundQuote;
use App\Models\InvestmentRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Cota de fechamento de cada mês dos fundos que alguém cadastrou (CNPJ no investimento), vinda dos dados abertos da CVM
 * (`inf_diario_fi_AAAAMM.zip`, a cota diária de todos os fundos). Só o que a rotina `cotas-de-fundos` e o cadastro pedem é guardado: um arquivo
 * mensal tem ~50 MB e centenas de milhares de linhas, então ele é lido em fluxo (nunca inteiro na memória) e filtrado pelos CNPJs pedidos.
 *
 * Nunca se usa o maisretorno.com (os Termos de Uso proíbem a extração automatizada); a CVM é a fonte oficial e gratuita.
 * O CNPJ de fundo é dado público: o que sai do Cerne são só os arquivos que baixamos, nada do usuário.
 */
class FundQuoteService
{
    public const MONTHS = 13;

    private const URL = 'https://dados.cvm.gov.br/dados/FI/DOC/INF_DIARIO/DADOS/inf_diario_fi_%s.zip';

    /** Cota mais antiga que isto (meses) já não serve a nenhuma estimativa. */
    private const KEEP_MONTHS = 24;

    /**
     * Busca as cotas de fechamento dos CNPJs pedidos nos últimos MONTHS meses.
     *
     * Mês atual e anterior sempre se refazem (o atual muda todo dia; o anterior pode ter sido fechado depois). Um mês mais antigo só se baixa se
     * falta: com `$completo` (cadastro novo) todo mês sem cota; sem ele (rotina diária), só os buracos entre a primeira e a última cota já guardadas,
     * para um CNPJ que a CVM não conhece não custar 13 downloads por dia.
     *
     * @param  list<string>  $cnpjs  14 dígitos
     * @return array{months: int, rows: int}
     */
    public function sync(array $cnpjs, bool $completo = false, ?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();
        $cnpjs = array_values(array_unique(array_filter($cnpjs, fn ($c) => preg_match('/^\d{14}$/', (string) $c) === 1)));

        if ($cnpjs === []) {
            return ['months' => 0, 'rows' => 0];
        }

        $conhecidos = FundQuote::query()->whereIn('fund_cnpj', $cnpjs)->get(['fund_cnpj', 'ref_year', 'ref_month'])
            ->groupBy('fund_cnpj')->map(fn ($linhas) => $linhas->map(fn ($l) => $l->ref_year * 12 + $l->ref_month)->unique()->values()->all());

        $meses = 0;
        $linhas = 0;

        for ($i = 0; $i < self::MONTHS; $i++) {
            $mes = $hoje->startOfMonth()->subMonths($i);
            $indice = $mes->year * 12 + $mes->month;
            $pedir = [];

            foreach ($cnpjs as $cnpj) {
                $tem = $conhecidos->get($cnpj, []);

                if ($i <= 1 || ($completo && ! in_array($indice, $tem, true)) || ($tem !== [] && ! in_array($indice, $tem, true) && $indice > min($tem) && $indice < max($tem))) {
                    $pedir[$cnpj] = true;
                }
            }

            if ($pedir === []) {
                continue;
            }

            $achadas = $this->readMonth($mes, $pedir);

            if ($achadas === null) {
                continue;
            }

            $meses++;
            $linhas += count($achadas);

            if ($achadas !== []) {
                FundQuote::upsert($achadas, ['fund_cnpj', 'subclass', 'ref_year', 'ref_month'], ['quote_date', 'quota', 'updated_at']);
            }
        }

        return ['months' => $meses, 'rows' => $linhas];
    }

    /** Os CNPJs de fundo dos investimentos ativos, de todos os perfis (a rotina diária trabalha para todos de uma vez). @return list<string> */
    public function activeCnpjs(): array
    {
        return InvestmentRecord::withoutProfileScope()->whereNotNull('fund_cnpj')->where('is_active', true)->distinct()->pluck('fund_cnpj')->all();
    }

    /** Apaga cota velha demais e de CNPJ que nenhum investimento usa mais. */
    public function prune(?CarbonImmutable $hoje = null): int
    {
        $hoje ??= CarbonImmutable::today();
        $limite = $hoje->startOfMonth()->subMonths(self::KEEP_MONTHS);
        $emUso = InvestmentRecord::withoutProfileScope()->whereNotNull('fund_cnpj')->distinct()->pluck('fund_cnpj')->all();

        return FundQuote::query()
            ->where(fn ($q) => $q->whereRaw('(ref_year * 12 + ref_month) < ?', [$limite->year * 12 + $limite->month])->orWhereNotIn('fund_cnpj', $emUso))
            ->delete();
    }

    /**
     * Lê o arquivo do mês e devolve, por CNPJ pedido e subclasse, a última cota do mês pronta para gravar.
     * Nulo se o arquivo não existe (mês ainda não publicado) ou não pôde ser lido; vazio se nenhum CNPJ pedido está nele.
     *
     * @param  array<string, true>  $pedir  CNPJs (14 dígitos) como chaves
     * @return list<array<string, mixed>>|null
     */
    private function readMonth(CarbonImmutable $mes, array $pedir): ?array
    {
        $pasta = storage_path('app/tmp');
        File::ensureDirectoryExists($pasta);
        $arquivo = $pasta.'/cvm-'.$mes->format('Ym').'-'.bin2hex(random_bytes(4)).'.zip';

        try {
            $resposta = Http::timeout(300)->sink($arquivo)->get(sprintf(self::URL, $mes->format('Ym')));

            if (! $resposta->successful() || ! is_file($arquivo) || filesize($arquivo) === 0) {
                return null;
            }

            return $this->scan($arquivo, $mes, $pedir);
        } catch (\Throwable $e) {
            report($e);

            return null;
        } finally {
            if (is_file($arquivo)) {
                @unlink($arquivo);
            }
        }
    }

    /** @param array<string, true> $pedir @return list<array<string, mixed>>|null */
    private function scan(string $arquivo, CarbonImmutable $mes, array $pedir): ?array
    {
        $zip = new \ZipArchive;

        if ($zip->open($arquivo) !== true || $zip->numFiles < 1) {
            return null;
        }

        $fluxo = $zip->getStream((string) $zip->getNameIndex(0));

        if ($fluxo === false) {
            $zip->close();

            return null;
        }

        $cabecalho = array_map('trim', explode(';', (string) fgets($fluxo)));
        $iCnpj = $this->column($cabecalho, ['CNPJ_FUNDO_CLASSE', 'CNPJ_FUNDO']);
        $iSub = $this->column($cabecalho, ['ID_SUBCLASSE']);
        $iData = $this->column($cabecalho, ['DT_COMPTC']);
        $iCota = $this->column($cabecalho, ['VL_QUOTA']);

        if ($iCnpj === null || $iData === null || $iCota === null) {
            fclose($fluxo);
            $zip->close();

            return null;
        }

        /** @var array<string, array{date: string, quota: string}> $melhor */
        $melhor = [];

        while (($linha = fgets($fluxo)) !== false) {
            $c = explode(';', $linha);
            $cnpj = preg_replace('/\D/', '', $c[$iCnpj] ?? '');

            if (! isset($pedir[$cnpj]) || ! isset($c[$iData], $c[$iCota])) {
                continue;
            }

            $cota = trim($c[$iCota]);

            if (! is_numeric($cota) || (float) $cota <= 0) {
                continue;
            }

            $sub = $iSub !== null ? mb_substr(trim($c[$iSub] ?? ''), 0, 40) : '';
            $chave = $cnpj.'|'.$sub;

            if (! isset($melhor[$chave]) || $c[$iData] > $melhor[$chave]['date']) {
                $melhor[$chave] = ['date' => $c[$iData], 'quota' => $cota];
            }
        }

        fclose($fluxo);
        $zip->close();

        $saida = [];

        foreach ($melhor as $chave => $v) {
            [$cnpj, $sub] = explode('|', $chave, 2);
            $saida[] = [
                'fund_cnpj' => $cnpj, 'subclass' => $sub, 'ref_year' => $mes->year, 'ref_month' => $mes->month,
                'quote_date' => $v['date'], 'quota' => number_format((float) $v['quota'], 10, '.', ''), 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        return $saida;
    }

    /** @param list<string> $cabecalho @param list<string> $nomes */
    private function column(array $cabecalho, array $nomes): ?int
    {
        foreach ($nomes as $nome) {
            $i = array_search($nome, $cabecalho, true);

            if ($i !== false) {
                return (int) $i;
            }
        }

        return null;
    }
}
