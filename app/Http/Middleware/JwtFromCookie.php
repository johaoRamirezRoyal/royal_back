<?php

namespace App\Http\Middleware;

use App\Services\AdminManagement\BasesDatosService;
use App\Services\AdminManagement\LlaveMaestraService;
use App\Services\Cloudinary\ArchivosPrivados;
use App\Services\Auth\SesionesActivasService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Token;

class JwtFromCookie
{
    public function handle(Request $request, Closure $next)
    {
        $token = null;

        // api/privado: el token de la URL dice para qué sistema se emitió y se usa la cookie de
        // ese sistema (con las dos abiertas, X-Sistema no llega en un <a href>). La otra cookie
        // nunca lo canjea: ArchivosPrivados::canjear exige el mismo usuario y sesión.
        // api/public NO acepta la del acudiente: recibe una ruta cualquiera.
        if ($request->is('api/privado/*')) {

            $sistema = ArchivosPrivados::leerToken((string) $request->route('token'))['sistema'] ?? null;
            $token = match ($sistema) {
                'general' => $request->cookie('token'),
                'admissions' => $request->cookie('admissions_token'),
                default => null,
            };

        } elseif ($request->is('api/compartido/*') || $request->is('api/auth/logout')) {

            // /api/auth/logout es compartido entre ambos sistemas (ver
            // AuthController::logout, que ya elige la cookie a invalidar según
            // ?system=) — necesita poder resolver auth('api')->user() con
            // cualquiera de las dos cookies, no solo la del sistema general.
            $token = $this->tokenCompartido($request);

        } elseif ($request->is('api/admisiones/*')) {

            $token = $request->cookie('admissions_token');

        } else {

            $token = $request->cookie('token');

        }

        if ($token && ! $request->headers->has('Authorization')) {

            try {

                $payload = JWTAuth::setToken($token)->getPayload();

                Log::debug('JwtFromCookie: token válido, system=' . ($payload->get('system') ?? 'sin system'));

                // Multi-tenant: switchea `database.default` a la base del tenant ANTES de que
                // cualquier modelo (empezando por la resolución de $request->user() vía el
                // guard JWT) toque la DB — Usuario/LogActividad ya resuelven su connection
                // dinámicamente contra `database.default` (ver Usuario::__construct). Aplica a
                // ambos sistemas: el general (elegido al login por email, ver
                // AuthServices::resolverUsuarioMultiTenant) y admisiones (elegido por el slug
                // de colegio en la URL al momento del login del acudiente, ver
                // ResolveColegioAdmision + JwtService::generateAdmissionsToken). Un token de
                // admisiones sin el claim (emitido antes de este cambio, o por
                // TokenExchangeController en el puente admin->admisiones) cae a 'mysql'.
                if (in_array($payload->get('system'), ['general', 'admissions'], true)) {
                    // Payload::get() no soporta un segundo argumento de default (ver
                    // vendor/tymon/jwt-auth/src/Payload.php) — devuelve null si el claim no
                    // existe (tokens emitidos antes de este cambio).
                    $connection = $payload->get('db_connection') ?? 'mysql';

                    if (BasesDatosService::esConnectionValida($connection)) {
                        Config::set('database.default', $connection);
                    }
                }

                $request->headers->set(
                    'Authorization',
                    'Bearer '.$token
                );

            } catch (\Exception $e) {

                Log::error(
                    'Token JWT inválido: '.$e->getMessage()
                );
            }
        } else {
            Log::debug('JwtFromCookie: no se setea Authorization', [
                'token_is_null' => is_null($token),
                'has_authorization' => $request->headers->has('Authorization'),
            ]);
        }

        $this->cortarSesionCerrada($request);

        return $next($request);
    }

    /**
     * Una sesión cerrada deja de autenticar aunque su JWT no haya vencido: por llave maestra
     * (logout o cierre desde administración, ver LlaveMaestraService::sesionVigente) o por
     * entrar en más dispositivos de los permitidos (ver SesionesActivasService). Se invalida y
     * se quita el header, y auth:api responde 401. Lee el token con el mismo parser que el
     * guard (solo el header, ver AppServiceProvider), así no se salta mandándolo por otro lado.
     */
    private function cortarSesionCerrada(Request $request): void
    {
        $token = JWTAuth::parser()->setRequest($request)->parseToken();

        if (! $token) {
            return;
        }

        try {
            // Sin revisar la lista negra (eso ya lo hace el guard): corre en cada petición.
            $payload = JWTAuth::manager()->decode(new Token($token), false);
        } catch (\Exception $e) {
            return;
        }

        $connection = (string) ($payload->get('db_connection') ?? 'mysql');
        $idUser = (int) $payload->get('user_id');

        if ($payload->get('via_llave_maestra')) {
            $llaveId = $payload->get('llave_maestra_id');
            $cerrada = ! app(LlaveMaestraService::class)->sesionVigente($connection, $idUser, $llaveId === null ? null : (int) $llaveId);
        } else {
            // Sin sid: token de admisiones o emitido antes del máximo de dispositivos.
            $sid = $payload->get('sid');
            $cerrada = $sid !== null && app(SesionesActivasService::class)->cerrada($connection, $idUser, (string) $sid);
        }

        if (! $cerrada) {
            return;
        }

        try {
            JWTAuth::setToken($token)->invalidate();
        } catch (\Exception $e) {
            // Ya en la lista negra: igual se quita el header.
        }

        $request->headers->remove('Authorization');
    }

    /**
     * /api/compartido sirve a los dos sistemas: se usa la cookie del sistema de la página que
     * llama (header X-Sistema que pone apiFetch). Sin header, el orden de siempre. Antes se
     * prefería siempre la de admisiones, y con una sesión de acudiente abierta en el mismo
     * navegador las páginas del personal hablaban como ese acudiente. El header solo elige
     * entre las cookies que ya tiene el navegador: no da acceso a nada nuevo.
     */
    public function tokenCompartido(Request $request): ?string
    {
        $general = $request->cookie('token');
        $admisiones = $request->cookie('admissions_token');

        return $request->header('X-Sistema') === 'general'
            ? ($general ?? $admisiones)
            : ($admisiones ?? $general);
    }
}
