<?php

namespace App\Services;

use App\Enums\ConsultantClientStatus;
use App\Enums\InviteStatus;
use App\Enums\MemberRole;
use App\Enums\ProfileType;
use App\Enums\UserRole;
use App\Models\ConsultantClient;
use App\Models\ConsultantInvite;
use App\Models\FinancialProfile;
use App\Models\PartnerInvite;
use App\Models\ProfileMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transforma um convite aceito em cliente operante.
 *
 * São até cinco inserções que precisam acontecer juntas ou não acontecer:
 * usuário, perfil, membro titular, vínculo com o consultor (pulado quando o
 * convite não tem consultor — ver ConsultantInvite::issue()) e baixa do
 * convite. Um cliente com perfil mas sem membro titular é um estado
 * quebrado difícil de diagnosticar depois — daí a transação.
 */
class ClientOnboardingService
{
    /**
     * @param  string  $password  Senha em claro; o cast `hashed` do model cuida do resto.
     *
     * @throws ValidationException  quando o e-mail já pertence a uma conta que não é de cliente.
     */
    public function acceptInvite(ConsultantInvite $invite, string $password): User
    {
        return DB::transaction(function () use ($invite, $password): User {
            // A conta pode já existir sem ter passado por convite nenhum —
            // ex.: importação em lote (planilha de seguros), que cria
            // usuário direto com senha aleatória desconhecida, sem enviar
            // e-mail, pra vincular a apólice logo. O convite aqui é só o
            // jeito de finalmente dar acesso: define a senha de verdade
            // na conta que já existe, sem duplicar usuário/perfil/vínculo
            // (que já existem certos). Sem este desvio, User::create()
            // abaixo bateria no e-mail único e devolveria erro 500 pra
            // quem só está tentando ativar a própria conta.
            $existente = User::where('email', $invite->client_email)->first();

            if ($existente !== null) {
                if (! $existente->isClient()) {
                    throw ValidationException::withMessages([
                        'password' => 'Esse e-mail já pertence a uma conta que não é de cliente — fale com o consultor.',
                    ]);
                }

                // Conta que a pessoa já ativou NUNCA tem a senha trocada por convite: quem tem o link (inclusive o consultor que o emitiu) tomaria a conta.
                // Só a conta criada por profissional, com senha aleatória que ninguém conhece, pode ser ativada por aqui.
                if (! $existente->password_pending) {
                    throw ValidationException::withMessages([
                        'password' => 'Esse e-mail já tem uma conta ativa. Entre com a sua senha: o vínculo com o consultor é pedido por lá.',
                    ]);
                }

                $existente->forceFill(['password' => $password, 'password_pending' => false, 'email_verified_at' => $existente->email_verified_at ?? now()])->save();

                $invite->update([
                    'status' => InviteStatus::Accepted,
                    'accepted_at' => now(),
                ]);

                return $existente;
            }

            $user = User::create([
                'name' => $invite->client_name,
                'email' => $invite->client_email,
                'password' => $password,
                'role' => UserRole::Client,
                'is_active' => true,
            ]);

            $user->forceFill(['email_verified_at' => now()])->save();

            // O nome do perfil é sempre o que o consultor escreveu ao
            // convidar — "Marcelo Müller" vira o perfil "Marcelo Müller",
            // "Marcelo e Helen" vira "Marcelo e Helen". Não é mais algo
            // que o cliente escolhe na tela de aceite.
            $profile = FinancialProfile::create([
                'owner_user_id' => $user->id,
                'profile_name' => $invite->client_name,
                'profile_type' => ProfileType::Single,
                'base_currency' => 'BRL',
                'reference_month' => 1,
            ]);

            ProfileMember::create([
                'profile_id' => $profile->id,
                'user_id' => $user->id,
                'name' => $invite->client_name,
                'role' => MemberRole::Primary,
                'is_active' => true,
            ]);

            // Convite emitido pelo painel admin (ver ClientInviteService::
            // sendStandalone()) não tem consultor — a conta fica
            // deliberadamente sem vínculo nenhum, ninguém além do próprio
            // dono enxerga os dados dela.
            if ($invite->consultant_id !== null) {
                ConsultantClient::create([
                    'consultant_id' => $invite->consultant_id,
                    'client_id' => $user->id,
                    'status' => ConsultantClientStatus::Active,
                    'invited_at' => $invite->created_at,
                    'accepted_at' => now(),
                ]);
            }

            $invite->update([
                'status' => InviteStatus::Accepted,
                'accepted_at' => now(),
            ]);

            return $user;
        });
    }

