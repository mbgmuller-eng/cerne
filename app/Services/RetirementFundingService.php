<?php

namespace App\Services;

use App\Models\ConsultantClient;
use App\Models\FinancialProfile;
use App\Models\GoalRetirementRule;
use App\Models\ProfileMember;
use App\Notifications\RetirementFundingGap;
use App\Support\ClientDisplayName;
use App\Support\Money;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Confere se a regra de orçamento comporta o aporte que a aposentadoria pede.
 *
 * O aporte necessário (`Goal::monthlyNeeded`: montante, saldo de hoje, Selic cheia, sem retirar nada até a data) concorre com os outros objetivos pelo balde
 * "Objetivos" da regra de orçamento (`GoalAllocationService`, por prioridade). Se o que a regra reserva ao objetivo é menos que o necessário, falta ajuste:
 * da regra de orçamento ou do objetivo. O objetivo pode ser salvo assim, mas a tela mostra a faixa de ajuste e a rotina avisa a pessoa e o consultor vinculado.
 *
 * Tudo é calculado sob o contexto de QUEM RECEBE, nunca de um contexto único: a receita do mês, os investimentos ligados e os objetivos que dividem o balde
 * dependem do que cada um enxerga (regra 2 do CLAUDE.md), e o consultor vê tudo. Sem regra de orçamento, sem item "Objetivos" ou sem receita no mês, não há
 * com o que comparar e não se avisa.
 */
class RetirementFundingService
{
    /** De quantos em quantos dias o aviso se repete enquanto a regra ou o objetivo não for ajustado. */
    public const REPEAT_DAYS = 7;

    public function __construct(
        private readonly BudgetRuleService $regras,
        private readonly GoalAllocationService $alocacao,
        private readonly ReminderLedger $livro,
        private readonly ProfileContext $contexto,
    ) {}

    /**
     * Os objetivos de aposentadoria que a pessoa enxerga e cujo aporte necessário passa do que a regra de orçamento reserva ao objetivo, sob o
     * contexto ATUAL.
     *
     * @return array<string, array{goal: \App\Models\Goal, needed: string, reserved: string, missing: string}> pelo id do objetivo
     */
    public function shortfalls(?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::now();
        $objetivos = GoalAllocationService::goalsForAllocation();

        if (array_filter($objetivos, fn ($g) => $g->retirementRule !== null && $g->target_date !== null) === []) {
            return [];
        }

        $relatorio = $this->regras->report($hoje->year, $hoje->month);

        if ($relatorio === null || bccomp($relatorio['income']['total'], '0', 2) <= 0) {
            return [];
        }

        $balde = GoalAllocationService::poolFrom($relatorio);

        if ($balde === null) {
            return [];
        }

        $faltas = [];

        foreach ($this->alocacao->allocate($balde, $objetivos, 'priority', $hoje)['rows'] as $linha) {
            $objetivo = $linha['goal'];

            if ($objetivo->retirementRule === null || $linha['needed'] === null || bccomp($linha['needed'], '0', 2) <= 0) {
                continue;
            }

            if (bccomp($linha['suggested'], $linha['needed'], 2) < 0) {
                $faltas[$objetivo->id] = [
                    'goal' => $objetivo,
                    'needed' => $linha['needed'],
                    'reserved' => $linha['suggested'],
                    'missing' => bcsub($linha['needed'], $linha['suggested'], 2),
                ];
            }
        }

        return $faltas;
    }

    /** A frase do aviso, a mesma na tela, no sino, no e-mail e no push. */
    public static function line(array $falta, ?string $cliente = null): string
    {
        $objetivo = $falta['goal'];
        $ate = $objetivo->target_date->format('m/Y');

        return ($cliente !== null ? $cliente.': ' : '')
            .'para chegar a '.Money::format($objetivo->estimated_value).' até '.$ate.', o aporte necessário é de '.Money::format($falta['needed']).' por mês, '
            .'e a regra de orçamento reserva '.Money::format($falta['reserved']).' para este objetivo (faltam '.Money::format($falta['missing']).'). '
            .'Ajuste a regra de orçamento ou o objetivo.';
    }

