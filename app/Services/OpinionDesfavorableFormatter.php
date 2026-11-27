<?php

namespace App\Services;

use App\Exceptions\DomainException;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

class OpinionDesfavorableFormatter
{
    /** Adapta la plantilla favorable vigente cuando aún no ofrece un bloque desfavorable. */
    public function aplicar(string $ruta, array $mapa): void
    {
        $zip = new ZipArchive;
        if ($zip->open($ruta) !== true) {
            throw new DomainException('No se pudo abrir la carta de opinión para adaptarla.');
        }
        try {
            $xml = $zip->getFromName('word/document.xml');
            $dom = new DOMDocument;
            if (! is_string($xml) || ! $dom->loadXML($xml, LIBXML_NONET)) {
                throw new DomainException('La plantilla de opinión técnica no contiene un documento válido.');
            }
            $xpath = new DOMXPath($dom);
            $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
            $xpath->registerNamespace('w', $ns);
            $reemplazos = [
                'Tengo el agrado de dirigirme' => 'Me dirijo a usted en atención a la solicitud de financiamiento para la publicación del artículo científico presentada por '.$mapa['nombre_docente'].', de la Escuela Profesional de '.$mapa['escuela_profesional'].'. Tras revisar la documentación, se identificaron requisitos que no cumplen el artículo 8 del Reglamento aprobado por Resolución '.$mapa['resolucion_reglamento'].'.',
                'Al respecto, el artículo científico' => 'El artículo científico titulado “'.$mapa['titulo_articulo'].'”, de la revista '.$mapa['nombre_revista'].', fue revisado con la documentación presentada para esta solicitud.',
                'Como resultado de la evaluación' => 'La evaluación de los requisitos documentales presenta el siguiente resultado:',
                'De acuerdo con la evaluación realizada' => 'Declaración jurada del docente (Anexo 2): '.$this->estadoDeclaracion($mapa).'. Se concluye que la solicitud no reúne todos los requisitos del artículo 8.'.($mapa['observacion_calidad'] !== '' ? ' Observación de Calidad: '.$mapa['observacion_calidad'].'.' : ''),
                'Por lo expuesto, se emite' => 'Por lo expuesto, se emite OPINIÓN TÉCNICA NO FAVORABLE. La solicitud no puede continuar a la etapa de carta dirigida a OPP mientras no se subsanen los requisitos observados.',
            ];
            $encontrados = array_fill_keys(array_keys($reemplazos), false);
            foreach ($xpath->query('//w:body//w:p') as $parrafo) {
                if (! $parrafo instanceof DOMElement) {
                    continue;
                }
                $texto = trim($parrafo->textContent);
                foreach ($reemplazos as $inicio => $nuevoTexto) {
                    if (str_starts_with($texto, $inicio) || ($inicio === 'De acuerdo con la evaluación realizada' && str_contains($texto, $inicio))) {
                        $this->reemplazarParrafo($dom, $parrafo, $nuevoTexto, $ns);
                        $encontrados[$inicio] = true;
                        break;
                    }
                }
            }
            if (in_array(false, $encontrados, true)) {
                throw new DomainException('La plantilla de opinión técnica requiere un bloque desfavorable para generar esta carta.');
            }
            if (! $zip->addFromString('word/document.xml', $dom->saveXML())) {
                throw new DomainException('No se pudo guardar la carta de opinión no favorable.');
            }
        } finally {
            $zip->close();
        }
    }

    private function estadoDeclaracion(array $mapa): string
    {
        return ($mapa['declaracion_jurada_inicio'] ?? '') === 'Asimismo, se verificó la presentación de la Declaración Jurada del Docente ('
            ? 'presentada y verificada'
            : 'no presentada o no verificada';
    }

    private function reemplazarParrafo(DOMDocument $dom, DOMElement $parrafo, string $texto, string $ns): void
    {
        $formatoParrafo = null;
        $formatoTexto = null;
        foreach ($parrafo->childNodes as $hijo) {
            if ($hijo instanceof DOMElement && $hijo->localName === 'pPr') {
                $formatoParrafo = $hijo->cloneNode(true);
            }
            if ($hijo instanceof DOMElement && $hijo->localName === 'r') {
                foreach ($hijo->childNodes as $propiedad) {
                    if ($propiedad instanceof DOMElement && $propiedad->localName === 'rPr') {
                        $formatoTexto = $propiedad->cloneNode(true);
                        break 2;
                    }
                }
            }
        }
        while ($parrafo->firstChild !== null) {
            $parrafo->removeChild($parrafo->firstChild);
        }
        if ($formatoParrafo !== null) {
            $parrafo->appendChild($formatoParrafo);
        }
        $run = $dom->createElementNS($ns, 'w:r');
        if ($formatoTexto !== null) {
            $run->appendChild($formatoTexto);
        }
        $nodoTexto = $dom->createElementNS($ns, 'w:t');
        $nodoTexto->appendChild($dom->createTextNode($texto));
        $run->appendChild($nodoTexto);
        $parrafo->appendChild($run);
    }
}
