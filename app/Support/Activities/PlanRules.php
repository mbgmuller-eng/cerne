<?php

namespace App\Support\Activities;

/**
 * Os números do plano da semana, em um lugar só. São escolhas de produto, pendentes de revisão por um profissional de educação física
 * (entram em App\Support\Rules\RuleBook). A referência de 150 a 300 minutos por semana é a da OMS para adultos.
 */
final class PlanRules
{
    public const WHO_MINIMUM = 150;

    public const CEILING = 300;

    /** Com que volume começa a primeira semana de quem parte de pouco ou nada (e pode progredir). */
    public const START_MINUTES = 80;

    /** A meta de quem quer perder peso, quando o que já faz mais o acréscimo fica abaixo dela. */
    public const WEIGHT_LOSS_TARGET = 200;

    /** Nenhum bloco de aeróbico menor que isto: sessões de poucos minutos não servem para nada. */
    public const MIN_BLOCK = 10;

    /** Em um dia só de aeróbico, o máximo. */
    public const AEROBIC_DAY_MAX = 70;

    /** A parte da semana que cada dia só de aeróbico recebe primeiro. */
    public const AEROBIC_DAY_SHARE = 35;

    /** Sem treino montado, quanto do tempo do dia fica reservado para a musculação. */
    public const STRENGTH_RESERVE = 45;

    /** No objetivo de perder peso, o plano mira o que a pessoa já faz mais isto (entre o mínimo e o teto). */
    public const WEIGHT_LOSS_EXTRA = 90;

    public const MAX_WEEKLY_INCREASE = 15;

    public const DELOAD_EVERY = 4;

    public const DELOAD_PERCENT = 20;

    /** A progressão só anda quando a semana teve ao menos isto do aeróbico planejado. */
    public const ADHERENCE_PERCENT = 80;

    /** Sem liberação médica e sem nada no diário, o plano leve começa com isto por semana. */
    public const LIGHT_MINUTES = 40;

    public const LIGHT_EFFORT = 4;

    public const AEROBIC_EFFORT = 5;

    public const STRENGTH_DAYS_MIN = 2;

    public const STRENGTH_DAYS_MAX = 3;

    public const SESSION_MAX = 60;

    public const WEEKS_SHOWN = 12;
}
