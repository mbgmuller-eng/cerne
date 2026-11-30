@props(['exercicios'])

@php($partes = \App\Enums\GymBodyPart::trained($exercicios))

@if ($partes !== [])
    <p {{ $attributes->class('mt-1 text-xs text-slate-500 dark:text-slate-400') }} data-trabalha>
        <span class="font-medium text-slate-700 dark:text-slate-300">Trabalha:</span> {{ implode(', ', $partes) }}
    </p>
@endif
