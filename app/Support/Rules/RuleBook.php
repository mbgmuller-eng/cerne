<?php

namespace App\Support\Rules;

use App\Enums\ActivityType;
use App\Enums\BodyRegion;
use App\Enums\GymBodyPart;
use App\Enums\GymGoal;
use App\Enums\GymLevel;
use App\Enums\GymMeasureType;
use App\Enums\GymMuscleGroup;
use App\Enums\MovementLoad;
use App\Models\GymExercise;
use App\Models\GymPlan;
use App\Services\Activities\ActivityWeekService;
use App\Services\GymWorkoutGenerator;
use App\Support\Activities\PlanRules;
use App\Support\Activities\ReadinessQuestions;
use App\Support\Activities\RunningLadder;
use App\Support\Activities\SessionGuide;
use App\Support\GymExerciseClassifier;
use App\Support\Health\BodyMass;

/**
 * As regras de atividade física do Cerne, lidas do PRÓPRIO CÓDIGO, para um profissional de educação física revisar. A "versão" de cada regra é
 * a impressão digital do conteúdo dela: mudou a regra no código, a aprovação antiga deixa de valer sozinha e a tela volta a dizer que não foi
 * revisada. Regra nova que o app use entra aqui.
 */
final class RuleBook
{
    private const EQUIPMENT_NOTE = 'A marcação é pelo NOME do exercício: o Cerne não conhece a execução nem a carga usada.';

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $memo = null;

