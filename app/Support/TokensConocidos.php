<?php

namespace App\Support;

/**
 * Tokens con mapeo de datos conocidos por tipo de documento (§Fases 6-7).
 * Lo que no esté aquí se reporta como «sin mapeo conocido» al subir la
 * plantilla (advertencia, no bloqueo) — p. ej. NOMBRE_JEFE_OPP y
 * CARGO_JEFE_OPP hasta que el usuario edite plantilla_carta.docx (D-10).
 */
final class TokensConocidos
{
    /** @var array<int, string> */
    public const CARTA = [
        'CIUDAD',
        'FECHA_CARTA_VRIN',
        'NUMERO_CARTA_VRIN',
        'ANIO',
        'ASUNTO_CARTA',
        'FECHA_ACEPTACION',
        'GRADO',
        'GENERO',
        'NOMBRES',
        'APELLIDO_PATERNO',
        'APELLIDO_MATERNO',
        'CARTA_DOCENTE',
        'CARTA_CALIDAD',
        'REGISTRO_MESA_PARTES_CALIDAD',
        'REGISTRO_MESA_PARTES',
        'MONTO_TOTAL_SOLICITADO',
        'TITULO_ARTICULO',
        'REVISTA',
        'BASE_DATOS',
        'CUARTIL',
        'ESCUELA_PROFESIONAL',
        'REGLAMENTO_BASE',
    ];

    /** @var array<int, string> */
    public const OPINION_TECNICA = [
        'OPINION', 'cargo_destinatario', 'cargo_firmante', 'codigo_carta',
        'condicion_docente', 'declaracion_jurada_anexo', 'declaracion_jurada_fin',
        'declaracion_jurada_inicio', 'denominacion_anio', 'destinatario',
        'editorial', 'escuela_profesional', 'estado_revision', 'etapa_revision',
        'evaluacion_requisito_1', 'evaluacion_requisito_2',
        'evaluacion_requisito_3', 'evaluacion_requisito_4', 'fecha',
        'firmante', 'genero_docente', 'indexacion', 'nombre_docente', 'nombre_revista',
        'prefijo_editorial', 'resolucion_reglamento', 'saludo_destinatario',
        'solicitante_asunto', 'texto_cuartil', 'titulo_articulo',
    ];

    public const RESOLUCION = [
        'numero_resolucion',
        'anio',
        'fecha_emision',
        'NUMERO_REGISTRO_VRIN',
        'FECHA_REGISTRO_VRIN',
        'TITULO_ARTICULO',
        'GRADO',
        'GENERO',
        'GENEROV2',
        'NOMBRES',
        'APELLIDO_PATERNO',
        'APELLIDO_MATERNO',
        'CARTA_OPP',
        'FECHA_CARTA_OPP',
        'CARTA_ESPECIALISTA_INVESTIGACION',
        'FECHA_CARTA_ESPECIALISTA_INVESTIGACION',
        'CARTA_DOCENTE',
        'FECHA_CARTA_DOCENTE',
        'REVISTA',
        'BASE_DATOS',
        'CUARTIL',
        'MONTO_TOTAL_SOLICITADO',
        'META',
        'ESPECIFICA',
        'FUENTE',
        'MONTO_APROBADO',
        'ESCUELA',
        'REGLAMENTO_BASE',
    ];

    /**
     * @return array<int, string>
     */
    public static function conocidos(string $tipoCodigo): array
    {
        return match ($tipoCodigo) {
            'CARTA' => self::CARTA,
            'RESOLUCION' => self::RESOLUCION,
            'OPINION_TECNICA' => self::OPINION_TECNICA,
            default => [],
        };
    }

    /**
     * Tokens de la plantilla sin mapeo conocido para su tipo (ordenados).
     *
     * @param  array<int, string>  $tokens
     * @return array<int, string>
     */
    public static function sinMapeo(array $tokens, string $tipoCodigo): array
    {
        $sinMapeo = array_diff($tokens, self::conocidos($tipoCodigo));
        sort($sinMapeo);

        return array_values($sinMapeo);
    }
}
