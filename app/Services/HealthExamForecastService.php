<?php

namespace App\Services;

use App\Enums\HealthAppointmentKind;
use App\Enums\HealthAppointmentStatus;
use App\Models\HealthAppointment;
use App\Models\HealthExamItem;
use App\Models\HealthExamReport;
use App\Models\User;
use App\Notifications\HealthExamResultDue;
use App\Support\Health\ExamForecast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Quando sai o resultado. Só se pergunta depois que o exame é confirmado como feito. Num pedido, cada exame tem a própria data; no compromisso
 * marcado direto na Agenda (sem pedido), a data é do compromisso.
 */
class HealthExamForecastService
{
    public const MODE_SAME = 'same';

    public const MODE_EACH = 'each';

    public const MODE_READY = 'ready';

    public const MODE_UNKNOWN = 'unknown';

    public const MODES = [self::MODE_SAME, self::MODE_EACH, self::MODE_READY, self::MODE_UNKNOWN];

    /** @return Collection<int, HealthExamItem> os exames deste compromisso que ainda esperam resultado */
    public function openItems(HealthAppointment $consulta): Collection
    {
        return $consulta->examItems->whereNull('report_id')->values();
    }

    /** O compromisso veio de um pedido de exame (mesmo que todos já tenham resultado). */
    public function hasOrder(HealthAppointment $consulta): bool
    {
        return $consulta->examItems->isNotEmpty();
    }

    /** Exame confirmado como feito que ainda espera resultado: é quando faz sentido perguntar a data. */
    public function asks(HealthAppointment $consulta): bool
    {
        if ($consulta->kind !== HealthAppointmentKind::Exam || $consulta->status !== HealthAppointmentStatus::Done) {
            return false;
        }

        return $this->hasOrder($consulta) ? $this->openItems($consulta)->isNotEmpty() : ! $this->stored($consulta);
    }

    /** O compromisso sem pedido já tem o resultado: ligado a um guardado, ou a pessoa disse que já guardou. */
    public function stored(HealthAppointment $consulta): bool
    {
        return $consulta->result_report_id !== null || $consulta->result_closed;
    }

    /** Dá para voltar a esperar: exame sem pedido, feito, que deixou de esperar o resultado. */
    public function canReopen(HealthAppointment $consulta): bool
    {
        return $consulta->kind === HealthAppointmentKind::Exam && $consulta->status === HealthAppointmentStatus::Done
            && ! $this->hasOrder($consulta) && $this->stored($consulta);
    }

    /**
     * Os resultados já guardados da pessoa que podem ser o deste compromisso, os de data mais próxima do exame primeiro. Um mesmo laudo pode valer
     * para dois compromissos (dois exames anotados em separado que saíram no mesmo papel). Nada é ligado sem a pessoa escolher.
     *
     * @return Collection<int, HealthExamReport>
     */
    public function storedCandidates(HealthAppointment $consulta): Collection
    {
        $dia = $consulta->scheduled_at->startOfDay();

        return HealthExamReport::query()->where('member_id', $consulta->member_id)->with('values')->orderByDesc('performed_on')->limit(200)->get()
            ->sortBy(fn (HealthExamReport $r) => abs($dia->diffInDays($r->performed_on->startOfDay())))
            ->take(20)
            ->values();
    }

    /** "Já guardei o resultado": liga o resultado escolhido ou, sem ele, só deixa de esperar. Nada é criado nem copiado. */
    public function markStored(HealthAppointment $consulta, ?HealthExamReport $laudo): void
    {
        $consulta->load('examItems');

        if ($this->hasOrder($consulta) || ! $this->asks($consulta)) {
            throw new InvalidArgumentException('Este compromisso não está esperando um resultado.');
        }

        if ($laudo !== null && $laudo->member_id !== $consulta->member_id) {
            throw new InvalidArgumentException('Este resultado é de outra pessoa.');
        }

        $consulta->update([
            'result_report_id' => $laudo?->id,
            'result_closed' => $laudo === null,
            'result_expected_on' => null,
            'result_ready' => false,
        ]);
    }

    /** Escolha errada: o compromisso volta a esperar. O resultado guardado não é mexido. */
    public function reopen(HealthAppointment $consulta): void
    {
        $consulta->load('examItems');

        if (! $this->canReopen($consulta)) {
            throw new InvalidArgumentException('Este compromisso não tem resultado para reabrir.');
        }

        $consulta->update(['result_report_id' => null, 'result_closed' => false]);
    }

