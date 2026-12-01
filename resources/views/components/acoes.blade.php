{{-- A fileira de botões de ação (<x-acao>). Com `rodape`, vai no pé do cartão ou do item, separada das informações por uma linha. --}}
@props(['rodape' => false])
<div {{ $attributes->class(['acoes', 'acoes-rodape' => $rodape]) }}>{{ $slot }}</div>
