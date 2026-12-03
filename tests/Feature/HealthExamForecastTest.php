<?php

namespace Tests\Feature;

use App\Enums\HealthAppointmentKind;
use App\Enums\HealthAppointmentStatus;
use App\Enums\HealthExamItemStatus;
use App\Enums\MemberRole;
use App\Enums\SubscriptionBundle;
use App\Enums\SubscriptionKind;
use App\Enums\SubscriptionStatus;
use App\Jobs\ReadExamReportJob;
use App\Livewire\Health\Exams\HealthExamIndex;
use App\Livewire\Health\Exams\HealthExamResultForm;
use App\Livewire\Health\Exams\HealthExamShow;
use App\Livewire\Health\Exams\HealthExamUpload;
use App\Livewire\Health\HealthAppointmentIndex;
use App\Models\Document;
use App\Models\FinancialProfile;
use App\Models\HealthAppointment;
use App\Models\HealthExamItem;
use App\Models\HealthExamReading;
use App\Models\HealthExamReport;
use App\Models\HealthExamRequest;
use App\Models\ProfileMember;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\HealthExamResultDue;
use App\Services\HealthAppointmentService;
use App\Services\HealthExamForecastService;
use App\Services\HealthExamReadingService;
use App\Services\HealthExamResultService;
use App\Services\HealthExamService;
use App\Support\Health\ExamForecast;
use App\Support\NotificationPresenter;
use App\Support\ProfileContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** Marcar todos os exames de uma vez, confirmar que foram feitos e dizer quando sai o resultado (com o aviso no dia). */
class HealthExamForecastTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    private User $joao;

    private FinancialProfile $perfil;

    private ProfileMember $membroAna;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00'));
        config(['cerne.ai.api_key' => 'chave-de-teste']);
        Storage::fake(config('cerne.documents.disk'));
        Storage::fake(config('cerne.document_vault.disk'));
        Queue::fake();

        $this->ana = User::factory()->create(['name' => 'Ana Teste']);
        $this->joao = User::factory()->create(['name' => 'João Teste']);
        $this->perfil = FinancialProfile::factory()->create(['owner_user_id' => $this->ana->id]);
        $this->membroAna = ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->ana->id, 'name' => 'Ana Teste', 'role' => MemberRole::Primary]);
        ProfileMember::factory()->create(['profile_id' => $this->perfil->id, 'user_id' => $this->joao->id, 'name' => 'João Teste', 'role' => MemberRole::Secondary]);

        Subscription::create([
            'user_id' => $this->ana->id, 'kind' => SubscriptionKind::Direct, 'bundle' => SubscriptionBundle::Completo, 'status' => SubscriptionStatus::Active,
            'current_period_ends_at' => now()->addMonth(), 'started_at' => now(),
        ]);

        $this->entrarComoAna();
    }

    // --- Selecionar todos -----------------------------------------------------------------------

    public function test_selecionar_todos_marca_so_o_que_espera_data_e_um_toque_desmarca(): void
    {
        $pedido = $this->pedido(['Hemograma completo', 'TSH', 'Creatinina', 'Vitamina D']);
        $comData = $pedido->items()->get()->last();
        app(HealthExamService::class)->schedule($pedido, [$comData->id], '2026-12-05 08:00', null, $this->membroAna);

        $tela = Livewire::test(HealthExamShow::class, ['pedido' => $pedido->id])
            ->assertSee('Selecionar todos os que faltam agendar (3)')
            ->call('toggleSelectAll');

        $this->assertEqualsCanonicalizing($pedido->items()->where('id', '!=', $comData->id)->pluck('id')->all(), $tela->get('selected'));

        $tela->assertSee('Marcar data (3)')->call('toggleSelectAll')->assertSet('selected', []);

        // Com um marcado à mão, o toque completa a seleção; marcando todos, vira um compromisso só.
        $tela->set('selected', [$pedido->items()->value('id')])->call('toggleSelectAll')->assertCount('selected', 3)
            ->call('startScheduling')->set('date', '2026-12-04')->set('time', '07:30')->call('schedule')->assertHasNoErrors()
            ->assertDontSee('Selecionar todos');

        $this->assertSame(2, HealthAppointment::query()->count());
        $this->assertSame(3, HealthExamItem::query()->where('appointment_id', HealthAppointment::query()->whereDate('scheduled_at', '2026-12-04')->value('id'))->count());
    }

    // --- Confirmar e informar a data -------------------------------------------------------------

    public function test_a_data_do_resultado_so_se_informa_depois_de_confirmado(): void
    {
        [, $consulta] = $this->pedidoFeitoOntem(['TSH']);

        $this->expectException(InvalidArgumentException::class);
        app(HealthExamForecastService::class)->save($consulta, 'same', '2026-12-08');
    }

    public function test_confirmar_pela_agenda_abre_a_pergunta_e_grava_a_mesma_data_em_todos(): void
    {
        [$pedido, $consulta] = $this->pedidoFeitoOntem(['Hemograma completo', 'TSH', 'Creatinina']);

        Livewire::test(HealthAppointmentIndex::class)
            ->assertDontSee('Quando sai o resultado?')
            ->call('markStatus', $consulta->id, 'done')
            ->assertSet('forecastId', $consulta->id)
            ->assertSee('Exame confirmado. Quando sai o resultado?')
            ->assertSee('Informe a data prevista.')
            ->call('quickForecast', 7)
            ->assertSet('forecastDate', '2026-12-08')
            ->assertSee('Os 3 exames ficam com resultado previsto para 08/12.')
            ->assertSee('Nesse dia o Cerne avisa quem recebe o lembrete das consultas desta pessoa.')
            ->call('saveForecast')->assertHasNoErrors()
            ->assertSet('forecastId', null)
            ->assertSee('Resultado: previsto para 08/12');

        $this->assertSame(
            ['2026-12-08', '2026-12-08', '2026-12-08'],
            $pedido->items()->get()->map(fn (HealthExamItem $i) => $i->result_expected_on?->toDateString())->all(),
        );
        $this->assertSame(HealthAppointmentStatus::Done, $consulta->fresh()->status);
    }

    public function test_pelo_pedido_datas_separadas_um_que_ja_saiu_e_um_que_nao_foi_feito(): void
    {
        [$pedido, $consulta] = $this->pedidoFeitoOntem(['Hemograma completo', 'TSH', 'Creatinina', 'Vitamina D']);
        [$hemograma, $tsh, $creatinina, $vitamina] = $pedido->items()->get()->all();

        $tela = Livewire::test(HealthExamShow::class, ['pedido' => $pedido->id])
            ->assertSee('Os exames foram feitos?')
            ->call('confirmDone', $consulta->id)
            ->assertSee('Exame confirmado. Quando sai o resultado?')
            ->call('setForecastMode', 'each')
            ->set('forecastDates.'.$hemograma->id, '2026-12-08')
            ->set('forecastReady.'.$tsh->id, true)
            ->set('forecastNotDone', [$vitamina->id])
            ->assertSee('1 com data prevista.')
            ->assertSee('1 com resultado disponível para guardar.')
            ->assertSee('1 sem data por enquanto.')
            ->assertSee('1 exame volta para "falta agendar".')
            ->call('saveForecast')->assertHasNoErrors()
            ->assertSee('Resultado previsto para 08/12')
            ->assertSee('Resultado saiu, falta guardar')
            ->assertSee('Feito, sem data do resultado');

        $this->assertSame(['2026-12-08', false], [$hemograma->fresh()->result_expected_on->toDateString(), $hemograma->fresh()->result_ready]);
        $this->assertSame([null, true], [$tsh->fresh()->result_expected_on, $tsh->fresh()->result_ready]);
        $this->assertSame([null, false, $consulta->id], [$creatinina->fresh()->result_expected_on, $creatinina->fresh()->result_ready, $creatinina->fresh()->appointment_id]);
        $this->assertNull($vitamina->fresh()->appointment_id);
        $this->assertSame(HealthExamItemStatus::Pending, $vitamina->fresh()->load('appointment')->status());

        // Reabrir traz o que está gravado, sem perguntar de novo o que ficou de fora.
        $tela->call('openForecast', $consulta->id)
            ->assertSet('forecastMode', 'each')
            ->assertSet('forecastDates.'.$hemograma->id, '2026-12-08')
            ->assertSet('forecastReady.'.$tsh->id, true)
            ->assertSee('Data do resultado')
            ->assertDontSee('Algum exame não foi feito?')
            ->call('repeatForecastDate')
            ->assertSet('forecastDates.'.$creatinina->id, '2026-12-08');
    }

    public function test_chegando_o_dia_o_exame_pede_para_guardar_o_resultado(): void
    {
        [$pedido, $consulta] = $this->pedidoFeitoOntem(['TSH']);
        $this->confirmar($consulta);
        app(HealthExamForecastService::class)->save($consulta, 'same', '2026-12-08');
        $item = $pedido->items()->sole();

        Livewire::test(HealthExamShow::class, ['pedido' => $pedido->id])->assertSee('Resultado previsto para 08/12')->assertDontSee('Enviar PDF');
        Livewire::test(HealthExamIndex::class)->assertSee('Resultado previsto para 08/12');

        $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00'));
        Livewire::test(HealthExamShow::class, ['pedido' => $pedido->id])->assertSee('Resultado previsto para hoje')->assertSee('Enviar PDF')->assertSee('Digitar');
        Livewire::test(HealthExamIndex::class)->assertSee('1 para guardar');

        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00'));
        Livewire::test(HealthExamShow::class, ['pedido' => $pedido->id])->assertSee('Era para 08/12, falta guardar');

        // "Digitar" a partir do exame: ele já vem marcado; id de outro pedido no endereço é ignorado.
        $alheio = $this->pedido(['Ureia'])->items()->value('id');
        Livewire::withQueryParams(['pedido' => $pedido->id, 'exames' => $item->id.','.$alheio])
            ->test(HealthExamResultForm::class)->assertSet('itemIds', [$item->id]);
    }

    public function test_datas_invalidas_exame_alheio_e_nenhum_feito_sao_recusados_sem_gravar(): void
    {
        [$pedido, $consulta] = $this->pedidoFeitoOntem(['Hemograma completo', 'TSH']);
        $this->confirmar($consulta);
        $servico = app(HealthExamForecastService::class);
        $alheio = $this->pedido(['Ureia'])->items()->value('id');

        foreach ([
            fn () => $servico->save($consulta, 'same', ''),
            fn () => $servico->save($consulta, 'same', '2026-11-29'),
            fn () => $servico->save($consulta, 'same', '2028-01-01'),
            fn () => $servico->save($consulta, 'same', '2026-02-31'),
            fn () => $servico->save($consulta, 'qualquer', null),
            fn () => $servico->save($consulta, 'unknown', null, [], [$alheio]),
            fn () => $servico->save($consulta, 'unknown', null, [], $pedido->items()->pluck('id')->all()),
        ] as $tentativa) {
            try {
                $tentativa();
                $this->fail('deveria recusar');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, HealthExamItem::query()->whereNotNull('result_expected_on')->count());
        $this->assertSame(2, HealthExamItem::query()->where('appointment_id', $consulta->id)->count());

        // A data pode ser a do próprio exame (saiu na hora e a pessoa confirmou depois).
        $servico->save($consulta, 'same', '2026-11-30');
        $this->assertSame(2, HealthExamItem::query()->whereDate('result_expected_on', '2026-11-30')->count());
    }

    public function test_compromisso_de_outro_pedido_nao_se_confirma_por_aqui(): void
    {
        [, $consulta] = $this->pedidoFeitoOntem(['TSH']);
        $outro = $this->pedido(['Ureia']);

        $this->expectException(NotFoundHttpException::class);

        $tela = Livewire::test(HealthExamShow::class, ['pedido' => $outro->id]);
        $tela->instance()->confirmDone($consulta->id, app(HealthAppointmentService::class));
    }

    public function test_desfazer_a_confirmacao_apaga_a_previsao(): void
    {
        [$pedido, $consulta] = $this->pedidoFeitoOntem(['TSH']);
        $this->confirmar($consulta);
        app(HealthExamForecastService::class)->save($consulta, 'ready', null);

        Livewire::test(HealthAppointmentIndex::class)->call('markStatus', $consulta->id, 'scheduled')->assertSet('forecastId', null);

        $item = $pedido->items()->sole();
        $this->assertSame([null, false], [$item->result_expected_on, $item->result_ready]);
    }

    public function test_consulta_nao_pergunta_data_de_resultado(): void
    {
        $consulta = app(HealthAppointmentService::class)->create($this->membroAna, ['kind' => HealthAppointmentKind::Consultation->value, 'title' => 'Retorno', 'scheduled_at' => '2026-11-30 08:00'], $this->membroAna);

        Livewire::test(HealthAppointmentIndex::class)->call('markStatus', $consulta->id, 'done')
            ->assertSet('forecastId', null)->assertDontSee('Quando sai o resultado?')->assertDontSee('data-resultado-do-exame', false);
    }

    // --- Exame marcado direto na Agenda, sem pedido ---------------------------------------------

    public function test_exame_sem_pedido_guarda_a_data_no_compromisso_e_o_resultado_digitado_o_resolve(): void
    {
        $consulta = $this->exameDaAgenda();

        Livewire::test(HealthAppointmentIndex::class)->call('markStatus', $consulta->id, 'done')
            ->assertSee('Quando sai o resultado?')
            ->assertDontSee('Datas separadas')
            ->set('forecastDate', '2026-12-03')
            ->assertSee('O resultado fica previsto para 03/12.')
            ->call('saveForecast')->assertHasNoErrors()
            ->assertSee('Resultado previsto para 03/12')
            ->assertSee('Digitar resultado');

        $this->assertSame('2026-12-03', $consulta->fresh()->result_expected_on->toDateString());

        Livewire::withQueryParams(['compromisso' => $consulta->id])->test(HealthExamResultForm::class)
            ->assertSet('performedOn', '2026-11-30')
            ->assertSet('examName', 'Ecografia de abdômen')
            ->set('kind', 'report')->set('conclusion', 'Sem alterações.')
            ->call('save')->assertHasNoErrors();

        $laudo = HealthExamReport::query()->sole();
        $this->assertSame($laudo->id, $consulta->fresh()->result_report_id);
        Livewire::test(HealthAppointmentIndex::class)->assertSee('Resultado guardado')->assertDontSee('Digitar resultado');

        // Excluir o resultado devolve o compromisso para a espera.
        app(HealthExamResultService::class)->delete($laudo);
        $this->assertNull($consulta->fresh()->result_report_id);
        Livewire::test(HealthAppointmentIndex::class)->assertSee('Digitar resultado');
    }

    public function test_exame_sem_pedido_com_o_laudo_enviado_so_se_resolve_depois_da_revisao(): void
    {
        $consulta = $this->exameDaAgenda();
        $this->confirmar($consulta);
        $this->simularLeitura(['tipo' => 'laudo', 'data' => '2026-11-30', 'exame' => 'Ecografia de abdômen', 'conclusao' => 'Sem alterações.', 'destaque' => '', 'valores' => [], 'local' => '', 'medico' => '', 'observacoes' => '']);

        Livewire::withQueryParams(['compromisso' => $consulta->id])->test(HealthExamIndex::class)->assertSet('appointmentId', $consulta->id)->assertSee('Laudo de');

        Livewire::test(HealthExamUpload::class, ['appointmentId' => $consulta->id])
            ->set('arquivo', UploadedFile::fake()->create('laudo.pdf', 30, 'application/pdf'))
            ->call('send')->assertHasNoErrors();

        $leitura = HealthExamReading::query()->sole();
        $this->assertSame($consulta->id, $leitura->appointment_id);

        app(ProfileContext::class)->clear();
        (new ReadExamReportJob($leitura->id))->handle(app(HealthExamReadingService::class), app(ProfileContext::class));
        $this->entrarComoAna();
        $this->assertNull($consulta->fresh()->result_report_id, 'nada vira resultado antes da revisão');

        Livewire::test(HealthExamResultForm::class, ['leitura' => $leitura->id])->call('save')->assertHasNoErrors();

        $this->assertSame(HealthExamReport::query()->sole()->id, $consulta->fresh()->result_report_id);
        $this->assertSame($consulta->id, Document::query()->sole()->health_appointment_id);
    }

    // --- "Já guardei o resultado" ---------------------------------------------------------------

    public function test_ja_guardei_liga_o_resultado_escolhido_sem_criar_outro_e_da_para_voltar_atras(): void
    {
        $laudo = fn (string $data, string $nome) => app(HealthExamResultService::class)->save($this->membroAna, null, ['kind' => 'report', 'performed_on' => $data, 'exam_name' => $nome, 'conclusion' => 'Ok.'], [], null);
        $antigo = $laudo('2025-03-10', 'Raio X antigo');
        $certo = $laudo('2026-11-30', 'Ecografia guardada antes');
        $consulta = $this->exameDaAgenda();
        $this->confirmar($consulta);

        $tela = Livewire::test(HealthAppointmentIndex::class)
            ->assertSee('Feito, sem data do resultado')
            ->assertSee('Já guardei o resultado')
            ->call('openStored', $consulta->id)
            ->assertSee('Qual resultado é deste exame?')
            ->assertSet('storedChoice', '');

        // O de data mais próxima do exame vem primeiro, e "só parar de esperar" por último.
        $posicoes = array_map(fn (string $t) => mb_strpos($tela->html(), $t), ['Ecografia guardada antes', 'Raio X antigo', 'Não ligar a nenhum']);
        $this->assertNotContains(false, $posicoes);
        $this->assertSame($posicoes, collect($posicoes)->sort()->values()->all());

        // Nada vem escolhido: salvar sem escolher não grava.
        $tela->call('saveStored')->assertHasErrors('stored')
            ->set('storedChoice', $certo->id)
            ->assertSee('Nada é copiado nem duplicado.')
            ->call('saveStored')->assertHasNoErrors()
            ->assertSet('storedFor', null)
            ->assertSee('Resultado guardado')
            ->assertDontSee('Já guardei o resultado')
            ->assertDontSee('Digitar resultado');

        $this->assertSame([$certo->id, false], [$consulta->fresh()->result_report_id, $consulta->fresh()->result_closed]);
        $this->assertSame(2, HealthExamReport::query()->count());

        $tela->call('reopenResult', $consulta->id)->assertSee('Já guardei o resultado')->assertSee('Feito, sem data do resultado');
        $this->assertNull($consulta->fresh()->result_report_id);
        $this->assertNotNull($certo->fresh(), 'o resultado guardado não é mexido');
        $this->assertNotNull($antigo->fresh());
    }

    public function test_parar_de_esperar_sem_ligar_nao_cria_resultado_nem_avisa(): void
    {
        $consulta = $this->exameDaAgenda();
        $this->confirmar($consulta);
        app(HealthExamForecastService::class)->save($consulta, 'same', '2026-12-08');

        Livewire::test(HealthAppointmentIndex::class)->call('openStored', $consulta->id)
            ->assertSee('Não há resultado guardado desta pessoa no Cerne.')
            ->set('storedChoice', 'none')
            ->assertSee('O compromisso para de esperar o resultado, e não haverá aviso.')
            ->call('saveStored')->assertHasNoErrors()
            ->assertSee('Resultado guardado')
            ->assertSee('Voltar a esperar o resultado');

        $consulta->refresh();
        $this->assertSame([true, null, null], [$consulta->result_closed, $consulta->result_report_id, $consulta->result_expected_on]);
        $this->assertSame(0, HealthExamReport::query()->count());

        $this->travelTo(CarbonImmutable::parse('2026-12-08 03:35'));
        app(ProfileContext::class)->clear();
        $this->assertSame(0, app(HealthExamForecastService::class)->notifyExpected());

        // Desfazer a confirmação também apaga a escolha.
        $this->entrarComoAna();
        app(HealthAppointmentService::class)->setStatus($consulta, HealthAppointmentStatus::Scheduled, $this->ana);
        $this->assertFalse($consulta->fresh()->result_closed);
    }

    public function test_ja_guardei_recusa_resultado_de_outra_pessoa_e_exame_de_pedido(): void
    {
        $membroJoao = ProfileMember::query()->where('user_id', $this->joao->id)->sole();
        $doJoao = app(HealthExamResultService::class)->save($membroJoao, null, ['kind' => 'report', 'performed_on' => '2026-11-30', 'exam_name' => 'Ecografia do João', 'conclusion' => 'Ok.'], [], null);
        $consulta = $this->exameDaAgenda();
        $this->confirmar($consulta);

        Livewire::test(HealthAppointmentIndex::class)->call('openStored', $consulta->id)->assertDontSee('Ecografia do João');

        try {
            app(HealthExamForecastService::class)->markStored($consulta, $doJoao);
            $this->fail('resultado de outra pessoa');
        } catch (InvalidArgumentException) {
            $this->assertNull($consulta->fresh()->result_report_id);
        }

        [, $doPedido] = $this->pedidoFeitoOntem(['TSH']);
        $this->confirmar($doPedido);

        Livewire::test(HealthAppointmentIndex::class)->call('openStored', $doPedido->id)->assertSet('storedFor', null);

        $this->expectException(InvalidArgumentException::class);
        app(HealthExamForecastService::class)->markStored($doPedido, null);
    }

    // --- Aviso no dia previsto ------------------------------------------------------------------

    public function test_no_dia_previsto_o_aviso_sai_uma_vez_por_compromisso_pela_rotina_da_agenda(): void
    {
        [, $comPedido] = $this->pedidoFeitoOntem(['Hemograma completo', 'TSH', 'Creatinina']);
        $this->confirmar($comPedido);
        $ids = $comPedido->examItems()->pluck('id')->all();
        app(HealthExamForecastService::class)->save($comPedido, 'each', null, [
            $ids[0] => ['date' => '2026-12-08'], $ids[1] => ['date' => '2026-12-08'], $ids[2] => ['date' => '2026-12-15'],
        ]);
        $semPedido = $this->exameDaAgenda();
        $this->confirmar($semPedido);
        app(HealthExamForecastService::class)->save($semPedido, 'same', '2026-12-08');

        Notification::fake();
        app(ProfileContext::class)->clear();
        auth()->logout();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 03:35'));
        $this->rodarRotinaDaAgenda();
        Notification::assertNothingSentTo($this->ana, HealthExamResultDue::class);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 03:35'));
        $this->rodarRotinaDaAgenda();
        $this->rodarRotinaDaAgenda();

        Notification::assertSentToTimes($this->ana, HealthExamResultDue::class, 2);
        Notification::assertSentTo($this->ana, HealthExamResultDue::class, fn (HealthExamResultDue $n) => $n->appointmentId === $comPedido->id
            && str_contains($n->message, '(2 exames)') && str_contains($n->message, 'está previsto para hoje'));
        Notification::assertSentTo($this->ana, HealthExamResultDue::class, fn (HealthExamResultDue $n) => $n->appointmentId === $semPedido->id
            && str_contains($n->message, 'Ecografia de abdômen'));

        // O outro exame do pedido avisa na data dele.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 03:35'));
        $this->rodarRotinaDaAgenda();
        Notification::assertSentToTimes($this->ana, HealthExamResultDue::class, 3);
    }

    public function test_resultado_ja_guardado_ou_marcado_como_saido_nao_avisa(): void
    {
        [$pedido, $consulta] = $this->pedidoFeitoOntem(['Hemograma completo', 'TSH']);
        $this->confirmar($consulta);
        [$a, $b] = $pedido->items()->get()->all();
        app(HealthExamForecastService::class)->save($consulta, 'each', null, [$a->id => ['date' => '2026-12-08'], $b->id => ['ready' => true]]);
        app(HealthExamResultService::class)->save($this->membroAna, $pedido, ['kind' => 'values', 'performed_on' => '2026-11-30', 'values' => [['name' => 'Hemoglobina', 'value' => '14']]], [$a->id], null);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 03:35'));
        app(ProfileContext::class)->clear();

        $this->assertSame(0, app(HealthExamForecastService::class)->notifyExpected());
    }

    public function test_o_aviso_guarda_o_texto_cifrado_e_leva_a_agenda(): void
    {
        $consulta = $this->exameDaAgenda();
        $this->confirmar($consulta);
        app(HealthExamForecastService::class)->save($consulta, 'same', '2026-12-08');
        $this->ana->forceFill(['notify_email_enabled' => false, 'notify_push_enabled' => false])->save();

        $this->ana->notifyNow(HealthExamResultDue::forAppointment($consulta->load('member'), 0));

        $cru = (string) DB::table('notifications')->value('data');
        $this->assertStringNotContainsString('Ecografia', $cru);

        $mostrado = NotificationPresenter::present($this->ana->notifications()->sole());
        $this->assertSame('Resultado de exame', $mostrado['heading']);
        $this->assertStringContainsString('Ecografia de abdômen', $mostrado['message']);
        $this->assertSame(route('health.appointments.index'), $mostrado['url']);
        $this->assertSame($this->perfil->id, NotificationPresenter::profileId($this->ana->notifications()->sole()));
    }

    public function test_a_situacao_por_extenso(): void
    {
        $this->assertSame('Resultado saiu, falta guardar', ExamForecast::label(null, true));
        $this->assertSame('Feito, sem data do resultado', ExamForecast::label(null, false));
        $this->assertSame('Resultado previsto para hoje', ExamForecast::label(CarbonImmutable::parse('2026-12-01'), false));
        $this->assertSame('Era para 30/11, falta guardar', ExamForecast::label(CarbonImmutable::parse('2026-11-30'), false));
        $this->assertSame('Resultado previsto para 02/12', ExamForecast::label(CarbonImmutable::parse('2026-12-02'), false));
        $this->assertFalse(ExamForecast::canStore(CarbonImmutable::parse('2026-12-02'), false));
        $this->assertTrue(ExamForecast::canStore(CarbonImmutable::parse('2026-12-01'), false));
    }

    // --- apoio --------------------------------------------------------------------------------

    private function entrarComoAna(): void
    {
        $this->actingAs($this->ana);
        app(ProfileContext::class)->set($this->perfil, $this->membroAna);
    }

    /** @param  list<string>  $nomes */
    private function pedido(array $nomes): HealthExamRequest
    {
        return app(HealthExamService::class)->createOrder($this->membroAna, ['title' => 'Exames de sangue', 'category' => 'blood', 'items' => array_map(fn (string $n) => ['name' => $n], $nomes)], null, null, $this->membroAna);
    }

    /**
     * @param  list<string>  $nomes
     * @return array{0: HealthExamRequest, 1: HealthAppointment} o pedido com tudo marcado num compromisso que foi ontem
     */
    private function pedidoFeitoOntem(array $nomes): array
    {
        $pedido = $this->pedido($nomes);
        $consulta = app(HealthExamService::class)->schedule($pedido, $pedido->items()->pluck('id')->all(), '2026-11-30 07:30', 'Laboratório Exemplo', $this->membroAna);

        return [$pedido, $consulta];
    }

    private function exameDaAgenda(): HealthAppointment
    {
        return app(HealthAppointmentService::class)->create($this->membroAna, ['kind' => HealthAppointmentKind::Exam->value, 'title' => 'Ecografia de abdômen', 'scheduled_at' => '2026-11-30 10:00'], $this->membroAna);
    }

    private function confirmar(HealthAppointment $consulta): void
    {
        app(HealthAppointmentService::class)->setStatus($consulta, HealthAppointmentStatus::Done, $this->ana);
    }

    /** O fechamento agendado de verdade (routes/console.php): um nome errado ali já derrubou outra rotina sem teste ver. */
    private function rodarRotinaDaAgenda(): void
    {
        $evento = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'agenda-saude');
        $this->assertNotNull($evento);
        $evento->run($this->app);
    }

    private function simularLeitura(array $resposta): void
    {
        $this->app->bind(HealthExamReadingService::class, fn () => new class($resposta) extends HealthExamReadingService
        {
            public function __construct(private readonly array $resposta) {}

            protected function ask(string $conteudo, string $mime = 'application/pdf'): array
            {
                return $this->resposta;
            }
        });
    }
}
