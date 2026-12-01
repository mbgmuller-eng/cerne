<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Botões de ação sobre um item (<x-acao>): um padrão só no Cerne inteiro. Nada de texto solto para editar ou remover, nada de rótulo começando em
 * minúscula e nenhum atributo que a tag do componente não entende.
 */
class ActionButtonsTest extends TestCase
{
    public function test_o_botao_leva_o_tipo_o_icone_e_os_atributos_da_acao(): void
    {
        $html = Blade::render('<x-acao tipo="remover" data-write wire:click="delete(\'{{ $id }}\')" wire:confirm="Remover?">Remover</x-acao>', ['id' => 'abc']);

        $this->assertStringContainsString('type="button"', $html);
        $this->assertStringContainsString('class="acao acao-remover"', $html);
        $this->assertStringContainsString("wire:click=\"delete('abc')\"", $html);
        $this->assertStringContainsString('wire:confirm="Remover?"', $html);
        $this->assertStringContainsString('data-write', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('<span>Remover</span>', $html);

        $link = Blade::render('<x-acao icone="abrir" :href="$destino" wire:navigate>Abrir</x-acao>', ['destino' => '/saude/exames']);

        $this->assertStringContainsString('<a href="/saude/exames"', $link);
        $this->assertStringContainsString('acao acao-editar', $link);
        $this->assertStringNotContainsString('type="button"', $link);
    }

    public function test_nenhum_botao_comeca_em_minuscula(): void
    {
        $achados = [];

        foreach ($this->telas() as $caminho => $conteudo) {
            preg_match_all('/<(button|x-acao)\b((?:[^>"\'{]|\{\{.*?\}\}|\{!!.*?!!\}|\{|"[^"]*"|\'[^\']*\')*)>(.*?)<\/\1>/su', $conteudo, $botoes, PREG_SET_ORDER);

            foreach ($botoes as $botao) {
                $texto = trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace(['/<svg.*?<\/svg>/su', '/\{\{--.*?--\}\}/su', '/@\w+(\((?:[^()]++|(?1))*\))?/u'], ' ', preg_replace('/\{\{.*?\}\}/su', 'X', $botao[3])))));

                if (preg_match('/^\p{Ll}\p{L}+/u', $texto) === 1) {
                    $achados[] = "{$caminho}: {$texto}";
                }

                // Rótulo escolhido por condição ({{ $x ? 'um' : 'outro' }}) também começa em maiúscula.
                if (preg_match('/^\s*\{\{[^}]*\?\s*\'(\p{Ll}[^\']*)\'/u', $botao[3], $escolha) === 1) {
                    $achados[] = "{$caminho}: {$escolha[1]}";
                }
            }
        }

        $this->assertSame([], $achados);
    }

    public function test_editar_e_remover_nao_voltam_a_ser_texto_solto(): void
    {
        $achados = [];

        foreach ($this->telas() as $caminho => $conteudo) {
            preg_match_all('/<button\b((?:[^>"\'{]|\{\{.*?\}\}|\{!!.*?!!\}|\{|"[^"]*"|\'[^\']*\')*)>\s*(Editar|Remover|Excluir|Desfazer|Pausar|Reabrir|Apagar|Tirar|Dispensar|Sim|Não)\s*<\/button>/su', $conteudo, $botoes, PREG_SET_ORDER);

            foreach ($botoes as $botao) {
                // Os itens do menu de três pontinhos (uma lista de linhas inteiras) já são um padrão próprio.
                if (! preg_match('/(block|flex) w-full|btn-primary|btn-secondary/', $botao[1])) {
                    $achados[] = "{$caminho}: {$botao[2]}";
                }
            }
        }

        $this->assertSame([], $achados, 'Ação sobre um item usa <x-acao> (resources/views/components/acao.blade.php).');
    }

    public function test_a_tag_do_componente_nao_recebe_o_que_ela_nao_compila(): void
    {
        $achados = [];

        foreach ($this->telas() as $caminho => $conteudo) {
            preg_match_all('/<x-acao\b((?:[^>"\'{]|\{\{.*?\}\}|\{!!.*?!!\}|\{|"[^"]*"|\'[^\']*\')*)>/su', $conteudo, $tags);

            foreach ($tags[1] as $atributos) {
                // Diretiva do Blade não é compilada dentro da tag, "@click" some e ":disabled" vira PHP.
                if (preg_match('/@(js|disabled|class|checked|if|click)\b|(?<![\w:-]):(disabled|class)=/', $atributos) === 1) {
                    $achados[] = "{$caminho}: ".trim(preg_replace('/\s+/', ' ', $atributos));
                }
            }
        }

        $this->assertSame([], $achados);
    }

    /** @return iterable<string, string> caminho => conteúdo das telas do app (o site público e os e-mails têm estilo próprio) */
    private function telas(): iterable
    {
        $base = resource_path('views');
        $arquivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));

        foreach ($arquivos as $arquivo) {
            $caminho = str_replace('\\', '/', substr($arquivo->getPathname(), strlen($base) + 1));

            if (str_ends_with($caminho, '.blade.php') && ! preg_match('#^(mail|pdf|vendor)/|landing|professionals|marketing|components/acao#', $caminho)) {
                // O que está entre parênteses numa diretiva ("$loop->first") confundiria a leitura das tags.
                yield $caminho => preg_replace('/@(disabled|class|checked|selected|style)(\((?:[^()]++|(?2))*\))/u', '', file_get_contents($arquivo->getPathname()));
            }
        }
    }
}
