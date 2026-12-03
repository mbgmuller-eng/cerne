<?php

namespace Tests\Feature;

use App\Enums\MemberRole;
use App\Livewire\Profile\MyAccount;
use App\Models\FinancialProfile;
use App\Models\ProfileMember;
use App\Models\User;
use App\Support\ProfileContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_desligar_email_persiste_na_hora(): void
    {
        [$perfil, $titular] = $this->criarPerfil();

        Livewire::test(MyAccount::class)
            ->assertSet('notifyEmail', true)
            ->set('notifyEmail', false);

        self::assertFalse($titular->fresh()->notify_email_enabled);
    }

    /**
     * O interruptor de push saiu de Minha conta: o estado é o do aparelho de verdade (resources/js/push.js), escrito na tela. A flag só liga
     * quando o navegador confirma a inscrição (PushSubscriptionController::store) e desliga com o último aparelho (::destroy).
     */
    public function test_minha_conta_mostra_o_estado_do_aparelho_e_nao_tem_interruptor_de_push(): void
    {
        [$perfil, $titular] = $this->criarPerfil();
        $titular->updatePushSubscription('https://fcm.googleapis.com/fcm/send/aparelho-um', 'chave', 'token');

        $html = Livewire::test(MyAccount::class)->assertSee('Avisos neste aparelho (push)')->assertSee('Enviar um aviso de teste')->html();

        self::assertStringNotContainsString('wire:model.live="notifyPush"', $html);
        self::assertStringContainsString('Aparelhos da conta recebendo: <span data-push-aparelhos>1</span>', $html);
    }

    public function test_desativar_um_aparelho_so_apaga_o_dele_e_a_flag_acompanha_o_ultimo(): void
    {
        [$perfil, $titular] = $this->criarPerfil();
        $titular->updatePushSubscription('https://fcm.googleapis.com/fcm/send/aparelho-um', 'chave', 'token');
        $titular->updatePushSubscription('https://fcm.googleapis.com/fcm/send/aparelho-dois', 'chave', 'token');
        $titular->update(['notify_push_enabled' => true]);

        $this->deleteJson(route('push.unsubscribe'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/aparelho-um'])->assertOk()->assertExactJson(['wanted' => true]);
        self::assertSame(1, $titular->pushSubscriptions()->count());
        self::assertTrue($titular->fresh()->notify_push_enabled, 'ainda sobra um aparelho');

        $this->deleteJson(route('push.unsubscribe'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/aparelho-dois'])->assertOk()->assertExactJson(['wanted' => false]);
        self::assertSame(0, $titular->pushSubscriptions()->count());
        self::assertFalse($titular->fresh()->notify_push_enabled);
    }

    public function test_desativar_nao_apaga_aparelho_de_outra_conta_nem_vale_no_entrar_como(): void
    {
        [$perfil, $titular] = $this->criarPerfil();
        $outra = User::factory()->create();
        $outra->updatePushSubscription('https://fcm.googleapis.com/fcm/send/da-outra', 'chave', 'token');

        $this->deleteJson(route('push.unsubscribe'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/da-outra'])->assertOk();
        self::assertSame(1, $outra->pushSubscriptions()->count());

        $this->deleteJson(route('push.unsubscribe'), [])->assertInvalid(['endpoint']);

        // Por último: a sessão de "Entrar como" fica valendo nas chamadas seguintes do mesmo teste.
        $this->withSession(['impersonator_id' => 'qualquer'])->deleteJson(route('push.unsubscribe'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/da-outra'])->assertForbidden();
        self::assertSame(1, $outra->pushSubscriptions()->count());
    }
    public function test_inscricao_de_push_liga_a_flag_e_grava_a_inscricao(): void
    {
        [$perfil, $titular] = $this->criarPerfil();
        $this->actingAs($titular);

        $resposta = $this->postJson('/preferencias/push', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
            'keys' => ['p256dh' => 'chave-p256dh', 'auth' => 'chave-auth'],
        ]);

        $resposta->assertOk();
        self::assertTrue($titular->fresh()->notify_push_enabled);
        self::assertDatabaseHas('push_subscriptions', [
            'subscribable_id' => $titular->id,
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
        ]);
    }

    /** @return array{0: FinancialProfile, 1: User} */
    private function criarPerfil(): array
    {
        $titular = User::factory()->create();
        $perfil = FinancialProfile::factory()->create(['owner_user_id' => $titular->id]);
        $membro = ProfileMember::factory()->create(['profile_id' => $perfil->id, 'user_id' => $titular->id, 'role' => MemberRole::Primary]);
        $this->actingAs($titular);
        app(ProfileContext::class)->set($perfil, $membro);

        return [$perfil, $titular];
    }
}
