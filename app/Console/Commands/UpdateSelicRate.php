<?php

namespace App\Console\Commands;

use App\Services\SelicRateService;
use Illuminate\Console\Command;

/** Meta Selic do dia e novo valor dos objetivos de aposentadoria que a usam. Roda todo dia às 03:02 (rotina `selic`). */
class UpdateSelicRate extends Command
{
    protected $signature = 'cerne:update-selic';

    protected $description = 'Busca a meta Selic no Banco Central e atualiza o valor dos objetivos de aposentadoria';

    public function handle(SelicRateService $selic): int
    {
        $r = $selic->update();

        if ($r === null) {
            $this->components->error('O Banco Central não respondeu. A taxa anterior continua valendo.');

            return self::FAILURE;
        }

        $this->components->info('Meta Selic de '.number_format((float) $r['annual'], 2, ',', '.').'% ao ano = '.number_format((float) $r['monthly'], 4, ',', '.').'% ao mês.');
        $this->line("  Objetivos de aposentadoria com o valor alterado: {$r['goals']}");

        return self::SUCCESS;
    }
}
