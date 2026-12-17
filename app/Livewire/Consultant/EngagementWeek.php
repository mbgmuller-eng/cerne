<?php

namespace App\Livewire\Consultant;

use App\Enums\CalendarView;
use App\Livewire\Concerns\HasCalendar;
use App\Livewire\Concerns\ShowsProfessionalAgenda;
use App\Services\EngagementWeekService;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Minha semana: o calendário do consultor (reuniões, prazos de tarefas e retornos de leads, o mesmo da Agenda) e, abaixo, o que
 * pede atenção nos acompanhamentos de todos os clientes. Só consultor financeiro.
 */
#[Layout('components.layouts.app', ['wide' => true])]
class EngagementWeek extends Component
{
    use HasCalendar;
    use ShowsProfessionalAgenda;

    public function mount(): void
    {
        abort_unless(auth()->user()?->isConsultant(), 403);

        // Esta tela é "a semana": abre na visão de semana, a menos que o endereço peça outra (a escolha feita aqui continua valendo
        // ao navegar pelo calendário, e fica na conta como em qualquer calendário).
        if (CalendarView::tryFrom($this->calView) === null) {
            $this->calView = CalendarView::Week->value;
        }

        $this->mountAgendaTypes();
    }

    public function render(EngagementWeekService $semana)
    {
        return view('livewire.consultant.engagement-week', ['dados' => $semana->forConsultant(auth()->user())] + $this->agendaViewData());
    }
}