    /**
     * Rotina diária: avisa a pessoa e o consultor vinculado, a cada `REPEAT_DAYS` dias, enquanto o aporte da aposentadoria não couber na regra. Roda sem perfil
     * ativo e monta o contexto de cada destinatário. Idempotente pelo livro de lembretes: o tipo leva o dia (`ret_261217`), então o agendador repetido ou
     * concorrente nunca avisa duas vezes no mesmo dia; e só avisa de novo depois de `REPEAT_DAYS` dias do último aviso do mesmo objetivo.
     *
     * @return int quantos avisos foram enviados
     */
    public function notifyShortfalls(?CarbonImmutable $hoje = null): int
    {
        $hoje ??= CarbonImmutable::now();
        $enviados = 0;

        GoalRetirementRule::withoutProfileScope()->select('profile_id')->distinct()->orderBy('profile_id')->pluck('profile_id')->chunk(100)->each(function ($ids) use (&$enviados, $hoje): void {
            foreach (FinancialProfile::query()->whereIn('id', $ids)->with('owner', 'members.user')->get() as $perfil) {
                try {
                    $enviados += $this->notifyProfile($perfil, $hoje);
                } catch (Throwable $e) {
                    // Um perfil com dado estranho não derruba os outros.
                    report($e);
                }
            }
        });

        return $enviados;
    }

    private function notifyProfile(FinancialProfile $perfil, CarbonImmutable $hoje): int
    {
        $enviados = 0;

        foreach ($perfil->members as $membro) {
            if ($membro->is_active && $membro->user !== null) {
                $enviados += $this->notifyRecipient($perfil, $membro, $membro->user, null, $hoje);
            }
        }

        $nome = null;

        foreach (ConsultantClient::query()->active()->where('client_id', $perfil->owner_user_id)->with('consultant')->get() as $vinculo) {
            $consultor = $vinculo->consultant;

            if ($consultor === null || ! $consultor->isConsultant()) {
                continue;
            }

            $nome ??= ClientDisplayName::forProfile($perfil);
            $enviados += $this->notifyRecipient($perfil, null, $consultor, $nome, $hoje);
        }

        return $enviados;
    }

    private function notifyRecipient(FinancialProfile $perfil, ?ProfileMember $membro, \App\Models\User $usuario, ?string $cliente, CarbonImmutable $hoje): int
    {
        $antes = [$this->contexto->profile(), $this->contexto->member(), $this->contexto->isConsultant()];
        $this->contexto->set($perfil, $membro, $membro === null);

        try {
            $faltas = $this->shortfalls($hoje);
        } finally {
            $this->contexto->clear();

            if ($antes[0] !== null) {
                $this->contexto->set($antes[0], $antes[1], $antes[2]);
            }
        }

        $enviados = 0;

        foreach ($faltas as $id => $falta) {
            if ($this->sentRecently($usuario->id, $id, $hoje) || ! $this->livro->claim($usuario->id, 'retirement_goal', $id, 'ret_'.$hoje->format('ymd'))) {
                continue;
            }

            $nomeObjetivo = $falta['goal']->name;
            $usuario->notify(new RetirementFundingGap(
                $perfil->id,
                $id,
                $cliente !== null ? $cliente.' · '.$nomeObjetivo : $nomeObjetivo,
                self::line($falta, $cliente),
            ));
            $enviados++;
        }

        return $enviados;
    }

    /** Já houve aviso deste objetivo para esta pessoa nos últimos `REPEAT_DAYS` dias? */
    private function sentRecently(string $userId, string $goalId, CarbonImmutable $hoje): bool
    {
        return DB::table('engagement_reminders')
            ->where('user_id', $userId)
            ->where('subject_type', 'retirement_goal')
            ->where('subject_id', $goalId)
            ->where('kind', 'like', 'ret\_%')
            ->where('sent_on', '>', $hoje->subDays(self::REPEAT_DAYS)->toDateString())
            ->exists();
    }
}
