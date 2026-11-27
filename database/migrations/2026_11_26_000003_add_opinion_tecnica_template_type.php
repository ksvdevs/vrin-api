<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_documento_plantilla')->insertOrIgnore([
            'codigo' => 'OPINION_TECNICA',
            'nombre' => 'Opinión técnica de Calidad',
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $tipo = DB::table('tipos_documento_plantilla')->where('codigo', 'OPINION_TECNICA')->first();
        if ($tipo && ! DB::table('plantillas')->where('tipo_documento_id', $tipo->id)->exists()) {
            DB::table('tipos_documento_plantilla')->where('id', $tipo->id)->delete();
        }
    }
};
