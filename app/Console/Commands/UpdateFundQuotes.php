<?php

namespace App\Console\Commands;

use App\Services\Market\FundQuoteService;
use Illuminate\Console\Command;

/** Cotas de fechamento dos fundos cadastrados, nos dados abertos da CVM. Roda todo dia às 04:40 (rotina `cotas-de-fundos`). */
class UpdateFundQuotes extends Command
{
    protected $signature = 'cerne:update-fund-quotes {--cnpj= : só este CNPJ (14 dígitos), com o histórico completo}';

    protected $description = 'Busca na CVM o histórico de cotas dos fundos cadastrados nos investimentos';

    public function handle(FundQuoteService $service): int
    {
        $cnpj = preg_replace('/\D/', '', (string) $this->option('cnpj'));
        $lista = $cnpj !== '' ? [$cnpj] : $service->activeCnpjs();

        if ($lista === []) {
            $this->components->info('Nenhum fundo cadastrado nos investimentos.');

            return self::SUCCESS;
        }

        $r = $service->sync($lista, completo: $cnpj !== '');
        $apagadas = $cnpj === '' ? $service->prune() : 0;

        $this->components->info(count($lista).' fundo(s): '.$r['months'].' arquivo(s) mensal(is) lido(s), '.$r['rows'].' cota(s) gravada(s), '.$apagadas.' antiga(s) apagada(s).');

        return self::SUCCESS;
    }
}
