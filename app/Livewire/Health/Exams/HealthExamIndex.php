<?php

namespace App\Livewire\Health\Exams;

use App\Enums\HealthExamItemStatus;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Livewire\Concerns\RequiresPersonalHealth;
use App\Livewire\Health\Exams\Concerns\FindsExamPeople;
use App\Models\HealthExamReading;
use App\Models\HealthExamRequest;
use App\Services\HealthExamForecastService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Exames: os pedidos com o andamento de cada um e os laudos esperando revisão. Mesma visibilidade da Agenda de Saúde. */
#[Layout('components.layouts.app')]
class HealthExamIndex extends Component
{
    use FindsExamPeople, RequiresActiveProfile, RequiresPersonalHealth;

    /** Veio de "Enviar laudo" num exame da Agenda sem pedido: o envio já abre ligado a ele. */
    #[Locked]
    public ?string $appointmentId = null;

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        $this->abortUnlessHealthParticipant();

        $id = request()->query('compromisso');
        $this->appointmentId = is_string($id) && $id !== '' ? app(HealthExamForecastService::class)->awaitingWithoutOrder($id)?->id : null;
    }

    public function render()
    {
        $pedidos = HealthExamRequest::query()->with(['member', 'items.appointment', 'routine', 'followup', 'createdByUser'])
            ->orderByDesc('requested_on')->orderByDesc('created_at')->get()
            // Quem ainda tem o que fazer vem primeiro; os completos ficam embaixo, como histórico.
            ->sortBy(fn (HealthExamRequest $p) => $p->items->every(fn ($i) => $i->status() === HealthExamItemStatus::Result) ? 1 : 0)
            ->values();

        return view('livewire.health.exams.health-exam-index', [
            'pedidos' => $pedidos,
            'leituras' => HealthExamReading::query()->where('source_path', '!=', '')->with('member')->latest()->get(),
            'variasPessoas' => $this->people()->count() > 1,
        ]);
    }
}
