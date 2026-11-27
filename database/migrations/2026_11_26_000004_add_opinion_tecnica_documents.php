<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validaciones_calidad', function (Blueprint $table) {
            $table->string('opinion_tipo', 30)->nullable()->after('resultado');
            $table->string('etapa_revision', 255)->nullable()->after('editorial_revista');
        });

        Schema::create('cartas_opinion_tecnica', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expediente_id')->unique()->constrained('expedientes');
            $table->unsignedInteger('numero');
            $table->unsignedSmallInteger('anio');
            $table->date('fecha');
            $table->string('codigo', 100);
            $table->string('tipo', 30);
            $table->string('destinatario', 160);
            $table->string('cargo_destinatario', 160);
            $table->string('saludo_destinatario', 30);
            $table->string('firmante', 160);
            $table->string('cargo_firmante', 160);
            $table->foreignId('generado_por')->constrained('actores_historicos');
            $table->timestamps();
            $table->unique(['anio', 'numero']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE documentos_generados MODIFY tipo ENUM('CARTA_VRIN','RESOLUCION','OPINION_TECNICA') NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' && ! DB::table('documentos_generados')->where('tipo', 'OPINION_TECNICA')->exists()) {
            DB::statement("ALTER TABLE documentos_generados MODIFY tipo ENUM('CARTA_VRIN','RESOLUCION') NOT NULL");
        }
        Schema::dropIfExists('cartas_opinion_tecnica');
        Schema::table('validaciones_calidad', function (Blueprint $table) {
            $table->dropColumn(['opinion_tipo', 'etapa_revision']);
        });
    }
};
