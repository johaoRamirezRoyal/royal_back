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

        $this->aplicarSesion($request);

        return $next($request);
    }

    /**
     * Fija la base del colegio de la sesión y corta las cerradas.
     *
     * Una sesión cerrada deja de autenticar aunque su JWT no haya vencido: por llave maestra
     * (logout o cierre desde administración, ver LlaveMaestraService::sesionVigente) o por
     * entrar en más dispositivos de los permitidos (ver SesionesActivasService). Se invalida y
     * se quita el header, y auth:api responde 401. Lee el token con el mismo parser que el
     * guard (solo el header, ver AppServiceProvider), así no se salta mandándolo por otro lado.
     */
    private function aplicarSesion(Request $request): void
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

        // Multi-tenant: la base del colegio de la sesión, ANTES de que cualquier modelo (empezando por
        // $request->user() del guard JWT) toque la BD — Usuario/LogActividad resuelven su connection
        // contra `database.default` (ver Usuario::__construct). Sale del token con el que autentica el
        // guard, venga de la cookie o del header: cuando solo se miraba la cookie, un token de otro
        // colegio mandado por header se buscaba en la base por defecto y entraba como el usuario de
        // Royal con su mismo id. Un token sin el claim cae a 'mysql'.
        if (BasesDatosService::esConnectionValida($connection)) {
            Config::set('database.default', $connection);
        }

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
