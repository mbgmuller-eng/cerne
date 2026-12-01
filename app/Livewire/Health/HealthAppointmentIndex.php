<?php

namespace App\Livewire\Health;

use App\Enums\AgendaLayout;
use App\Livewire\Concerns\HasCalendar;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Livewire\Concerns\RequiresPersonalHealth;
use App\Models\HealthAppointment;
use App\Models\HealthCareItem;
use App\Models\ProfileMember;
use App\Services\HealthAppointmentService;
use App\Support\Calendar\CalendarEvent;
use App\Support\MemberPalette;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Agenda de consulta/exame do casal — mesma visibilidade da Ficha de
 * Saúde (CoupleHealthScope): os dois veem tudo, consultor não vê nada.
 *
 * A tela mostra a lista (próximas e histórico) e o calendário em mês, semana ou dia (HasCalendar); a
 * preferência da pessoa (AgendaLayout, guardada na conta) só decide qual vem primeiro. No calendário,
 * cada pessoa do perfil tem a sua cor (ProfileMember::calendarColor), editável por qualquer uma das duas.
 */
#[Layout('components.layouts.app')]
class HealthAppointmentIndex extends Component
{
    use \App\Livewire\Health\Concerns\EditsExamForecast, \App\Livewire\Health\Concerns\LinksStoredResult, \App\Livewire\Health\Concerns\PicksHealthProfessional, HasCalendar, RequiresActiveProfile, RequiresPersonalHealth;

    public bool $showForm = false;
    public ?string $editingId = null;
    public ?string $memberId = null;
    public string $kind = 'consultation';
    public string $title = '';
    public string $professionalName = '';
    public string $specialty = '';
    /** Nome do estabelecimento (clínica, hospital, laboratório): a coluna `location`. */
    public string $location = '';
    public string $address = '';
    public string $phone = '';
    public string $bookedByName = '';
    public string $bookedWithName = '';
    public string $scheduledDate = '';
    public string $scheduledTime = '';
    public string $notes = '';

    /** Check-up ou rotina a que o compromisso pertence (vazio = nenhum). */
    public string $routineId = '';

    /** Acompanhamento em que ele aparece; ao editar, vem o primeiro ligado, e trocar a escolha troca só esse. */
    public string $followupId = '';

    #[\Livewire\Attributes\Locked]
    public string $followupAtOpen = '';

