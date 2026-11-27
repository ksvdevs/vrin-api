<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerarOpinionTecnicaRequest;
use App\Models\CartaOpinionTecnica;
use App\Models\Expediente;
use App\Services\OpinionTecnicaService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;

class OpinionTecnicaController extends Controller
{
    use AuthorizesRequests;

    public function sugerencia(Request $request)
    {
        $this->authorize('generarOpinionTecnica', new Expediente);
        $anio = (int) $request->validate(['anio' => ['required', 'integer', 'between:2020,2100']])['anio'];

        return response()->json([
            'siguiente_numero' => (int) CartaOpinionTecnica::where('anio', $anio)->max('numero') + 1,
            'serie' => config('vrin.opinion_serie'),
            'denominacion_anio' => config('vrin.opinion_denominacion_anio'),
            'saludo_destinatario' => config('vrin.opinion_saludo_destinatario'),
            'destinatario' => config('vrin.opinion_destinatario'),
            'cargo_destinatario' => config('vrin.opinion_cargo_destinatario'),
            'firmante' => config('vrin.opinion_firmante'),
            'cargo_firmante' => config('vrin.opinion_cargo_firmante'),
        ]);
    }

    public function preview(GenerarOpinionTecnicaRequest $request, Expediente $expediente, OpinionTecnicaService $service)
    {
        $this->authorize('generarOpinionTecnica', $expediente);
        $pdf = $service->vistaPrevia($expediente, $request->validated());

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store']);
    }

    public function store(GenerarOpinionTecnicaRequest $request, Expediente $expediente, OpinionTecnicaService $service)
    {
        $this->authorize('generarOpinionTecnica', $expediente);
        $documento = $service->generar($expediente, $request->user(), $request->validated());

        return response()->json([
            'carta' => $expediente->opinionTecnica()->firstOrFail(),
            'documento' => ['id' => $documento->id, 'version' => $documento->version],
        ], 201);
    }
}
