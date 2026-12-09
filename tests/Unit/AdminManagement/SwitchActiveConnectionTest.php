<?php

namespace Tests\Unit\AdminManagement;

use App\Http\Middleware\SwitchActiveConnection;
use App\Models\Usuarios\Usuario;
use App\Services\AdminManagement\BasesDatosService;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

/**
 * `base_datos_cambiada`: el aviso ámbar del indicador del frontend (UsuarioResource `base_datos`)
 * sale solo cuando la base elegida en "Bases de datos" no es la de la institución del Super Admin.
 */
class SwitchActiveConnectionTest extends TestCase
{
    private function correr(string $propia, string $elegida): Request
    {
        config(['adminmanagement.emails' => ['admin@x.co'], 'database.default' => $propia]);

        $servicio = Mockery::mock(BasesDatosService::class);
        $servicio->shouldReceive('conexionActiva')->andReturn($elegida);

        $usuario = new Usuario();
        $usuario->id_user = 1;
        $usuario->perfil = 1;
        $usuario->correo = 'admin@x.co';

        $request = Request::create('/api/auth/check');
        $request->setUserResolver(fn () => $usuario);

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
}
