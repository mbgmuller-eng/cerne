<?php

namespace App\Console\Commands;

use App\Casts\Sensitive;
use App\Casts\SensitiveNotificationData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Cifra o que ainda está em texto puro nos campos sensíveis (CPF/CNPJ e dado de saúde). Idempotente: o que já está cifrado fica como está,
 * então pode rodar de novo sem problema (e é o que se faz depois de importar dado antigo). Escreve direto na tabela, sem passar pelo model:
 * não gera registro de auditoria nem mexe em `updated_at`.
 */
class EncryptSensitiveData extends Command
{
    protected $signature = 'cerne:encrypt-sensitive {--dry-run : Só conta o que seria cifrado}';

    protected $description = 'Cifra CPF/CNPJ e dados de saúde que ainda estão em texto puro';

    /** @var array<string, list<string>> */
    public const COLUMNS = [
        'users' => ['cpf_cnpj', 'phone'],
        'billing_details' => ['document'],
        'health_allergies' => ['description'],
        'health_conditions' => ['description'],
        'health_medications' => ['name', 'dose', 'schedule', 'reason', 'prescriber'],
        'health_appointments' => ['title', 'professional_name', 'specialty', 'notes', 'location', 'address', 'phone', 'booked_by_name', 'booked_with_name'],
        'health_medication_changes' => ['old_value', 'new_value', 'note'],
        // Check-ups, acompanhamentos e programa de atividades (já nascem cifrados).
        'health_routines' => ['name'],
        'health_followups' => ['title', 'guided_by', 'avoid'],
        'health_followup_notes' => ['text'],
        'health_exam_requests' => ['title', 'requested_by', 'notes'],
        'health_exam_items' => ['name', 'detail'],
        'health_exam_reports' => ['lab', 'doctor', 'exam_name', 'conclusion', 'highlight'],
        'health_exam_values' => ['name', 'value', 'unit', 'reference'],
        'health_exam_readings' => ['original_filename', 'summary'],
        'health_professionals' => ['name', 'specialty', 'registry', 'place', 'address', 'phone', 'notes'],
        'health_activities' => ['name'],
        'health_activity_exercises' => ['name', 'dose', 'note'],
        'health_activity_sessions' => ['note'],
        'activity_profiles' => ['goals', 'weight_goal', 'weight_goal_start', 'avoided_exercises'],
        'activity_wishes' => ['custom_name', 'reason', 'history', 'cleared_by'],
        'activity_readiness' => ['answers', 'cleared_by'],
        'health_measurements' => ['weight_kg', 'height_cm', 'waist_cm'],
        'activity_commitments' => ['custom_name'],
        'activity_records' => ['custom_name', 'note'],
        'physical_limitations' => ['region', 'avoid', 'guidance', 'professional', 'answers'],

        // Segunda leva (revisão de segurança 2026-11): telefone, conta bancária, notas, textos do acompanhamento e as listas lidas por IA
        // (JSON guardado como texto cifrado, ver SensitiveArray). Mantenha igual a database/migrations/*widen_more_sensitive_columns*.
        'health_care_items' => ['name', 'device_name', 'notes'],
        'bank_accounts' => ['agency', 'account_number', 'notes'],
        'debts' => ['creditor_document', 'notes'],
        'insurance_policies' => ['insured_person_name', 'notes'],
        'engagement_notes' => ['body'],
        'engagement_meetings' => ['location', 'agenda', 'prep_notes', 'summary'],
        'engagement_tasks' => ['description'],
        'engagement_requests' => ['body'],
        'engagement_request_comments' => ['body'],
        'consultant_clients' => ['notes'],
        'leads' => ['phone', 'notes'],
        'document_uploads' => ['extraction_summary'],
        'debt_simulations' => ['proposals'],
        'goal_contributions' => ['note'],
        'lead_attachments' => ['extraction_summary'],
    ];

    /** Quantas linhas ainda têm algum campo sensível em texto puro (o cerne:check avisa enquanto for maior que zero). */
    public static function plaintextRows(): int
    {
        $total = 0;

        foreach (self::COLUMNS as $tabela => $colunas) {
            DB::table($tabela)->orderBy('id')->chunkById(500, function ($linhas) use ($colunas, &$total): void {
                foreach ($linhas as $linha) {
                    foreach ($colunas as $coluna) {
                        if (! Sensitive::isEncrypted($linha->{$coluna})) {
                            $total++;

                            break;
                        }
                    }
                }
            });
        }

        // Textos das notificações do sino (título, mensagem, nome da pessoa): cifrados campo a campo, ver SensitiveNotificationData.
        DB::table('notifications')->orderBy('id')->chunkById(500, function ($linhas) use (&$total): void {
            foreach ($linhas as $linha) {
                if (SensitiveNotificationData::rowHasPlaintext((string) $linha->data)) {
                    $total++;
                }
            }
        });

        return $total;
    }

    public function handle(): int
    {
        $simular = (bool) $this->option('dry-run');
        $total = 0;

        foreach (self::COLUMNS as $tabela => $colunas) {
            $feitos = 0;

            DB::table($tabela)->orderBy('id')->chunkById(200, function ($linhas) use ($tabela, $colunas, $simular, &$feitos): void {
                foreach ($linhas as $linha) {
                    $novos = [];

                    foreach ($colunas as $coluna) {
                        $valor = $linha->{$coluna};

                        if (! Sensitive::isEncrypted($valor)) {
                            $novos[$coluna] = Crypt::encryptString((string) $valor);
                        }
                    }

                    if ($novos !== []) {
                        $feitos++;

                        if (! $simular) {
                            DB::table($tabela)->where('id', $linha->id)->update($novos);
                        }
                    }
                }
            });

            $this->line("  {$tabela}: {$feitos} ".($simular ? 'a cifrar' : 'cifrados'));
            $total += $feitos;
        }

        $notificacoes = 0;

        DB::table('notifications')->orderBy('id')->chunkById(200, function ($linhas) use ($simular, &$notificacoes): void {
            foreach ($linhas as $linha) {
                if (! SensitiveNotificationData::rowHasPlaintext((string) $linha->data)) {
                    continue;
                }

                $notificacoes++;

                if (! $simular) {
                    $dados = SensitiveNotificationData::encryptFields((array) json_decode((string) $linha->data, true));
                    DB::table('notifications')->where('id', $linha->id)->update(['data' => json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
        });

        $this->line("  notifications: {$notificacoes} ".($simular ? 'a cifrar' : 'cifradas'));
        $total += $notificacoes;

        $this->components->info(($simular ? '[SIMULAÇÃO] ' : '')."Linhas com campo sensível em texto puro: {$total}.");

        return self::SUCCESS;
    }
}
