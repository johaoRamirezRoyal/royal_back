<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * La ruta de una petición tal como la guardan logs_dominio y logs_actividad (columna `ruta`,
 * 255). El token de /api/privado/{token}/{nombre} se reemplaza por `{token}`: es largo (desde
 * 2026-12-02 lleva usuario, sesión y vencimiento) y no aporta al log; con él la ruta pasaba de
 * 255, el insert fallaba y el error copiaba el token entero en laravel.log. Cualquier otra ruta
 * larga se recorta en vez de perder el registro.
 */
final class RutaParaLog
{
    public const LARGO = 255;

    public static function de(Request $request): string
    {
        $ruta = preg_replace('#^(api/privado/)[^/]+#', '$1{token}', $request->path());

        return mb_substr($ruta, 0, self::LARGO);
    }
}
