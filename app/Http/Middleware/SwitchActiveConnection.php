<?php

namespace App\Http\Middleware;

use App\Services\AdminManagement\BasesDatosService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use App\Support\Permiso;

/**
 * Infraestructura para el multi-tenant a futuro: un Super Admin de la allowlist de
 * administración (config('adminmanagement.emails')) puede elegir, vía
 * `/api/admin-management/bases-datos/conexion-activa` (BasesDatosController), qué
 * connection usar como `database.default` durante sus propias peticiones — todo modelo que
 * NO declare `$connection` explícito (la inmensa mayoría: Usuario, Inventario, académico,
 * ...) empieza a resolver contra esa connection en su lugar. Los modelos de
 * `admin_management` (MarcaDominio, LogDominio, BaseDatosNombre, ConexionActiva) declaran
 * su connection explícita y NO se ven afectados — es a propósito, son tablas transversales,
 * no datos de un tenant.
 *
 * Solo afecta la petición actual (Config::set no persiste entre requests en PHP-FPM/
 * artisan serve) y solo la de ESE Super Admin — nunca la de otros usuarios concurrentes.
 * Hoy solo existen `mysql` y `admin_management` como connections reales, y esta última no
 * tiene tablas de negocio: elegirla rompe la mayoría de los módulos hasta que existan
 * bases operativas reales por tenant — comportamiento esperado, no un bug de este
 * middleware.
 *
 * El `id_user` de la sesión es de la base de origen: en otra base no existe (falla la FK al
 * guardar) o es de otra persona (quedaría como autora). Por eso, con la base cambiada, la
 * petición sigue como la cuenta de Super Admin activa con el mismo correo en esa base; sin
 * ella, solo se puede consultar.
 */
class SwitchActiveConnection
{
    private const PERFIL_SUPER_ADMIN = Permiso::PERFIL_SUPER_ADMIN;

    /** Guardan con el id de origen: administración transversal (incluye volver a la base propia) y sesión. */
    private const RUTAS_CON_ID_DE_ORIGEN = ['api/admin-management/*', 'api/branding', 'api/branding/*', 'api/auth/*'];

    public function __construct(private BasesDatosService $basesDatosService)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (
            $user
            && $user->perfil === self::PERFIL_SUPER_ADMIN
            && RestrictToAdminEmails::autorizado($request, $user->correo)
        ) {
            $connection = $this->basesDatosService->conexionActiva($user->id_user);

            if ($connection !== 'mysql') {
                // La de su institución la puso JwtFromCookie; si cambia, el indicador del
                // frontend lo avisa (UsuarioResource `base_datos.cambiada`).
                $propia = config('database.default');
                Config::set('database.default', $connection);
                $request->attributes->set('base_datos_cambiada', $connection !== $propia);

                if ($connection !== $propia && ($rechazo = $this->usarCuentaDeEsaBase($request, $user->correo, $connection))) {
                    return $rechazo;
                }
            }
        }

        return $next($request);
    }

    /** Deja como usuario de la petición a la cuenta equivalente; devuelve el rechazo si no hay y se intenta guardar. */
    private function usarCuentaDeEsaBase(Request $request, string $correo, string $connection): ?JsonResponse
    {
        // `auth/check` sí cambia: el frontend debe conocer el mismo id con el que responde la API.
        if ($request->is(...self::RUTAS_CON_ID_DE_ORIGEN) && ! $request->is('api/auth/check')) {
            return null;
        }

        if ($cuenta = $this->basesDatosService->superAdminPorCorreo($correo, $connection)) {
            Auth::setUser($cuenta);

            return null;
        }

        if ($request->isMethodSafe()) {
            return null;
        }

        return response()->json([
            'error' => true,
            'error_type' => 'logic',
            'error_code' => 403,
            'message' => 'Tu usuario no existe como Super Admin en este colegio: solo puedes consultar. Para guardar cambios, entra con una cuenta de allí.',
        ], 403);
    }
}
