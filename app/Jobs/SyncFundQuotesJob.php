<?php

namespace App\Jobs;

use App\Services\Market\FundQuoteService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Busca na CVM o histórico de cotas de um fundo recém-cadastrado (13 meses). A rotina `cotas-de-fundos` mantém os dias seguintes. */
class SyncFundQuotesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 2;

    public function __construct(public string $cnpj) {}

    public function handle(FundQuoteService $service): void
    {
        $service->sync([$this->cnpj], completo: true);
    }
}
