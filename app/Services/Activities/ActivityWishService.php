<?php

namespace App\Services\Activities;

use App\Enums\ActivityType;
use App\Enums\WishIntent;
use App\Enums\WishStart;
use App\Models\ActivityWish;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;

/**
 * As atividades que a pessoa quer voltar, começar ou fazer no futuro. "Chegou a hora" é calculado a cada leitura (data, liberação informada ou
 * semanas cumpridas); colocar na semana é sempre um ato da pessoa. A corrida não é ligada por aqui: ela tem programa e travas próprias.
 */
class ActivityWishService
{
    public const MAX = 20;

    /** @return Collection<int, ActivityWish> */
    public function all(): Collection
    {
        return ActivityWish::query()->where('is_active', true)->orderBy('created_at')->get();
    }

    /** @return Collection<int, ActivityWish> as que já estão na semana */
    public function started(): Collection
    {
        return $this->all()->filter(fn (ActivityWish $w) => $w->isStarted())->values();
    }

    /**
     * @param  array{activity: string, custom_name?: ?string, intent: string, times_per_week: int, minutes: int, weekday?: ?int, start_when: string, start_on?: ?string, start_weeks?: ?int, reason?: ?string, history?: ?string}  $d
     */
    public function save(array $d, ?string $id = null): ActivityWish
    {
        $tipo = ActivityType::from($d['activity']);
        $quando = WishStart::from($d['start_when']);

        if ($tipo === ActivityType::Gym) {
            throw new DomainException('A academia entra pelos dias marcados no perfil.');
        }

        $dados = [
            'activity' => $tipo,
            'custom_name' => $tipo === ActivityType::Other ? (trim((string) ($d['custom_name'] ?? '')) ?: null) : null,
            'intent' => WishIntent::from($d['intent']),
            'times_per_week' => max(1, min(7, (int) $d['times_per_week'])),
            'minutes' => max(10, min(ActivityService::MAX_MINUTES, (int) $d['minutes'])),
            'weekday' => isset($d['weekday']) && $d['weekday'] !== '' ? max(0, min(6, (int) $d['weekday'])) : null,
            'start_when' => $quando,
            // Cada condição guarda só o campo que usa; o resto vai nulo.
            'start_on' => $quando === WishStart::Date ? (($d['start_on'] ?? null) ?: null) : null,
            'start_weeks' => $quando === WishStart::Weeks ? max(1, min(52, (int) ($d['start_weeks'] ?? 4))) : null,
            'reason' => trim((string) ($d['reason'] ?? '')) ?: null,
            'history' => trim((string) ($d['history'] ?? '')) ?: null,
        ];

        if ($quando === WishStart::Date && $dados['start_on'] === null) {
            throw new DomainException('Informe a partir de que data.');
        }

        if ($id !== null) {
            $desejo = $this->find($id);
            $desejo->update($dados);

            return $desejo;
        }

        if ($this->all()->count() >= self::MAX) {
            throw new DomainException('A lista chegou ao limite. Tire alguma antes de acrescentar outra.');
        }

        return ActivityWish::create($dados + ['is_active' => true]);
    }

    public function find(string $id): ActivityWish
    {
        return ActivityWish::query()->where('is_active', true)->findOrFail($id);
    }

    public function remove(string $id): void
    {
        $this->find($id)->update(['is_active' => false]);
    }

    /** A pessoa registra que um profissional liberou. O Cerne não confere. */
    public function registerClearance(string $id, string $quem, string $quando): void
    {
        if (trim($quem) === '' || $quando === '') {
            throw new DomainException('Informe quem liberou e quando.');
        }

        $this->find($id)->update(['cleared_by' => trim($quem), 'cleared_on' => $quando]);
    }

    /**
     * Já dá para entrar na semana? E o que dizer enquanto não dá.
     *
     * @return array{ready: bool, text: string}
     */
    public function readiness(ActivityWish $desejo, int $semanasCumpridas = 0, ?CarbonImmutable $hoje = null): array
    {
        $hoje ??= CarbonImmutable::today();

        return match ($desejo->start_when) {
            WishStart::Now => ['ready' => true, 'text' => 'Pode entrar na semana quando você aceitar.'],
            WishStart::Manual => ['ready' => false, 'text' => 'Guardada. Entra quando você pedir.'],
            WishStart::Clearance => $desejo->cleared_on !== null
                ? ['ready' => true, 'text' => 'Liberação informada em '.$desejo->cleared_on->format('d/m/Y').'. Pode entrar na semana.']
                : ['ready' => false, 'text' => 'Aguarda a liberação de um profissional.'],
            WishStart::Date => $desejo->start_on->lte($hoje)
                ? ['ready' => true, 'text' => 'Chegou a data que você escolheu.']
                : ['ready' => false, 'text' => 'A partir de '.$desejo->start_on->format('d/m/Y').'.'],
            WishStart::Weeks => $semanasCumpridas >= (int) $desejo->start_weeks
                ? ['ready' => true, 'text' => 'Você cumpriu '.$semanasCumpridas.' semanas do plano.']
                : ['ready' => false, 'text' => 'Depois de '.$desejo->start_weeks.' semanas cumpridas (você tem '.$semanasCumpridas.').'],
        };
    }

    /** Põe na semana. "Quando eu pedir" entra a pedido; as outras condições precisam estar cumpridas. */
    public function start(string $id, int $semanasCumpridas = 0): ActivityWish
    {
        $desejo = $this->find($id);

        if ($desejo->activity === ActivityType::Running) {
            throw new DomainException('A corrida começa pelo programa de caminhada e corrida, na aba Corrida.');
        }

        $situacao = $this->readiness($desejo, $semanasCumpridas);

        if (! $situacao['ready'] && $desejo->start_when !== WishStart::Manual) {
            throw new DomainException($situacao['text']);
        }

        $desejo->update(['started_on' => CarbonImmutable::today()->toDateString()]);

        return $desejo;
    }

    /** Tira da semana e volta a esperar; o diário continua. */
    public function pause(string $id): void
    {
        $this->find($id)->update(['started_on' => null]);
    }
}