    public bool $showColors = false;

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        $this->abortUnlessHealthParticipant();
        $this->openFromLink();
        $this->openWithProfessional();
    }

    /** Veio de "Marcar consulta" na ficha de um profissional: o formulário abre com ele escolhido. */
    private function openWithProfessional(): void
    {
        $id = request()->query('profissional');
        $profissional = is_string($id) && $id !== '' ? app(\App\Services\HealthProfessionalService::class)->visible()->firstWhere('id', $id) : null;

        if ($profissional === null) {
            return;
        }

        $this->newAppointment();

        if (! $profissional->links->contains('member_id', $this->memberId)) {
            $this->memberId = $profissional->links->first()->member_id;
        }

        $this->pickProfessional($profissional->id);
    }

    /** Veio de "+ Consulta" num check-up ou num acompanhamento: o formulário já abre ligado a ele. */
    private function openFromLink(): void
    {
        $rotina = ($id = request()->query('rotina')) && is_string($id) ? \App\Models\HealthRoutine::query()->find($id) : null;
        $acompanhamento = ($id = request()->query('acompanhamento')) && is_string($id) ? \App\Models\HealthFollowup::query()->find($id) : null;

        if ($rotina === null && $acompanhamento === null) {
            return;
        }

        $this->newAppointment();
        $this->memberId = $rotina?->member_id ?? $acompanhamento->member_id;
        $this->routineId = (string) $rotina?->id;
        $this->followupId = (string) $acompanhamento?->id;
    }

    /** Rotina e acompanhamento são de uma pessoa: trocar a pessoa solta a escolha. */
    public function updatedMemberId(): void
    {
        $this->routineId = '';
        $this->followupId = '';
        $this->professionalId = '';
    }

    protected function professionalPersonId(): string
    {
        return $this->editingId !== null ? HealthAppointment::query()->findOrFail($this->editingId)->member_id : (string) $this->memberId;
    }

    /** O cadastro preenche o que ele tem; o que a ficha não tem fica como a pessoa digitou. O telefone só entra se couber no formato da consulta. */
    protected function applyProfessional(\App\Models\HealthProfessional $profissional): void
    {
        $this->professionalName = $profissional->name;
        $this->specialty = $profissional->specialty !== null ? mb_substr($profissional->specialty, 0, 80) : $this->specialty;
        $this->location = $profissional->place !== null ? mb_substr($profissional->place, 0, 160) : $this->location;
        $this->address = $profissional->address ?? $this->address;

        if (preg_match('/^[\d\s().+\-]{8,30}$/', (string) $profissional->phone) === 1) {
            $this->phone = (string) $profissional->phone;
        }
    }

    // -----------------------------------------------------------------
    // Calendário
    // -----------------------------------------------------------------

    public function setLayout(string $layout): void
    {
        $escolha = AgendaLayout::tryFrom($layout);

        if ($escolha !== null) {
            auth()->user()->update(['agenda_layout' => $escolha]);
        }
    }

    public function toggleColors(): void
    {
        $this->showColors = ! $this->showColors;
    }

    /** Qualquer pessoa do perfil escolhe a cor de qualquer uma das duas; só vale cor da paleta. */
    public function setMemberColor(string $memberId, string $hex): void
    {
        if (! MemberPalette::isAllowed($hex)) {
            return;
        }

        $this->membroOuFalha($memberId)->update(['color_hex' => strtoupper($hex)]);
    }

    public function newAppointmentOn(string $date): void
    {
        $this->newAppointment();

        $dia = $this->parseDay($date);

        if ($dia !== null) {
            $this->scheduledDate = $dia->toDateString();
        }
    }

    private function parseDay(string $date): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        $dia = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        return $dia !== false && $dia->toDateString() === $date ? $dia : null;
    }

    /**
     * Os compromissos do período: consulta e exame com horário, na cor de quem é, e item de cuidado como compromisso de dia
     * inteiro (vazado). Cada compromisso já traz o que a pessoa precisa ver sem abrir: o título, o horário, quem é e onde.
     *
     * @return Collection<int, CalendarEvent>
     */
    protected function calendarEvents(CarbonImmutable $inicio, CarbonImmutable $fim): Collection
    {
        $profileId = app(ProfileContext::class)->profileId();
        $membros = $this->membros();
        $ehCasal = $membros->count() > 1;
        $cores = $membros->mapWithKeys(fn (ProfileMember $m) => [$m->id => $m->calendarColor()]);
        $padrao = MemberPalette::defaultFor(null);

        $consultas = HealthAppointment::query()
            ->where('profile_id', $profileId)
            ->whereBetween('scheduled_at', [$inicio->startOfDay(), $fim->endOfDay()])
            ->with('member')
            ->orderBy('scheduled_at')
            ->get()
            ->map(function (HealthAppointment $c) use ($cores, $padrao, $ehCasal): CalendarEvent {
                $quemAtende = implode(' · ', array_filter([$c->specialty, $c->professional_name]));

                return new CalendarEvent(
                    key: 'consulta:'.$c->id,
                    title: ($c->status->didNotHappen() ? '('.mb_strtolower($c->status->label()).') ' : '').$c->title,
                    start: CarbonImmutable::instance($c->scheduled_at),
                    color: $cores[$c->member_id] ?? $padrao,
                    tag: $c->kind->label().($c->status !== \App\Enums\HealthAppointmentStatus::Scheduled ? ' · '.$c->status->label() : ($c->awaitsConfirmation() ? ' · confirmar' : '')),
                    lines: array_values(array_filter([
                        $ehCasal ? $c->member->name : null,
                        $quemAtende !== '' && $quemAtende !== $c->title ? $quemAtende : null,
                        $c->location,
                    ])),
                    muted: $c->isPast() || $c->status !== \App\Enums\HealthAppointmentStatus::Scheduled,
                    // O detalhe já mostra quem atende, onde e como falar (x-appointment-details): aqui só entra de quem é.
                    detailLines: $ehCasal ? [$c->member->name] : [],
                );
            });

        $cuidados = HealthCareItem::query()
            ->where('profile_id', $profileId)
            ->where('is_active', true)
            ->whereBetween('next_due_on', [$inicio->toDateString(), $fim->toDateString()])
            ->with('member')
            ->get()
            ->map(fn (HealthCareItem $i): CalendarEvent => new CalendarEvent(
                key: 'cuidado:'.$i->id,
                title: 'Trocar ou revisar: '.$i->name,
                start: CarbonImmutable::parse($i->next_due_on->toDateString())->startOfDay(),
                allDay: true,
                color: $cores[$i->member_id] ?? $padrao,
                tag: 'Item de cuidado',
                lines: array_values(array_filter([$ehCasal ? $i->member->name : null, $i->device_name, $i->frequencyLabel()])),
                hollow: true,
                shortTitle: $i->name,
                detailLines: array_values(array_filter([$ehCasal ? $i->member->name : null, $i->device_name, $i->frequencyLabel()])),
            ));

        return $consultas->concat($cuidados)->values();
    }

    /** A consulta ou o item de cuidado aberto no detalhe do calendário, para a tela mostrar o que é próprio de cada um. */
    private function compromissoAberto(): array
    {
        [$tipo, $id] = array_pad(explode(':', (string) $this->openEvent, 2), 2, null);

        return [
            'consultaAberta' => $tipo === 'consulta' && $id !== null ? HealthAppointment::query()->with('member')->find($id) : null,
            'cuidadoAberto' => $tipo === 'cuidado' && $id !== null ? HealthCareItem::query()->with('member')->find($id) : null,
        ];
    }

    public function newAppointment(): void
    {
        $this->resetForm();
        $this->memberId = $this->membros()->first()?->id;
        $this->showForm = true;
    }

    public function editAppointment(string $appointmentId): void
    {
        $consulta = HealthAppointment::query()->findOrFail($appointmentId);

        $this->resetForm();
        $this->closeEvent();
        $this->editingId = $consulta->id;
        $this->memberId = $consulta->member_id;
        $this->kind = $consulta->kind->value;
        $this->title = $consulta->title;
        $this->professionalName = (string) $consulta->professional_name;
        $this->specialty = (string) $consulta->specialty;
        $this->location = (string) $consulta->location;
        $this->address = (string) $consulta->address;
        $this->phone = (string) $consulta->phone;
        $this->bookedByName = (string) $consulta->booked_by_name;
        $this->bookedWithName = (string) $consulta->booked_with_name;
        $this->scheduledDate = $consulta->scheduled_at->toDateString();
        $this->scheduledTime = $consulta->scheduled_at->format('H:i');
        $this->notes = (string) $consulta->notes;
        $this->routineId = (string) $consulta->routine_id;
        $this->followupId = $this->followupAtOpen = (string) $consulta->followups()->first()?->id;
        $this->resetProfessional($consulta->professional_id, (string) $consulta->professional_name === '');
        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->showForm = false;
    }

    public function save(HealthAppointmentService $service): void
    {
        $this->validate([
            'memberId' => ['required', 'string'],
            'kind' => ['required', 'in:consultation,exam'],
            // Consulta com profissional ou especialidade ganha o título sozinha; nos demais casos ele é obrigatório.
            'title' => [
                Rule::requiredIf(fn () => $this->kind === 'exam' || ($this->professionalName === '' && $this->specialty === '')),
                'nullable', 'string', 'max:120',
            ],
            'professionalName' => ['nullable', 'string', 'max:120'],
            'specialty' => ['nullable', 'string', 'max:80'],
            'location' => ['nullable', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[\d\s().+\-]{8,30}$/'],
            'bookedByName' => ['nullable', 'string', 'max:120'],
            'bookedWithName' => ['nullable', 'string', 'max:120'],
            'scheduledDate' => ['required', 'date'],
            'scheduledTime' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], attributes: [
            'memberId' => 'pessoa', 'kind' => 'tipo', 'title' => 'título', 'professionalName' => 'profissional',
            'specialty' => 'especialidade', 'location' => 'estabelecimento', 'address' => 'endereço', 'phone' => 'telefone',
            'bookedByName' => 'quem agendou', 'bookedWithName' => 'agendado com', 'scheduledDate' => 'data',
            'scheduledTime' => 'hora', 'notes' => 'observações',
        ]);

        $consulta = $this->kind === 'consultation';

        $dados = [
            'kind' => $this->kind,
            'title' => $this->title,
            // Profissional e especialidade só existem em consulta; em exame o título já diz o que é.
            'professional_name' => $consulta ? $this->professionalName : null,
            'specialty' => $consulta ? $this->specialty : null,
            'location' => $this->location,
            'address' => $this->address,
            'phone' => $this->phone,
            'booked_by_name' => $this->bookedByName,
            'booked_with_name' => $this->bookedWithName,
            'scheduled_at' => "{$this->scheduledDate} {$this->scheduledTime}",
            'notes' => $this->notes,
        ];
        // Os ids vêm do navegador: só valem os da própria pessoa do compromisso (e que quem olha enxerga). Conferidos ANTES de gravar.
        $pessoa = $this->editingId !== null ? HealthAppointment::query()->findOrFail($this->editingId)->member_id : $this->memberId;
        $rotina = $this->routineId !== '' ? \App\Models\HealthRoutine::query()->where('member_id', $pessoa)->findOrFail($this->routineId) : null;
        $acompanhamento = $this->followupId !== '' ? \App\Models\HealthFollowup::query()->where('member_id', $pessoa)->findOrFail($this->followupId) : null;

        $profissional = $consulta ? $this->resolveProfessional((string) $pessoa, $this->professionalName, [
            'specialty' => $this->specialty, 'place' => $this->location, 'address' => $this->address, 'phone' => $this->phone,
        ]) : null;

        if ($this->editingId !== null) {
            $gravada = $service->update(HealthAppointment::query()->findOrFail($this->editingId), $dados);
        } else {
            $gravada = $service->create($this->membroOuFalha($this->memberId), $dados, $this->autor());
        }

        if ($gravada->professional_id !== $profissional) {
            $gravada->update(['professional_id' => $profissional]);
        }

        $this->ligar($gravada, $rotina, $acompanhamento);

        $this->showForm = false;
    }

    private function ligar(HealthAppointment $consulta, ?\App\Models\HealthRoutine $rotina, ?\App\Models\HealthFollowup $acompanhamento): void
    {
        if ($consulta->routine_id !== $rotina?->id) {
            $consulta->update(['routine_id' => $rotina?->id]);
        }

        if ($this->followupAtOpen === (string) $acompanhamento?->id) {
            return;
        }

        $servico = app(\App\Services\HealthFollowupService::class);

        if ($this->followupAtOpen !== '') {
            $anterior = \App\Models\HealthFollowup::query()->find($this->followupAtOpen);
            if ($anterior !== null) {
                $servico->detachAppointment($anterior, $consulta->id);
            }
        }

        if ($acompanhamento !== null) {
            $servico->attachAppointment($acompanhamento, $consulta);
        }
    }

    /** Confirma o que aconteceu: realizada, não realizada, cancelada, ou volta para agendada (corrige um engano). */
    public function markStatus(string $appointmentId, string $status, HealthAppointmentService $service): void
    {
        try {
            $consulta = $service->setStatus(HealthAppointment::query()->findOrFail($appointmentId), \App\Enums\HealthAppointmentStatus::from($status), auth()->user());
        } catch (\DomainException $e) {
            $this->addError('status', $e->getMessage());

            return;
        }

        // Só depois de confirmado é que se sabe quando sai o resultado: a pergunta abre na hora (e pode ficar para depois).
        $this->closeForecast();
        $this->closeStored();

        if ($consulta->status === \App\Enums\HealthAppointmentStatus::Done) {
            $this->openForecast($consulta->id, false);
        }
    }

    protected function forecastAppointment(string $id): HealthAppointment
    {
        return HealthAppointment::query()->findOrFail($id);
    }

    /** "Eu levo": qualquer participante, inclusive o de leitura (ver HealthAppointmentService::volunteerEscort). */
    public function takeEscort(string $appointmentId, HealthAppointmentService $service): void
    {
        $service->volunteerEscort($this->consultaDeCuidado($appointmentId), auth()->user());
    }

    public function assignEscort(string $appointmentId, string $userId, HealthAppointmentService $service): void
    {
        if ($userId === '') {
            $service->releaseEscort($this->consultaDeCuidado($appointmentId), auth()->user());

            return;
        }

        $service->assignEscort($this->consultaDeCuidado($appointmentId), \App\Models\User::query()->findOrFail($userId), auth()->user());
    }

    public function releaseEscort(string $appointmentId, HealthAppointmentService $service): void
    {
        $service->releaseEscort($this->consultaDeCuidado($appointmentId), auth()->user());
    }

    /** A consulta, só se o perfil ativo é de uma pessoa acompanhada ("quem leva" só existe ali). */
    private function consultaDeCuidado(string $appointmentId): HealthAppointment
    {
        $consulta = HealthAppointment::query()->findOrFail($appointmentId);

        // Em pessoa acompanhada, e em perfil comum só quando um familiar acompanha a saúde da pessoa (quem pode ser escolhido é conferido no serviço).
        abort_if(app(\App\Services\CareParticipants::class)->forAppointment($consulta)->isEmpty(), 404);

        return $consulta;
    }

    public function delete(string $appointmentId, HealthAppointmentService $service): void
    {
        $service->delete(HealthAppointment::query()->findOrFail($appointmentId));
        $this->closeEvent();
    }

    public function render()
    {
        $profileId = app(ProfileContext::class)->profileId();
        $membros = $this->membros();

        return view('livewire.health.health-appointment-index', [
            'membros' => $membros,
            'layout' => auth()->user()->agenda_layout ?? AgendaLayout::List,
            'coresDosMembros' => $membros->mapWithKeys(fn (ProfileMember $m) => [$m->id => $m->calendarColor()])->all(),
            'paleta' => MemberPalette::COLORS,
            'calendario' => $this->calendarData(),
            'upcoming' => HealthAppointment::query()->where('profile_id', $profileId)->upcoming()->with(['member', 'createdByUser', 'escort', 'routine', 'followups'])->get(),
            'past' => HealthAppointment::query()->where('profile_id', $profileId)->past()->with(['member', 'createdByUser', 'statusBy', 'routine', 'followups', 'examItems'])->get(),
            'previsao' => app(\App\Services\HealthExamForecastService::class),
            'painelDoResultado' => $this->forecastPanel(),
            'painelDoGuardado' => $this->storedPanel(),
            'pedidosSemData' => \App\Models\HealthExamRequest::query()->open()->with(['member', 'items.appointment'])->orderBy('requested_on')->get(),
            'campoProfissional' => $this->showForm && $this->kind === 'consultation' ? $this->professionalField((string) $this->memberId, $this->professionalName) : null,
            'rotinasDaPessoa' => $this->showForm && $this->memberId ? \App\Models\HealthRoutine::query()->where('member_id', $this->memberId)->get() : collect(),
            'acompanhamentosDaPessoa' => $this->showForm && $this->memberId ? \App\Models\HealthFollowup::query()->where('member_id', $this->memberId)->orderByDesc('started_on')->get() : collect(),
            'editingExisting' => $this->editingId !== null,
            'emPessoaAcompanhada' => app(ProfileContext::class)->isCaregiver() || app(ProfileContext::class)->profile()?->isCare(),
            // Quem pode ser escolhido para levar cada pessoa: na pessoa acompanhada, o dono, os cuidadores e ela; em perfil comum, ela, o cônjuge e os
            // familiares que acompanham a SAÚDE dela (vazio, e sem "quem leva", se ninguém de fora acompanha).
            'participantes' => $this->participantesPorPessoa($membros),
            'podeEscalar' => app(ProfileContext::class)->canWriteAsCaregiver(),
        ] + $this->compromissoAberto());
    }

    /** @return array<string, Collection<int, \App\Models\User>> id da pessoa => quem pode levá-la */
    private function participantesPorPessoa(Collection $membros): array
    {
        $perfil = app(ProfileContext::class)->profile();
        $servico = app(\App\Services\CareParticipants::class);

        if ($perfil === null || app(ProfileContext::class)->isConsultant()) {
            return [];
        }

        if ($perfil->isCare()) {
            $todos = $servico->forProfile($perfil);

            return $membros->mapWithKeys(fn (ProfileMember $m) => [$m->id => $todos])->all();
        }

        return $membros->mapWithKeys(fn (ProfileMember $m) => [$m->id => $servico->forMember($perfil, $m)])->all();
    }

    private function membros(): Collection
    {
        return ProfileMember::query()
            ->visibleHere()
            ->orderBy('role')
            ->get();
    }

    private function membroOuFalha(?string $memberId): ProfileMember
    {
        return ProfileMember::query()
            ->visibleHere()
            ->findOrFail($memberId);
    }

    private function autor(): ?ProfileMember
    {
        return app(ProfileContext::class)->member();
    }

    private function resetForm(): void
    {
        $this->reset(
            'editingId', 'memberId', 'kind', 'title', 'professionalName', 'specialty', 'location', 'address', 'phone',
            'bookedByName', 'bookedWithName', 'scheduledDate', 'scheduledTime', 'notes', 'routineId', 'followupId', 'followupAtOpen',
        );
        $this->kind = 'consultation';
        $this->resetProfessional();
        $this->resetErrorBag();
    }
}
