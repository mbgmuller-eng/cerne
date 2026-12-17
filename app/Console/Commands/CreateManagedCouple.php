<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClientOnboardingService;
use App\Services\ConsultantCapacityService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Cadastra um casal novo a pedido do consultor (ver ClientOnboardingService::createManagedCouple): um perfil compartilhado e um
 * login por pessoa, SEM e-mail de acesso. Serve para carregar as apólices antes de o casal ganhar acesso.
 *
 * O JSON traz `profile_name` e `people` (duas pessoas: name, email, cpf, birthdate d/m/Y, phone). Fica fora do repositório
 * porque leva CPF. Sem --apply nada é gravado: o relatório mostra o que seria criado e o que impede.
 */
class CreateManagedCouple extends Command
{
    protected $signature = 'cerne:create-managed-couple
        {json : Caminho do JSON com o casal}
        {--consultant= : E-mail do consultor dono da carteira}
        {--apply : Grava de verdade (sem isto é só simulação)}';

    protected $description = 'Cria um casal (perfil compartilhado e um login por pessoa) sem enviar e-mail de acesso';

    public function handle(ClientOnboardingService $onboarding, ConsultantCapacityService $capacidade): int
    {
        $consultor = User::query()->where('email', $this->option('consultant'))->first();
        if ($consultor === null) {
            $this->error('Consultor não encontrado: informe --consultant=email.');

            return self::FAILURE;
        }

        $dados = json_decode((string) @file_get_contents($this->argument('json')), true);
        $pessoas = is_array($dados) ? ($dados['people'] ?? null) : null;
        if (! is_array($pessoas) || count($pessoas) !== 2 || blank($dados['profile_name'] ?? null)) {
            $this->error('JSON ilegível: precisa de profile_name e de exatamente duas pessoas em people.');

            return self::FAILURE;
        }

        $pessoas = array_map(fn (array $p) => [
            'name' => trim((string) ($p['name'] ?? '')),
            'email' => mb_strtolower(trim((string) ($p['email'] ?? ''))),
            'cpf' => ($p['cpf'] ?? null) ?: null,
            'birthdate' => $this->data($p['birthdate'] ?? null),
            'phone' => ($p['phone'] ?? null) ?: null,
        ], array_values($pessoas));

        $problemas = [];
        foreach ($pessoas as $p) {
            if ($p['name'] === '' || Validator::make($p, ['email' => 'required|email'])->fails()) {
                $problemas[] = 'Nome ou e-mail inválido: '.($p['name'] ?: '(sem nome)').'.';
            } elseif (User::query()->where('email', $p['email'])->exists()) {
                $problemas[] = "O e-mail {$p['email']} já tem conta: nada foi feito.";
            }
        }
        if ($pessoas[0]['email'] === $pessoas[1]['email']) {
            $problemas[] = 'As duas pessoas têm o mesmo e-mail.';
        }
        // O titular conta como um cliente novo do consultor; o cônjuge não ocupa vaga (não é vínculo).
        if ($problemas === [] && ! $capacidade->hasRoomForNewClient($consultor)) {
            $problemas[] = 'O consultor não tem vaga para mais um cliente.';
        }

        $this->table(['Pessoa', 'E-mail', 'Papel', 'Nascimento'], [
            [$pessoas[0]['name'], $pessoas[0]['email'], 'titular (vínculo com o consultor)', $pessoas[0]['birthdate'] ?? '-'],
            [$pessoas[1]['name'], $pessoas[1]['email'], 'cônjuge (login próprio)', $pessoas[1]['birthdate'] ?? '-'],
        ]);
        $this->line('Perfil compartilhado: '.$dados['profile_name'].'. Senha aleatória, e-mail não verificado, nenhum e-mail enviado.');

        if ($problemas !== []) {
            foreach ($problemas as $problema) {
                $this->error($problema);
            }

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->line('Simulação: nada foi gravado. Rode de novo com --apply para criar.');

            return self::SUCCESS;
        }

        $onboarding->createManagedCouple($consultor, (string) $dados['profile_name'], [$pessoas[0], $pessoas[1]]);
        $this->line('Casal criado. Nenhum e-mail foi enviado.');

        return self::SUCCESS;
    }

    private function data(?string $valor): ?string
    {
        if (blank($valor)) {
            return null;
        }

        $data = CarbonImmutable::createFromFormat('!d/m/Y', $valor);

        return $data instanceof CarbonImmutable && $data->format('d/m/Y') === $valor ? $data->toDateString() : null;
    }
}
