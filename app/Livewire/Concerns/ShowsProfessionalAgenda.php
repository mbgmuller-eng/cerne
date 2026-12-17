<?php

namespace App\Livewire\Concerns;

use App\Services\ConsultantAgendaService;
use App\Support\Calendar\CalendarEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/**
 * A agenda do profissional (reuniões, prazos de tarefas e retornos de leads) dentro de uma tela Livewire que já usa `HasCalendar`.
 * Serve à "Agenda" e à "Minha semana", para as duas mostrarem exatamente o mesmo calendário, com o mesmo filtro.
 *
 * Quem usa chama `mountAgendaTypes()` no `mount()` (depois de conferir que o usuário é profissional) e passa `agendaViewData()` à tela.
 */
trait ShowsProfessionalAgenda
{
    /** O que aparece na agenda; guardado na URL para valer ao recarregar. Vazio = tudo o que o profissional pode ver. */
    #[Url(as: 'ver')]
    public array $types = [];

    protected function mountAgendaTypes(): void
    {
        $permitidos = array_keys(app(ConsultantAgendaService::class)->typesFor(auth()->user()));
        $escolhidos = array_values(array_intersect($this->types, $permitidos));
        $this->types = $escolhidos === [] ? $permitidos : $escolhidos;
    }

    /** Liga ou desliga um tipo de compromisso; sempre fica ao menos um ligado. */
    public function toggleType(string $tipo, ConsultantAgendaService $agenda): void
    {
        if (! array_key_exists($tipo, $agenda->typesFor(auth()->user()))) {
            return;
        }

        $novos = in_array($tipo, $this->types, true) ? array_values(array_diff($this->types, [$tipo])) : [...$this->types, $tipo];

        if ($novos !== []) {
            $this->types = $novos;
            $this->closeEvent();
        }
    }

    /** @return Collection<int, CalendarEvent> */
    protected function calendarEvents(CarbonImmutable $inicio, CarbonImmutable $fim): Collection
    {
        return app(ConsultantAgendaService::class)->events(auth()->user(), $inicio, $fim, $this->types);
    }

    /** O que a view do calendário (`partials/agenda-calendar`) espera. @return array<string, mixed> */
    protected function agendaViewData(): array
    {
        return [
            'calendario' => $this->calendarData(),
            'tipos' => app(ConsultantAgendaService::class)->typesFor(auth()->user()),
            'cores' => ConsultantAgendaService::COLORS,
        ];
    }
}
