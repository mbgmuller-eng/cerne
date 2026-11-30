<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O que o plano da semana precisa para ser montado a partir do que a pessoa quer: onde no corpo (lado, dói ou está sendo investigado, cuidar ou
 * só observar), as preferências da semana e da academia, e as atividades que ela quer voltar, começar ou fazer no futuro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('physical_limitations', function (Blueprint $table): void {
            $table->string('side', 8)->nullable();
            // 'felt' = onde a pessoa sente; 'suspected' = o que está sendo investigado. Nulo = não informado.
            $table->string('relation', 10)->nullable();
            // 'care' = os programas tiram o que mais exige da região; 'watch' = só perguntam a dor.
            $table->string('care', 8)->default('care');
        });

        Schema::table('activity_profiles', function (Blueprint $table): void {
            $table->string('plan_goal', 20)->nullable();
            // {"0": 90, "1": 60}: quanto tempo a pessoa tem em cada dia da academia.
            $table->json('day_minutes')->nullable();
            // O foco de cada treino, na ordem: ["upper", "lower", "upper"].
            $table->json('gym_split')->nullable();
            $table->boolean('abs_every_workout')->default(false);
            $table->boolean('cardio_in_workout')->default(false);
            $table->string('gym_level', 20)->nullable();
            $table->string('equipment', 20)->nullable();
            $table->text('avoided_exercises')->nullable();
            $table->json('aerobic_types')->nullable();
        });

        Schema::create('activity_wishes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('profile_id')->constrained('financial_profiles')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('profile_members')->cascadeOnDelete();
            $table->string('activity', 20);
            $table->text('custom_name')->nullable();
            // 'return' (quero voltar), 'start' (quero começar), 'future' (quero no futuro).
            $table->string('intent', 10);
            $table->unsignedTinyInteger('times_per_week')->default(1);
            $table->unsignedSmallInteger('minutes')->default(30);
            $table->unsignedTinyInteger('weekday')->nullable();
            // Quando começar: 'now', 'clearance', 'date', 'weeks' (semanas cumpridas) ou 'manual' (quando eu pedir).
            $table->string('start_when', 10)->default('manual');
            $table->date('start_on')->nullable();
            $table->unsignedTinyInteger('start_weeks')->nullable();
            $table->text('reason')->nullable();
            $table->text('history')->nullable();
            $table->date('cleared_on')->nullable();
            $table->text('cleared_by')->nullable();
            // Em que dia a atividade entrou na semana (nulo = ainda esperando).
            $table->date('started_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['member_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_wishes');
        Schema::table('activity_profiles', fn (Blueprint $t) => $t->dropColumn([
            'plan_goal', 'day_minutes', 'gym_split', 'abs_every_workout', 'cardio_in_workout', 'gym_level', 'equipment', 'avoided_exercises', 'aerobic_types',
        ]));
        Schema::table('physical_limitations', fn (Blueprint $t) => $t->dropColumn(['side', 'relation', 'care']));
    }
};
