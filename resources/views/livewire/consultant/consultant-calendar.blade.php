<div class="space-y-6">
    <div>
        <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Agenda</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
            {{ auth()->user()->isConsultant() ? 'Reuniões com os clientes, prazos de tarefas e retornos de leads.' : 'Os retornos combinados com os seus leads.' }}
        </p>
    </div>

    @include('livewire.consultant.partials.agenda-calendar')
</div>
