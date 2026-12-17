<?php

namespace App\Console\Commands;

use App\Enums\FixedBillPaymentStatus;
use App\Enums\InvoiceStatus;
use App\Models\CreditCardInvoice;
use App\Models\ExpenseRecord;
use App\Models\FixedBill;
use App\Models\FixedBillPayment;
use App\Services\FixedBillService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Limpa os vencimentos que a tela de Contas fixas gerou sem querer ao navegar para meses em que a conta ainda não existia (e o que isso lançou nas
 * faturas de cartão). Mexe SÓ em conta que não vem de dívida. O padrão é simular: roda a limpeza de verdade dentro de uma transação e desfaz.
 *
 *   php artisan cerne:clean-fixed-bill-history            # simulação: lista o que sairia e desfaz tudo
 *   php artisan cerne:clean-fixed-bill-history --apply    # grava
 *
 * O que sai:
 *  1. vencimento em aberto, vencido ou pulado de ANTES do mês em que a conta começa (`starts_on`);
 *  2. vencimento PAGO antes do início que o Cerne lançou sozinho no cartão (pago no próprio dia do vencimento, conta de valor fixo): o lançamento da fatura
 *     é excluído, o total da fatura é refeito e a fatura que ficou vazia sai. Pago de outro jeito (alguém clicou em "Pagar") só é listado, nunca mexido;
 *  3. vencimento em aberto além do horizonte da tela (12 meses à frente);
 *  4. "pulada" que a exclusão da conta deixou do mês da exclusão em diante.
 * O que foi pago e o histórico até o mês de cada conta ficam.
 */
class CleanFixedBillHistory extends Command
{
    protected $signature = 'cerne:clean-fixed-bill-history {--apply : grava de verdade (sem isto, só simula e desfaz)} {--profile= : só este perfil}';

    protected $description = 'Remove vencimentos de contas fixas gerados antes de a conta existir (simulação por padrão)';

    private int $antesDoInicio = 0;

    private int $pagosNoCartao = 0;

    private int $alemDoHorizonte = 0;

    private int $puladasDaExclusao = 0;

    private int $faturasVazias = 0;

    /** @var list<array<int, string>> */
    private array $linhas = [];

    /** @var list<array<int, string>> */
    private array $pagosParaConferir = [];

    public function handle(FixedBillService $servico): int
    {
        $aplicar = (bool) $this->option('apply');
        $perfil = $this->option('profile') ?: null;

        if (! $aplicar) {
            DB::beginTransaction();
        }

        try {
            $this->limpar($servico, $perfil);
        } finally {
            if (! $aplicar) {
                DB::rollBack();
            }
        }

        if ($this->linhas !== []) {
            $this->table(['O que', 'Conta', 'Vencimento', 'Detalhe', 'Perfil'], $this->linhas);
        }

        if ($this->pagosParaConferir !== []) {
            $this->warn('Pagos antes do início que NÃO foram mexidos (alguém clicou em "Pagar"); confira com o dono da conta:');
            $this->table(['Conta', 'Vencimento', 'Pago em', 'Perfil'], $this->pagosParaConferir);
        }

        $this->info(($aplicar ? 'Gravado. ' : 'Simulação (nada foi gravado). ')
            .'Antes do início: '.$this->antesDoInicio
            .' | pagos no cartão desfeitos: '.$this->pagosNoCartao
            .' | faturas vazias removidas: '.$this->faturasVazias
            .' | além do horizonte: '.$this->alemDoHorizonte
            .' | "pulada" da exclusão: '.$this->puladasDaExclusao);

        return self::SUCCESS;
    }

    private function limpar(FixedBillService $servico, ?string $perfil): void
    {
        $hoje = CarbonImmutable::now();
        $horizonte = $hoje->startOfMonth()->addMonths(FixedBillService::HORIZON_MONTHS + 1)->toDateString();
        $abertos = [FixedBillPaymentStatus::Pending, FixedBillPaymentStatus::Overdue, FixedBillPaymentStatus::Skipped];

        FixedBill::withoutProfileScope()
            ->whereNull('debt_id')
            ->when($perfil, fn ($q) => $q->where('profile_id', $perfil))
            ->orderBy('profile_id')
            ->chunkById(200, function ($contas) use ($servico, $abertos, $horizonte): void {
                foreach ($contas as $conta) {
                    $this->limparConta($servico, $conta, $abertos, $horizonte);
                }
            });
    }

