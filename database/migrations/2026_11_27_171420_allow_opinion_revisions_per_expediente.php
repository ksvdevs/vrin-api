<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cartas_opinion_tecnica', function (Blueprint $table) {
            $table->boolean('es_vigente')->default(true)->after('tipo');
            $table->index(['expediente_id', 'es_vigente']);
        });
        Schema::table('cartas_opinion_tecnica', function (Blueprint $table) {
            $table->dropUnique(['expediente_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cartas_opinion_tecnica', function (Blueprint $table) {
            $table->unique('expediente_id');
        });
        Schema::table('cartas_opinion_tecnica', function (Blueprint $table) {
            $table->dropIndex(['expediente_id', 'es_vigente']);
            $table->dropColumn('es_vigente');
        });
    }
};