    /** Uma linha sobre o resultado, para a Agenda. Nulo quando não há o que dizer (consulta, ou exame que não foi feito). */
    public function summary(HealthAppointment $consulta): ?string
    {
        if ($consulta->kind !== HealthAppointmentKind::Exam || $consulta->status !== HealthAppointmentStatus::Done) {
            return null;
        }

        if (! $this->hasOrder($consulta)) {
            return $this->stored($consulta)
                ? 'Resultado guardado'
                : ExamForecast::label($consulta->result_expected_on, $consulta->result_ready);
        }

        $abertos = $this->openItems($consulta);

        if ($abertos->isEmpty()) {
            return 'Resultado guardado';
        }

        if ($abertos->count() === 1) {
            return ExamForecast::label($abertos->first()->result_expected_on, $abertos->first()->result_ready);
        }

        $paraGuardar = $abertos->filter(fn (HealthExamItem $i) => ExamForecast::canStore($i->result_expected_on, $i->result_ready))->count();
        $datas = $abertos->reject(fn (HealthExamItem $i) => ExamForecast::canStore($i->result_expected_on, $i->result_ready))
            ->pluck('result_expected_on')->filter()->sort()->values();
        $semData = $abertos->count() - $paraGuardar - $datas->count();
        $partes = [];

        if ($datas->isNotEmpty()) {
            [$primeira, $ultima] = [$datas->first()->format('d/m'), $datas->last()->format('d/m')];
            $partes[] = $primeira === $ultima ? "previsto para {$primeira}" : "previsto entre {$primeira} e {$ultima}";
        }

        if ($paraGuardar > 0) {
            $partes[] = "{$paraGuardar} para guardar";
        }

        if ($semData > 0) {
            $partes[] = "{$semData} sem data";
        }

        return 'Resultado: '.implode(' · ', $partes);
    }

    /**
     * Grava o que a pessoa respondeu. O que ela marcou como não feito sai do compromisso e volta a esperar data.
     *
     * @param  array<string, array{date?: ?string, ready?: bool}>  $porExame  id do exame => resposta (só no modo "datas separadas")
     * @param  list<string>  $naoFeitos  ids dos exames que ficaram de fora
     */
    public function save(HealthAppointment $consulta, string $modo, ?string $data, array $porExame = [], array $naoFeitos = []): void
    {
        $consulta->load('examItems');

        if (! $this->asks($consulta)) {
            throw new InvalidArgumentException('A data do resultado só se informa depois de confirmar que o exame foi feito.');
        }

        if (! in_array($modo, self::MODES, true)) {
            throw new InvalidArgumentException('Escolha quando sai o resultado.');
        }

        $comPedido = $this->hasOrder($consulta);
        $abertos = $this->openItems($consulta);
        $fora = $abertos->whereIn('id', $naoFeitos)->values();

        // Os ids vêm do navegador: só valem os exames abertos deste compromisso.
        if ($fora->count() !== count(array_unique($naoFeitos))) {
            throw new InvalidArgumentException('Um dos exames não é deste compromisso.');
        }

        if ($comPedido && $fora->count() === $abertos->count()) {
            throw new InvalidArgumentException('Se nenhum exame foi feito, desfaça a confirmação e marque "Não foi realizada" na Agenda.');
        }

        if ($modo === self::MODE_EACH && ! $comPedido) {
            throw new InvalidArgumentException('Escolha quando sai o resultado.');
        }

        $unica = $modo === self::MODE_SAME ? $this->date($data, $consulta, 'Informe a data prevista.') : null;

        DB::transaction(function () use ($consulta, $modo, $unica, $porExame, $abertos, $fora, $comPedido): void {
            if (! $comPedido) {
                $consulta->update(['result_expected_on' => $unica, 'result_ready' => $modo === self::MODE_READY]);

                return;
            }

            foreach ($abertos as $exame) {
                if ($fora->contains('id', $exame->id)) {
                    $exame->update(['appointment_id' => null, 'result_expected_on' => null, 'result_ready' => false]);

                    continue;
                }

                $resposta = $porExame[$exame->id] ?? [];
                $saiu = $modo === self::MODE_READY || ($modo === self::MODE_EACH && (bool) ($resposta['ready'] ?? false));
                $previsto = $unica;

                if ($modo === self::MODE_EACH && ! $saiu && trim((string) ($resposta['date'] ?? '')) !== '') {
                    $previsto = $this->date($resposta['date'], $consulta, 'Confira a data de '.$exame->name.'.');
                }

                $exame->update(['result_expected_on' => $saiu ? null : $previsto, 'result_ready' => $saiu]);
            }
        });

        $consulta->load('examItems');
    }

