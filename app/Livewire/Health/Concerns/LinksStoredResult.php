<?php

namespace App\Livewire\Health\Concerns;

use App\Models\HealthAppointment;
use App\Models\HealthExamReport;
use App\Services\HealthExamForecastService;
use App\Support\Forms\FormConsequence;
use InvalidArgumentException;

/**
 * "Já guardei o resultado", para o exame marcado direto na Agenda: a pessoa escolhe o resultado salvo que é deste exame, ou só para de esperar.
 * Nada vem escolhido.
 */
trait LinksStoredResult
{
    public ?string $storedFor = null;

    /** id do resultado, 'none' (só parar de esperar) ou vazio (nada escolhido). */
    public string $storedChoice = '';

    public function openStored(string $appointmentId): void
    {
        $this->closeStored();
        $this->closeForecast();

        $consulta = HealthAppointment::query()->findOrFail($appointmentId)->load('examItems');
        $service = app(HealthExamForecastService::class);

        if (! $service->hasOrder($consulta) && $service->asks($consulta)) {
            $this->storedFor = $consulta->id;
        }
    }

    public function saveStored(HealthExamForecastService $service): void
    {
        if ($this->storedFor === null) {
            return;
        }

        $consulta = HealthAppointment::query()->findOrFail($this->storedFor);

        if ($this->storedChoice === '') {
            $this->addError('stored', 'Escolha o resultado, ou marque que é só para parar de esperar.');

            return;
        }

        // O id vem do navegador: só vale resultado da mesma pessoa que quem olha enxerga.
        $laudo = $this->storedChoice === 'none' ? null : HealthExamReport::query()->where('member_id', $consulta->member_id)->findOrFail($this->storedChoice);

        try {
            $service->markStored($consulta, $laudo);
        } catch (InvalidArgumentException $e) {
            $this->addError('stored', $e->getMessage());

            return;
        }

        $this->closeStored();
    }

    public function reopenResult(string $appointmentId, HealthExamForecastService $service): void
    {
        $this->closeStored();

        try {
            $service->reopen(HealthAppointment::query()->findOrFail($appointmentId));
        } catch (InvalidArgumentException $e) {
            $this->addError('status', $e->getMessage());
        }
    }

    public function closeStored(): void
    {
        $this->reset('storedFor', 'storedChoice');
        $this->resetErrorBag('stored');
    }

    /** @return array<string, mixed>|null o que o painel mostra; nulo quando está fechado */
    protected function storedPanel(): ?array
    {
        if ($this->storedFor === null) {
            return null;
        }

        $service = app(HealthExamForecastService::class);
        $consulta = HealthAppointment::query()->findOrFail($this->storedFor)->load('examItems');

        if ($service->hasOrder($consulta) || ! $service->asks($consulta)) {
            return null;
        }

        return [
            'consulta' => $consulta,
            'resultados' => $service->storedCandidates($consulta),
            'consequencia' => FormConsequence::examStored($this->storedChoice),
        ];
    }
}
