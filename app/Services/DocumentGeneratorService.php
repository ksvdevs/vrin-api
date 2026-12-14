<?php

namespace App\Services;

use App\Events\DocumentoGeneradoCreado;
use App\Exceptions\DomainException;
use App\Jobs\ConvertDocxToPdfJob;
use App\Models\DocumentoGenerado;
use App\Models\Expediente;
use App\Models\Plantilla;
use App\Models\PlantillaSeleccionada;
use App\Models\TipoDocumentoPlantilla;
use App\Models\Usuario;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * Motor de generación documental (núcleo reutilizable de las Fases 6-7).
 *
 * Lee la plantilla vigente seleccionada (RN-13), arma el mapa token→valor
 * (defaults del expediente + datosExtra del ejecutor), verifica contra los
 * tokens indexados de la plantilla que nada quede sin dato (RN-09), produce
 * el DOCX con PhpWord (dos pasadas de delimitadores) y encola la conversión
 * a PDF. NO cambia el estado del expediente: eso lo hace el workflow.
 */
class DocumentGeneratorService
{
    /** Mapeo codigo tipo_documento => valor del ENUM documentos_generados.tipo. */
    private const TIPO_GENERADO = [
        'CARTA' => 'CARTA_VRIN',
        'RESOLUCION' => 'RESOLUCION',
        'OPINION_TECNICA' => 'OPINION_TECNICA',
    ];

    public function __construct(private readonly TokenParserService $parser) {}

    /**
     * @param  array<string, mixed>  $datosExtra
     */
    public function generar(Expediente $expediente, string $tipo, array $datosExtra, Usuario $actor): DocumentoGenerado
    {
        $tipoGenerado = self::TIPO_GENERADO[$tipo];
        $version = (int) DocumentoGenerado::where('expediente_id', $expediente->id)->where('tipo', $tipoGenerado)->max('version') + 1;
        $directorio = "documentos/{$expediente->id}";
        File::ensureDirectoryExists(storage_path("app/{$directorio}"));
        $rutaFinal = $directorio.'/'.sprintf('%s_%d_%s.docx', $tipoGenerado, $version, Str::lower(Str::random(8)));
        [$plantilla, $mapa] = $this->prepararDocx($expediente, $tipo, $datosExtra, $this->rutaAbsoluta($rutaFinal));

        $documento = DocumentoGenerado::create([
            'expediente_id' => $expediente->id,
            'tipo' => $tipoGenerado,
            'version' => $version,
            'plantilla_id' => $plantilla->id,
            'datos' => $mapa,
            'docx_path' => $rutaFinal,
            'pdf_path' => null,
            'sha256' => hash_file('sha256', $this->rutaAbsoluta($rutaFinal)),
            'codigo_verificacion' => $this->generarCodigoVerificacion(),
            'es_vigente' => true,
            'generado_por' => $actor->id,
            'generado_at' => now(),
        ]);

        ConvertDocxToPdfJob::dispatch($documento->id)->afterCommit();

        event(new DocumentoGeneradoCreado($documento, $actor));

        return $documento;
    }

    public function vistaPrevia(Expediente $expediente, array $datosExtra, string $tipo = 'CARTA'): string
    {
        $directorio = storage_path('app/previews/'.Str::uuid());
        File::ensureDirectoryExists($directorio);
        try {
            $docx = $directorio.'/documento.docx';
            $this->prepararDocx($expediente, $tipo, $datosExtra, $docx);
            $pdf = app(ConvertidorPdfService::class)->convertir($docx);

            return File::get($pdf);
        } finally {
            File::deleteDirectory($directorio);
        }
    }

    public function vistaPreviaWord(Expediente $expediente, array $datosExtra, string $tipo = 'CARTA'): string
    {
        $directorio = storage_path('app/previews/'.Str::uuid());
        File::ensureDirectoryExists($directorio);

        try {
            $docx = $directorio.'/documento.docx';
            $this->prepararDocx($expediente, $tipo, $datosExtra, $docx);

            return File::get($docx);
        } finally {
            File::deleteDirectory($directorio);
        }
    }

