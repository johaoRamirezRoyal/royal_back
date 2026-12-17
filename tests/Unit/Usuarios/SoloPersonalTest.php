<?php

namespace Tests\Unit\Usuarios;

use App\Http\Middleware\SoloPersonal;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Support\Permiso;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Las rutas que entregan datos de otros usuarios no las ve un acudiente ni un estudiante. */
class SoloPersonalTest extends TestCase
{
    public static function casos(): array
    {
        return [
            'acudiente en un listado' => ['ACUDIENTE', null, 403],
            'estudiante en un listado' => ['ESTUDIANTE', null, 403],
            'acudiente en la ficha de otro' => ['ACUDIENTE', 8, 403],
            'acudiente en la suya' => ['ACUDIENTE', 7, 200],
            'estudiante en la suya' => ['ESTUDIANTE', 7, 200],
            'docente en un listado' => ['DOCENTE', null, 200],
            'administrativo en la ficha de otro' => ['ADMINISTRATIVO', 8, 200],
        ];
    }

    #[DataProvider('casos')]
    public function test_quien_pasa(string $tipo, ?int $id, int $esperado): void
    {
        $usuario = (new Usuario)->forceFill(['id_user' => 7]);
        $usuario->setRelation('perfilRelacion', (new Perfil)->forceFill(['tipo' => $tipo]));

        $peticion = Request::create($id ? "/usuarios/$id" : '/usuarios');
        $peticion->setUserResolver(fn () => $usuario);
        $ruta = Route::get($id ? '/usuarios/{id}' : '/usuarios', fn () => null)->bind($peticion);
        $peticion->setRouteResolver(fn () => $ruta);

        $this->assertSame($esperado, (new SoloPersonal)->handle($peticion, fn () => response('ok'))->getStatusCode());
    }

    public function test_todas_las_rutas_que_listan_usuarios_lo_llevan(): void
    {
        $sinRegla = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true) && preg_match('#^api/usuarios(/|$)#', $r->uri()))
            ->reject(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => $m === 'personal' || str_starts_with($m, 'permiso:')))
            ->map(fn ($r) => substr($r->uri(), 4))->sort()->values()->all();

        // Lo propio y los catálogos. Una ruta nueva que entregue datos de usuarios lleva `personal` o `permiso`.
        $this->assertSame(['usuarios/firma', 'usuarios/mis-permisos', 'usuarios/niveles', 'usuarios/niveles-academicos', 'usuarios/perfiles'], $sinRegla);
    }

    public static function opciones(): array
    {
        return [
            'proveedores' => ['api/proveedores', [Permiso::PROVEEDORES]],
            'select de proveedores' => ['api/proveedores/select', [Permiso::PROVEEDORES, Permiso::COMPRAS_GESTION, Permiso::COMPRAS_VENTAS]],
            'lista de usuarios' => ['api/usuarios/paginados', Permiso::LISTAR_USUARIOS],
            'elegir responsable' => ['api/usuarios/select', Permiso::ELEGIR_RESPONSABLE],
            'inscripciones' => ['api/usuarios/inscripcionesUsuarios', Permiso::ADMISIONES_PERSONAL],
            'todos, paginados' => ['api/usuarios/all/general', [Permiso::USUARIOS, Permiso::BIBLIOTECA]],
            'todo el personal' => ['api/usuarios/all', [Permiso::USUARIOS]],
            'personal activo' => ['api/usuarios', [Permiso::USUARIOS]],
            'filtro' => ['api/usuarios/filtro', [Permiso::USUARIOS]],
            'usuarios activos' => ['api/usuarios/all/activos', [Permiso::COMPRAS_GESTION, Permiso::COMPRAS_VENTAS]],
        ];
    }

    #[DataProvider('opciones')]
    public function test_los_listados_piden_su_opcion(string $uri, array $opciones): void
    {
        $ruta = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri && in_array('GET', $r->methods(), true));

        $this->assertContains(Permiso::ruta($opciones), $ruta->gatherMiddleware());
    }
}
