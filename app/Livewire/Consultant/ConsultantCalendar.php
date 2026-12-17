<?php

namespace App\Livewire\Consultant;

use App\Livewire\Concerns\HasCalendar;
use App\Livewire\Concerns\ShowsProfessionalAgenda;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * A agenda do profissional: reuniões com os clientes, prazos das tarefas e retornos de leads, em mês, semana ou dia. O
 * consultor financeiro vê as três coisas; o corretor, só os retornos de leads. Só leitura: marcar e remarcar continua nas telas
 * de cada acompanhamento e do quadro de leads. O mesmo calendário aparece em "Minha semana" (`EngagementWeek`).
 */
#[Layout('components.layouts.app', ['wide' => true])]
class ConsultantCalendar extends Component
{
    use HasCalendar;
    use ShowsProfessionalAgenda;

    public function mount(): void
    {
        abort_unless(auth()->user()?->isConsultant() || auth()->user()?->isBroker(), 403);

        $this->mountAgendaTypes();
    }

    public function render()
    {
        return view('livewire.consultant.consultant-calendar', $this->agendaViewData());
    }
}
