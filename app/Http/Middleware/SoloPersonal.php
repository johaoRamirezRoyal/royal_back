<?php

namespace App\Http\Middleware;

use App\Enums\TipoPerfil;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Datos de otras personas: un acudiente o un estudiante no los ve, aunque tenga sesión del sistema
 * general (el portal para padres la usa). En una ruta con {id}, sí los suyos.
 */
class SoloPersonal
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if (! $usuario || ($usuario->esTipo(TipoPerfil::ACUDIENTE, TipoPerfil::ESTUDIANTE)
            && (string) $request->route('id') !== (string) $usuario->id_user)) {
            return response()->json(['error' => true, 'message' => 'No tienes permiso para esta acción.'], 403);
        }

        return $next($request);
    }
}
