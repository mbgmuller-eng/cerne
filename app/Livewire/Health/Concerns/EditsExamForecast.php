<?php

namespace App\Livewire\Health\Concerns;

use App\Models\HealthAppointment;
use App\Models\HealthExamItem;
use App\Services\HealthExamForecastService;
use App\Support\Forms\FormConsequence;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * O painel "Quando sai o resultado?", o mesmo na Agenda de Saúde e no pedido de exame (partials/exam-forecast). Abre um compromisso por vez, depois
 * de confirmado. Quem usa diz quais compromissos a tela alcança (`forecastAppointment`).
 */
trait EditsExamForecast
{
    public ?string $forecastId = null;

    /** Falso logo depois da confirmação (aí se pergunta também se algum exame ficou de fora). */
    public bool $forecastEditing = false;

    public string $forecastMode = HealthExamForecastService::MODE_SAME;

    public string $forecastDate = '';

    /** @var array<string, string> id do exame => data */
    public array $forecastDates = [];

    /** @var array<string, bool> id do exame => já saiu */
    public array $forecastReady = [];

    /** @var list<string> */
    public array $forecastNotDone = [];

    /** O compromisso, só se esta tela o alcança: o id vem do navegador. */
    abstract protected function forecastAppointment(string $id): HealthAppointment;

    public function openForecast(string $appointmentId, bool $editando = true): void
    {
        $this->closeForecast();

        // Um painel por vez: abrir a data do resultado fecha o "Já guardei".
        if (method_exists($this, 'closeStored')) {
            $this->closeStored();
        }

        $consulta = $this->forecastAppointment($appointmentId)->load('examItems');
        $service = app(HealthExamForecastService::class);

        if (! $service->asks($consulta)) {
            return;
        }

        $this->forecastId = $consulta->id;
        $this->forecastEditing = $editando;

        // Cada exame como está gravado; compromisso sem pedido tem uma resposta só.
        $respostas = $service->hasOrder($consulta)
            ? $service->openItems($consulta)->map(fn (HealthExamItem $i) => [$i->id, $i->result_expected_on?->toDateString() ?? '', $i->result_ready])
            : collect([['', $consulta->result_expected_on?->toDateString() ?? '', $consulta->result_ready]]);

        if (! $editando) {
            return;
        }

        $datas = $respostas->pluck(1)->unique();
        $prontos = $respostas->pluck(2)->unique();

        if ($prontos->count() === 1 && $prontos->first()) {
            $this->forecastMode = HealthExamForecastService::MODE_READY;
        } elseif ($datas->count() === 1 && $prontos->count() === 1) {
            $this->forecastMode = $datas->first() === '' ? HealthExamForecastService::MODE_UNKNOWN : HealthExamForecastService::MODE_SAME;
            $this->forecastDate = $datas->first();
        } else {
            $this->forecastMode = HealthExamForecastService::MODE_EACH;
        }

        foreach ($respostas as [$id, $data, $saiu]) {
            if ($id !== '') {
                $this->forecastDates[$id] = $data;
                $this->forecastReady[$id] = $saiu;
            }
        }
    }

    public function setForecastMode(string $modo): void
    {
        if (in_array($modo, HealthExamForecastService::MODES, true)) {
            $this->forecastMode = $modo;
            $this->resetErrorBag('forecast');
        }
    }

    /** Atalhos "Amanhã", "Em 7 dias"... contados de hoje. */
    public function quickForecast(int $dias): void
    {
        $this->forecastDate = CarbonImmutable::today()->addDays(max(0, min($dias, 365)))->toDateString();
    }

    /** Preenche os exames sem data com a primeira data digitada. */
    public function repeatForecastDate(): void
    {
        if ($this->forecastId === null) {
            return;
        }

        $abertos = app(HealthExamForecastService::class)->openItems($this->forecastAppointment($this->forecastId)->load('examItems'));
        $primeira = $abertos->map(fn (HealthExamItem $i) => ($this->forecastReady[$i->id] ?? false) ? '' : ($this->forecastDates[$i->id] ?? ''))->first(fn (string $d) => $d !== '');

        if ($primeira === null) {
            $this->addError('forecast', 'Preencha uma data primeiro.');

            return;
        }

        foreach ($abertos as $exame) {
            if (! ($this->forecastReady[$exame->id] ?? false) && ($this->forecastDates[$exame->id] ?? '') === '') {
                $this->forecastDates[$exame->id] = $primeira;
            }
        }

        $this->resetErrorBag('forecast');
    }

    public function saveForecast(HealthExamForecastService $service): void
    {
        if ($this->forecastId === null) {
            return;
        }

        $porExame = [];

        foreach (array_keys($this->forecastDates + $this->forecastReady) as $id) {
            $porExame[$id] = ['date' => $this->forecastDates[$id] ?? '', 'ready' => (bool) ($this->forecastReady[$id] ?? false)];
        }

        try {
            $service->save(
                $this->forecastAppointment($this->forecastId),
                $this->forecastMode,
                $this->forecastDate,
                $porExame,
                $this->forecastEditing ? [] : array_values($this->forecastNotDone),
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('forecast', $e->getMessage());

            return;
        }

        $this->closeForecast();
    }

    public function closeForecast(): void
    {
        $this->reset('forecastId', 'forecastEditing', 'forecastMode', 'forecastDate', 'forecastDates', 'forecastReady', 'forecastNotDone');
        $this->resetErrorBag('forecast');
    }

    /** @return array<string, mixed>|null o que o painel mostra; nulo quando está fechado */
    protected function forecastPanel(): ?array
    {
        if ($this->forecastId === null) {
            return null;
        }

        $service = app(HealthExamForecastService::class);
        $consulta = $this->forecastAppointment($this->forecastId)->load('examItems');

        if (! $service->asks($consulta)) {
            return null;
        }

        $abertos = $service->openItems($consulta);

        return [
            'consulta' => $consulta,
            'comPedido' => $service->hasOrder($consulta),
            'exames' => $abertos,
            'consequencia' => FormConsequence::examForecast(
                $this->forecastMode,
                $this->forecastDate,
                $service->hasOrder($consulta) ? $abertos->map(fn (HealthExamItem $i) => [
                    'date' => $this->forecastDates[$i->id] ?? '',
                    'ready' => (bool) ($this->forecastReady[$i->id] ?? false),
                    'out' => ! $this->forecastEditing && in_array($i->id, $this->forecastNotDone, true),
                ])->values()->all() : null,
            ),
        ];
    }
}
