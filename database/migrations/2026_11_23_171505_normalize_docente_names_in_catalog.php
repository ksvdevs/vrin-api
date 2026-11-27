<?php

use App\Support\NombreDocente;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['docentes', 'docentes_historicos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            DB::table($tabla)->select(['id', 'nombres', 'apellido_paterno', 'apellido_materno'])
                ->orderBy('id')->chunkById(500, function ($docentes) use ($tabla): void {
                    foreach ($docentes as $docente) {
                        $cambios = [];
                        foreach (['nombres', 'apellido_paterno', 'apellido_materno'] as $campo) {
                            $normalizado = NombreDocente::normalizar($docente->{$campo});
                            if ($normalizado !== $docente->{$campo}) {
                                $cambios[$campo] = $normalizado;
                            }
                        }
                        if ($cambios !== []) {
                            DB::table($tabla)->where('id', $docente->id)->update($cambios);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        // El formato anterior de mayúsculas y minúsculas no se puede reconstruir.
    }
};