    /** A confirmação foi desfeita (ou virou "não realizada"): o que se sabia sobre o resultado deixa de valer. */
    public function clear(HealthAppointment $consulta): void
    {
        if ($consulta->result_expected_on !== null || $consulta->result_ready || $this->stored($consulta)) {
            $consulta->update(['result_expected_on' => null, 'result_ready' => false, 'result_closed' => false, 'result_report_id' => null]);
        }

        $consulta->examItems()->whereNull('report_id')
            ->where(fn ($q) => $q->whereNotNull('result_expected_on')->orWhere('result_ready', true))
            ->get()
            ->each(fn (HealthExamItem $i) => $i->update(['result_expected_on' => null, 'result_ready' => false]));
    }

    /** O compromisso sem pedido que ainda espera resultado e pode recebê-lo, para a pessoa. Nulo se não for o caso. */
    public function awaitingWithoutOrder(string $consultaId, ?string $membroId = null): ?HealthAppointment
    {
        $consulta = HealthAppointment::query()->with(['examItems', 'member'])
            ->when($membroId !== null, fn ($q) => $q->where('member_id', $membroId))
            ->find($consultaId);

        return $consulta !== null && ! $this->hasOrder($consulta) && $this->asks($consulta) ? $consulta : null;
    }

    /** O resultado guardado resolve o compromisso sem pedido. */
    public function attachReport(HealthAppointment $consulta, HealthExamReport $laudo): void
    {
        if ($consulta->member_id !== $laudo->member_id) {
            throw new InvalidArgumentException('Este compromisso é de outra pessoa.');
        }

        $consulta->update(['result_report_id' => $laudo->id]);
    }

    /**
     * Roda no cron, sem ProfileContext. Avisa no dia previsto quem recebe o lembrete das consultas da pessoa, uma vez por compromisso e data
     * (índice único do livro de lembretes).
     */
    public function notifyExpected(?CarbonImmutable $hoje = null): int
    {
        $hoje = ($hoje ?? CarbonImmutable::today())->toDateString();
        $semEscopo = fn ($q) => $q->withoutGlobalScopes();

        $doPedido = HealthExamItem::query()->withoutGlobalScopes()
            ->whereNull('report_id')->where('result_ready', false)->whereDate('result_expected_on', $hoje)->whereNotNull('appointment_id')
            ->with(['appointment' => $semEscopo])
            ->get()
            ->groupBy('appointment_id')
            ->map(fn (Collection $exames) => [$exames->first()->appointment, $exames->count()]);

        $semPedido = HealthAppointment::query()->withoutGlobalScopes()
            ->whereNull('result_report_id')->where('result_closed', false)->where('result_ready', false)->whereDate('result_expected_on', $hoje)
            ->get()
            ->keyBy('id')
            ->map(fn (HealthAppointment $c) => [$c, 0]);

        $enviados = 0;

        foreach ($doPedido->union($semPedido) as [$consulta, $quantos]) {
            if ($consulta === null || $consulta->status !== HealthAppointmentStatus::Done) {
                continue;
            }

            try {
                $consulta->load(['member' => $semEscopo]);

                foreach (app(HealthReminderRecipients::class)->forProfile($consulta->profile_id, 'appointments', $consulta->member_id) as $user) {
                    if (app(ReminderLedger::class)->claim($user->id, 'exam_result', $consulta->id, 'due_'.$hoje)) {
                        $user->notify(HealthExamResultDue::forAppointment($consulta, $quantos));
                        $enviados++;
                    }
                }
            } catch (\Throwable $e) {
                // Um compromisso com problema não deixa os outros sem aviso.
                report($e);
            }
        }

        return $enviados;
    }

    /** A data prevista não pode ser anterior ao exame nem passar de um ano. */
    private function date(?string $valor, HealthAppointment $consulta, string $mensagem): CarbonImmutable
    {
        $valor = trim((string) $valor);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1 || ! checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4))) {
            throw new InvalidArgumentException($mensagem);
        }

        $data = CarbonImmutable::createFromFormat('!Y-m-d', $valor);

        if ($data->lt($consulta->scheduled_at->startOfDay())) {
            throw new InvalidArgumentException('A data do resultado não pode ser antes do exame ('.$consulta->scheduled_at->format('d/m/Y').').');
        }

        if ($data->gt(today()->addYear())) {
            throw new InvalidArgumentException('A data do resultado está longe demais. Confira o ano.');
        }

        return $data;
    }
}
