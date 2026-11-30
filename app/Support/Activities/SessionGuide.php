<?php

namespace App\Support\Activities;

use App\Enums\ActivityType;

/**
 * O roteiro de uma sessão e a dose de entrada, por atividade. Regras fixas, em um lugar só, que entram na revisão por um profissional de
 * educação física (App\Support\Rules\RuleBook). O Cerne descreve o formato da sessão; estilo, técnica e o que a pessoa pode fazer são do
 * profissional. Atividade que ele não conhece (pilates, lutas, "outra") só tem o horário reservado.
 */
final class SessionGuide
{
    /** Quanto dura a primeira sessão de quem está entrando ou voltando; depois aumenta até o que a pessoa quer. */
    public const INTRO = ['swimming' => 30, 'cycling' => 30, 'elliptical' => 25, 'walking' => 30];

    public const INTRO_STEP = 5;

    /** Em semanas cumpridas, quando o bloco de natação passa de 2 para 3 minutos. */
    public const SWIM_LONGER_BLOCK_AFTER = 3;

    /** @return list<ActivityType> as que o plano encaixa como aeróbico, com roteiro */
    public static function guided(): array
    {
        return [ActivityType::Walking, ActivityType::Cycling, ActivityType::Swimming, ActivityType::Elliptical];
    }

    public static function knows(ActivityType $tipo): bool
    {
        return in_array($tipo, self::guided(), true);
    }

    /** A duração da sessão no N-ésimo passo (1 = estreia) de uma atividade que está entrando. */
    public static function introMinutes(ActivityType $tipo, int $desejado, int $passo): int
    {
        $entrada = self::INTRO[$tipo->value] ?? null;

        return $entrada === null ? $desejado : min($desejado, $entrada + self::INTRO_STEP * max(0, $passo - 1));
    }

    /** @return list<string> os passos da sessão, em frases */
    public static function steps(ActivityType $tipo, int $minutos, int $semanasCumpridas = 0, bool $leve = false): array
    {
        $ritmo = $leve ? 'em ritmo leve, que deixa conversar (3 a 4 de 10)' : 'em ritmo que deixa conversar com algum esforço (4 a 5 de 10)';

        if ($tipo === ActivityType::Swimming) {
            $bloco = $semanasCumpridas >= self::SWIM_LONGER_BLOCK_AFTER ? 3 : 2;

            return [
                '5 min soltando, no estilo que você está liberado para nadar.',
                max(5, $minutos - 10).' min em blocos: '.$bloco.' min nadando e 30 s parado.',
                '5 min bem leve.',
            ];
        }

        if (self::knows($tipo)) {
            $inicio = min(3, max(1, intdiv($minutos, 5)));
            $fim = min(2, max(1, intdiv($minutos, 8)));

            return [$inicio.' min bem leve.', max(1, $minutos - $inicio - $fim).' min '.$ritmo.'.', $fim.' min soltando.'];
        }

        if ($tipo->isSport()) {
            return ['8 a 10 min de aquecimento: andar, trote leve se estiver liberado e mobilidade das articulações que o esporte usa.', 'Jogo, treino ou aula.', 'Registre duração, esforço e dor.'];
        }

        return ['Horário reservado: os exercícios são da aula ou de quem orienta você.', 'Registre duração, esforço e dor.'];
    }
}
