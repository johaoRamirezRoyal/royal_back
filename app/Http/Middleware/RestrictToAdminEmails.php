<?php

namespace App\Http\Middleware;

use App\Services\AdminManagement\BasesDatosService;
use Closure;
use Illuminate\Http\Request;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Los módulos de administración transversal (marcas por dominio, bases de datos vinculadas,
 * logs por dominio, elegir la connection activa — todos en `admin_management`) solo son
 * alcanzables para los correos exactos de `config('adminmanagement.emails')`
 * (ADMIN_MANAGEMENT_EMAILS) — allowlist fija, no un dominio de correo. Fail-closed: un
 * correo fuera de la lista (o sin correo) siempre devuelve 403, sin importar el perfil del
 * usuario — este chequeo va antes/además de PERFILES_PERMITIDOS en cada controller, no lo
 * reemplaza. Además la sesión tiene que ser del colegio de ese correo (ver `autorizado`). Corre dentro del grupo ya autenticado, así que `$request->user()` siempre existe.
 */
class RestrictToAdminEmails
{
    public function handle(Request $request, Closure $next)
    {
        if (! self::autorizado($request, $request->user()->correo)) {
            abort(response()->json([
                'error' => true,
                'error_type' => 'logic',
                'error_code' => 403,
                'message' => 'Este recurso solo es accesible para correos autorizados de administración.',
            ], 403));
        }

        return $next($request);
    }

    /**
     * Correo de la allowlist y sesión iniciada en la base del colegio de ese correo. Sin lo segundo,
     * un Super Admin de otro colegio se ponía en su cuenta un correo de la lista y administraba todos.
     * La base sale del token firmado, no de `database.default`: SwitchActiveConnection la cambia.
     * Reutilizado por SwitchActiveConnection.
     */
    public static function autorizado(Request $request, ?string $correo): bool
    {
        if (! self::esCorreoPermitido($correo)) {
            return false;
        }

        try {
            $origen = JWTAuth::setRequest($request)->parseToken()->getPayload()->get('db_connection') ?? 'mysql';
        } catch (Throwable) {
            return false;
        }

        return BasesDatosService::connectionDeCorreo(trim($correo)) === $origen;
    }

    private static function esCorreoPermitido(?string $correo): bool
    {
        if (!$correo) {
            return false;
        }

        return in_array(mb_strtolower(trim($correo)), config('adminmanagement.emails'), true);
    }
}
