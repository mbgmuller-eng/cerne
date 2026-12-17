<?php

namespace App\Console\Commands;

use App\Services\Market\MarketIndexService;
use Illuminate\Console\Command;

/** CDI do dia e IPCA mensal do Banco Central. Roda todo dia às 03:04 (rotina `indices-de-mercado`). */
class UpdateMarketIndexes extends Command
{
    protected $signature = 'cerne:update-indexes';

    protected $description = 'Busca o CDI e o IPCA no Banco Central (usados na estimativa de rendimento dos objetivos)';

    public function handle(MarketIndexService $indices): int
    {
        $r = $indices->update();

        if ($r['cdi'] === null && $r['ipca'] === 0) {
            $this->components->error('O Banco Central não respondeu. Os índices anteriores continuam valendo.');

            return self::FAILURE;
        }

        $this->components->info($r['cdi'] !== null ? 'CDI de '.number_format((float) $r['cdi'], 2, ',', '.').'% ao ano.' : 'CDI: o Banco Central não respondeu.');
        $this->line("  Meses de IPCA gravados: {$r['ipca']}");

        return self::SUCCESS;
    }
}
