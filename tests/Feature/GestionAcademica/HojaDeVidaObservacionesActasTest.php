<?php

namespace Tests\Feature\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\GestionAcademica\ActasEstudianteController;
use App\Http\Controllers\GestionAcademica\ObservacionEstudianteController;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Support\Permiso;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 228 «Hoja de vida — Consultar observaciones» y 229 «Hoja de vida — Consultar actas»: ven todas
 * las de un estudiante, pero no abren el listado general. Contra la base real, en una transacción
 * (ver HojaDeVidaDocentesTest).
 */
class HojaDeVidaObservacionesActasTest extends TestCase
{
    private Usuario $administrativo;

    private Usuario $estudiante;

    protected function setUp(): void
    {
        parent::setUp();

        $env = file_get_contents(base_path('.env'));
        preg_match('/^DB_DATABASE=(.*)$/m', $env, $match);
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.database', trim($match[1] ?? 'laravel', " \t\n\r\0\x0B\"'"));
        DB::purge('mysql');
        DB::beginTransaction();

        $this->administrativo = Usuario::create([
            'documento' => '9999000500', 'nombre' => 'Adm', 'apellido' => 'Zqxprueba', 'correo' => '9999000500@prueba.test',
            'perfil' => Perfil::idParaCrear(TipoPerfil::ADMINISTRATIVO), 'estado' => 'activo', 'pass' => 'x',
        ]);
        $this->estudiante = Usuario::create([
            'documento' => '9999000501', 'nombre' => 'Est', 'apellido' => 'Zqxprueba', 'correo' => '9999000501@prueba.test',
            'perfil' => Perfil::idParaCrear(TipoPerfil::ESTUDIANTE), 'estado' => 'activo', 'pass' => 'x',
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /** Petición GET a `$uri`, con su ruta resuelta, el usuario y las opciones ya cargadas (lo que hace el middleware `permiso`). */
    private function peticion(string $uri, array $opciones): Request
    {
        $request = Request::create($uri, 'GET');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
        $request->attributes->set('permisos_perfil', array_fill_keys($opciones, true));
        // Después de registrarla: al registrarla, Auth le cambia el resolvedor del usuario.
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => $this->administrativo);

        return $request;
    }

    public function test_la_228_ve_todas_las_observaciones_de_un_estudiante(): void
    {
        $id = $this->estudiante->id_user;
        $peticion = $this->peticion("/api/gestion-convivencial/observaciones/estudiantes/{$id}/acta", [Permiso::HOJA_DE_VIDA_OBSERVACIONES]);
        $acta = app(ObservacionEstudianteController::class)->acta($peticion, $id)->getData(true);

        $this->assertFalse($acta['error'] ?? false, $acta['message'] ?? '');
        $this->assertTrue($acta['data']['ver_todas']);
        $this->assertFalse($acta['data']['puede_registrar']);

        // El buscador general no se abre: sin otras opciones, no lista a nadie.
        $peticion = $this->peticion('/api/gestion-convivencial/observaciones/estudiantes?todos=1', [Permiso::HOJA_DE_VIDA_OBSERVACIONES]);
        $this->assertSame([], app(ObservacionEstudianteController::class)->estudiantes($peticion)->getData(true)['data']);
    }

    public function test_la_229_ve_las_actas_de_un_estudiante_y_no_el_listado(): void
    {
        $controller = app(ActasEstudianteController::class);
        $soloHoja = [Permiso::HOJA_DE_VIDA_ACTAS];

        $deUno = $controller->index($this->peticion("/api/gestion-academica/actas?id_estudiante={$this->estudiante->id_user}", $soloHoja));
        $this->assertSame(200, $deUno->getStatusCode());
        $this->assertSame(200, $controller->filtros($this->peticion('/api/gestion-academica/actas/filtros', $soloHoja))->getStatusCode());
        // El listado general y las gráficas, no.
        $this->assertSame(403, $controller->index($this->peticion('/api/gestion-academica/actas', $soloHoja))->getStatusCode());
        $this->assertSame(403, $controller->estadisticas($this->peticion('/api/gestion-academica/actas/estadisticas', $soloHoja))->getStatusCode());
    }
}
