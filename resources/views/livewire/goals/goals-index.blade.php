@use('App\Support\Money')

<div class="space-y-6">

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="font-display text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">Sonhos &amp; Objetivos</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Ordenados por prioridade.</p>
        </div>
        <button type="button" wire:click="openForm" class="btn-secondary px-3 py-1.5 text-sm">Novo objetivo</button>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-5">
            <p class="eyebrow">Soma dos objetivos</p>
            <p class="figure mt-2 text-2xl font-medium text-slate-900 dark:text-white">{{ Money::format($totalTarget) }}</p>
        </div>
        <div class="card p-5">
            <p class="eyebrow">Já acumulado</p>
            <p class="figure mt-2 text-2xl font-medium text-brand-800 dark:text-brand-300">{{ Money::format($totalAccumulated) }}</p>
        </div>
        <div class="card p-5">
            <p class="eyebrow">Guardar por mês</p>
            <p class="figure mt-2 text-2xl font-medium text-amber-700 dark:text-amber-400">{{ Money::format($totalMonthlyNeeded) }}</p>
            <p class="mt-1 text-xs text-slate-400">Para cumprir os prazos definidos.</p>
        </div>
    </div>

    @if ($goals->isEmpty())
        <div class="rounded-2xl border border-dashed border-slate-300 dark:border-slate-600 bg-white/60 dark:bg-slate-800/40 px-5 py-12 text-center">
            <p class="text-sm text-slate-600 dark:text-slate-300">Nenhum objetivo cadastrado.</p>
            <p class="mt-1 text-xs text-slate-400">Cadastre um sonho ou meta, com valor e prazo, e acompanhe o quanto já avançou.</p>
        </div>
    @else
        <ul class="grid gap-3 lg:grid-cols-2">
            @foreach ($goals as $objetivo)
                <li class="card min-w-0 p-5" data-goal-card>
                    <div class="flex items-start gap-4">
                        <x-anel-progresso :pct="$objetivo->progressPercentage()" :cor="$objetivo->isAchieved() ? 'text-emerald-600 dark:text-emerald-400' : 'text-brand-700 dark:text-brand-400'" />
                    <div class="flex min-w-0 flex-1 flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-800 text-xs font-medium text-white">
                                    {{ $objetivo->priority }}
                                </span>
                                <p class="truncate text-sm font-medium text-slate-800 dark:text-slate-200">{{ $objetivo->name }}</p>
                            </div>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                {{ $objetivo->funding_method->label() }}
                                @if ($objetivo->retirementRule) · aposentadoria @endif
                                @if ($objetivo->target_date) · até {{ $objetivo->target_date->format('m/Y') }} @endif
                                @if ($objetivo->member) · {{ $objetivo->member->name }} @else · do casal @endif
                                @if ($objetivo->investments->isNotEmpty()) · ligado a {{ $objetivo->investments->pluck('name')->implode(', ') }} @elseif ($objetivo->hasInvestmentLinks()) · ligado a investimento que você não vê @endif
                                @if ($objetivo->linkedDebt) · consórcio {{ $objetivo->linkedDebt->name }} @endif
                            </p>
                        </div>

                        <div class="shrink-0 text-right">
                            <p class="text-sm tabular-nums text-slate-800 dark:text-slate-200">{{ Money::format($objetivo->estimated_value) }}</p>
                            @if ($mensal = $objetivo->monthlyNeeded())
                                <p class="text-xs tabular-nums text-slate-500 dark:text-slate-400" data-goal-ideal>ideal {{ Money::format($mensal) }}/mês</p>
                            @endif
                        </div>
                    </div>
                    </div>

                    <div class="mt-2 flex items-baseline justify-between">
                        @if ($objetivo->usesInstallments())
                            @php($parcelas = $objetivo->installmentProgress())
                            <p class="text-sm text-slate-700 dark:text-slate-300">
                                {{ $parcelas['paid'] }} de {{ $parcelas['total'] }} parcelas
                                <span class="text-slate-400">· {{ number_format($objetivo->progressPercentage(), 1, ',', '.') }}%</span>
                            </p>
                            @if ($objetivo->isAchieved())
                                <span class="text-xs text-brand-700 dark:text-brand-300">objetivo alcançado</span>
                            @else
                                <span class="text-xs text-slate-400">faltam {{ $parcelas['total'] - $parcelas['paid'] }} parcelas</span>
                            @endif
                        @else
                            <p class="text-sm text-slate-700 dark:text-slate-300">
                                {{ Money::format($objetivo->accumulated()) }}
                                <span class="text-slate-400">· {{ number_format($objetivo->progressPercentage(), 1, ',', '.') }}%</span>
                            </p>
                            @if ($objetivo->isAchieved())
                                <span class="text-xs text-brand-700 dark:text-brand-300">objetivo alcançado</span>
                            @else
                                <span class="text-xs text-slate-400">faltam {{ Money::format($objetivo->remaining()) }}@if ($objetivo->target_date && $objetivo->target_date->isFuture()) · {{ max(1, (int) ceil(now()->diffInMonths($objetivo->target_date))) }} {{ max(1, (int) ceil(now()->diffInMonths($objetivo->target_date))) === 1 ? 'mês' : 'meses' }}@endif</span>
                            @endif
                        @endif
                    </div>

                    @if ($plano = $retirementPlans[$objetivo->id] ?? null)
                        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400" data-goal-retirement>
                            Aposentadoria: renda líquida de {{ Money::format($plano['desired_net']) }} por mês, com rendimento de {{ number_format((float) $plano['monthly_rate_percent'], 4, ',', '.') }}% ao mês{{ $plano['selic'] === '1' ? ' (Selic de hoje)' : '' }}, depois de tirar {{ number_format((float) $plano['haircut_percent'], 2, ',', '.') }}% de imposto e margem. O valor do objetivo é refeito sozinho{{ $plano['selic'] === '1' ? ' quando a Selic muda' : ' quando o custo de vida muda' }}.
                            @if ((float) $plano['extra_percent'] <= 0)
                                <span class="text-amber-700 dark:text-amber-400" data-retirement-inflation-warning>{{ \App\Livewire\Goals\GoalsIndex::INFLATION_WARNING }}</span>
                            @endif
                        </p>

                        @if (($mensalAposentadoria = $objetivo->monthlyNeeded()) !== null)
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400" data-retirement-contribution>
                                @if (bccomp($mensalAposentadoria, '0', 2) > 0)
                                    Para chegar lá em {{ $objetivo->target_date->format('m/Y') }}, guarde cerca de {{ Money::format($mensalAposentadoria) }} por mês. A conta considera o que já está guardado e cada aporte rendendo a mesma taxa, sem retirar nada até lá.
                                @else
                                    O que já está guardado, só rendendo, chega ao montante até {{ $objetivo->target_date->format('m/Y') }}: não é preciso guardar mais por mês.
                                @endif
                            </p>
                        @elseif ($objetivo->target_date === null)
                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-400" data-retirement-no-date>Informe a data da aposentadoria (Editar) para o Cerne calcular quanto guardar por mês.</p>
                        @endif

                        @if ($falta = $retirementShortfalls[$objetivo->id] ?? null)
                            <div class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-800 ring-1 ring-red-200 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/20" data-retirement-shortfall>
                                <strong class="font-medium">Ajuste necessário.</strong> {{ \App\Services\RetirementFundingService::line($falta) }}
                                <a href="{{ route('budget.index') }}" class="underline">Abrir a regra de orçamento</a>
                                <span class="block mt-1">O Cerne repete este aviso a cada 7 dias, para você e para o seu consultor, até a regra ou o objetivo ser ajustado.</span>
                            </div>
                        @endif
                    @endif

                    @if (! $objetivo->retirementRule && ($previsao = $objetivo->forecastLine()))
                        <p @class(['mt-2 text-xs', 'text-slate-500 dark:text-slate-400' => $objetivo->forecast()['on_track'] !== false, 'text-amber-700 dark:text-amber-400' => $objetivo->forecast()['on_track'] === false]) data-goal-forecast>{{ $previsao }}</p>
                    @endif

                    @if (! $objetivo->retirementRule)
                        @php($retorno = $objetivo->expectedReturn())
                        @if ($retorno !== null && $retorno['rate'] !== null)
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400" data-goal-return>Rendimento considerado: {{ $retorno['text'] }}. É uma estimativa: o rendimento real pode ser diferente.</p>
                            @if (($cenarios = $objetivo->returnScenarios()) !== null)
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400" data-goal-return-scenarios>{{ \App\Livewire\Goals\GoalsIndex::returnScenarioLine($objetivo, $cenarios) }}</p>
                            @endif
                        @elseif ($retorno !== null && $retorno['problem'] !== null)
                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-400" data-goal-return-problem>{{ $retorno['problem'] }}</p>
                        @endif

                        @if (($vencimento = $objetivo->maturityHint()) !== null)
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400" data-goal-maturity>O investimento {{ $vencimento['name'] }} vence em {{ $vencimento['date']->format('d/m/Y') }}. Para chegar lá até o vencimento, guarde cerca de {{ Money::format($vencimento['monthly']) }} por mês.</p>
                        @elseif (($cenarios = $objetivo->scenarios()) !== [])
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400" data-goal-scenarios>Sem data-alvo nem valor por mês definidos. Para chegar lá: {{ \App\Livewire\Goals\GoalsIndex::scenarioText($cenarios) }}.</p>
                        @endif
                    @endif

                    @if (($ritmos[$objetivo->id]['late'] ?? false) === true)
                        <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/20" data-goal-behind-pace>
                            <strong class="font-medium">Abaixo do planejado.</strong> {{ $paceService->line($objetivo, $ritmos[$objetivo->id]) }}
                        </p>
                    @endif

                    <x-acoes rodape>
                        @if (! $objetivo->isAchieved())
                            <x-acao tipo="confirmar" wire:click="markAchieved('{{ $objetivo->id }}')" wire:confirm="Marcar este objetivo como conquistado?">Marcar como conquistado</x-acao>
                        @endif
                        @if ($objetivo->acceptsContributions())
                            <x-acao icone="dinheiro" wire:click="$dispatch('open-goal-history', { id: '{{ $objetivo->id }}' })"  data-open-goal-history>Aportes</x-acao>
                        @endif
                        <x-acao wire:click="edit('{{ $objetivo->id }}')">Editar</x-acao>
                    </x-acoes>
                </li>
            @endforeach
        </ul>
    @endif

    <livewire:goals.goal-history />

    @if ($achieved->isNotEmpty())
        <section>
            <h2 class="text-sm font-semibold text-slate-900 dark:text-white">Conquistados</h2>
            <ul class="mt-3 card divide-y divide-slate-100 dark:divide-white/10">
                @foreach ($achieved as $objetivo)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3" wire:key="conquistado-{{ $objetivo->id }}">
                        <p class="text-sm text-slate-600 dark:text-slate-300">{{ $objetivo->name }}</p>
                        <div class="flex items-center gap-2 flex-wrap">
                            <p class="text-sm tabular-nums text-slate-500 dark:text-slate-400">{{ Money::format($objetivo->estimated_value) }}</p>
                            <x-acao tipo="desfazer" wire:click="reopen('{{ $objetivo->id }}')">Reabrir</x-acao>
                            <x-acao wire:click="edit('{{ $objetivo->id }}')">Editar</x-acao>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <x-modal wire-model="showForm" max-width="2xl">
        <form wire:submit="save" class="space-y-4">
            <div class="flex items-baseline justify-between">
                <h2 class="text-sm font-semibold text-slate-900 dark:text-white">{{ $editingId ? 'Editar objetivo' : 'Novo objetivo' }}</h2>
                <button type="button" wire:click="$set('showForm', false)" class="btn-ghost px-2 py-1 text-xs">Cancelar</button>
            </div>

            <div class="grid gap-4 @sm:grid-cols-2 *:min-w-0">
                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Nome</label>
                    <input type="text" wire:model="name" maxlength="120" class="input mt-1.5" placeholder="Ex.: Trocar de carro, Viagem ao Japão">
                    @error('name') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="@sm:col-span-2">
                    <label class="flex cursor-pointer items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input type="checkbox" wire:model.live="isRetirement" class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500" data-retirement-toggle>
                        Este objetivo é a aposentadoria
                    </label>
                    <p class="mt-1 text-xs text-slate-400">O Cerne calcula quanto é preciso ter investido para o rendimento pagar o seu custo de vida, já descontando imposto de renda e uma margem de segurança.</p>
                </div>

                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Como o objetivo avança</label>
                    <select wire:model.live="linkType" class="select mt-1.5 w-full">
                        <option value="">Pelo dinheiro que eu informar</option>
                        <option value="investment">Pelo saldo de investimentos</option>
                        @unless ($isRetirement)
                            <option value="debt">Pelas parcelas pagas de um consórcio</option>
                        @endunless
                    </select>
                    @error('linkType') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                @if ($linkType === 'investment')
                    <div class="@sm:col-span-2">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Investimentos ligados</label>
                        <div class="mt-1.5 max-h-56 space-y-0.5 overflow-y-auto rounded-lg border border-slate-200 p-1.5 dark:border-white/10" data-goal-investments>
                            @forelse ($investimentos as $inv)
                                <label class="flex cursor-pointer items-center justify-between gap-3 rounded-md px-2 py-1.5 text-sm hover:bg-slate-50 dark:hover:bg-white/5" wire:key="goal-inv-{{ $inv->id }}">
                                    <span class="flex min-w-0 items-center gap-2">
                                        <input type="checkbox" wire:model.live="linkedInvestmentIds" value="{{ $inv->id }}" class="h-4 w-4 shrink-0 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                                        <span class="truncate text-slate-700 dark:text-slate-300">{{ $inv->institution ? $inv->institution.' · ' : '' }}{{ $inv->displayName() }}</span>
                                    </span>
                                    <span class="shrink-0 text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ Money::format($inv->current_amount) }}</span>
                                </label>
                            @empty
                                <p class="px-2 py-1.5 text-sm text-slate-500 dark:text-slate-400">Nenhum investimento ativo para ligar.</p>
                            @endforelse
                        </div>
                        <p class="mt-1 text-xs text-slate-400">O quanto já guardou é a soma dos saldos dos marcados. O mesmo investimento pode servir a mais de um objetivo: o saldo inteiro conta em cada um.@if ($isRetirement) Na aposentadoria, marque os investimentos que já fazem parte dela: o saldo deles entra na conta de quanto ainda falta guardar por mês.@endif</p>
                        @error('linkedInvestmentIds') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                @elseif ($linkType === 'debt')
                    <div class="@sm:col-span-2">
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Consórcio</label>
                        <select wire:model.live="linkedDebtId" class="select mt-1.5 w-full">
                            <option value="">Escolha</option>
                            @foreach ($consorcios as $c)
                                <option value="{{ $c->id }}">{{ $c->name }} · carta de {{ Money::format($c->credit_amount) }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">O valor do objetivo é a carta e o avanço é parcelas pagas por total de parcelas. Só aparecem consórcios sem objetivo.</p>
                        @error('linkedDebtId') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                @endif

                @if ($isRetirement)
                    <div class="@sm:col-span-2 space-y-4 rounded-xl border border-slate-200 p-4 dark:border-white/10" data-retirement-rule>
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Regra de aposentadoria</p>

                        <div class="grid gap-4 @sm:grid-cols-2 *:min-w-0">
                            <div>
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Custo de vida</label>
                                <select wire:model.live="retCostSource" class="select mt-1.5 w-full" data-ret-cost-source>
                                    @foreach ($costSources as $valor => $rotulo)
                                        <option value="{{ $valor }}">{{ $rotulo }}</option>
                                    @endforeach
                                </select>
                                <p class="mt-1 text-xs text-slate-400">Médias usam até 12 meses fechados, sem aportes em investimento e sem o que foi marcado como oculto do cônjuge.</p>
                                @error('retCostSource') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>

                            @if ($retCostSource === 'manual')
                                <div wire:key="ret-manual-cost">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Custo de vida por mês</label>
                                    <input type="text" wire:model.live.blur="retManualCost" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 10800,00" data-ret-manual-cost>
                                    @error('retManualCost') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                                </div>
                            @endif

                            <div wire:key="ret-extra">
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Renda a mais que o custo (%)</label>
                                <input type="text" wire:model.live.blur="retExtraPercent" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 30" data-ret-extra>
                                <p class="mt-1 text-xs text-slate-400">Folga para imprevistos, oportunidades e aumento de custos. Com 0, a renda é só o custo de vida.</p>
                                @if (trim($retExtraPercent) === '' || (float) str_replace(',', '.', $retExtraPercent) <= 0)
                                    <p class="mt-1 text-xs text-amber-700 dark:text-amber-400" data-retirement-inflation-warning>{{ \App\Livewire\Goals\GoalsIndex::INFLATION_WARNING }}</p>
                                @endif
                                @error('retExtraPercent') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>

                            <div>
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Rendimento considerado</label>
                                <select wire:model.live="retRateSource" class="select mt-1.5 w-full" data-ret-rate-source>
                                    <option value="selic">A Selic de hoje{{ $selicAnnual !== null ? ' ('.number_format((float) $selicAnnual, 2, ',', '.').'% a.a. = '.number_format((float) $selicMonthly, 4, ',', '.').'% a.m.)' : '' }}</option>
                                    <option value="manual">Uma taxa que eu informar</option>
                                </select>
                                @if ($selicAnnual === null)
                                    <p class="mt-1 text-xs text-amber-700 dark:text-amber-400">A Selic de hoje ainda não foi buscada. Informe uma taxa ou tente de novo mais tarde.</p>
                                @endif
                                @error('retRateSource') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>

                            @if ($retRateSource === 'manual')
                                <div wire:key="ret-manual-rate">
                                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Rendimento ao mês (%)</label>
                                    <input type="text" wire:model.live.blur="retManualRate" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 0,8" data-ret-manual-rate>
                                    @error('retManualRate') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                                </div>
                            @endif

                            <div wire:key="ret-tax">
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Imposto de renda do rendimento (%)</label>
                                <input type="text" wire:model.live.blur="retTax" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 15" data-ret-tax>
                                <p class="mt-1 text-xs text-slate-400">15% é a alíquota da renda fixa de longo prazo.</p>
                                @error('retTax') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>

                            <div wire:key="ret-safety">
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Margem de segurança (%)</label>
                                <input type="text" wire:model.live.blur="retSafety" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 10" data-ret-safety>
                                <p class="mt-1 text-xs text-slate-400">Outra parte do rendimento que não conta, porque nem tudo rende a Selic.</p>
                                @error('retSafety') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </div>
                @else
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Valor do objetivo</label>
                        <input type="text" wire:model.live.blur="estimatedValue" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 100000,00">
                        @error('estimatedValue') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div>
                    @if ($isRetirement)
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data da aposentadoria</label>
                        <input type="date" wire:model.live="targetDate" class="input mt-1.5" data-retirement-date>
                        <p class="mt-1 text-xs text-slate-400">Com a data, o Cerne calcula quanto guardar por mês até lá.</p>
                        @if (($retirementAge['age'] ?? null) !== null)
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400" data-retirement-age>{{ $retirementAge['name'] ?? 'Você' }} terá {{ $retirementAge['age'] }} anos nesta data.</p>
                        @elseif (($retirementAge['hasBirthdate'] ?? true) === false)
                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-400" data-retirement-birthdate-missing>Cadastre a data de nascimento em <a href="{{ route('my-account') }}" class="underline">Minha conta</a> para ver a idade na aposentadoria.</p>
                        @endif
                    @else
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Data-alvo <span class="font-normal text-slate-400">(opcional)</span></label>
                        <input type="date" wire:model.live="targetDate" class="input mt-1.5">
                        <p class="mt-1 text-xs text-slate-400">Com a data, o Cerne calcula quanto guardar por mês.</p>
                    @endif
                    @error('targetDate') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                @if ($linkType !== 'debt')
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Como vai juntar</label>
                        <select wire:model.live="fundingMethod" class="select mt-1.5 w-full">
                            @foreach ($metodos as $valor => $rotulo)
                                <option value="{{ $valor }}">{{ $rotulo }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">Só descreve o objetivo na lista.</p>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Quanto vou guardar por mês <span class="font-normal text-slate-400">(opcional)</span></label>
                        <input type="text" wire:model.live.blur="installmentAmount" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 1500,00" data-goal-monthly>
                        <p class="mt-1 text-xs text-slate-400">Com ele, a tela estima em que mês o objetivo chega{{ $isRetirement ? '.' : ', contando o rendimento escolhido abaixo, se houver.' }}</p>
                        @error('installmentAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    @if (! $isRetirement)
                        <div>
                            <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Rendimento esperado</label>
                            <select wire:model.live="returnSource" class="select mt-1.5 w-full" data-goal-return-source>
                                @foreach (\App\Enums\GoalReturnSource::options() as $valor => $rotulo)
                                    @if ($valor !== 'investment' || $linkType === 'investment')
                                        <option value="{{ $valor }}">{{ $rotulo }}</option>
                                    @endif
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-slate-400">É uma estimativa, antes do imposto de renda. Sem rendimento, só conta o que você guardar.</p>
                            @error('returnSource') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        @if ($returnSource === 'manual')
                            <div>
                                <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Rendimento ao mês (%)</label>
                                <input type="text" wire:model.live.blur="returnMonthlyRate" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 0,8" data-goal-return-rate>
                                <p class="mt-1 text-xs text-slate-400">Quanto o dinheiro guardado rende por mês, em média.</p>
                                @error('returnMonthlyRate') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    @endif
                @endif

                @if ($linkType === '')
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Quanto já tem</label>
                        <input type="text" wire:model.live.blur="currentAmount" inputmode="decimal" class="input mt-1.5" placeholder="Ex.: 5000,00">
                        <p class="mt-1 text-xs text-slate-400">É o valor que você informa e atualiza à mão. Com investimento ou consórcio ligado, ele não vale.</p>
                        @error('currentAmount') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                @endif

                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Prioridade</label>
                    <input type="number" wire:model="priority" min="1" max="999" class="input mt-1.5">
                    <p class="mt-1 text-xs text-slate-400">1 é a mais importante.</p>
                    @error('priority') <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                @if ($editingId)
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Situação</label>
                        <select wire:model.live="status" class="select mt-1.5 w-full">
                            <option value="active">Em andamento</option>
                            <option value="achieved">Conquistado</option>
                        </select>
                    </div>
                @endif

                @if ($membros->count() > 1)
                    <div>
                        <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">De quem é</label>
                        <select wire:model.live="memberId" class="select mt-1.5 w-full">
                            <option value="">Do casal</option>
                            @foreach ($membros as $m)
                                <option value="{{ $m->id }}">{{ $m->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($memberId !== '')
                        <div class="flex items-end">
                            <label class="inline-flex items-center gap-2 pb-2 text-xs text-slate-600 dark:text-slate-300">
                                <input type="checkbox" wire:model.live="isPrivate" class="rounded border-slate-300">
                                Só esta pessoa vê
                            </label>
                        </div>
                    @endif
                @endif

                <div class="@sm:col-span-2">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">Observações <span class="font-normal text-slate-400">(opcional)</span></label>
                    <textarea wire:model="notes" rows="2" maxlength="2000" class="input mt-1.5"></textarea>
                </div>
            </div>

            <x-form-consequence :lines="$goalConsequence" />

            <div class="flex flex-wrap items-center justify-between gap-3">
                @if ($editingId)
                    <x-acao tipo="remover" wire:click="delete('{{ $editingId }}')" wire:confirm="Excluir este objetivo? Isso não apaga o investimento nem o consórcio ligados a ele.">Excluir objetivo</x-acao>
                @else
                    <span></span>
                @endif
                <button type="submit" class="btn-primary px-4 py-2 text-sm">Salvar</button>
            </div>
        </form>
    </x-modal>

</div>
