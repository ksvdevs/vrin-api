<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cartas_vrin', function (Blueprint $table) {
            $table->date('fecha_carta_especialista_investigacion')->nullable()->after('carta_calidad');
        });
    }

    public function down(): void
    {
        Schema::table('cartas_vrin', function (Blueprint $table) {
            $table->dropColumn('fecha_carta_especialista_investigacion');
        });
    }
};