    private function prepararDocx(Expediente $expediente, string $tipo, array $datosExtra, string $rutaFinal): array
    {
        $tipoDocumento = TipoDocumentoPlantilla::where('codigo', $tipo)->first();

        if ($tipoDocumento === null) {
            throw new DomainException("Tipo de documento desconocido: {$tipo}.");
        }

        $seleccion = PlantillaSeleccionada::where('modulo', 'ARTICULOS')
            ->where('tipo_documento_id', $tipoDocumento->id)
            ->with('plantilla')
            ->first();

        $plantilla = $seleccion?->plantilla;

        if ($plantilla === null || $plantilla->estado !== 'ACTIVO') {
            throw new DomainException("No hay plantilla seleccionada para {$tipo} (RN-13).");
        }

        $tokens = $plantilla->tokens ?? [];
        $mapa = $this->construirMapa($expediente, $tipo, $datosExtra);

        if ($tipo === 'CARTA' && in_array('ANIO', $tokens, true) && $mapa['ANIO'] !== null) {
            $registro = (string) ($mapa['REGISTRO_MESA_PARTES'] ?? '');
            if (preg_match('/^(.*?)[\/–-]\s*([0-9]{4})$/u', trim($registro), $partes) === 1) {
                if ($partes[2] !== (string) $mapa['ANIO']) {
                    throw new DomainException('El año del registro de mesa de partes no coincide con la fecha de registro de la carta docente.');
                }
                $mapa['REGISTRO_MESA_PARTES'] = trim($partes[1]);
            }
        }

        foreach ($tokens as $token) {
            if (! array_key_exists($token, $mapa) || $mapa[$token] === null) {
                throw new DomainException("Token sin dato: {$token} (RN-09).");
            }
        }

        if ($tipo === 'OPINION_TECNICA') {
            $this->prepararOpinionTecnica($plantilla, $mapa, $rutaFinal);
            $this->validarDocx($rutaFinal);

            return [$plantilla, $mapa];
        }

        $rutaTemporal = $rutaFinal.'.tmp.docx';

        // Pasada 1: delimitadores << >> (cuerpo).
        PlantillaProcessor::fijarDelimitadores('<<', '>>');
        $procesador = new PlantillaProcessor($this->rutaAbsoluta($plantilla->archivo_path));
        $procesador->normalizarDelimitadores();

        foreach ($mapa as $clave => $valor) {
            $procesador->setValue($clave, $this->escapar($valor));
        }

        $procesador->saveAs($rutaTemporal);

        // Pasada 2: delimitadores {{ }} (membrete de la resolución).
        PlantillaProcessor::fijarDelimitadores('{{', '}}');
        $procesador2 = new PlantillaProcessor($rutaTemporal);
        $procesador2->normalizarDelimitadores();

        foreach ($mapa as $clave => $valor) {
            $procesador2->setValue($clave, $this->escapar($valor));
        }

        $procesador2->saveAs($rutaFinal);
        unlink($rutaTemporal);

        if ($tipo === 'RESOLUCION') {
            app(FormatoResolucionService::class)->aplicar($rutaFinal, $mapa);
        }

        $this->validarDocx($rutaFinal);

        return [$plantilla, $mapa];

    }

