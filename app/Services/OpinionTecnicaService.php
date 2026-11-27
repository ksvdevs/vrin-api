<?php

namespace App\Services;

use App\Exceptions\DomainException;
use App\Models\CartaOpinionTecnica;
use App\Models\DocumentoGenerado;
use App\Models\Expediente;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class OpinionTecnicaService
{
    public function __construct(private readonly DocumentGeneratorService $generator) {}

    public function generar(Expediente $expediente, Usuario $actor, array $datos): DocumentoGenerado
    {
        return DB::transaction(function () use ($expediente, $actor, $datos) {
            $expediente = Expediente::query()->whereKey($expediente->id)->lockForUpdate()->firstOrFail();
            $this->verificarElegibilidad($expediente);
            $anio = Carbon::parse($datos['fecha'])->year;
            if (CartaOpinionTecnica::where('anio', $anio)->where('numero', $datos['numero'])->exists()) {
                throw new DomainException('El número de carta de opinión técnica ya se usó este año.');
            }
            $codigo = sprintf('%03d-%d-%s', $datos['numero'], $anio, $datos['serie']);
            $expediente->opinionesTecnicas()->where('es_vigente', true)->update(['es_vigente' => false]);
            $expediente->documentosGenerados()->where('tipo', 'OPINION_TECNICA')
                ->where('es_vigente', true)->update(['es_vigente' => false]);
            CartaOpinionTecnica::create([
                'expediente_id' => $expediente->id,
                'numero' => $datos['numero'],
                'anio' => $anio,
                'fecha' => $datos['fecha'],
                'codigo' => $codigo,
                'tipo' => $expediente->validacionCalidad->opinion_tipo,
                'es_vigente' => true,
                'destinatario' => $datos['destinatario'],
                'cargo_destinatario' => $datos['cargo_destinatario'],
                'saludo_destinatario' => $datos['saludo_destinatario'],
                'firmante' => $datos['firmante'],
                'cargo_firmante' => $datos['cargo_firmante'],
                'generado_por' => $actor->id,
            ]);

            return $this->generator->generar($expediente, 'OPINION_TECNICA', $this->construirMapa($expediente, $datos), $actor);
        });
    }

    public function vistaPrevia(Expediente $expediente, array $datos): string
    {
        $this->verificarElegibilidad($expediente);

        return $this->generator->vistaPrevia($expediente, $this->construirMapa($expediente, $datos), 'OPINION_TECNICA');
    }

    public function verificarElegibilidad(Expediente $expediente): void
    {
        $expediente->loadMissing('validacionCalidad');
        $tipo = $expediente->validacionCalidad?->opinion_tipo;
        $validada = ($expediente->estado === 'VALIDADO_CALIDAD' && in_array($tipo, ['FAVORABLE', 'FAVORABLE_CONDICIONADA'], true))
            || ($expediente->estado === 'NO_CUMPLE' && $tipo === 'DESFAVORABLE');
        if (! $validada) {
            throw new DomainException('Calidad debe validar los requisitos antes de generar la carta de opinión.');
        }
    }

    private function construirMapa(Expediente $expediente, array $datos): array
    {
        $expediente->loadMissing(['docente', 'escuela', 'articulo', 'validacionCalidad']);
        $validacion = $expediente->validacionCalidad;
        $articulo = $expediente->articulo;
        $docente = $expediente->docente;
        $anio = Carbon::parse($datos['fecha'])->year;
        $codigo = sprintf('%03d-%d-%s', $datos['numero'], $anio, $datos['serie']);
        $nombre = trim(implode(' ', array_filter([
            $docente?->nombres, $docente?->apellido_paterno, $docente?->apellido_materno,
        ])));
        $nombreConGrado = trim($expediente->grado.' '.$nombre);
        $bases = $articulo?->bases_indexadoras ?? [];
        $indexacion = count($bases) > 1
            ? implode(', ', array_slice($bases, 0, -1)).' y '.end($bases)
            : ($bases[0] ?? '');
        $condicionada = $validacion?->opinion_tipo === 'FAVORABLE_CONDICIONADA';
        $desfavorable = $validacion?->opinion_tipo === 'DESFAVORABLE';
        $checklist = $validacion?->checklist ?? [];
        $reglamento = (string) config('vrin.reglamento_base');
        $reglamento = preg_replace('/^Resolución\s+N[.º°o]*\s*/iu', '', $reglamento);

        return [
            'TIPO_OPINION' => $validacion?->opinion_tipo,
            'denominacion_anio' => $datos['denominacion_anio'],
            'fecha' => Carbon::parse($datos['fecha'])->locale('es')->translatedFormat('j \d\e F \d\e\l Y'),
            'codigo_carta' => $codigo,
            'saludo_destinatario' => $datos['saludo_destinatario'],
            'destinatario' => $datos['destinatario'],
            'cargo_destinatario' => $datos['cargo_destinatario'],
            'solicitante_asunto' => (str_starts_with($expediente->grado, 'Dra') ? 'de la ' : 'del ').$nombreConGrado,
            'nombre_docente' => $nombreConGrado,
            'genero_docente' => match ($docente?->genero) {
                'MASCULINO' => 'el',
                'FEMENINO' => 'la',
                'OTRO' => 'la persona docente',
                default => str_starts_with($expediente->grado, 'Dra') ? 'la' : 'el',
            },
            'condicion_docente' => $expediente->tipo_contrato === 'NOMBRADO' ? 'docente ordinario' : 'docente contratado',
            'escuela_profesional' => $expediente->escuela?->nombre ?? '',
            'resolucion_reglamento' => $reglamento,
            'titulo_articulo' => $articulo?->titulo ?? '',
            'nombre_revista' => $articulo?->revista ?? '',
            'prefijo_editorial' => $validacion?->editorial_revista ? ', de la editorial ' : '',
            'editorial' => $validacion?->editorial_revista ?? '',
            'indexacion' => $indexacion,
            'texto_cuartil' => $articulo?->cuartil ? ' y clasificada en el cuartil '.$articulo->cuartil : '',
            'evaluacion_requisito_1' => ($checklist['revista_indexada'] ?? null) === 'cumple' ? 'Cumple' : 'No cumple',
            'evaluacion_requisito_2' => ($checklist['alcance_reglamento'] ?? null) === 'cumple' ? 'Cumple' : 'No cumple',
            'evaluacion_requisito_3' => ($checklist['afiliacion_universidad'] ?? null) === 'cumple' ? 'Cumple' : 'No cumple',
            'evaluacion_requisito_4' => $condicionada
                ? 'Procede el inicio del trámite, con financiamiento condicionado a la aceptación final.'
                : (($checklist['carta_aceptacion'] ?? null) === 'aceptada' ? 'Cumple' : 'No cumple'),
            'declaracion_jurada_inicio' => $desfavorable && ($checklist['declaracion_jurada'] ?? null) !== 'verificada'
                ? 'No se verificó la presentación de la Declaración Jurada del Docente ('
                : 'Asimismo, se verificó la presentación de la Declaración Jurada del Docente (',
            'declaracion_jurada_anexo' => 'Anexo 2',
            'declaracion_jurada_fin' => $desfavorable && ($checklist['declaracion_jurada'] ?? null) !== 'verificada'
                ? '). '
                : '), conforme a las disposiciones del citado Reglamento. ',
            'observacion_calidad' => $validacion?->observacion ?? '',
            'estado_revision' => $validacion?->etapa_revision ?? '',
            'etapa_revision' => $validacion?->etapa_revision ?? '',
            'OPINION' => $desfavorable ? 'NO FAVORABLE' : 'FAVORABLE',
            'firmante' => $datos['firmante'],
            'cargo_firmante' => $datos['cargo_firmante'],
        ];
    }
}
