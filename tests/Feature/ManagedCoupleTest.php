<?php

namespace Tests\Feature;

use App\Enums\ConsultantClientStatus;
use App\Enums\MemberRole;
use App\Enums\ProfileType;
use App\Models\ConsultantClient;
use App\Models\FinancialProfile;
use App\Models\InsurancePolicy;
use App\Models\ProfileMember;
use App\Models\User;
use App\Services\PolicyCertificateImporter;
use App\Support\ProfileContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Casal cadastrado direto pelo consultor (cerne:create-managed-couple): um perfil compartilhado, um login por pessoa
 * e NENHUM e-mail de acesso. As apólices de cada um entram depois, pela carga de sempre.
 */
class ManagedCoupleTest extends TestCase
{
    use RefreshDatabase;

    private string $arquivoJson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arquivoJson = sys_get_temp_dir().'/cerne-casal-'.uniqid().'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->arquivoJson);
        parent::tearDown();
    }

    private function arquivoDoCasal(array $sobre = []): string
    {
        file_put_contents($this->arquivoJson, json_encode($sobre + [
            'profile_name' => 'Carlos e Helena',
            'people' => [
                ['name' => 'Carlos Souza', 'email' => 'carlos@example.test', 'cpf' => '111.444.777-35', 'birthdate' => '26/01/1975', 'phone' => '(11) 90000-0001'],
                ['name' => 'Helena Souza', 'email' => 'helena@example.test', 'cpf' => '529.982.247-25', 'birthdate' => '04/01/1977', 'phone' => '(11) 90000-0002'],
            ],
        ]));

        return $this->arquivoJson;
    }

    public function test_a_simulacao_nao_grava_nada(): void
    {
        $consultor = User::factory()->consultant()->create();

        $this->artisan('cerne:create-managed-couple', ['json' => $this->arquivoDoCasal(), '--consultant' => $consultor->email])->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'carlos@example.test']);
        $this->assertSame(0, FinancialProfile::withoutGlobalScopes()->count());
    }

    public function test_cria_o_casal_com_um_login_por_pessoa_e_sem_enviar_e_mail(): void
    {
        Mail::fake();
        Notification::fake();
        $consultor = User::factory()->consultant()->create();

        $this->artisan('cerne:create-managed-couple', ['json' => $this->arquivoDoCasal(), '--consultant' => $consultor->email, '--apply' => true])->assertSuccessful();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();

        $titular = User::where('email', 'carlos@example.test')->firstOrFail();
        $conjuge = User::where('email', 'helena@example.test')->firstOrFail();

        foreach ([$titular, $conjuge] as $usuario) {
            $this->assertTrue((bool) $usuario->password_pending, 'a senha é aleatória e a pessoa define a dela depois');
            $this->assertNull($usuario->email_verified_at);
            $this->assertTrue($usuario->isClient());
        }
        $this->assertSame('111.444.777-35', $titular->cpf_cnpj);
        $this->assertSame('1977-01-04', $conjuge->birthdate->toDateString());

        $perfil = FinancialProfile::query()->where('owner_user_id', $titular->id)->firstOrFail();
        $this->assertSame(ProfileType::Couple, $perfil->profile_type);
        $this->assertSame('Carlos e Helena', $perfil->profile_name);
        $this->assertSame(1, FinancialProfile::withoutGlobalScopes()->count(), 'um perfil só, dos dois');

        $membros = ProfileMember::query()->where('profile_id', $perfil->id)->get();
        $this->assertCount(2, $membros);
        $this->assertSame($titular->id, $membros->firstWhere('role', MemberRole::Primary)->user_id);
        $this->assertSame($conjuge->id, $membros->firstWhere('role', MemberRole::Secondary)->user_id);
        $this->assertSame('1975-01-26', $membros->firstWhere('role', MemberRole::Primary)->birthdate->toDateString());

        // Só o titular é cliente do consultor, como em todo casal.
        $this->assertSame(1, ConsultantClient::where('consultant_id', $consultor->id)->count());
        $this->assertSame(ConsultantClientStatus::Active, ConsultantClient::where('client_id', $titular->id)->firstOrFail()->status);
    }

    public function test_recusa_e_mail_que_ja_tem_conta_sem_gravar_nada(): void
    {
        $consultor = User::factory()->consultant()->create();
        User::factory()->create(['email' => 'helena@example.test']);

        $this->artisan('cerne:create-managed-couple', ['json' => $this->arquivoDoCasal(), '--consultant' => $consultor->email, '--apply' => true])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'carlos@example.test']);
    }

    public function test_as_apolices_do_casal_entram_cada_uma_na_pessoa_certa(): void
    {
        Storage::fake(config('cerne.document_vault.disk'));
        $consultor = User::factory()->consultant()->create();
        $this->artisan('cerne:create-managed-couple', ['json' => $this->arquivoDoCasal(), '--consultant' => $consultor->email, '--apply' => true])->assertSuccessful();

        $pasta = sys_get_temp_dir().'/cerne-casal-pdf-'.uniqid();
        mkdir($pasta);
        file_put_contents($pasta.'/a.pdf', '%PDF-1.4 teste');
        file_put_contents($pasta.'/b.pdf', '%PDF-1.4 teste');

        $base = [
            'produto' => 'NOVO ESSENCIAL', 'emissao' => '17/12/2026', 'periodicidade' => 'MENSAL', 'forma_pagamento' => 'Cartão de crédito',
            'indice' => 'IPCA-2', 'vigencia_apolice' => '11/12/2026', 'informacoes_vigentes' => '11/12/2026',
        ];
        $certificados = [
            $base + ['arquivo' => 'a.pdf', 'nome' => 'Helena Prado Souza', 'cpf' => '529.982.247-25', 'nascimento' => '04/01/1977', 'certificado' => '200000000001', 'apolice' => '90.000.001', 'premio_total' => '154.48',
                'coberturas' => [['name' => 'Morte Qualquer Causa', 'titular' => '100000.00']],
                'beneficiarios' => [['name' => 'CARLOS ALBERTO SOUZA', 'percentage' => '100', 'relationship' => 'Esposo']]],
            $base + ['arquivo' => 'b.pdf', 'nome' => 'Carlos Alberto Souza', 'cpf' => '111.444.777-35', 'nascimento' => '26/01/1975', 'certificado' => '200000000002', 'apolice' => '90.000.002', 'premio_total' => '365.38',
                'coberturas' => [['name' => 'Morte Qualquer Causa', 'titular' => '100000.00']],
                'beneficiarios' => []],
        ];

        $linhas = app(PolicyCertificateImporter::class)->run($consultor, $certificados, $pasta, true);

        $this->assertSame(['ok', 'ok'], array_column($linhas, 'status'));

        $perfil = FinancialProfile::firstOrFail();
        $membroDe = fn (string $email) => ProfileMember::query()->where('profile_id', $perfil->id)->where('user_id', User::where('email', $email)->value('id'))->firstOrFail();
        $helena = $membroDe('helena@example.test');
        $dil = $membroDe('carlos@example.test');

        app(ProfileContext::class)->set($perfil, null, true);
        $this->assertSame($helena->id, InsurancePolicy::where('policy_number', '90.000.001')->firstOrFail()->member_id);
        $this->assertSame($dil->id, InsurancePolicy::where('policy_number', '90.000.002')->firstOrFail()->member_id);
        $this->assertSame('Esposo', InsurancePolicy::where('policy_number', '90.000.001')->firstOrFail()->beneficiaries[0]['relationship']);

        array_map('unlink', glob($pasta.'/*'));
        rmdir($pasta);
    }
}
