<?php

namespace Tests\Feature;

use App\Models\CommissionRule;
use App\Models\FinancialProfile;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A Icatu é só "Icatu" em tudo (decisão do dono em 2026-12-17): o nome oficial, as grafias reconhecidas e a migração
 * que ajusta o que já estava gravado.
 */
class IcatuStandardNameTest extends TestCase
{
    use RefreshDatabase;

    private function migracao(): object
    {
        return require base_path('database/migrations/2026_12_24_100000_standardize_icatu_name.php');
    }

    public function test_toda_grafia_conhecida_volta_ao_nome_oficial_icatu(): void
    {
        $canonico = Insurer::canonicalizer();

        foreach (['ICATU', 'Icatu', 'Icatu Seguros', 'icatu seguros', 'ICATU Seguros S/A', 'Icatu Novo Essencial', ' icatu '] as $grafia) {
            self::assertSame('Icatu', $canonico($grafia), $grafia);
        }
    }

    public function test_a_cor_de_marca_vale_para_o_novo_nome(): void
    {
        self::assertNotNull(Insurer::colorFor('Icatu'));
        self::assertSame(Insurer::colorFor('Icatu'), Insurer::colorFor('Icatu Seguros'));
    }

    public function test_a_migracao_padroniza_cadastro_apolices_cotacoes_e_regras(): void
    {
        $perfil = FinancialProfile::factory()->create();
        $grafias = ['Icatu Seguros', 'ICATU', 'Icatu Novo Essencial', 'Icatu Seguros S/A', 'Icatu'];
        foreach ($grafias as $i => $grafia) {
            InsurancePolicy::factory()->for($perfil, 'profile')->create(['insurer_name' => $grafia, 'policy_number' => 'N'.$i]);
        }
        $outra = InsurancePolicy::factory()->for($perfil, 'profile')->create(['insurer_name' => 'Azos', 'policy_number' => 'AZ1']);

        $profissional = User::factory()->create();
        CommissionRule::query()->create([
            'professional_id' => $profissional->id, 'kind' => 'insurance', 'counterparty' => 'Icatu Seguros',
            'counterparty_key' => 'icatu seguros', 'type_key' => '*', 'first_year_percent' => '30.000', 'payout_delay_days' => 0, 'is_active' => true,
        ]);

        $this->migracao()->up();

        self::assertSame(
            ['Icatu'],
            InsurancePolicy::withoutProfileScope()->whereIn('policy_number', ['N0', 'N1', 'N2', 'N3', 'N4'])->pluck('insurer_name')->unique()->values()->all(),
        );
        self::assertSame('Azos', $outra->fresh()->insurer_name, 'outra seguradora não é tocada');
        self::assertSame(1, Insurer::query()->whereNull('profile_id')->where('name', 'Icatu')->count());
        self::assertSame(0, Insurer::query()->whereNull('profile_id')->where('name', 'Icatu Seguros')->count());

        $regra = CommissionRule::query()->where('professional_id', $profissional->id)->sole();
        self::assertSame('Icatu', $regra->counterparty);
        self::assertSame('icatu', $regra->counterparty_key);
        self::assertSame('30.000', $regra->first_year_percent);
    }

    public function test_a_migracao_nao_quebra_se_a_regra_de_comissao_nova_ja_existe(): void
    {
        $profissional = User::factory()->create();
        $base = ['professional_id' => $profissional->id, 'kind' => 'insurance', 'type_key' => '*', 'payout_delay_days' => 0, 'is_active' => true];
        CommissionRule::query()->create($base + ['counterparty' => 'Icatu', 'counterparty_key' => 'icatu', 'first_year_percent' => '25.000']);
        CommissionRule::query()->create($base + ['counterparty' => 'Icatu Seguros', 'counterparty_key' => 'icatu seguros', 'first_year_percent' => '30.000']);

        $this->migracao()->up();

        self::assertSame(2, DB::table('commission_rules')->where('professional_id', $profissional->id)->count());
        self::assertSame('25.000', CommissionRule::query()->where('professional_id', $profissional->id)->where('counterparty_key', 'icatu')->sole()->first_year_percent);
    }
}
