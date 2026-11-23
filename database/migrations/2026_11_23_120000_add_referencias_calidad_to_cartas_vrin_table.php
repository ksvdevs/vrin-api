<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cartas_vrin', function (Blueprint $table) {
            $table->string('carta_calidad', 160)->nullable()->after('asunto');
            $table->string('registro_mp_calidad', 80)->nullable()->after('carta_calidad');
        });
    }

    public function down(): void
    {
        Schema::table('cartas_vrin', function (Blueprint $table) {
            $table->dropColumn(['carta_calidad', 'registro_mp_calidad']);
        });
    }
};
