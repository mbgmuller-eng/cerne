<?php

namespace App\Livewire\Health\Exams;

use App\Livewire\Concerns\RequiresPersonalHealth;
use App\Livewire\Health\Exams\Concerns\FindsExamPeople;
use App\Models\HealthAppointment;
use App\Models\HealthExamItem;
use App\Models\HealthExamRequest;
use App\Services\HealthExamForecastService;
use App\Services\HealthExamReadingService;
use App\Support\Forms\FormConsequence;
use App\Support\ProfileContext;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/** Envio do PDF de um laudo para leitura, dentro de um pedido ou avulso (um laudo antigo, para começar o histórico). */
class HealthExamUpload extends Component
{
    use FindsExamPeople, RequiresPersonalHealth, WithFileUploads;

    #[Locked]
    public ?string $pedidoId = null;

    /** O compromisso sem pedido que este laudo resolve. */
    #[Locked]
    public ?string $appointmentId = null;

    /** @var list<string> os exames do pedido em cujo botão "Enviar PDF" a pessoa tocou: a revisão já vem com eles marcados */
    #[Locked]
    public array $itemIds = [];

    public string $memberId = '';

    public $arquivo = null;

    public bool $open = false;

    public function mount(?string $pedidoId = null, ?string $appointmentId = null): void
    {
        $this->abortUnlessHealthParticipant();
        $this->pedidoId = $pedidoId !== null ? HealthExamRequest::query()->findOrFail($pedidoId)->id : null;
        $this->memberId = $this->defaultPersonId();

        $consulta = $appointmentId !== null ? app(HealthExamForecastService::class)->awaitingWithoutOrder($appointmentId) : null;

        if ($consulta !== null) {
            $this->appointmentId = $consulta->id;
            $this->memberId = $consulta->member_id;
            $this->open = true;
        }
    }

    #[On('open-exam-upload')]
    public function openFor(string $itemId): void
    {
        if ($this->pedidoId === null) {
            return;
        }

        $this->itemIds = HealthExamItem::query()->where('request_id', $this->pedidoId)->whereNull('report_id')->whereKey($itemId)->pluck('id')->all();
        $this->open = true;
        $this->dispatch('exam-upload-opened');
    }

    /** Escolher (ou trocar) o arquivo começa de novo: um erro de antes não pode ficar na tela. */
    public function updatedArquivo(): void
    {
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->open = false;
        $this->arquivo = null;
        $this->resetErrorBag();
    }

    public function send(HealthExamReadingService $leitor): void
    {
        $this->validate(
            ['arquivo' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:'.(config('cerne.ai.max_upload_mb') * 1024)]],
            ['arquivo.mimes' => 'Envie o laudo em PDF ou em foto (JPG, PNG ou WEBP).'],
            ['arquivo' => 'arquivo'],
        );

        $pedido = $this->pedidoId !== null ? HealthExamRequest::query()->findOrFail($this->pedidoId) : null;

        // O mesmo arquivo não é lido duas vezes (cada leitura é uma chamada paga).
        $hash = @hash_file('sha256', $this->arquivo->getRealPath());
        $membroDoArquivo = $pedido?->member_id ?? $this->memberId;

        if (is_string($hash) && $membroDoArquivo !== '' && $leitor->alreadySent($membroDoArquivo, $hash) !== null) {
            $this->addError('arquivo', 'Este arquivo já foi enviado antes. Veja em Laudos antigos ou nos Documentos.');

            return;
        }

        $consulta = $this->appointmentId !== null ? app(HealthExamForecastService::class)->awaitingWithoutOrder($this->appointmentId) : null;

        try {
            $leitura = $leitor->request($this->personOrFail($pedido?->member_id ?? $consulta?->member_id ?? $this->memberId), $pedido, $this->arquivo, $this->author(), $consulta);
        } catch (InvalidArgumentException $e) {
            $this->addError('arquivo', $e->getMessage());

            return;
        }

        $this->redirect(route('health.exams.reading', ['leitura' => $leitura->id] + ($this->itemIds !== [] ? ['exames' => implode(',', $this->itemIds)] : [])), navigate: true);
    }

    public function render(HealthExamReadingService $leitor)
    {
        $perfil = (string) app(ProfileContext::class)->profileId();

        return view('livewire.health.exams.health-exam-upload', [
            'disponivel' => $leitor->available(),
            'restantes' => max(0, (int) config('cerne.ai.exam_reads_per_day') - $leitor->readsToday($perfil)),
            'pessoas' => $this->pedidoId === null ? $this->people() : collect(),
            'consequencia' => FormConsequence::examReading(),
            'doCompromisso' => $this->appointmentId !== null ? HealthAppointment::query()->find($this->appointmentId) : null,
            'dosExames' => $this->itemIds !== [] ? HealthExamItem::query()->whereIn('id', $this->itemIds)->get() : collect(),
        ]);
    }
}
