<?php

namespace Database\Seeders;

use App\Models\Plantilla;
use App\Models\TipoDocumentoPlantilla;
use App\Services\TokenParserService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class PlantillaCartaOppV2Seeder extends Seeder
{
    public function run(): void
    {
        $origen = resource_path('plantillas/plantilla_carta_opp_v2.docx');
        $hash = hash_file('sha256', $origen);
        $tipo = TipoDocumentoPlantilla::where('codigo', 'CARTA')->firstOrFail();
        $ruta = 'plantillas/carta_opp_v2_'.$hash.'.docx';
        File::ensureDirectoryExists(storage_path('app/plantillas'));
        if (! File::exists(storage_path('app/'.$ruta))) {
            File::copy($origen, storage_path('app/'.$ruta));
        }

        DB::transaction(function () use ($tipo, $ruta, $hash, $origen): void {
            $seleccion = DB::table('plantilla_seleccionada')
                ->where('modulo', 'ARTICULOS')
                ->where('tipo_documento_id', $tipo->id)
                ->lockForUpdate()
                ->first();
            $plantilla = Plantilla::where('tipo_documento_id', $tipo->id)
                ->where('sha256', $hash)
                ->first();

            if ($plantilla === null) {
                $base = $seleccion ? Plantilla::find($seleccion->plantilla_id) : null;
                $familiaId = $base?->familia_id ?? $base?->id;
                $version = $familiaId
                    ? (int) Plantilla::withTrashed()->where('familia_id', $familiaId)->max('version') + 1
                    : 1;
                $plantilla = Plantilla::create([
                    'codigo' => 'PENDIENTE',
                    'familia_id' => $familiaId,
                    'nombre' => 'Carta VRIN a OPP versión 2',
                    'modulo' => 'ARTICULOS',
                    'tipo_documento_id' => $tipo->id,
                    'version' => $version,
                    'archivo_path' => $ruta,
                    'sha256' => $hash,
                    'tokens' => app(TokenParserService::class)->extraer($origen),
                    'estado' => 'ACTIVO',
                    'created_by' => $seleccion?->seleccionado_por,
                ]);
                $plantilla->update([
                    'codigo' => 'PLA-'.str_pad((string) $plantilla->id, 4, '0', STR_PAD_LEFT),
                    'familia_id' => $familiaId ?? $plantilla->id,
                ]);
            }

            DB::table('plantilla_seleccionada')->updateOrInsert(
                ['modulo' => 'ARTICULOS', 'tipo_documento_id' => $tipo->id],
                ['plantilla_id' => $plantilla->id, 'seleccionado_por' => $seleccion?->seleccionado_por, 'seleccionado_at' => now()]
            );
        });
    }
}
