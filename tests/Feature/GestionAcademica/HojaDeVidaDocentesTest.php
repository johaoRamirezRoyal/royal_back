<?php

namespace Tests\Feature\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\GestionAcademica\HojaDeVidaController;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Models\GestionAcademica\CargaAcademica;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Support\Permiso;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hoja de vida con la opción 225: ficha del estudiante y sus docentes (director de grupo primero
 * y los de la carga académica activa de su curso). Contra la base real, en una transacción (ver
 * Acudientes\BuscarAcudientesPorHijoTest).
 */
class HojaDeVidaDocentesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $env = file_get_contents(base_path('.env'));
        preg_match('/^DB_DATABASE=(.*)$/m', $env, $match);
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.database', trim($match[1] ?? 'laravel', " \t\n\r\0\x0B\"'"));
        DB::purge('mysql');
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /** Petición con las opciones ya cargadas (lo que hace el middleware `permiso`). */
    private function peticion(array $opciones, array $cuerpo = []): Request
    {
        $request = Request::create('/', 'POST', $cuerpo);
        $request->attributes->set('permisos_perfil', array_fill_keys($opciones, true));

        return $request;
    }

    public function test_trae_al_estudiante_y_a_sus_docentes_con_el_director_primero(): void
    {
        $curso = DB::table('curso')->whereNotNull('id_director')
            ->whereIn('id', DB::table('academico_carga_academica')->where('activo', 1)->select('id_curso'))
            ->first(['id', 'nombre', 'id_director']);
        if (! $curso) {
            $this->markTestSkipped('La base no tiene un curso con director y carga académica activa.');
        }

        $estudiante = Usuario::create([
            'documento' => '9999000400', 'nombre' => 'Est', 'apellido' => 'Zqxprueba', 'correo' => '9999000400@prueba.test',
            'perfil' => Perfil::idParaCrear(TipoPerfil::ESTUDIANTE), 'estado' => 'activo', 'pass' => 'x',
        ]);
        DB::table('usuarios')->where('id_user', $estudiante->id_user)->update(['id_curso' => $curso->id]);
        $mama = Usuario::create([
            'documento' => '9999000401', 'nombre' => 'Mama', 'apellido' => 'Zqxprueba', 'correo' => '9999000401@prueba.test', 'telefono' => '3000000401',
            'perfil' => Perfil::idParaCrear(TipoPerfil::ACUDIENTE), 'estado' => 'activo', 'pass' => 'x',
        ]);
        $exAcudiente = Usuario::create([
            'documento' => '9999000402', 'nombre' => 'Ex', 'apellido' => 'Zqxprueba', 'correo' => '9999000402@prueba.test',
            'perfil' => Perfil::idParaCrear(TipoPerfil::ACUDIENTE), 'estado' => 'activo', 'pass' => 'x',
        ]);
        EstudiantesPadre::create(['id_estudiante' => $estudiante->id_user, 'id_acudiente' => $mama->id_user, 'ciudad' => 'Barranquilla', 'responsable' => 1]);
        EstudiantesPadre::create(['id_estudiante' => $estudiante->id_user, 'id_acudiente' => $exAcudiente->id_user, 'activo' => 0]);

        $esperados = CargaAcademica::with('docenteAsignatura')->where('id_curso', $curso->id)->where('activo', 1)->get()
            ->map(fn ($c) => $c->id_docente_efectivo)->filter()->push($curso->id_director)->unique()->sort()->values()->all();

        $controller = app(HojaDeVidaController::class);
        $datos = $controller->estudiante($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR, Permiso::HOJA_DE_VIDA_ACUDIENTES]), $estudiante->id_user)->getData(true)['data'];
        // Sin la 226 la ficha no trae acudientes.
        $sinAcudientes = $controller->estudiante($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR]), $estudiante->id_user)->getData(true)['data'];
        $this->assertArrayNotHasKey('acudientes', $sinAcudientes);
        // Con la 226 sola: la ficha y sus acudientes, sin los docentes; y la lista.
        $soloAcudientes = $controller->estudiante($this->peticion([Permiso::HOJA_DE_VIDA_ACUDIENTES]), $estudiante->id_user)->getData(true)['data'];
        $this->assertArrayNotHasKey('docentes', $soloAcudientes);
        $this->assertSame([$mama->id_user], array_column($soloAcudientes['acudientes'], 'id_user'));
        $this->assertContains($estudiante->id_user, array_column($controller->estudiantes($this->peticion([Permiso::HOJA_DE_VIDA_ACUDIENTES]))->getData(true)['data'], 'id'));

        $this->assertSame('Est Zqxprueba', $datos['estudiante']['nombre']);
        $this->assertSame($curso->nombre, $datos['estudiante']['curso']);
        $this->assertSame($esperados, collect($datos['docentes'])->pluck('id_user')->sort()->values()->all());
        $this->assertSame($curso->id_director, $datos['docentes'][0]['id_user']);
        $this->assertTrue($datos['docentes'][0]['director']);
        // Acudientes con vínculo activo y sus datos (del usuario y del vínculo).
        $this->assertSame([$mama->id_user], array_column($datos['acudientes'], 'id_user'));
        $this->assertSame('3000000401', $datos['acudientes'][0]['telefono']);
        $this->assertSame('Barranquilla', $datos['acudientes'][0]['ciudad']);
        $this->assertTrue($datos['acudientes'][0]['responsable']);

        // Exportar: solo las secciones pedidas, una fila por estudiante–docente y estudiante–acudiente.
        $cuerpo = ['ids' => [$estudiante->id_user], 'incluir' => ['docentes', 'acudientes']];
        // Sin la 227 no exporta; con la 227 pero sin la 226, no exporta acudientes.
        $this->assertSame(403, $controller->exportar($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR, Permiso::HOJA_DE_VIDA_ACUDIENTES], $cuerpo))->getStatusCode());
        $this->assertSame(403, $controller->exportar($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR, Permiso::HOJA_DE_VIDA_EXPORTAR], $cuerpo))->getStatusCode());
        $exportado = $controller->exportar($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR, Permiso::HOJA_DE_VIDA_ACUDIENTES, Permiso::HOJA_DE_VIDA_EXPORTAR], $cuerpo))->getData(true)['data'];

        $this->assertArrayNotHasKey('estudiantes', $exportado);
        $this->assertCount(count($esperados), $exportado['docentes']);
        $this->assertSame('Director de grupo', $exportado['docentes'][0]['rol']);
        $this->assertSame([['Est Zqxprueba', 'Mama Zqxprueba', 'Sí', 'Barranquilla']], array_map(
            fn ($a) => [$a['estudiante'], $a['acudiente'], $a['responsable'], $a['ciudad']],
            $exportado['acudientes'],
        ));

        // Sin la 225 ni la 226 no entra, aunque tenga otras opciones de Gestión convivencial.
        $this->assertSame(403, $controller->estudiante($this->peticion([Permiso::OBSERVACIONES]), $estudiante->id_user)->getStatusCode());
        // Un id que no es de un estudiante activo: 404.
        $this->assertSame(404, $controller->estudiante($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR]), $curso->id_director)->getStatusCode());
        // El listado lo incluye.
        $lista = $controller->estudiantes($this->peticion([Permiso::HOJA_DE_VIDA_CONSULTAR]))->getData(true)['data'];
        $this->assertContains($estudiante->id_user, array_column($lista, 'id'));
    }
}