    private function prepararOpinionTecnica(Plantilla $plantilla, array $mapa, string $rutaFinal): void
    {
        // La plantilla de Calidad usa macros ${...} y dos bloques excluyentes.
        PlantillaProcessor::fijarDelimitadores('${', '}');
        try {
            $procesador = new TemplateProcessor($this->rutaAbsoluta($plantilla->archivo_path));
            $tipo = $mapa['TIPO_OPINION'] ?? '';
            $tieneBloqueDesfavorable = in_array('bloque_desfavorable', $procesador->getVariables(), true);
            $bloqueElegido = match ($tipo) {
                'FAVORABLE_CONDICIONADA' => 'bloque_condicionado',
                'DESFAVORABLE' => $tieneBloqueDesfavorable ? 'bloque_desfavorable' : 'bloque_aceptado',
                default => 'bloque_aceptado',
            };
            foreach (['bloque_aceptado', 'bloque_condicionado', 'bloque_desfavorable'] as $bloque) {
                if ($bloque !== 'bloque_desfavorable' || $tieneBloqueDesfavorable) {
                    $procesador->cloneBlock($bloque, $bloque === $bloqueElegido ? 1 : 0);
                }
            }
            foreach ($mapa as $clave => $valor) {
                if (is_scalar($valor) || $valor === null) {
                    $procesador->setValue($clave, $this->escapar($valor));
                }
            }
            $procesador->saveAs($rutaFinal);
            if ($tipo === 'DESFAVORABLE' && ! $tieneBloqueDesfavorable) {
                app(OpinionDesfavorableFormatter::class)->aplicar($rutaFinal, $mapa);
            }
        } finally {
            PlantillaProcessor::fijarDelimitadores('<<', '>>');
        }

        $zip = new \ZipArchive;
        if ($zip->open($rutaFinal) !== true) {
            throw new DomainException('No se pudo verificar la opinión técnica generada.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if (! is_string($xml) || preg_match('/\$\{[^}]+\}/', html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'))) {
            throw new DomainException('La plantilla de opinión técnica contiene campos sin completar.');
        }
    }

    /**
     * Defaults desde el expediente (snapshot + relaciones) fusionados con los
     * datosExtra del ejecutor (estos ganan). Los tokens de etapas futuras
     * (FECHA_CARTA_VRIN, META, …) NO se inventan: deben venir en datosExtra.
     *
     * @param  array<string, mixed>  $datosExtra
     * @return array<string, mixed>
     */
    public function construirMapa(Expediente $expediente, string $tipo, array $datosExtra): array
    {
        $expediente->loadMissing(['docente', 'articulo', 'escuela']);

        $articulo = $expediente->articulo;

        $mapa = [
            'CIUDAD' => config('vrin.ciudad'),
            'GRADO' => $expediente->grado,
            'GENERO' => $expediente->docente?->tratamientoGenero(),
            'NOMBRES' => $expediente->docente?->nombres,
            'APELLIDO_PATERNO' => $expediente->docente?->apellido_paterno,
            'APELLIDO_MATERNO' => $expediente->docente?->apellido_materno ?? '',
            // El dato puede venir como «N°29-…» o «CARTA N°29-…».
            // La plantilla ya aporta «CARTA N°», así evitamos duplicarlo.
            'CARTA_DOCENTE' => 'CARTA N° '.preg_replace(
                '/^(?:CARTA\s*)?N[°º.]?\s*/iu',
                '',
                trim((string) $expediente->carta_docente_numero)
            ),
            'FECHA_CARTA_DOCENTE' => $expediente->carta_docente_fecha?->format('d/m/Y'),
            'TITULO_ARTICULO' => $articulo?->titulo,
            'REVISTA' => $articulo?->revista,
            'BASE_DATOS' => $articulo ? implode(', ', $articulo->bases_indexadoras) : null,
            'CUARTIL' => $articulo?->cuartil,
            'MONTO_TOTAL_SOLICITADO' => $articulo !== null
                ? number_format((float) $articulo->monto_solicitado, 2, '.', ',')
                : null,
            'ESCUELA' => $expediente->escuela?->nombre,
            'ESCUELA_PROFESIONAL' => $expediente->escuela?->nombre,
            'REGLAMENTO_BASE' => config('vrin.reglamento_base'),
        ];

        $mapa = array_merge($mapa, $datosExtra);

        if (isset($mapa['CARTA_CALIDAD']) && trim((string) $mapa['CARTA_CALIDAD']) !== '') {
            $numeroCalidad = preg_replace(
                '/^(?:CARTA\s*)?N[°º.]?\s*/iu',
                '',
                trim((string) $mapa['CARTA_CALIDAD'])
            );
            $mapa['CARTA_CALIDAD'] = 'CARTA N° '.trim((string) $numeroCalidad);
        }

        return $mapa;
    }

    private function generarCodigoVerificacion(): string
    {
        do {
            $codigo = Str::upper(Str::random(12));
        } while (DocumentoGenerado::where('codigo_verificacion', $codigo)->exists());

        return $codigo;
    }

    private function escapar(mixed $valor): string
    {
        return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Defensa de calidad (RN-09): verifica que TODAS las partes XML del DOCX
     * resultante (cuerpo, encabezados y pies) estén bien formadas antes de
     * persistir la fila; si alguna parte quedó corrupta, aborta con un
     * mensaje claro en vez de dejar un documento que LibreOffice no cargue.
     */
    private function validarDocx(string $rutaAbsoluta): void
    {
        $zip = new \ZipArchive;

        if ($zip->open($rutaAbsoluta) !== true) {
            throw new \RuntimeException("No se pudo abrir el DOCX generado para validarlo: {$rutaAbsoluta}");
        }

        $errores = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parte = $zip->getNameIndex($i);

            if (! is_string($parte) || ! preg_match('/^word\/(document|header|footer)\d*\.xml$/', $parte)) {
                continue;
            }

            $xml = $zip->getFromName($parte);

            if ($xml === false) {
                continue;
            }

            $documento = new \DOMDocument;
            $anterior = libxml_use_internal_errors(true);

            if (! $documento->loadXML($xml, LIBXML_NONET)) {
                $mensajes = array_map(
                    fn (\LibXMLError $e): string => trim($e->message),
                    libxml_get_errors()
                );
                $errores[] = "{$parte}: ".implode(' | ', array_slice($mensajes, 0, 2));
            }

            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }

        $zip->close();

        if ($errores !== []) {
            throw new \RuntimeException(
                'El DOCX generado tiene XML mal formado ('.implode('; ', $errores).').'
            );
        }
    }

    private function rutaAbsoluta(string $relativa): string
    {
        return storage_path('app/'.$relativa);
    }
}
