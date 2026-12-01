<div class="space-y-6">

    <div class="flex items-start justify-between gap-3">
        <div>
            <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Agenda de Saúde</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                Consultas e exames, com quem atende, onde fica e como falar com o local. @if ($emPessoaAcompanhada) Visível para quem cuida desta pessoa. @else Visível para você e seu cônjuge. @endif Avisamos um dia antes.
            </p>
        </div>
        <button type="button" data-write wire:click="newAppointment" class="btn-primary shrink-0 px-3 py-2 text-sm">+ Agendar</button>
    </div>

    {{-- O que vem primeiro na tela: a preferência fica na conta, a tela mostra sempre os dois. --}}
    @php
        $ehCasal = $membros->count() > 1;
        $calendarioPrimeiro = $layout === \App\Enums\AgendaLayout::Calendar;
    @endphp
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-xs text-slate-500 dark:text-slate-400" role="group" aria-label="O que mostrar primeiro">
            <span>Mostrar primeiro:</span>
            @foreach (\App\Enums\AgendaLayout::cases() as $opcao)
                <button
                    type="button"
                    wire:click="setLayout('{{ $opcao->value }}')"
                    aria-pressed="{{ $layout === $opcao ? 'true' : 'false' }}"
                    @class([
                        'rounded-full px-3 py-1 font-medium transition',
                        'bg-saude-800 text-white dark:bg-saude-200 dark:text-saude-950' => $layout === $opcao,
                        'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-white/10 dark:text-slate-300 dark:hover:bg-white/15' => $layout !== $opcao,
                    ])
                >{{ $opcao === \App\Enums\AgendaLayout::Calendar ? 'Calendário' : 'Lista' }}</button>
            @endforeach
        </div>
        @if ($ehCasal)
            <button type="button" wire:click="toggleColors" class="btn-ghost px-2 py-1 text-xs">{{ $showColors ? 'Fechar cores' : 'Cores do calendário' }}</button>
        @endif
    </div>

    {{-- Cada pessoa do casal tem a sua cor; qualquer uma das duas pode mudar. Só cores da paleta. --}}
    @if ($ehCasal && $showColors)
        <section class="card space-y-4 p-5">
            <p class="eyebrow">Cores do calendário</p>
            @foreach ($membros as $membro)
                <div class="flex flex-wrap items-center gap-3" wire:key="cor-{{ $membro->id }}">
                    <span class="flex min-w-24 items-center gap-2 text-sm font-medium text-slate-800 dark:text-slate-200">
                        <span class="inline-block h-3 w-3 rounded-full" style="background-color: {{ $coresDosMembros[$membro->id] }}"></span>
                        {{ $membro->name }}
                    </span>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($paleta as $hex => $nome)
                            <button
                                type="button"
                                wire:click="setMemberColor('{{ $membro->id }}', '{{ $hex }}')"
                                title="{{ $nome }}"
                                aria-label="{{ $nome }} para {{ $membro->name }}"
                                aria-pressed="{{ $coresDosMembros[$membro->id] === $hex ? 'true' : 'false' }}"
                                @class([
                                    'h-7 w-7 rounded-full ring-offset-2 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-500 dark:ring-offset-slate-900',
                                    'ring-2 ring-slate-800 dark:ring-white' => $coresDosMembros[$membro->id] === $hex,
                                ])
                                style="background-color: {{ $hex }}"
                            ></button>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    {{-- Exames pedidos que ainda não têm data: a Agenda só guarda o que tem dia e hora, então eles ficam avisados aqui. --}}
    @if ($pedidosSemData->isNotEmpty())
        <section class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200" data-pedidos-sem-data>
            <p class="font-medium">{{ $pedidosSemData->count() === 1 ? '1 pedido ainda sem data' : $pedidosSemData->count().' pedidos ainda sem data' }}</p>
            <ul class="mt-1 space-y-0.5">
                @foreach ($pedidosSemData as $p)
                    <li>
                        {{ $p->member->name }} · {{ $p->title }}
                        <a href="{{ route('health.exams.show', $p->id) }}" class="font-medium underline">Marcar data</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @php
        $aguardando = $past->filter(fn ($c) => $c->awaitsConfirmation())->count();
    @endphp

    {{-- Consulta que já passou e ninguém confirmou se aconteceu: aviso no alto, o item fica no histórico (no fim da tela). --}}
    @if ($aguardando > 0)
        <a href="#historico" class="flex items-center gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 hover:bg-amber-100 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200">
            <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-full bg-amber-500"></span>
            <span>
                @if ($aguardando === 1) 1 consulta já passou e ainda não foi confirmada. @else {{ $aguardando }} consultas já passaram e ainda não foram confirmadas. @endif
                Diga se foi realizada: ajuda quem acompanha a saber o que aconteceu.
            </span>
        </a>
    @endif

    <div class="space-y-6">

    {{-- Na ordem que a pessoa escolheu: o HTML já sai nela, para o foco do teclado e o leitor de tela seguirem o que se vê. O histórico fica SEMPRE no fim. --}}
    @if ($calendarioPrimeiro)
        @include('livewire.health.partials.agenda-calendar')
    @endif

    <section class="card space-y-3 p-5">
        <p class="eyebrow">Próximas</p>
        @if ($upcoming->isEmpty())
            <p class="text-xs text-slate-400">Nada agendado.</p>
        @else
            <ul class="space-y-2">
                @foreach ($upcoming as $consulta)
                    <li class="rounded-xl border border-l-4 border-slate-100 border-l-saude-800 p-3 dark:border-white/10 dark:border-l-saude-200" wire:key="up-{{ $consulta->id }}">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-slate-800 dark:text-slate-200">
                                {{ $consulta->title }}
                                <span class="ml-1 rounded-full bg-saude-200/40 px-2 py-0.5 text-[10px] font-medium text-saude-800 dark:bg-saude-800/30 dark:text-saude-200">{{ $consulta->kind->label() }}</span>
                                <span class="ml-1 rounded-full bg-saude-800 px-2 py-0.5 text-[10px] font-medium text-white dark:bg-saude-200 dark:text-saude-950">Agendada</span>
                            </p>
                            @include('livewire.health.partials.appointment-links', ['consulta' => $consulta])
                            <p class="mt-0.5 flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                @if ($ehCasal)<span class="inline-block h-2 w-2 shrink-0 rounded-full" style="background-color: {{ $coresDosMembros[$consulta->member_id] ?? '#2563EB' }}"></span>@endif
                                <span>{{ $consulta->member->name }} · {{ $consulta->scheduled_at->format('d/m/Y \à\s H:i') }}</span>
                            </p>
                            <x-appointment-details :consulta="$consulta" />
                            <p class="mt-0.5"><x-registered-by :model="$consulta" /></p>
                            @php $quemLeva = $participantes[$consulta->member_id] ?? collect(); @endphp
                            @if ($quemLeva->isNotEmpty())
                                <x-escort-line :consulta="$consulta" :participantes="$quemLeva" :pode-escalar="$podeEscalar" />
                            @endif
                            <x-calendar-actions :consulta="$consulta" :show-person="$membros->count() > 1" />
                        </div>
                        <x-acoes rodape>
                            <x-acao data-write wire:click="editAppointment('{{ $consulta->id }}')">Editar</x-acao>
                            <x-acao tipo="cancelar" data-write wire:click="markStatus('{{ $consulta->id }}', 'cancelled')" wire:confirm="Marcar esta consulta como cancelada? Ela sai das próximas e vai para o histórico.">Cancelar</x-acao>
                            <x-acao tipo="remover" data-write wire:click="delete('{{ $consulta->id }}')" wire:confirm="Remover este agendamento?">Remover</x-acao>
                        </x-acoes>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @unless ($calendarioPrimeiro)
        @include('livewire.health.partials.agenda-calendar')
    @endunless

    {{-- Histórico: sempre por último. Cada item mostra, sem dúvida, se a consulta foi realizada, não realizada, cancelada ou se ainda espera confirmação. --}}
    <section id="historico" class="card space-y-3 p-5">
        <p class="eyebrow">Histórico</p>
        @error('status') <p class="text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
        @if ($past->isEmpty())
            <p class="text-xs text-slate-400">Nenhum registro ainda.</p>
        @else
            <ul class="space-y-2">
                @foreach ($past as $consulta)
                    @php
                        $status = $consulta->status;
                        $pendente = $consulta->awaitsConfirmation();
                        $estilo = match (true) {
                            $pendente => 'border-l-amber-400 bg-amber-50/70 dark:bg-amber-500/10',
                            $status === \App\Enums\HealthAppointmentStatus::Done => 'border-l-emerald-500 bg-emerald-50/50 dark:bg-emerald-500/10',
                            $status === \App\Enums\HealthAppointmentStatus::Cancelled => 'border-l-rose-500 bg-rose-50/60 dark:bg-rose-500/10',
                            $status === \App\Enums\HealthAppointmentStatus::NotDone => 'border-l-orange-500 bg-orange-50/60 dark:bg-orange-500/10',
                            default => 'border-l-slate-300 bg-slate-50 dark:bg-white/5',
                        };
                        $selo = match (true) {
                            $pendente => 'bg-amber-200 text-amber-900 dark:bg-amber-500/30 dark:text-amber-100',
                            $status === \App\Enums\HealthAppointmentStatus::Done => 'bg-emerald-200 text-emerald-900 dark:bg-emerald-500/30 dark:text-emerald-100',
                            $status === \App\Enums\HealthAppointmentStatus::Cancelled => 'bg-rose-200 text-rose-900 dark:bg-rose-500/30 dark:text-rose-100',
                            $status === \App\Enums\HealthAppointmentStatus::NotDone => 'bg-orange-200 text-orange-900 dark:bg-orange-500/30 dark:text-orange-100',
                            default => 'bg-slate-200 text-slate-700',
                        };
                    @endphp
                    <li class="rounded-xl border border-l-4 border-slate-100 p-3 dark:border-white/10 {{ $estilo }}" wire:key="past-{{ $consulta->id }}">
                            <div class="min-w-0">
                                <p @class(['text-sm font-medium', 'text-slate-800 dark:text-slate-200' => ! $status->didNotHappen(), 'text-slate-500 line-through decoration-rose-500 dark:text-slate-400' => $status->didNotHappen()])>
                                    {{ $consulta->title }}
                                </p>
                                <p class="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide {{ $selo }}">{{ $pendente ? 'Aguardando confirmação' : $status->label() }}</span>
                                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-500 dark:bg-white/10 dark:text-slate-400">{{ $consulta->kind->label() }}</span>
                                </p>
                                <p class="mt-1 flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                    @if ($ehCasal)<span class="inline-block h-2 w-2 shrink-0 rounded-full" style="background-color: {{ $coresDosMembros[$consulta->member_id] ?? '#2563EB' }}"></span>@endif
                                    <span>{{ $consulta->member->name }} · {{ $consulta->scheduled_at->format('d/m/Y') }}</span>
                                </p>
                                @include('livewire.health.partials.appointment-links', ['consulta' => $consulta])
                                <x-appointment-details :consulta="$consulta" />
                                @if ($status !== \App\Enums\HealthAppointmentStatus::Scheduled && $consulta->status_at)
                                    <p class="mt-0.5 text-xs text-slate-400">{{ $consulta->statusBy ? 'Confirmado por '.$consulta->statusBy->name : 'Confirmado' }} em {{ $consulta->status_at->format('d/m/Y') }}</p>
                                @endif
                                <p class="mt-0.5"><x-registered-by :model="$consulta" /></p>
                                @if ($status === \App\Enums\HealthAppointmentStatus::Done)
                                    <x-health.add-to-card class="mt-1" :member="$consulta->member_id" :origin="'appointment:'.$consulta->id" />
                                @endif

                                @php $resultado = $previsao->summary($consulta); @endphp
                                @if ($resultado !== null)
                                    <p class="mt-1.5 text-xs font-semibold text-slate-700 dark:text-slate-200" data-resultado-do-exame>{{ $resultado }}</p>
                                @endif

                                @if ($pendente)
                                    <x-acoes class="mt-2" data-write>
                                        <span class="text-xs text-slate-500 dark:text-slate-400">Como foi?</span>
                                        <x-acao tipo="confirmar" wire:click="markStatus('{{ $consulta->id }}', 'done')">Foi realizada</x-acao>
                                        <x-acao tipo="cancelar" wire:click="markStatus('{{ $consulta->id }}', 'not_done')">Não foi realizada</x-acao>
                                        <x-acao tipo="remover" icone="x" wire:click="markStatus('{{ $consulta->id }}', 'cancelled')">Foi cancelada</x-acao>
                                    </x-acoes>
                                @endif
                            </div>

                        @if ($painelDoResultado !== null && $painelDoResultado['consulta']->id === $consulta->id)
                            @include('livewire.health.partials.exam-forecast', ['painel' => $painelDoResultado])
                        @endif

                        @if ($painelDoGuardado !== null && $painelDoGuardado['consulta']->id === $consulta->id)
                            @include('livewire.health.partials.stored-result', ['painel' => $painelDoGuardado])
                        @endif

                        <x-acoes rodape>
                            <x-acao data-write wire:click="editAppointment('{{ $consulta->id }}')">Editar</x-acao>
                            @if ($previsao->asks($consulta))
                                @if ($forecastId !== $consulta->id)
                                    <x-acao icone="calendario" data-write wire:click="openForecast('{{ $consulta->id }}')">Data do resultado</x-acao>
                                @endif
                                @unless ($previsao->hasOrder($consulta))
                                    <x-acao tipo="confirmar" icone="enviar" data-write :href="route('health.exams.index', ['compromisso' => $consulta->id])" wire:navigate>Enviar laudo</x-acao>
                                    <x-acao data-write :href="route('health.exams.manual', ['compromisso' => $consulta->id])" wire:navigate>Digitar resultado</x-acao>
                                    @if ($storedFor !== $consulta->id)
                                        <x-acao tipo="confirmar" data-write wire:click="openStored('{{ $consulta->id }}')">Já guardei o resultado</x-acao>
                                    @endif
                                @endunless
                            @endif
                            @if ($previsao->canReopen($consulta))
                                <x-acao tipo="desfazer" data-write wire:click="reopenResult('{{ $consulta->id }}')" wire:confirm="Voltar a esperar o resultado deste exame? O resultado guardado continua em Exames.">Voltar a esperar o resultado</x-acao>
                            @endif
                            @foreach ($consulta->examItems->pluck('request_id')->unique() as $pedidoDoExame)
                                <x-acao icone="abrir" :href="route('health.exams.show', $pedidoDoExame)" wire:navigate>Abrir pedido</x-acao>
                            @endforeach
                            @if ($status !== \App\Enums\HealthAppointmentStatus::Scheduled)
                                <x-acao tipo="desfazer" data-write wire:click="markStatus('{{ $consulta->id }}', 'scheduled')" wire:confirm="Voltar esta consulta para agendada?">Desfazer</x-acao>
                            @endif
                            <x-acao tipo="remover" data-write wire:click="delete('{{ $consulta->id }}')" wire:confirm="Remover este registro de vez?">Remover</x-acao>
                        </x-acoes>

                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    </div>{{-- /calendário, próximas e histórico --}}

    <x-modal wire-model="showForm">
        <form wire:submit="save" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingExisting ? 'Editar' : 'Agendar' }}</h2>
                <button type="button" wire:click="closeForm" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <div class="grid gap-4 @sm:grid-cols-2 *:min-w-0">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Pessoa</label>
                    <select wire:model.live="memberId" class="select mt-1.5 w-full">
                        @foreach ($membros as $membro)
                            <option value="{{ $membro->id }}">{{ $membro->name }}</option>
                        @endforeach
                    </select>
                    @error('memberId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Tipo</label>
                    <select wire:model.live="kind" class="select mt-1.5 w-full">
                        <option value="consultation">Consulta</option>
                        <option value="exam">Exame</option>
                    </select>
                    @error('kind') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                @if ($kind === 'consultation')
                    <div wire:key="profissional-da-consulta">
                        @if ($campoProfissional)
                            <x-health.professional-field model="professionalName" label="Profissional" :field="$campoProfissional" placeholder="Ex.: Dr. João Silva" />
                        @endif
                        @error('professionalName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        @if ($professionalId !== '')
                            <p class="mt-1 text-xs text-slate-400">Dados preenchidos pelo cadastro. Você pode mudar só nesta consulta.</p>
                        @endif
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Especialidade</label>
                        <input type="text" wire:model="specialty" class="input mt-1.5" placeholder="Ex.: Otorrinolaringologia" maxlength="80">
                        @error('specialty') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">
                        {{ $kind === 'consultation' ? 'Título' : 'Nome do exame' }}
                        @if ($kind === 'consultation')<span class="font-normal text-slate-400">(opcional se informar profissional ou especialidade)</span>@endif
                    </label>
                    <input type="text" wire:model="title" class="input mt-1.5" placeholder="{{ $kind === 'consultation' ? 'Ex.: Retorno do aparelho auditivo' : 'Ex.: Hemograma completo' }}" maxlength="120">
                    @error('title') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data</label>
                    <input type="date" wire:model="scheduledDate" class="input mt-1.5">
                    @error('scheduledDate') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Hora</label>
                    <input type="time" wire:model="scheduledTime" class="input mt-1.5">
                    @error('scheduledTime') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="@sm:col-span-2 border-t border-slate-100 pt-4 dark:border-white/10">
                    <p class="text-xs font-semibold text-slate-700 dark:text-slate-300">Onde fica</p>
                </div>
                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Estabelecimento <span class="font-normal text-slate-400">(clínica, hospital, laboratório)</span></label>
                    <input type="text" wire:model="location" class="input mt-1.5" placeholder="Ex.: Clínica Vida" maxlength="160">
                    @error('location') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Endereço</label>
                    <input type="text" wire:model="address" autocomplete="off" class="input mt-1.5" placeholder="Ex.: Rua das Flores, 100, sala 3" maxlength="200">
                    @error('address') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Telefone ou contato</label>
                    <input type="tel" wire:model="phone" autocomplete="off" class="input mt-1.5" placeholder="(41) 3000-0000" maxlength="30">
                    @error('phone') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="@sm:col-span-2 border-t border-slate-100 pt-4 dark:border-white/10">
                    <p class="text-xs font-semibold text-slate-700 dark:text-slate-300">Agendamento</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Agendado por</label>
                    <input type="text" wire:model="bookedByName" class="input mt-1.5" placeholder="Quem da família marcou" maxlength="120">
                    @error('bookedByName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Agendado com</label>
                    <input type="text" wire:model="bookedWithName" class="input mt-1.5" placeholder="Secretária ou atendente" maxlength="120">
                    @error('bookedWithName') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Observações</label>
                    <textarea wire:model="notes" class="input mt-1.5" rows="2" placeholder="Antes: levar exames anteriores. Depois: o que aconteceu, resultado, próximos passos."></textarea>
                    @error('notes') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                @if ($rotinasDaPessoa->isNotEmpty())
                    <div wire:key="campo-rotina">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Check-up ou rotina (opcional)</label>
                        <select wire:model="routineId" class="select mt-1.5 w-full">
                            <option value="">Nenhum</option>
                            @foreach ($rotinasDaPessoa as $r)
                                <option value="{{ $r->id }}">{{ $r->name }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">Conta no ciclo da rotina quando for realizada.</p>
                    </div>
                @endif
                @if ($acompanhamentosDaPessoa->isNotEmpty())
                    <div wire:key="campo-acompanhamento">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Acompanhamento (opcional)</label>
                        <select wire:model="followupId" class="select mt-1.5 w-full">
                            <option value="">Nenhum</option>
                            @foreach ($acompanhamentosDaPessoa as $a)
                                <option value="{{ $a->id }}">{{ $a->title }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">Entra na linha do tempo do problema.</p>
                    </div>
                @endif
            </div>

            <button type="submit" class="btn-primary w-full">Salvar</button>
        </form>
    </x-modal>
</div>