    /**
     * @return array<string, array{key: string, title: string, description: string, version: string, load: ?string, headers: list<string>, rows: list<list<string>>}>
     */
    public static function all(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $regras = [];

        foreach (MovementLoad::cases() as $carga) {
            $regras[] = ['key' => 'load_'.$carga->value, 'title' => 'Evitar: '.mb_strtolower($carga->label()), 'load' => $carga->value,
                'description' => self::EQUIPMENT_NOTE, 'headers' => ['Palavras no nome que marcam o exercício'], 'rows' => [[implode(', ', $carga->keywords())]]];
        }

        $regioes = ['knee' => 'Joelho', 'shoulder' => 'Ombro', 'lower_back' => 'Lombar'];
        $regras[] = self::rule('region_lists', 'Listas por região', 'Valem além do "o que evitar", só nestas três regiões. As outras não têm lista própria.', ['Região', 'Palavras'],
            collect(GymExerciseClassifier::regionKeywords())->map(fn (array $p, string $r) => [$regioes[$r] ?? $r, implode(', ', $p)])->values()->all());

        $regras[] = self::rule('region_suggestions', 'O que vem marcado por região', 'Ponto de partida que a pessoa ajusta.', ['Região', 'Vem marcado'],
            array_map(fn (BodyRegion $r) => [$r->label(), implode(', ', array_map(fn (MovementLoad $c) => mb_strtolower($c->label()), $r->suggestedAvoid())) ?: 'nada'], BodyRegion::cases()));

        $regras[] = self::rule('running', 'Programa de caminhada e corrida',
            'Cada sessão começa com '.RunningLadder::WARM_UP_MINUTES.' min de caminhada. Avança só com a semana completa, dor informada e sem passar da dor inicial. Falta repete. Dor maior volta um passo. Até 3 vezes por semana. Sem liberação médica, quando as perguntas pedem, não começa.',
            ['Passo', 'Sessão'], array_map(fn (string $t, int $i) => [(string) ($i + 1), $t], RunningLadder::all(), array_keys(RunningLadder::all())));

        $regras[] = self::rule('readiness', 'Perguntas de prontidão',
            'Qualquer "sim" recomenda liberação médica. Sem a liberação, o plano fica leve (esforço até '.PlanRules::LIGHT_EFFORT.' em 10), não progride e a corrida não começa. As respostas valem '.ReadinessQuestions::VALID_MONTHS.' meses, ou até a pessoa registrar um problema que peça cuidado no exercício.',
            ['Nº', 'Pergunta'], array_values(array_map(fn (string $p, int $i) => [(string) ($i + 1), $p], array_values(ReadinessQuestions::ALL), array_keys(array_values(ReadinessQuestions::ALL)))));

        $regras[] = self::rule('week_plan', 'Plano da semana e progressão do aeróbico', 'Os minutos de esporte contam como aproximação, porque o jogo é intermitente.', ['Regra', 'Valor'], [
            ['Ponto de partida', 'média das 4 últimas semanas do diário (sem diário, o que a pessoa informou que costuma fazer)'],
            ['Perder peso: alvo', 'o que já faz mais '.PlanRules::WEIGHT_LOSS_EXTRA.' min, entre '.PlanRules::WEIGHT_LOSS_TARGET.' e '.PlanRules::CEILING.' min por semana'],
            ['Saúde e condicionamento: alvo', 'ao menos '.PlanRules::WHO_MINIMUM.' min por semana'],
            ['Quem parte de pouco ou nada', 'a primeira semana tem '.PlanRules::START_MINUTES.' min (quando há liberação para progredir)'],
            ['Quem já passa do teto', 'não aumenta'],
            ['Aumento', 'até '.PlanRules::MAX_WEEKLY_INCREASE.' min por semana, e só depois de uma semana com ao menos '.PlanRules::ADHERENCE_PERCENT.'% do planejado'],
            ['Semana leve', 'a cada '.PlanRules::DELOAD_EVERY.' semanas, com '.PlanRules::DELOAD_PERCENT.'% a menos'],
            ['Musculação', 'os dias da academia marcados no perfil; sem dias marcados, '.PlanRules::STRENGTH_DAYS_MIN.' a '.PlanRules::STRENGTH_DAYS_MAX.' dias, evitando pernas na véspera de um esporte'],
            ['Como o aeróbico é dividido', 'cada dia só de aeróbico recebe primeiro '.PlanRules::AEROBIC_DAY_SHARE.'% (até '.PlanRules::AEROBIC_DAY_MAX.' min); o resto vai para depois da musculação, no tempo que sobra do dia (sem treino montado, reservam-se '.PlanRules::STRENGTH_RESERVE.' min)'],
            ['Tamanho de cada bloco', 'de '.PlanRules::MIN_BLOCK.' a '.PlanRules::SESSION_MAX.' min depois da musculação, esforço '.PlanRules::AEROBIC_EFFORT.' em 10'],
            ['Atividades que a pessoa aceitou', 'entram sempre na semana e contam nos minutos; o aeróbico do plano só completa o que falta'],
            ['Impacto', 'com limitação que pede evitar impacto, o plano só usa caminhada, bicicleta, natação e elíptico; corrida fica no programa próprio'],
        ]);

        $regras[] = self::rule('session_guides', 'Roteiro das sessões e dose de entrada', 'O formato de cada sessão. Estilo, técnica e o que a pessoa pode fazer são do profissional. Para quem está entrando ou voltando, a sessão começa na dose de entrada e aumenta '.SessionGuide::INTRO_STEP.' min por semana.', ['Atividade', 'Entrada e roteiro (exemplo de 30 min)'],
            array_map(fn (ActivityType $t) => [$t->label(), 'entrada de '.(SessionGuide::INTRO[$t->value] ?? 30).' min. '.implode(' ', SessionGuide::steps($t, 30))], SessionGuide::guided()));

        $regras[] = self::rule('body_parts', 'Partes do corpo em cada treino',
            'O que vem marcado para cada foco; a pessoa marca e desmarca. Cada parte marcada ganha ao menos um exercício, mesmo que o treino passe do usual para o tempo (a tela avisa). O tempo que sobra dá um segundo exercício às partes maiores, e o abdômen leva até '.GymWorkoutGenerator::ABS_PER_WORKOUT.'. No treino automático da Academia o abdômen já vem marcado.',
            ['Foco', 'Vem marcado'],
            array_map(fn (string $foco, string $rotulo) => [$rotulo, implode(', ', array_map(fn (string $p) => mb_strtolower(GymBodyPart::from($p)->label()), GymBodyPart::defaultsFor($foco)))],
                array_keys(GymWorkoutGenerator::SPLIT_CHOICES), array_values(GymWorkoutGenerator::SPLIT_CHOICES)));

        $regras[] = self::rule('body_part_names', 'Como o exercício é separado em braços e pernas', self::EQUIPMENT_NOTE.' Peito, costas, ombros, antebraço, glúteos e abdômen seguem o grupo muscular do exercício.', ['Parte', 'Como é reconhecida'], [
            ['Bíceps ou tríceps', 'exercício de braço com bíceps, rosca, martelo ou scott no nome é bíceps; os demais são tríceps'],
            ['Posterior de coxa', 'exercício de perna com: '.implode(', ', GymBodyPart::HAMSTRING_WORDS)],
            ['Panturrilha', 'exercício de perna reconhecido como panturrilha pelo nome'],
            ['Glúteos', 'o grupo glúteos e, entre os de perna, abdutor e abdução'],
            ['Quadríceps e adutores', 'os demais exercícios de perna'],
        ]);

        $regras[] = self::rule('weight_loss_strength', 'Musculação no objetivo Emagrecer', 'O que o treino automático e a atualização do programa usam para quem tem nível intermediário.', ['Tipo', 'Séries, repetições e descanso'], [
            ['Composto (exemplo: supino reto)', self::prescription('Supino reto', GymMuscleGroup::Chest)],
            ['Isolado (exemplo: rosca direta)', self::prescription('Rosca direta', GymMuscleGroup::Arms)],
            ['Core', self::prescription('Prancha abdominal supra', GymMuscleGroup::Core)],
        ]);

        $regras[] = self::rule('bmi', 'IMC, faixa de peso e meta', 'A meta é opcional, só da própria pessoa, e não pode ficar abaixo do limite inferior da faixa. Quem já está abaixo não recebe meta de perda. Sem prazo prometido.', ['Idade', 'Faixa de referência (IMC)'], [
            [BodyMass::ADULT_AGE.' a '.(BodyMass::SENIOR_AGE - 1).' anos', 'de '.BodyMass::format(BodyMass::ADULT_MIN).' a '.BodyMass::format(BodyMass::ADULT_MAX)],
            [BodyMass::SENIOR_AGE.' anos ou mais', 'de '.BodyMass::format(BodyMass::SENIOR_MIN).' a '.BodyMass::format(BodyMass::SENIOR_MAX)],
            ['Menos de '.BodyMass::ADULT_AGE.' anos', 'não classifica'],
        ]);

        $regras[] = self::rule('week_warnings', 'Avisos da semana', 'O Cerne avisa e não move nada. A carga é minutos vezes esforço de 0 a 10.', ['Aviso', 'Quando'], [
            ['Pernas na véspera', 'treino com metade ou mais de exercícios de pernas e glúteos um dia antes de um esporte'],
            ['Sem descanso', 'os 7 dias com atividade'],
            ['Corrida', 'no dia seguinte ao treino de pernas, ou em dois dias seguidos'],
            ['Carga alta', 'mais de '.ActivityWeekService::LOAD_ALERT_PERCENT.'% acima da média das 4 semanas anteriores (precisa de 2 semanas com dado)'],
        ]);

        return self::$memo = collect($regras)->map(function (array $r): array {
            $r += ['load' => null];
            $r['version'] = sha1(json_encode([$r['description'], $r['headers'], $r['rows']], JSON_UNESCAPED_UNICODE));

            return $r;
        })->keyBy('key')->all();
    }

    /** @return array<string, mixed>|null */
    public static function find(string $chave): ?array
    {
        return self::all()[$chave] ?? null;
    }

    /**
     * @param  list<string>  $cabecalhos
     * @param  list<list<string>>  $linhas
     * @return array<string, mixed>
     */
    private static function rule(string $chave, string $titulo, string $descricao, array $cabecalhos, array $linhas): array
    {
        return ['key' => $chave, 'title' => $titulo, 'description' => $descricao, 'headers' => $cabecalhos, 'rows' => $linhas];
    }

    /** A prescrição que o gerador dá hoje, calculada pelo próprio gerador (nunca copiada à mão). */
    private static function prescription(string $nome, GymMuscleGroup $grupo): string
    {
        $exercicio = new GymExercise(['name' => $nome, 'muscle_group' => $grupo, 'measure_type' => GymMeasureType::LoadReps]);
        $fase = new GymPlan(['goal' => GymGoal::WeightLoss, 'level' => GymLevel::Intermediate]);
        $p = app(GymWorkoutGenerator::class)->prescriptionFor($exercicio, $fase);

        return $p['sets'].' séries, '.$p['reps_min'].' a '.$p['reps_max'].' repetições, '.$p['rest'].' s de descanso';
    }
}
