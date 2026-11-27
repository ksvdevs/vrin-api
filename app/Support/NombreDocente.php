<?php

namespace App\Support;

class NombreDocente
{
    public static function normalizar(?string $nombre): ?string
    {
        if ($nombre === null) {
            return null;
        }

        $nombre = preg_replace('/\s+/u', ' ', trim($nombre)) ?? trim($nombre);

        return implode(' ', array_map(static function (string $palabra): string {
            $formato = mb_convert_case($palabra, MB_CASE_TITLE, 'UTF-8');

            return mb_strpos($palabra, 'Ñ') > 0
                ? str_replace('ñ', 'Ñ', $formato)
                : $formato;
        }, explode(' ', $nombre)));
    }
}
