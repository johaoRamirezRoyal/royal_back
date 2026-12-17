<?php

namespace Tests\Unit\AdminManagement;

use App\Http\Middleware\RestrictToAdminEmails;
use App\Http\Middleware\SwitchActiveConnection;
use App\Models\Usuarios\Usuario;
use App\Services\AdminManagement\BasesDatosService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * `base_datos_cambiada`: el aviso ámbar del indicador del frontend (UsuarioResource `base_datos`)
 * sale solo cuando la base elegida en "Bases de datos" no es la de la institución del Super Admin.
 * Con la base cambiada, la petición sigue como su cuenta en esa base (mismo correo); sin ella, solo consulta.
 */
class SwitchActiveConnectionTest extends TestCase
{
    /** Pone en la petición un token real, iniciado en la base `$origen`. */
    private function conSesionDe(string $origen, Request $request, Usuario $usuario): void
    {
        JWTAuth::factory()->emptyClaims();
        $request->headers->set('Authorization', 'Bearer '.JWTAuth::claims(['db_connection' => $origen])->fromUser($usuario));
    }

    private function correr(string $propia, string $elegida): Request
    {
        // El correo autorizado es del colegio donde se inició sesión.
        $correo = $propia === 'mysql' ? 'admin@royalschool.edu.co' : 'admin@colegiohebreounion.edu.co';
        config(['adminmanagement.emails' => [$correo], 'database.default' => $propia]);

        $servicio = Mockery::mock(BasesDatosService::class);
        $servicio->shouldReceive('conexionActiva')->andReturn($elegida);
        $servicio->shouldReceive('superAdminPorCorreo')->andReturnNull();

        $usuario = new Usuario();
        $usuario->id_user = 1;
        $usuario->perfil = 1;
        $usuario->correo = $correo;

        $request = Request::create('/api/auth/check');
        $request->setUserResolver(fn () => $usuario);
        $this->conSesionDe($propia, $request, $usuario);

        (new SwitchActiveConnection($servicio))->handle($request, fn () => response('ok'));

        return $request;
    }

    public function test_marca_cambiada_si_la_base_elegida_no_es_la_propia(): void
    {
        $request = $this->correr('mysql', 'sami_hebreo');

        $this->assertSame('sami_hebreo', config('database.default'));
        $this->assertTrue($request->attributes->get('base_datos_cambiada'));
    }

    public function test_no_marca_cambiada_si_eligio_su_propia_base(): void
    {
        $request = $this->correr('sami_hebreo', 'sami_hebreo');

        $this->assertSame('sami_hebreo', config('database.default'));
        $this->assertFalse($request->attributes->get('base_datos_cambiada', false));
    }

    public function test_sin_eleccion_no_cambia_nada(): void
    {
        $request = $this->correr('sami_hebreo', 'mysql'); // conexionActiva devuelve mysql si no eligió ninguna

        $this->assertSame('sami_hebreo', config('database.default'));
        $this->assertNull($request->attributes->get('base_datos_cambiada'));
    }

    /** Petición de un Super Admin (id 1 en su base) operando en sami_play; devuelve [status, id con el que siguió]. */
    private function enOtraBase(string $metodo, string $ruta, array $cuentas): array
    {
        config([
            'adminmanagement.emails' => ['admin@royalschool.edu.co'],
            'database.default' => 'mysql',
            'database.connections.sami_play' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('sami_play');
        $this->assertSame('sqlite', DB::connection('sami_play')->getDriverName()); // nunca la base real
        Schema::connection('sami_play')->create('usuarios', function (Blueprint $t) {
            $t->integer('id_user');
            $t->string('correo');
            $t->integer('perfil');
            $t->string('estado');
        });
        DB::connection('sami_play')->table('usuarios')->insert($cuentas);

        $servicio = Mockery::mock(BasesDatosService::class)->makePartial();
        $servicio->shouldReceive('conexionActiva')->with(1)->andReturn('sami_play');

        Auth::setUser((new Usuario)->forceFill(['id_user' => 1, 'perfil' => 1, 'correo' => 'admin@royalschool.edu.co']));
        $request = Request::create($ruta, $metodo);
        $request->setUserResolver(fn () => Auth::user());
        $this->conSesionDe('mysql', $request, Auth::user());

        $id = null;
        $respuesta = (new SwitchActiveConnection($servicio))->handle($request, function (Request $r) use (&$id) {
            $id = $r->user()->id_user;

            return response('ok');
        });

        return [$respuesta->getStatusCode(), $id];
    }

    public function test_en_otra_base_sigue_como_su_cuenta_de_alli(): void
    {
        $cuentas = [
            ['id_user' => 1, 'correo' => 'otra@persona.co', 'perfil' => 3, 'estado' => 'activo'], // mismo id, otra persona
            ['id_user' => 70, 'correo' => 'admin@royalschool.edu.co', 'perfil' => 1, 'estado' => 'inactivo'],
            ['id_user' => 77, 'correo' => 'admin@royalschool.edu.co', 'perfil' => 1, 'estado' => 'activo'],
        ];

        $this->assertSame([200, 77], $this->enOtraBase('PUT', '/api/gestion-academica/notas/ajuste', $cuentas));
        $this->assertSame([200, 77], $this->enOtraBase('GET', '/api/auth/check', $cuentas));
        $this->assertSame([200, 1], $this->enOtraBase('DELETE', '/api/admin-management/bases-datos/conexion-activa', $cuentas), 'Volver a su base usa el id de origen.');
    }

    public function test_sin_cuenta_de_super_admin_en_esa_base_solo_consulta(): void
    {
        $cuentas = [['id_user' => 77, 'correo' => 'admin@royalschool.edu.co', 'perfil' => 3, 'estado' => 'activo']];

        $this->assertSame([403, null], $this->enOtraBase('PUT', '/api/gestion-academica/notas/ajuste', $cuentas));
        $this->assertSame([200, 1], $this->enOtraBase('GET', '/api/gestion-academica/notas/curso', $cuentas));
        $this->assertSame([200, 1], $this->enOtraBase('DELETE', '/api/admin-management/bases-datos/conexion-activa', $cuentas));
        $this->assertSame([200, 1], $this->enOtraBase('POST', '/api/auth/logout', $cuentas));
    }

    public function test_la_lista_de_administradores_exige_la_sesion_del_colegio_de_ese_correo(): void
    {
        config(['adminmanagement.emails' => ['admin@royalschool.edu.co', 'admin@gmail.com']]);
        $autorizado = function (?string $origen, string $correo): bool {
            $request = Request::create('/api/admin-management/llaves-maestras', 'POST');
            if ($origen) {
                $this->conSesionDe($origen, $request, (new Usuario)->forceFill(['id_user' => 1]));
            }

            return RestrictToAdminEmails::autorizado($request, $correo);
        };

        $this->assertTrue($autorizado('mysql', 'admin@royalschool.edu.co'));
        $this->assertFalse($autorizado('sami_play', 'admin@royalschool.edu.co'), 'Un Super Admin de Play que se puso ese correo.');
        $this->assertFalse($autorizado('mysql', 'otro@royalschool.edu.co'));
        $this->assertFalse($autorizado('mysql', 'admin@gmail.com'), 'Sin dominio institucional no hay colegio que comprobar.');
        $this->assertFalse($autorizado(null, 'admin@royalschool.edu.co'), 'Sin token.');
    }
}
