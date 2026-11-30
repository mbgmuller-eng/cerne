<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** As partes do corpo escolhidas para cada treino: na fase do treino automático e nas preferências da semana. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_plans', function (Blueprint $table) {
            $table->json('workout_layout')->nullable()->after('restrictions');
        });

        Schema::table('activity_profiles', function (Blueprint $table) {
            $table->json('gym_parts')->nullable()->after('gym_split');
        });
    }

    public function down(): void
    {
        Schema::table('gym_plans', fn (Blueprint $table) => $table->dropColumn('workout_layout'));
        Schema::table('activity_profiles', fn (Blueprint $table) => $table->dropColumn('gym_parts'));
    }
};