    /**
     * Cadastra um cliente DIRETO, a pedido do consultor, sem convite: conta com senha aleatória que ninguém conhece, perfil, titular
     * e vínculo ativo com o consultor. Não manda e-mail nenhum e NÃO marca o e-mail como verificado (ninguém o confirmou): a pessoa
     * entra depois pelo "esqueci a senha", e a verificação do e-mail acontece nessa hora. Serve às cargas em lote (planilha da
     * corretora, apólices), em que o dado precisa existir antes de o cliente ganhar acesso.
     *
     * Quem chama confere antes que o e-mail não tem conta (aqui ele já existiria = erro de e-mail único) e que o consultor tem vaga.
     */
    public function createManagedClient(User $consultor, string $name, string $email): User
    {
        return DB::transaction(function () use ($consultor, $name, $email): User {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Str::random(40),
                'role' => UserRole::Client,
                'is_active' => true,
            ]);

            // Senha aleatória que ninguém conhece: a pessoa define a dela pelo convite de acesso (única hora em que o convite troca senha).
            $user->forceFill(['password_pending' => true])->save();

            $perfil = FinancialProfile::create([
                'owner_user_id' => $user->id,
                'profile_name' => $name,
                'profile_type' => ProfileType::Single,
                'base_currency' => 'BRL',
                'reference_month' => 1,
            ]);

            ProfileMember::create([
                'profile_id' => $perfil->id,
                'user_id' => $user->id,
                'name' => $name,
                'role' => MemberRole::Primary,
                'is_active' => true,
            ]);

            ConsultantClient::create([
                'consultant_id' => $consultor->id,
                'client_id' => $user->id,
                'status' => ConsultantClientStatus::Active,
                'invited_at' => now(),
                'accepted_at' => now(),
            ]);

            return $user;
        });
    }

    /**
     * Cadastra um CASAL direto, a pedido do consultor: um perfil compartilhado e um login para cada pessoa, os dois com senha aleatória
     * que ninguém conhece (`password_pending`), e-mail NÃO verificado e nenhum e-mail enviado. Cada um entra depois pelo "esqueci a
     * senha" ou pelo convite de acesso. O vínculo com o consultor é do titular (primeira pessoa), como em todo casal.
     *
     * Cada item de `$pessoas`: name, email e, opcionais, cpf, birthdate (Y-m-d) e phone. Quem chama confere antes que nenhum e-mail tem conta.
     *
     * @param  array{0: array<string, ?string>, 1: array<string, ?string>}  $pessoas
     * @return array{perfil: FinancialProfile, titular: User, conjuge: User}
     */
    public function createManagedCouple(User $consultor, string $profileName, array $pessoas): array
    {
        return DB::transaction(function () use ($consultor, $profileName, $pessoas): array {
            [$primeira, $segunda] = $pessoas;

            $titular = $this->createManagedClient($consultor, $primeira['name'], $primeira['email']);
            $perfil = FinancialProfile::query()->where('owner_user_id', $titular->id)->firstOrFail();
            $perfil->update(['profile_name' => $profileName, 'profile_type' => ProfileType::Couple]);

            $conjuge = User::create([
                'name' => $segunda['name'],
                'email' => $segunda['email'],
                'password' => Str::random(40),
                'role' => UserRole::Client,
                'is_active' => true,
            ]);
            $conjuge->forceFill(['password_pending' => true])->save();

            ProfileMember::create([
                'profile_id' => $perfil->id,
                'user_id' => $conjuge->id,
                'name' => $segunda['name'],
                'role' => MemberRole::Secondary,
                'is_active' => true,
            ]);

            foreach ([[$titular, $primeira], [$conjuge, $segunda]] as [$usuario, $dados]) {
                $usuario->forceFill(array_filter([
                    'cpf_cnpj' => $dados['cpf'] ?? null,
                    'birthdate' => $dados['birthdate'] ?? null,
                    'phone' => $dados['phone'] ?? null,
                ]))->save();

                if (! empty($dados['birthdate'])) {
                    ProfileMember::query()
                        ->where('profile_id', $perfil->id)
                        ->where('user_id', $usuario->id)
                        ->update(['birthdate' => $dados['birthdate']]);
                }
            }

            return ['perfil' => $perfil, 'titular' => $titular, 'conjuge' => $conjuge];
        });
    }

    /**
     * Acrescenta o cônjuge a um perfil, promovendo-o a `couple`.
     *
     * Casal ganha privacidade granular (`is_private` por lançamento) quando
     * cada membro loga — mas login não é obrigatório: ver
     * addPartnerWithoutLogin() pra quem não quer conta nenhuma.
     *
     * Se já existe um cônjuge SEM login (cadastrado antes via
     * addPartnerWithoutLogin(), ou importado de planilha — ver o card
     * "convite pendente" na Carteira do consultor), o login novo entra
     * NESSE `ProfileMember` já existente em vez de criar outro — senão a
     * pessoa vira dois membros diferentes do mesmo casal, e tudo que já
     * tem o `member_id` antigo (conta, gasto, investimento) fica órfão do
     * login novo. Ver PartnerInviteService::send(), que permite reenviar
     * convite exatamente nesse caso.
     */
    public function addPartner(FinancialProfile $profile, string $name, string $email, string $password): User
    {
        return DB::transaction(function () use ($profile, $name, $email, $password): User {
            $partner = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'role' => UserRole::Client,
                'is_active' => true,
            ]);

            $partner->forceFill(['email_verified_at' => now()])->save();

            $profile->update(['profile_type' => ProfileType::Couple]);

            $membroSemLogin = ProfileMember::query()
                ->where('profile_id', $profile->id)
                ->where('role', MemberRole::Secondary)
                ->whereNull('user_id')
                ->first();

            if ($membroSemLogin !== null) {
                $membroSemLogin->update(['user_id' => $partner->id, 'name' => $name]);
            } else {
                ProfileMember::create([
                    'profile_id' => $profile->id,
                    'user_id' => $partner->id,
                    'name' => $name,
                    'role' => MemberRole::Secondary,
                    'is_active' => true,
                ]);
            }

            return $partner;
        });
    }

    /**
     * Acrescenta o cônjuge sem criar login nenhum — caso do casal em que
     * um dos dois não quer (ou não vai) acessar a plataforma. Conta
     * bancária, gasto e investimento em nome dele(a) funcionam normal
     * (tudo é vinculado por `member_id`, não por usuário); a única
     * consequência real é que nada dele(a) pode ser marcado como privado —
     * sem login, ninguém (nem ele(a)) veria esse dado, então
     * `MemberPrivacyScope` simplesmente esconde de todo mundo menos do
     * consultor. Ver `PartnerInviteService::alreadyHasPartner()`: verifica
     * por `role === Secondary`, não por `user_id`, então já bloqueia um
     * convite por e-mail depois deste cadastro sozinho.
     */
    public function addPartnerWithoutLogin(FinancialProfile $profile, string $name): ProfileMember
    {
        return DB::transaction(function () use ($profile, $name): ProfileMember {
            $profile->update(['profile_type' => ProfileType::Couple]);

            return ProfileMember::create([
                'profile_id' => $profile->id,
                'user_id' => null,
                'name' => $name,
                'role' => MemberRole::Secondary,
                'is_active' => true,
            ]);
        });
    }

    /**
     * Aceite do convite de cônjuge (PartnerInvite) — chama addPartner() e
     * baixa o convite na mesma transação, mesmo raciocínio de
     * acceptInvite() com o convite de cliente.
     */
    public function acceptPartnerInvite(PartnerInvite $invite, string $password): User
    {
        return DB::transaction(function () use ($invite, $password): User {
            $partner = $this->addPartner($invite->profile, $invite->partner_name, $invite->partner_email, $password);

            $invite->update([
                'status' => InviteStatus::Accepted,
                'accepted_at' => now(),
            ]);

            return $partner;
        });
    }
}