    /** @param  list<FixedBillPaymentStatus>  $abertos */
    private function limparConta(FixedBillService $servico, FixedBill $conta, array $abertos, string $horizonte): void
    {
        $vencimentos = fn () => FixedBillPayment::withoutProfileScope()->where('fixed_bill_id', $conta->id);

        if ($conta->starts_on !== null) {
            $inicio = CarbonImmutable::parse($conta->starts_on)->startOfMonth()->toDateString();

            // 2. Pago sozinho no cartão antes do início.
            $pagos = $vencimentos()->where('status', FixedBillPaymentStatus::Paid)->whereDate('due_date', '<', $inicio)->orderBy('due_date')->get();
            $menorCriacao = null;

            foreach ($pagos as $pago) {
                $automatico = $conta->credit_card_id !== null
                    && ! $conta->is_variable
                    && $pago->paid_at !== null
                    && $pago->paid_at->toDateString() === $pago->due_date->toDateString();

                if (! $automatico) {
                    $this->pagosParaConferir[] = [$conta->name, $pago->due_date->format('d/m/Y'), $pago->paid_at?->format('d/m/Y') ?? '-', $conta->profile_id];

                    continue;
                }

                $previa = $servico->undoPreview($pago);

                try {
                    $servico->unpay($pago);
                } catch (\InvalidArgumentException $e) {
                    $this->linhas[] = ['NÃO DESFEITO', $conta->name, $pago->due_date->format('d/m/Y'), $e->getMessage(), $conta->profile_id];

                    continue;
                }

                $this->linhas[] = [
                    'pago no cartão',
                    $conta->name,
                    $pago->due_date->format('d/m/Y'),
                    $previa['tipo'] === 'despesa' ? 'lançamento de R$ '.$previa['despesa']->amount.' excluído da fatura' : 'sem lançamento achado (só o vencimento sai)',
                    $conta->profile_id,
                ];

                $menorCriacao = $menorCriacao === null || $pago->created_at->lt($menorCriacao) ? $pago->created_at : $menorCriacao;
                $pago->delete();
                $this->pagosNoCartao++;
            }

            if ($menorCriacao !== null) {
                $this->removerFaturasVazias($conta, $menorCriacao);
            }

            // 1. Em aberto antes do início.
            foreach ($vencimentos()->whereIn('status', $abertos)->whereDate('due_date', '<', $inicio)->orderBy('due_date')->get() as $p) {
                $this->linhas[] = ['antes do início', $conta->name, $p->due_date->format('d/m/Y'), $p->status->label(), $conta->profile_id];
                $p->delete();
                $this->antesDoInicio++;
            }
        }

        // 3. Além do horizonte.
        foreach ($vencimentos()->where('status', FixedBillPaymentStatus::Pending)->whereDate('due_date', '>=', $horizonte)->orderBy('due_date')->get() as $p) {
            $this->linhas[] = ['além do horizonte', $conta->name, $p->due_date->format('d/m/Y'), $p->status->label(), $conta->profile_id];
            $p->delete();
            $this->alemDoHorizonte++;
        }

        // 4. "Pulada" que a exclusão da conta deixou do mês da exclusão em diante.
        if (! $conta->is_active && $conta->auto_ended_at === null) {
            $mesDaExclusao = CarbonImmutable::parse($conta->updated_at)->startOfMonth()->toDateString();

            $puladas = $vencimentos()
                ->where('status', FixedBillPaymentStatus::Skipped)
                ->where('notes', 'Conta fixa excluída')
                ->whereDate('due_date', '>=', $mesDaExclusao)
                ->orderBy('due_date')
                ->get();

            foreach ($puladas as $p) {
                $this->linhas[] = ['"pulada" da exclusão', $conta->name, $p->due_date->format('d/m/Y'), 'excluída em '.CarbonImmutable::parse($conta->updated_at)->format('m/Y'), $conta->profile_id];
                $p->delete();
                $this->puladasDaExclusao++;
            }
        }
    }

    /** Fatura do cartão da conta que ficou sem NENHUM lançamento, sem pagamento, e que nasceu junto com o que foi desfeito. */
    private function removerFaturasVazias(FixedBill $conta, CarbonImmutable $criadasDesde): void
    {
        $faturas = CreditCardInvoice::withoutGlobalScopes()
            ->where('credit_card_id', $conta->credit_card_id)
            ->where('status', '!=', InvoiceStatus::Paid)
            ->where('created_at', '>=', $criadasDesde->subMinute())
            ->get();

        foreach ($faturas as $fatura) {
            $temLancamento = ExpenseRecord::withoutGlobalScopes()->where('credit_card_invoice_id', $fatura->id)->exists();

            if ($temLancamento || bccomp((string) $fatura->total_amount, '0', 2) !== 0) {
                continue;
            }

            $this->linhas[] = ['fatura vazia', $conta->name, str_pad((string) $fatura->month, 2, '0', STR_PAD_LEFT).'/'.$fatura->year, 'sem lançamentos', $conta->profile_id];
            $fatura->delete();
            $this->faturasVazias++;
        }
    }
}
