{{--
    Botão de ação sobre um item (Editar, Remover, Desfazer...). Contorno neutro; a cor do sentido aparece ao passar o mouse, ao tocar, no foco do
    teclado e quando está selecionado (aria-pressed). O sentido é fixo no Cerne: editar/abrir (cor da área), confirmar (verde), desfazer (amarelo),
    cancelar (laranja) e remover (vermelho). Com `href` vira link. Fica no rodapé do cartão, dentro de <x-acoes rodape>.
--}}
@props(['tipo' => 'editar', 'icone' => null, 'href' => null])
@php
    $desenhos = [
        'lapis' => '<path d="M4 20h4L19 9l-4-4L4 16z"/>',
        'certo' => '<path d="M5 12l5 5L20 7"/>',
        'voltar' => '<path d="M9 14L4 9l5-5"/><path d="M4 9h10a6 6 0 010 12h-3"/>',
        'proibido' => '<circle cx="12" cy="12" r="9"/><path d="M6 6l12 12"/>',
        'lixeira' => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
        'x' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'calendario' => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/>',
        'enviar' => '<path d="M6 3h8l4 4v14H6z"/><path d="M12 18v-7M9 14l3-3 3 3"/>',
        'abrir' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'mais' => '<path d="M12 5v14M5 12h14"/>',
        'pausar' => '<path d="M9 5v14M15 5v14"/>',
        'iniciar' => '<path d="M7 5l11 7-11 7z"/>',
        'trocar' => '<path d="M7 7h12l-3-3M17 17H5l3 3"/>',
        'olho' => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
        'copiar' => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a1 1 0 011-1h10"/>',
        'dinheiro' => '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="3"/>',
        'baixar' => '<path d="M12 4v11M7 11l5 5 5-5M5 20h14"/>',
    ];
    $padrao = ['editar' => 'lapis', 'confirmar' => 'certo', 'desfazer' => 'voltar', 'cancelar' => 'proibido', 'remover' => 'lixeira'];
    $desenho = $desenhos[$icone ?? ($padrao[$tipo] ?? 'lapis')] ?? $desenhos['lapis'];
@endphp
@if ($href !== null)
    <a href="{{ $href }}" {{ $attributes->class(['acao', 'acao-'.$tipo]) }}><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $desenho !!}</svg><span>{{ $slot }}</span></a>
@else
    <button {{ $attributes->merge(['type' => 'button'])->class(['acao', 'acao-'.$tipo]) }}><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $desenho !!}</svg><span>{{ $slot }}</span></button>
@endif
