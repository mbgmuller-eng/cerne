<?php

namespace Tests\Feature;

use App\Enums\MemberRole;
use App\Enums\ProcessingStatus;
use App\Enums\SubscriptionBundle;
use App\Enums\SubscriptionKind;
use App\Enums\SubscriptionStatus;
use App\Jobs\ReadExamReportJob;
use App\Livewire\Health\Exams\HealthExamHistory;
use App\Livewire\Health\Exams\HealthExamIndex;
use App\Livewire\Health\Exams\HealthExamResultForm;
use App\Livewire\Health\Exams\HealthExamUpload;
use App\Models\Document;
use App\Models\FinancialProfile;
use App\Models\HealthExamReading;
use App\Models\HealthExamReport;
use App\Models\ProfileMember;
use App\Models\Subscription;
use App\Models\User;
use App\Services\DocumentFolderService;
use App\Services\HealthExamReadingService;
use App\Services\HealthExamResultService;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Laudos antigos: subir vários de uma vez (PDF ou foto), conferir um a um, guardar só o arquivo e ver o histórico por ano. A leitura por IA
 * é simulada: o que importa aqui é o caminho do arquivo, a fila, o limite e o que vai para os Documentos.
 */
class HealthExamHistoryTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0: string, 1: int}> o tipo e o tamanho de cada arquivo que "foi à API" */
    public array $lidos = [];

    private User $ana;

    private FinancialProfile $perfil;

    private ProfileMember $membroAna;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00'));
        config(['cerne.ai.api_key' => 'chave-de-teste']);
        Storage::fake(config('cerne.documents.disk'));
        Storage::fake(config('cerne.document_vault.disk'));
        Queue::fake();

        $this->ana = User::factory()->create(['name' => 'Ana Teste']);
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $this->ana->id]);
        $this->membroAna = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->ana->id, 'name' => 'Ana Teste', 'role' => MemberRole::Primary]);

        Subscription::create([
            'user_id' => $this->ana->id, 'kind' => SubscriptionKind::Direct, 'bundle' => SubscriptionBundle::Completo, 'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => now()->addMonth(), 'started_at' => now(),
        ]);

        $this->entrarComoAna();
    }

    // --- Limite e subida em lote -----------------------------------------------------------------

    public function test_o_limite_de_leituras_por_dia_e_de_40(): void
    {
        $this->assertSame(40, config('cerne.ai.exam_reads_per_day'));
    }

    public function test_varios_arquivos_de_uma_vez_viram_varias_leituras_em_fila(): void
    {
        $tela = Livewire::test(HealthExamHistory::class)
            ->set('novos', [
                UploadedFile::fake()->createWithContent('hemograma-2021.pdf', 'conteudo A'),
                UploadedFile::fake()->createWithContent('lipidico-2022.pdf', 'conteudo B'),
                UploadedFile::fake()->image('foto-do-laudo.jpg', 600, 800),
            ])
            ->assertCount('fila', 3);

        $tela->call('send')->assertHasNoErrors();

        $this->assertSame(3, HealthExamReading::query()->count());
        $this->assertSame([ProcessingStatus::Pending], HealthExamReading::query()->get()->pluck('status')->unique()->all());
        $this->assertSame(3, HealthExamReading::query()->whereNotNull('file_hash')->count(), 'cada leitura guarda a impressão digital do arquivo');
        $this->assertSame(['pdf', 'pdf', 'jpg'], HealthExamReading::query()->oldest()->get()->map(fn (HealthExamReading $l) => pathinfo($l->source_path, PATHINFO_EXTENSION))->all());
        Queue::assertPushed(ReadExamReportJob::class, 3);
        $tela->assertCount('fila', 0)->assertSet('resultado.enviados', 3);
    }

    public function test_o_mesmo_arquivo_nao_e_lido_duas_vezes(): void
    {
        Livewire::test(HealthExamHistory::class)
            ->set('novos', [UploadedFile::fake()->createWithContent('a.pdf', 'mesmo conteudo')])
            ->call('send')->assertSet('resultado.enviados', 1);

        Livewire::test(HealthExamHistory::class)
            ->set('novos', [UploadedFile::fake()->createWithContent('copia-de-a.pdf', 'mesmo conteudo')])
            ->call('send')
            ->assertSet('resultado.enviados', 0)->assertSet('resultado.repetidos', ['copia-de-a.pdf'])
            ->assertSee('já foi enviado antes');

        $this->assertSame(1, HealthExamReading::query()->count(), 'a segunda não virou leitura nem gastou chamada');

        // Também no envio avulso, de dentro de Exames.
        Livewire::test(HealthExamUpload::class)->set('open', true)
            ->set('arquivo', UploadedFile::fake()->createWithContent('de-novo.pdf', 'mesmo conteudo'))
            ->call('send')->assertHasErrors('arquivo');
        $this->assertSame(1, HealthExamReading::query()->count());
    }

    public function test_passou_do_limite_do_dia_o_que_sobra_fica_na_fila(): void
    {
        config(['cerne.ai.exam_reads_per_day' => 2]);

        Livewire::test(HealthExamHistory::class)
            ->set('novos', [
                UploadedFile::fake()->createWithContent('1.pdf', 'um'),
                UploadedFile::fake()->createWithContent('2.pdf', 'dois'),
                UploadedFile::fake()->createWithContent('3.pdf', 'tres'),
            ])
            ->assertSeeHtml('data-passa-do-limite')
            ->call('send')
            ->assertSet('resultado.enviados', 2)->assertSet('resultado.sobra', 1)->assertCount('fila', 1);

        $this->assertSame(2, HealthExamReading::query()->count());
    }

    public function test_so_pdf_e_foto_entram_na_fila(): void
    {
        Livewire::test(HealthExamHistory::class)
            ->set('novos', [UploadedFile::fake()->createWithContent('planilha.csv', "a;b\n1;2"), UploadedFile::fake()->createWithContent('bom.pdf', 'pdf bom', 'application/pdf')])
            ->assertCount('fila', 1)->assertHasErrors('novos');
    }

    // --- Foto -------------------------------------------------------------------------------------

    public function test_a_foto_vai_a_leitura_como_imagem_e_o_original_vai_para_os_documentos(): void
    {
        $this->simular($this->resposta('2021-03-18'));
        $leitura = app(HealthExamReadingService::class)->request($this->membroAna, null, UploadedFile::fake()->image('laudo.jpg', 800, 1000), $this->membroAna);
        $this->lerNaFila($leitura);

        $this->assertSame('image/jpeg', $this->lidos[0][0]);
        $this->assertSame(ProcessingStatus::Completed, $leitura->fresh()->status);

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->call('save')->assertHasNoErrors();

        $documento = Document::query()->sole();
        $this->assertSame('image/jpeg', $documento->mime_type);
        $this->assertStringEndsWith('.jpg', $documento->storage_path);
        Storage::disk(config('cerne.document_vault.disk'))->assertExists($documento->storage_path);
    }

    public function test_foto_grande_e_reduzida_so_para_a_leitura(): void
    {
        // Ruído não comprime: um PNG de 1500 x 1500 passa de 4,5 MB e precisa ser reduzido para a API.
        $tela = imagecreatetruecolor(1500, 1500);
        for ($x = 0; $x < 1500; $x++) {
            for ($y = 0; $y < 1500; $y++) {
                imagesetpixel($tela, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($tela, null, 0);
        $png = (string) ob_get_clean();
        $this->assertGreaterThan(4_500_000, strlen($png));

        $this->simular($this->resposta('2021-03-18'));
        $leitura = app(HealthExamReadingService::class)->request($this->membroAna, null, UploadedFile::fake()->createWithContent('foto-grande.png', $png), $this->membroAna);
        $this->lerNaFila($leitura);

        $this->assertSame('image/jpeg', $this->lidos[0][0], 'foi reduzida e virou JPEG');
        $this->assertLessThanOrEqual(4_500_000, $this->lidos[0][1]);
        $this->assertSame(ProcessingStatus::Completed, $leitura->fresh()->status);
        $this->assertSame(strlen($png), Storage::disk(config('cerne.documents.disk'))->size($leitura->fresh()->source_path), 'o arquivo guardado continua o original');
    }

    // --- Conferir um a um ---------------------------------------------------------------------------

    public function test_salvar_na_fila_leva_ao_proximo_laudo_pronto_e_o_ultimo_leva_ao_historico(): void
    {
        $primeira = $this->lida('2021-03-18', 'a.pdf', 'A');
        $segunda = $this->lida('2022-04-09', 'b.pdf', 'B');

        $proxima = route('health.exams.reading', ['leitura' => $segunda->id, 'fila' => 1]);

        Livewire::withQueryParams(['fila' => 1])->test(HealthExamResultForm::class, ['leitura' => $primeira->id])
            ->assertSee('Salvar e conferir o próximo')->assertSeeHtml('data-faltam')->assertSeeHtml('data-deixar-para-depois')
            ->call('save')->assertRedirect($proxima);

        Livewire::withQueryParams(['fila' => 1])->test(HealthExamResultForm::class, ['leitura' => $segunda->id])
            ->assertSee('Este é o último laudo pronto')->assertSee('Salvar resultado')
            ->call('save')->assertRedirect(route('health.exams.history'));

        $this->assertSame(2, HealthExamReport::query()->count());
        $this->assertSame(2, Document::query()->count(), 'os dois arquivos estão nos Documentos');
    }

    public function test_fora_da_fila_salvar_continua_levando_ao_que_sempre_levou(): void
    {
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A');
        $this->lida('2022-04-09', 'b.pdf', 'B');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])
            ->assertDontSee('Salvar e conferir o próximo')
            ->call('save')->assertRedirect(route('health.exams.results'));
    }

    public function test_guardar_so_o_arquivo_vai_para_documentos_sem_criar_resultado(): void
    {
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A', 'Hemograma completo');

        Livewire::withQueryParams(['fila' => 1])->test(HealthExamResultForm::class, ['leitura' => $leitura->id])
            ->assertSeeHtml('data-guardar-so-arquivo')
            ->call('keepFile')->assertHasNoErrors()->assertRedirect(route('health.exams.history'));

        $this->assertSame(0, HealthExamReport::query()->count(), 'nenhum resultado entra no histórico');
        $documento = Document::query()->sole();
        $this->assertSame('health_exam', $documento->category->value);
        $this->assertSame($this->membroAna->id, $documento->member_id);
        $this->assertSame('Hemograma completo · 18/03/2021', $documento->title);
        Storage::disk(config('cerne.document_vault.disk'))->assertExists($documento->storage_path);

        $leitura = $leitura->fresh();
        $this->assertSame([ProcessingStatus::Committed, '', null, null], [$leitura->status, $leitura->source_path, $leitura->summary, $leitura->report_id]);
        $this->assertSame([], Storage::disk(config('cerne.documents.disk'))->allFiles(config('cerne.documents.path')), 'o arquivo sai da pasta de importação');

        // Só uma vez.
        $this->expectException(InvalidArgumentException::class);
        app(HealthExamReadingService::class)->keepFileOnly($leitura, null);
    }

    public function test_avisa_quando_o_laudo_parece_um_que_ja_esta_no_historico(): void
    {
        app(HealthExamResultService::class)->save($this->membroAna, null, [
            'kind' => 'values', 'performed_on' => '2021-03-18',
            'values' => [['name' => 'Colesterol LDL', 'value' => '140', 'unit' => 'mg/dL', 'reference' => 'menor que 130']],
        ], [], null);

        $mesmo = $this->lida('2021-03-18', 'repetido.pdf', 'R');
        $outroDia = $this->lida('2022-04-09', 'outro-dia.pdf', 'O');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $mesmo->id])->assertSeeHtml('data-laudo-parecido');
        Livewire::test(HealthExamResultForm::class, ['leitura' => $outroDia->id])->assertDontSeeHtml('data-laudo-parecido');
    }

    // --- Histórico por ano ------------------------------------------------------------------------------

    public function test_o_historico_agrupa_por_ano_filtra_por_area_e_mostra_o_arquivo_nos_documentos(): void
    {
        $this->lida('2022-04-09', 'sangue.pdf', 'S');
        Livewire::test(HealthExamResultForm::class, ['leitura' => HealthExamReading::query()->sole()->id])->call('save')->assertHasNoErrors();

        app(HealthExamResultService::class)->save($this->membroAna, null, ['kind' => 'report', 'performed_on' => '2023-08-02', 'exam_name' => 'Ecodopplercardiograma transtorácico', 'conclusion' => 'Função preservada.'], [], null);

        $tela = Livewire::test(HealthExamHistory::class)
            ->assertSee('2023')->assertSee('2022')->assertSee('2 laudos guardados')
            ->assertSee('Sangue')->assertSee('Cardiologia')
            ->assertSee('Arquivo em Documentos');

        $tela->set('area', 'Cardiologia')->assertSee('Ecodopplercardiograma')->assertDontSee('2022');
        $tela->set('area', 'Sangue')->assertDontSee('Ecodopplercardiograma')->assertSee('2022');
        $tela->set('area', 'Inventada')->assertSee('2 laudos guardados');
    }

    public function test_a_pagina_mostra_o_que_esta_lendo_e_o_que_esta_pronto_e_a_pagina_de_exames_leva_a_ela(): void
    {
        $this->lida('2021-03-18', 'pronto.pdf', 'P');
        $lendo = app(HealthExamReadingService::class)->request($this->membroAna, null, UploadedFile::fake()->createWithContent('lendo.pdf', 'L'), $this->membroAna);

        Livewire::test(HealthExamHistory::class)
            ->assertSeeHtml('data-laudos-em-andamento')->assertSee('Pronto para conferir')->assertSee('Lendo...')
            ->assertSeeHtml('data-conferir-agora')->assertSee('Conferir o laudo pronto');

        Livewire::test(HealthExamIndex::class)->assertSeeHtml('data-laudos-antigos');
        $this->get(route('health.exams.history'))->assertOk()->assertSee('Laudos antigos');
        $this->assertNotNull($lendo->id);
    }

    public function test_sem_a_chave_da_api_a_pagina_manda_digitar_a_mao(): void
    {
        config(['cerne.ai.api_key' => null]);

        Livewire::test(HealthExamHistory::class)->assertSee('A leitura automática não está disponível')->assertDontSeeHtml('data-campo-laudos');
    }

    // --- Pasta nos Documentos ---------------------------------------------------------------------------

    public function test_a_conferencia_so_oferece_pasta_quando_ha_pastas_nos_documentos(): void
    {
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->assertDontSeeHtml('data-pasta-do-laudo');

        app(DocumentFolderService::class)->create('Exames', null);

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])
            ->assertSeeHtml('data-pasta-do-laudo')->assertSee('Pasta nos Documentos (opcional)')->assertSee('Sem pasta (raiz)')->assertSee('Exames');
    }

    public function test_salvar_leva_o_arquivo_para_a_pasta_escolhida_inclusive_a_de_dentro_de_outra(): void
    {
        $exames = app(DocumentFolderService::class)->create('Exames', null);
        $sangue = app(DocumentFolderService::class)->create('Sangue', $exames);
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])
            ->set('folderId', $sangue->id)
            ->assertSee('na pasta Exames › Sangue')
            ->call('save')->assertHasNoErrors();

        $this->assertSame($sangue->id, Document::query()->sole()->folder_id);
    }

    public function test_sem_escolher_pasta_o_arquivo_vai_para_a_raiz_como_sempre(): void
    {
        app(DocumentFolderService::class)->create('Exames', null);
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->assertDontSee('na pasta')->call('save')->assertHasNoErrors();

        $this->assertNull(Document::query()->sole()->folder_id);
    }

    public function test_guardar_so_o_arquivo_tambem_respeita_a_pasta(): void
    {
        $pasta = app(DocumentFolderService::class)->create('Exames', null);
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A', 'Hemograma completo');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->set('folderId', $pasta->id)->call('keepFile')->assertHasNoErrors();

        $this->assertSame($pasta->id, Document::query()->sole()->folder_id);
        $this->assertSame(0, HealthExamReport::query()->count());
    }

    public function test_pasta_de_outro_perfil_ou_inventada_e_recusada_e_nada_e_salvo(): void
    {
        $outro = FinancialProfile::factory()->create();
        $alheia = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\DB::table('document_folders')->insert(['id' => $alheia, 'profile_id' => $outro->id, 'parent_id' => null, 'name' => 'Pasta de outra pessoa', 'created_at' => now(), 'updated_at' => now()]);
        $leitura = $this->lida('2021-03-18', 'a.pdf', 'A');

        foreach ([$alheia, 'inventada'] as $id) {
            Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->set('folderId', $id)->call('save')->assertHasErrors('folderId');
            Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->set('folderId', $id)->call('keepFile')->assertHasErrors('folderId');
        }

        $this->assertSame([0, 0], [HealthExamReport::query()->count(), Document::query()->count()]);
        $this->assertSame(ProcessingStatus::Completed, $leitura->fresh()->status, 'a leitura continua esperando a conferência');
    }

    public function test_na_fila_a_pasta_escolhida_acompanha_o_proximo_laudo(): void
    {
        $pasta = app(DocumentFolderService::class)->create('Exames', null);
        $primeira = $this->lida('2021-03-18', 'a.pdf', 'A');
        $segunda = $this->lida('2022-04-09', 'b.pdf', 'B');

        Livewire::withQueryParams(['fila' => 1])->test(HealthExamResultForm::class, ['leitura' => $primeira->id])
            ->set('folderId', $pasta->id)->call('save')
            ->assertRedirect(route('health.exams.reading', ['leitura' => $segunda->id, 'fila' => 1, 'pasta' => $pasta->id]));

        // O próximo já abre com a pasta marcada.
        Livewire::withQueryParams(['fila' => 1, 'pasta' => $pasta->id])->test(HealthExamResultForm::class, ['leitura' => $segunda->id])
            ->assertSet('folderId', $pasta->id)->call('save');

        $this->assertSame([$pasta->id, $pasta->id], Document::query()->orderBy('created_at')->pluck('folder_id')->all());
    }
    public function test_o_botao_de_enviar_nao_junta_wire_loading_attr_com_disabled_do_servidor(): void
    {
        // No navegador, wire:loading.attr="disabled" junto com @disabled deixava o botão preso fechado depois que o arquivo chegava (Livewire
        // restaura o estado de antes do upload). Teste de componente não roda JavaScript, então a trava é no texto das telas.
        foreach (['health-exam-upload', 'health-exam-history'] as $tela) {
            $html = file_get_contents(resource_path("views/livewire/health/exams/{$tela}.blade.php"));

            preg_match_all('/<button[^>]*@disabled[^>]*>/s', $html, $botoes);
            $this->assertNotEmpty($botoes[0], "{$tela}: o botão de enviar tem de existir");

            foreach ($botoes[0] as $botao) {
                $this->assertStringNotContainsString('wire:loading.attr', $botao, "{$tela}: o estado fechado vem só do servidor");
            }
        }
    }

    // --- Corrigir um laudo já guardado ------------------------------------------------------------------

    public function test_corrige_valor_e_referencia_de_um_laudo_guardado_e_a_comparacao_le_o_novo_sem_mexer_no_arquivo(): void
    {
        $this->lida('2022-04-09', 'sangue.pdf', 'S');
        Livewire::test(HealthExamResultForm::class, ['leitura' => HealthExamReading::query()->sole()->id])->call('save')->assertHasNoErrors();
        $laudo = HealthExamReport::query()->with('values')->sole();
        $arquivo = $laudo->document_id;
        $this->assertNotNull($arquivo);
        $this->assertSame('142', $laudo->values->first()->value);

        Livewire::test(HealthExamResultForm::class, ['laudo' => $laudo->id])
            ->assertSee('Editar resultado')->assertSet('values.0.value', '142')->assertSet('values.0.reference', 'menor que 130')
            ->assertSeeHtml('data-abrir-arquivo-do-laudo')->assertSee('O arquivo nos Documentos continua como está.')
            ->set('values.0.value', '124')->set('values.0.reference', 'menor que 100')->set('lab', 'Outro Laboratório')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('health.exams.history', ['pessoa' => $this->membroAna->id]));

        $depois = HealthExamReport::query()->with('values')->sole();
        $this->assertSame($laudo->id, $depois->id);
        $this->assertSame($arquivo, $depois->document_id);
        $this->assertSame('Outro Laboratório', $depois->lab);
        $this->assertCount(1, $depois->values);
        $this->assertSame('124', $depois->values->first()->value);
        $this->assertSame('menor que 100', $depois->values->first()->reference);
        $this->assertSame(1, Document::query()->count());

        $comparacao = app(HealthExamResultService::class)->comparison($this->membroAna->id);
        $this->assertSame('124', collect($comparacao['groups'])->flatten(1)->first()['cells']['2022-04-09']['value']);
    }

    public function test_o_historico_e_a_tela_de_comparacao_levam_a_edicao(): void
    {
        $this->lida('2022-04-09', 'sangue.pdf', 'S');
        Livewire::test(HealthExamResultForm::class, ['leitura' => HealthExamReading::query()->sole()->id])->call('save');
        $laudo = HealthExamReport::query()->sole();

        Livewire::test(HealthExamHistory::class)->assertSeeHtml('data-editar-laudo')->assertSeeHtml(route('health.exams.report.edit', $laudo->id));
        $this->get(route('health.exams.results'))->assertOk()->assertSee('Viu um valor errado?');
        $this->get(route('health.exams.report.edit', $laudo->id))->assertOk()->assertSee('Salvar alterações');
    }

    public function test_corrigir_pode_trocar_o_tipo_e_a_tela_avisa_o_que_sai(): void
    {
        $laudo = app(HealthExamResultService::class)->save($this->membroAna, null, ['kind' => 'values', 'performed_on' => '2023-02-01', 'values' => [
            ['name' => 'Glicemia', 'value' => '99', 'unit' => 'mg/dL', 'reference' => '70 a 99'],
        ]], [], null);

        Livewire::test(HealthExamResultForm::class, ['laudo' => $laudo->id])
            ->set('kind', 'report')->assertSee('Os resultados com valores deste laudo são substituídos pela conclusão.')
            ->call('save')->assertHasErrors(['examName', 'conclusion'])
            ->set('examName', 'Ultrassom de abdômen')->set('conclusion', 'Sem alterações.')
            ->call('save')->assertHasNoErrors();

        $depois = $laudo->fresh()->load('values');
        $this->assertSame('report', $depois->kind);
        $this->assertSame('Ultrassom de abdômen', $depois->exam_name);
        $this->assertSame('Sem alterações.', $depois->conclusion);
        $this->assertCount(0, $depois->values);
    }

    public function test_corrigir_nao_aceita_laudo_sem_resultado_nem_data_futura(): void
    {
        $laudo = app(HealthExamResultService::class)->save($this->membroAna, null, ['kind' => 'values', 'performed_on' => '2023-02-01', 'values' => [
            ['name' => 'Glicemia', 'value' => '99', 'unit' => 'mg/dL', 'reference' => '70 a 99'],
        ]], [], null);

        Livewire::test(HealthExamResultForm::class, ['laudo' => $laudo->id])
            ->set('values.0.value', '')->call('save')->assertHasErrors('form');
        Livewire::test(HealthExamResultForm::class, ['laudo' => $laudo->id])
            ->set('performedOn', '2027-01-01')->call('save')->assertHasErrors('performedOn');

        $this->assertSame('99', $laudo->fresh()->values()->first()->value);
    }

    public function test_excluir_pela_edicao_tira_o_laudo_da_comparacao_e_deixa_o_arquivo(): void
    {
        $this->lida('2022-04-09', 'sangue.pdf', 'S');
        Livewire::test(HealthExamResultForm::class, ['leitura' => HealthExamReading::query()->sole()->id])->call('save');
        $laudo = HealthExamReport::query()->sole();

        Livewire::test(HealthExamResultForm::class, ['laudo' => $laudo->id])->assertSeeHtml('data-excluir-laudo')
            ->call('deleteReport')->assertRedirect(route('health.exams.history', ['pessoa' => $this->membroAna->id]));

        $this->assertSame(0, HealthExamReport::query()->count());
        $this->assertSame(1, Document::query()->count());
        $this->assertSame([], app(HealthExamResultService::class)->comparison($this->membroAna->id)['columns']);
    }

    public function test_laudo_de_outro_perfil_nao_abre_para_edicao(): void
    {
        $laudo = app(HealthExamResultService::class)->save($this->membroAna, null, ['kind' => 'values', 'performed_on' => '2023-02-01', 'values' => [
            ['name' => 'Glicemia', 'value' => '99', 'unit' => 'mg/dL', 'reference' => '70 a 99'],
        ]], [], null);

        $outra = User::factory()->create();
        $perfilDela = FinancialProfile::factory()->create(['owner_user_id' => $outra->id]);
        $membroDela = ProfileMember::factory()->create(['profile_id' => $perfilDela->id, 'user_id' => $outra->id, 'role' => MemberRole::Primary]);
        $this->actingAs($outra);
        app(ProfileContext::class)->set($perfilDela, $membroDela);

        $this->get(route('health.exams.report.edit', $laudo->id))->assertNotFound();

        $this->entrarComoAna();
        $this->assertSame('99', $laudo->fresh()->values()->first()->value);
    }

    // ---------------------------------------------------------------------------------------------------

    private function entrarComoAna(): void
    {
        $this->actingAs($this->ana);
        app(ProfileContext::class)->set($this->perfil, $this->membroAna);
    }

    /** @return array<string, mixed> */
    private function resposta(string $data, string $exame = ''): array
    {
        return ['tipo' => 'valores', 'data' => $data, 'local' => 'Laboratório Exemplo', 'medico' => '', 'exame' => $exame, 'conclusao' => '', 'destaque' => '', 'observacoes' => '', 'valores' => [
            ['nome' => 'Colesterol LDL', 'valor' => '142', 'unidade' => 'mg/dL', 'referencia' => 'menor que 130', 'duvida' => ''],
        ]];
    }

    private function simular(array $resposta): void
    {
        $this->app->bind(HealthExamReadingService::class, fn () => new class($resposta, $this) extends HealthExamReadingService
        {
            public function __construct(private readonly array $resposta, private readonly HealthExamHistoryTest $teste) {}

            protected function ask(string $conteudo, string $mime = 'application/pdf'): array
            {
                $this->teste->lidos[] = [$mime, strlen($conteudo)];

                return $this->resposta;
            }
        });
    }

    /** Uma leitura já feita e pronta para conferir, com a data e o conteúdo (diferentes de uma para outra) que vierem. */
    private function lida(string $data, string $nome, string $conteudo, string $exame = ''): HealthExamReading
    {
        $this->simular($this->resposta($data, $exame));
        $leitura = app(HealthExamReadingService::class)->request($this->membroAna, null, UploadedFile::fake()->createWithContent($nome, $conteudo), $this->membroAna);
        $this->lerNaFila($leitura);

        return $leitura->fresh();
    }

    private function lerNaFila(HealthExamReading $leitura): void
    {
        app(ProfileContext::class)->clear();
        (new ReadExamReportJob($leitura->id))->handle(app(HealthExamReadingService::class), app(ProfileContext::class));
        $this->entrarComoAna();
    }
}
