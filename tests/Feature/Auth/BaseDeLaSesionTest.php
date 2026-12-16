<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\AuthController;
use App\Http\Middleware\JwtFromCookie;
use App\Models\Usuarios\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * La sesión de un colegio se resuelve en su base, llegue el token por cookie o por header: por
 * header entraba como el usuario de Royal con el mismo id. Bases sqlite en memoria.
 */
class BaseDeLaSesionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['mysql' => 'De Royal', 'sami_play' => 'De Play'] as $connection => $nombre) {
            config(["database.connections.{$connection}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($connection);
            $this->assertSame('sqlite', DB::connection($connection)->getDriverName()); // nunca la base real
            Schema::connection($connection)->create('usuarios', function (Blueprint $t) {
                $t->integer('id_user');
                $t->string('nombre');
            });
            DB::connection($connection)->table('usuarios')->insert(['id_user' => 5, 'nombre' => $nombre]);
        }
        config(['database.default' => 'mysql']);
    }

    public static function casos(): array
    {
        return [
            'Play por cookie' => ['sami_play', 'cookie', 'De Play'],
            'Play por header' => ['sami_play', 'header', 'De Play'],
            'Royal por cookie' => ['mysql', 'cookie', 'De Royal'],
            'Royal por header' => ['mysql', 'header', 'De Royal'],
            'sin claim por header' => [null, 'header', 'De Royal'],
        ];
    }

    #[DataProvider('casos')]
    public function test_el_usuario_sale_de_la_base_de_su_sesion(?string $connection, string $via, string $esperado): void
    {
        JWTAuth::factory()->emptyClaims();
        $token = JWTAuth::claims(['system' => 'general', 'user_id' => 5] + ($connection ? ['db_connection' => $connection] : []))
            ->fromUser((new Usuario)->forceFill(['id_user' => 5]));

        $request = Request::create('/api/perfil', 'GET', [], $via === 'cookie' ? ['token' => $token] : []);
        if ($via === 'header') {
            $request->headers->set('Authorization', "Bearer {$token}");
        }
        $this->app->instance('request', $request);

        $nombre = null;
        (new JwtFromCookie)->handle($request, function () use (&$nombre) {
            $nombre = Auth::guard('api')->user()?->nombre;

            return response('ok');
        });

        $this->assertSame($esperado, $nombre);
    }

    public function test_check_de_admisiones_usa_la_base_de_su_cookie(): void
    {
        JWTAuth::factory()->emptyClaims();
        $token = JWTAuth::claims(['system' => 'admissions', 'user_id' => 5, 'db_connection' => 'sami_play'])
            ->fromUser((new Usuario)->forceFill(['id_user' => 5]));

        $usuario = (new ReflectionMethod(AuthController::class, 'usuarioDeAdmisiones'))->invoke(app(AuthController::class), $token);

        $this->assertSame('De Play', $usuario->nombre);
    }
}
