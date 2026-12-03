<?php

namespace Tests\Feature;

use App\Console\Commands\ProductionCheck;
use App\Models\PushDelivery;
use App\Models\User;
use App\Notifications\HealthAppointmentChanged;
use App\Notifications\HealthExamResultDue;
use App\Services\Privacy\DataRetentionService;
use App\Support\DeliveryWindow;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\SubscriptionInterface;
use Minishlink\WebPush\WebPush;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use NotificationChannels\WebPush\ReportHandler;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;
use Tests\TestCase;

/**
 * Push: hora de entrega dos avisos de rotina, registro do resultado de cada envio, aviso de teste, saída da conta soltando o aparelho e a tela de
 * administrador.
 */
class PushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/aparelho-um';

    // --- Janela de entrega --------------------------------------------------------------------------

    public function test_a_janela_de_entrega_abre_as_8_e_fecha_as_21_no_fuso_do_app(): void
    {
        config(['app.timezone' => 'America/Sao_Paulo', 'cerne.notifications.deliver_between' => ['08:00', '21:00']]);
        $quando = fn (string $local) => DeliveryWindow::opensAt(CarbonImmutable::parse($local, 'America/Sao_Paulo'))?->format('Y-m-d H:i');

        $this->assertSame('2026-12-02 08:00', $quando('2026-12-02 03:10'), 'madrugada espera as 8 do mesmo dia');
        $this->assertSame('2026-12-02 08:00', $quando('2026-12-02 07:59'));
        $this->assertNull($quando('2026-12-02 08:00'));
        $this->assertNull($quando('2026-12-02 20:59'));
        $this->assertSame('2026-12-03 08:00', $quando('2026-12-02 21:00'), 'noite espera as 8 do dia seguinte');
        $this->assertSame('2026-12-03 08:00', $quando('2026-12-02 23:40'));

        // O horário do servidor (UTC) é convertido: 06:10 UTC são 03:10 em São Paulo.
        $this->assertSame('2026-12-02 08:00', DeliveryWindow::opensAt(CarbonImmutable::parse('2026-12-02 06:10', 'UTC'))->format('Y-m-d H:i'));

        config(['cerne.notifications.deliver_between' => [null, null]]);
        $this->assertNull($quando('2026-12-02 03:10'), 'sem janela configurada, nada espera');
    }

    public function test_aviso_de_rotina_de_madrugada_grava_o_sino_na_hora_e_segura_e_mail_e_push_para_as_8(): void
    {
        config(['app.timezone' => 'America/Sao_Paulo', 'cerne.notifications.deliver_between' => ['08:00', '21:00']]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 03:35', 'America/Sao_Paulo'));
        Bus::fake();
        $usuario = User::factory()->create(['notify_email_enabled' => true, 'notify_push_enabled' => true]);

        $usuario->notify(new HealthExamResultDue('p', null, 'a', 'Resultado previsto.', 'Ana'));

        $atrasos = collect(Bus::dispatched(SendQueuedNotifications::class))
            ->mapWithKeys(fn (SendQueuedNotifications $job) => [$job->channels[0] => $job->delay === null ? null : CarbonImmutable::parse($job->delay)->setTimezone('America/Sao_Paulo')->format('H:i')]);

        $this->assertSame(['database' => null, 'mail' => '08:00', WebPushChannel::class => '08:00'], $atrasos->all());
    }

    public function test_aviso_dentro_da_janela_ou_que_nasce_de_uma_acao_nao_espera(): void
    {
        config(['app.timezone' => 'America/Sao_Paulo', 'cerne.notifications.deliver_between' => ['08:00', '21:00']]);
        Bus::fake();
        $usuario = User::factory()->create(['notify_email_enabled' => true, 'notify_push_enabled' => true]);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo'));
        $usuario->notify(new HealthExamResultDue('p', null, 'a', 'Resultado previsto.', 'Ana'));

        // Alguém mudou uma consulta às 03:00: é ação de pessoa, não rotina, e chega na hora.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 03:00', 'America/Sao_Paulo'));
        $usuario->notify(new HealthAppointmentChanged('p', null, 'a', 'cancelled', 'Consulta cancelada', 'Mensagem.', 'Ana', '2026-12-05T10:00:00-03:00'));

        $this->assertSame([null], collect(Bus::dispatched(SendQueuedNotifications::class))->map->delay->unique()->values()->all());
    }

    public function test_a_verificacao_da_fila_nao_chama_de_presos_os_envios_que_esperam_a_janela(): void
    {
        $verificar = fn (): bool => (function () { return $this->filaSaudavel(); })->call(new ProductionCheck);
        $agora = now()->timestamp;
        $linha = fn (int $disponivel) => DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $disponivel, 'created_at' => $agora - 3 * 3600]);

        $linha($agora + 3600);
        $this->assertTrue($verificar(), 'criado há 3 h mas só deve rodar daqui a 1 h: espera a janela, não está preso');

        $linha($agora - 3 * 3600);
        $this->assertFalse($verificar(), 'devia ter rodado há 3 h e continua lá: preso');
    }

    // --- Resultado de cada envio --------------------------------------------------------------------

    public function test_cada_envio_vira_um_registro_com_o_tipo_do_aviso_e_o_resultado(): void
    {
        $usuario = User::factory()->create();
        $aparelho = $usuario->updatePushSubscription(self::ENDPOINT, 'chave', 'token');
        $mensagem = new WebPushMessage;
        $relatorio = fn (int $codigo, bool $ok) => new MessageSentReport(new PsrRequest('POST', self::ENDPOINT), new PsrResponse($codigo), $ok, $ok ? 'OK' : 'erro');

        event(new NotificationSending($usuario, new HealthExamResultDue('p', null, 'a', 'm', 'Ana'), WebPushChannel::class));
        event(new NotificationSent($relatorio(201, true), $aparelho, $mensagem));
        event(new NotificationFailed($relatorio(500, false), $aparelho, $mensagem));
        event(new NotificationFailed($relatorio(410, false), $aparelho, $mensagem));

        $this->assertSame(
            [['HealthExamResultDue', 'sent', null], ['HealthExamResultDue', 'failed', 500], ['HealthExamResultDue', 'expired', 410]],
            PushDelivery::query()->orderBy('id')->get()->map(fn (PushDelivery $d) => [$d->kind, $d->status, $d->http_status])->all(),
        );
        $this->assertSame($usuario->id, PushDelivery::query()->value('user_id'));

        // Nada que identifique o aparelho ou o aviso é guardado: só o domínio do serviço e o motivo.
        $this->assertSame(
            ['id', 'user_id', 'kind', 'status', 'service', 'http_status', 'reason', 'created_at'],
            array_keys((array) DB::table('push_deliveries')->first()),
        );
    }

    public function test_o_registro_guarda_o_servico_e_o_motivo_sem_o_endereco_do_aparelho(): void
    {
        $usuario = User::factory()->create();
        $aparelho = $usuario->updatePushSubscription(self::ENDPOINT, 'chave', 'token');
        $corpo = 'push subscription has unsubscribed or expired. '.self::ENDPOINT.' fim';
        $relatorio = new MessageSentReport(new PsrRequest('POST', self::ENDPOINT), new PsrResponse(410, [], $corpo), false, 'Gone');

        event(new NotificationFailed($relatorio, $aparelho, new WebPushMessage));

        $registro = PushDelivery::query()->firstOrFail();
        $this->assertSame(parse_url(self::ENDPOINT, PHP_URL_HOST), $registro->service);
        $this->assertStringContainsString('Gone', $registro->reason);
        $this->assertStringContainsString('unsubscribed or expired', $registro->reason);
        $this->assertStringNotContainsString('https://', $registro->reason);
        $this->assertStringNotContainsString(self::ENDPOINT, $registro->reason);
    }

    public function test_o_registro_de_entrega_dura_60_dias(): void
    {
        $usuario = User::factory()->create();
        PushDelivery::create(['user_id' => $usuario->id, 'kind' => 'X', 'status' => 'sent'])->forceFill(['created_at' => now()->subDays(61)])->save();
        PushDelivery::create(['user_id' => $usuario->id, 'kind' => 'Y', 'status' => 'sent']);

        app(DataRetentionService::class)->purge();

        $this->assertSame(['Y'], PushDelivery::query()->pluck('kind')->all());
    }

    // --- Inscrição, teste e saída da conta ------------------------------------------------------------

    public function test_inscrever_de_novo_o_mesmo_aparelho_nao_duplica(): void
    {
        $usuario = User::factory()->create();
        $corpo = ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'chave', 'auth' => 'token']];

        $this->actingAs($usuario)->postJson(route('push.subscribe'), $corpo)->assertOk();
        $this->actingAs($usuario)->postJson(route('push.subscribe'), $corpo)->assertOk();

        $this->assertSame(1, $usuario->pushSubscriptions()->count());
        $this->assertTrue($usuario->fresh()->notify_push_enabled);
    }

    public function test_o_aparelho_do_administrador_nunca_e_inscrito_na_conta_que_ele_esta_vendo(): void
    {
        $cliente = User::factory()->create();

        $this->actingAs($cliente)->withSession(['impersonator_id' => 'qualquer'])
            ->postJson(route('push.subscribe'), ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'chave', 'auth' => 'token']])->assertForbidden();
        $this->actingAs($cliente)->withSession(['impersonator_id' => 'qualquer'])->postJson(route('push.test'))->assertForbidden();

        $this->assertSame(0, $cliente->pushSubscriptions()->count());
    }

    public function test_o_aviso_de_teste_diz_o_que_aconteceu_com_cada_aparelho(): void
    {
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->postJson(route('push.test'))->assertOk()->assertExactJson(['devices' => 0, 'sent' => 0, 'failed' => 0, 'expired' => 0]);

        $usuario->updatePushSubscription(self::ENDPOINT, 'chave', 'token');

        $this->servidorDePush(201);
        $this->actingAs($usuario)->postJson(route('push.test'))->assertOk()->assertExactJson(['devices' => 1, 'sent' => 1, 'failed' => 0, 'expired' => 0]);
        $this->assertSame(['PushTest', 'sent'], [PushDelivery::query()->value('kind'), PushDelivery::query()->value('status')]);

        // Aparelho que não existe mais: a resposta diz e a inscrição é apagada.
        $this->servidorDePush(410);
        $this->actingAs($usuario)->postJson(route('push.test'))->assertOk()->assertExactJson(['devices' => 1, 'sent' => 0, 'failed' => 0, 'expired' => 1]);
        $this->assertSame(0, $usuario->pushSubscriptions()->count());
    }

    public function test_o_aviso_de_teste_chama_atencao_e_se_identifica_como_teste(): void
    {
        $mensagem = (new \App\Notifications\PushTest)->toWebPush(User::factory()->create(), new \App\Notifications\PushTest);
        $carga = $mensagem->toArray();

        $this->assertTrue($carga['requireInteraction'], 'fica na tela até alguém ver');
        $this->assertSame([200, 100, 200], $carga['vibrate']);
        $this->assertSame('cerne-teste', $carga['tag']);
        $this->assertTrue($carga['data']['teste'], 'o service worker avisa a página só quando é o teste');
        $this->assertSame('high', $mensagem->getOptions()['urgency']);
        $this->assertSame(600, $mensagem->getOptions()['TTL'], 'um teste velho não diz nada a quem olha a tela agora');
    }

    public function test_o_service_worker_avisa_a_pagina_que_o_navegador_recebeu_o_push(): void
    {
        $sw = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("tipo: 'push-recebido'", $sw);
        $this->assertStringContainsString('includeUncontrolled: true', $sw, 'avisa também a aba que ainda não é controlada pelo worker');
        // Payload que não é JSON ainda vira aviso (antes, o erro de leitura engolia o push em silêncio).
        $this->assertStringContainsString('evento.data.text()', $sw);

        $js = (string) file_get_contents(resource_path('js/push.js'));
        $this->assertStringContainsString("'cerne:push-recebido'", $js);
        $this->assertSame(2, substr_count($js, 'this.listenForReceipt()'), 'o cartão e Minha conta ouvem o recebimento');
    }

    public function test_os_textos_do_teste_nao_dizem_que_o_aparelho_e_um_celular(): void
    {
        foreach (['components/push-cartao', 'livewire/profile/partials/notifications'] as $arquivo) {
            $html = (string) file_get_contents(resource_path("views/{$arquivo}.blade.php"));

            $this->assertStringNotContainsString('tela do celular', $html, "{$arquivo}: quem ativa no computador não tem celular na mão");
            $this->assertStringContainsString('data-push-recebido', $html, "{$arquivo}: mostra que o navegador recebeu o aviso");
            $this->assertStringContainsString('data-push-sem-recebimento', $html, "{$arquivo}: avisa quando o navegador não confirma");
        }
    }
    public function test_sair_da_conta_solta_so_o_aparelho_desta_conta(): void
    {
        $quemSai = User::factory()->create();
        $outro = User::factory()->create();
        $quemSai->updatePushSubscription(self::ENDPOINT, 'chave', 'token');
        $quemSai->updatePushSubscription('https://fcm.googleapis.com/fcm/send/aparelho-dois', 'chave', 'token');
        $outro->updatePushSubscription('https://fcm.googleapis.com/fcm/send/aparelho-tres', 'chave', 'token');

        // O navegador manda o aparelho em que estava; mandar o de OUTRA conta não apaga nada dela.
        $this->actingAs($quemSai)->post(route('logout'), ['push_endpoint' => 'https://fcm.googleapis.com/fcm/send/aparelho-tres'])->assertRedirect(route('login'));
        $this->assertSame(1, $outro->pushSubscriptions()->count());
        $this->assertSame(2, $quemSai->pushSubscriptions()->count());

        $this->actingAs($quemSai)->post(route('logout'), ['push_endpoint' => self::ENDPOINT])->assertRedirect(route('login'));
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/aparelho-dois'], $quemSai->pushSubscriptions()->pluck('endpoint')->all());

        // Sem o aparelho (JS desligado, outro navegador): sai normalmente e nada é apagado.
        $this->actingAs($quemSai)->post(route('logout'))->assertRedirect(route('login'));
        $this->assertSame(1, $quemSai->pushSubscriptions()->count());
    }

    // --- Cartão de ativação na Visão geral -------------------------------------------------------

    public function test_o_cartao_de_ativacao_esta_na_visao_geral_e_nao_aparece_no_entrar_como(): void
    {
        $dono = User::factory()->create();
        $perfil = \App\Models\FinancialProfile::factory()->create(['owner_user_id' => $dono->id]);
        $membro = \App\Models\ProfileMember::factory()->create(['profile_id' => $perfil->id, 'user_id' => $dono->id, 'role' => \App\Enums\MemberRole::Primary]);
        $this->actingAs($dono);
        app(\App\Support\ProfileContext::class)->set($perfil, $membro);

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('data-push-cartao', false)
            ->assertSee('Receba os avisos neste aparelho')
            ->assertSee('Agora não')->assertSee('Não quero')
            ->assertSee('name="push-user"', false);

        // "Entrar como": o aparelho é do administrador, então nem o cartão nem a inscrição existem para a conta vista.
        $this->withSession(['impersonator_id' => 'qualquer'])->get(route('dashboard'))->assertOk()
            ->assertDontSee('data-push-cartao', false)
            ->assertDontSee('name="push-user"', false);
    }

    // --- Tela de administrador ----------------------------------------------------------------------

    public function test_a_tela_de_avisos_e_so_do_administrador_e_so_mostra_numeros(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $querSemAparelho = User::factory()->create(['notify_push_enabled' => true, 'email' => 'segredo@exemplo.test']);
        $comAparelho = User::factory()->create(['notify_push_enabled' => true]);
        $comAparelho->updatePushSubscription('https://web.push.apple.com/QWxndW1lc2VncmVkbw', 'chave', 'token');
        PushDelivery::create(['user_id' => $comAparelho->id, 'kind' => 'FixedBillDueSoon', 'status' => 'sent']);
        PushDelivery::create(['user_id' => $comAparelho->id, 'kind' => 'FixedBillDueSoon', 'status' => 'expired', 'http_status' => 410]);

        $this->actingAs($querSemAparelho)->get(route('admin.push'))->assertForbidden();

        $html = $this->actingAs($admin)->get(route('admin.push'))->assertOk()->assertSee('Apple (iPhone e Safari)')->assertSee('Fixed Bill Due Soon')->assertSee('o aparelho não existe mais')->getContent();

        $this->assertStringNotContainsString('QWxndW1lc2VncmVkbw', $html, 'o endereço do aparelho não aparece');
        $this->assertStringNotContainsString('segredo@exemplo.test', $html, 'nenhum e-mail aparece');
        $this->assertMatchesRegularExpression('/Querem push.*?>2<.*?Com aparelho.*?>1<.*?Querem, sem aparelho.*?>1</s', preg_replace('/\s+/', ' ', $html));
        $this->actingAs($admin)->get(route('admin.users'))->assertSee('Avisos');
    }

    // --- apoio --------------------------------------------------------------------------------------

    /** Troca o servidor de push por um que responde sempre com este código (201 chegou, 410 o aparelho não existe mais). */
    private function servidorDePush(int $codigo): void
    {
        $cliente = new class($codigo) extends WebPush
        {
            /** @var list<string> */
            private array $enderecos = [];

            public function __construct(private readonly int $codigo) {}

            public function queueNotification(SubscriptionInterface $subscription, ?string $payload = null, array $options = [], array $auth = []): void
            {
                $this->enderecos[] = $subscription->getEndpoint();
            }

            public function flush(?int $batchSize = null): \Generator
            {
                foreach ($this->enderecos as $endereco) {
                    yield new MessageSentReport(new PsrRequest('POST', $endereco), new PsrResponse($this->codigo), $this->codigo < 300, (string) $this->codigo);
                }

                $this->enderecos = [];
            }
        };

        $this->app->bind(WebPushChannel::class, fn () => new WebPushChannel($cliente, new ReportHandler($this->app->make(Dispatcher::class))));
        // O Laravel guarda o canal já criado: sem isto o segundo servidor de mentira não entra.
        $this->app->make(\Illuminate\Notifications\ChannelManager::class)->forgetDrivers();
    }
}
