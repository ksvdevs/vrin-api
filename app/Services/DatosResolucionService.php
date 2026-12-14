<?php

namespace App\Services;

use App\Models\Expediente;
use Carbon\Carbon;

class DatosResolucionService
{
    /** @return array<string, mixed> */
    public function construir(Expediente $expediente, int $numero, int $anio, string $fechaEmision, string $cartaEspecialistaInvestigacion, string $fechaCartaEspecialistaInvestigacion): array
    {
        $expediente->loadMissing(['respuestaOpp', 'docente', 'articulo', 'escuela']);
        $opp = $expediente->respuestaOpp;
        $docente = $expediente->docente;
        $articulo = $expediente->articulo;

        return [
            'numero_resolucion' => str_pad((string) $numero, 3, '0', STR_PAD_LEFT),
            'anio' => $anio,
            'fecha_emision' => $this->fechaLarga($fechaEmision),
            'NUMERO_REGISTRO_VRIN' => $opp->registro_vrin_numero,
            'FECHA_REGISTRO_VRIN' => $this->fechaLarga($opp->registro_vrin_fecha),
            'TITULO_ARTICULO' => $articulo->titulo,
            'GRADO' => $expediente->grado ?? $docente->grado,
            'GENERO' => $docente->tratamientoGenero(),
            'NOMBRES' => $docente->nombres,
            'APELLIDO_PATERNO' => $docente->apellido_paterno,
            'APELLIDO_MATERNO' => $docente->apellido_materno,
            'CARTA_OPP' => $opp->carta_numero,
            'FECHA_CARTA_OPP' => $this->fechaLarga($opp->carta_fecha),
            'CARTA_ESPECIALISTA_INVESTIGACION' => $cartaEspecialistaInvestigacion,
            'FECHA_CARTA_ESPECIALISTA_INVESTIGACION' => $this->fechaLarga($fechaCartaEspecialistaInvestigacion),
            // Las plantillas ya incluyen «Carta»/«carta» antes del token.
            // Entregar solo el número evita «Carta CARTA N° N°…».
            'CARTA_DOCENTE' => $this->numeroCartaDocente($expediente->carta_docente_numero),
            'GENERO_DOCENTE' => $docente->genero,
            'GENEROV2' => match ($docente->genero) {
                'FEMENINO' => 'la',
                'MASCULINO' => 'el',
                default => 'la',
            },
            'FECHA_CARTA_DOCENTE' => $this->fechaLarga($expediente->carta_docente_fecha),
            'REVISTA' => $articulo->revista,
            'BASE_DATOS' => implode(', ', $articulo->bases_indexadoras),
            'CUARTIL' => $articulo->cuartil,
            'MONTO_TOTAL_SOLICITADO' => number_format((float) $articulo->monto_solicitado, 2, '.', ','),
            'META' => $opp->meta_presupuestal,
            'ESPECIFICA' => $opp->especifica_gasto,
            'FUENTE' => $opp->fuente_financiamiento,
            'MONTO_APROBADO' => number_format((float) $opp->monto_aprobado, 2, '.', ','),
            'ESCUELA' => $expediente->escuela->nombre,
            'REGLAMENTO_BASE' => config('vrin.reglamento_base'),
        ];
    }

    private function fechaLarga(Carbon|string $fecha): string
    {
        return Carbon::parse($fecha)->locale('es')->translatedFormat('j \\d\\e F \\d\\e\\l Y');
    }

    private function numeroCartaDocente(string $valor): string
    {
        $numero = trim(preg_replace('/^CARTA\s*/iu', '', trim($valor)) ?? $valor);

        return preg_match('/^N[°º.]/iu', $numero) === 1 ? $numero : 'N°'.$numero;
    }
}
