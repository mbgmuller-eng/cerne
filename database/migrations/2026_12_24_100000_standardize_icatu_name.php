<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A Icatu passa a ser só "Icatu" em tudo (decisão do dono em 2026-12-17): "Icatu Seguros", "ICATU", "Icatu novo essencial"
 * e as grafias com S/A viram o mesmo nome, no cadastro oficial de seguradoras, nas apólices, nas cotações de lead e
 * nas regras de comissão. Só troca o texto do nome: valores, datas, números de apólice e o resto ficam como estão.
 *
 * Sem volta automática: o nome antigo de cada linha não é guardado (a grafia era só uma questão de digitação).
 */
return new class extends Migration
{
    /** Mesmas grafias de App\Models\Insurer::ALIASES para a Icatu, mais o nome oficial novo (cópia: migration não depende do model). */
    private const GRAFIAS = [
        'icatu', 'icatu seguros', 'icatu seguro', 'icatu seguros s/a', 'icatu seguros s.a.', 'icatu seguros s.a',
        'icatu seguros sa', 'icatu novo essencial',
    ];

    private const NOME = 'Icatu';

    public function up(): void
    {
        $lista = "'".implode("','", self::GRAFIAS)."'";

        // Cadastro oficial: o que já existe como oficial vira "Icatu"; sugestões de cliente com a mesma grafia saem (duplicariam o oficial).
        $oficiais = DB::table('insurers')->whereNull('profile_id')->whereRaw("LOWER(TRIM(name)) IN ($lista)")->orderBy('created_at')->get();
        if ($oficiais->isNotEmpty()) {
            DB::table('insurers')->where('id', $oficiais->first()->id)->update(['name' => self::NOME]);
            DB::table('insurers')->whereIn('id', $oficiais->skip(1)->pluck('id')->all())->delete();
        }
        DB::table('insurers')->whereNotNull('profile_id')->whereRaw("LOWER(TRIM(name)) IN ($lista)")->delete();

        DB::table('insurance_policies')->whereRaw("LOWER(TRIM(insurer_name)) IN ($lista)")->update(['insurer_name' => self::NOME]);
        DB::table('lead_quotes')->whereRaw("LOWER(TRIM(insurer_name)) IN ($lista)")->update(['insurer_name' => self::NOME]);

        // Regras de comissão: a chave única (profissional, tipo, contraparte, tipo de seguro) não admite duas "Icatu";
        // quem já tem a regra com o nome novo mantém as duas como estão (a tela agrupa pelo nome oficial).
        foreach (DB::table('commission_rules')->whereRaw("LOWER(TRIM(counterparty)) IN ($lista)")->get() as $regra) {
            if ($regra->counterparty_key === 'icatu' && $regra->counterparty === self::NOME) {
                continue;
            }

            $conflito = DB::table('commission_rules')
                ->where('id', '!=', $regra->id)
                ->where('professional_id', $regra->professional_id)
                ->where('kind', $regra->kind)
                ->where('counterparty_key', 'icatu')
                ->where('type_key', $regra->type_key)
                ->exists();

            if (! $conflito) {
                DB::table('commission_rules')->where('id', $regra->id)->update(['counterparty' => self::NOME, 'counterparty_key' => 'icatu']);
            }
        }
    }

    public function down(): void
    {
        // Sem volta: o nome que cada linha tinha antes não foi guardado.
    }
};
