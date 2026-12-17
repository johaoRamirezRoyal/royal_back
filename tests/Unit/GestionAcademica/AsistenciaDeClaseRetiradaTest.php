<?php

namespace Tests\Unit\GestionAcademica;

use App\Http\Controllers\GestionAcademica\GestionAcademicaController;
use App\Http\Requests\GestionAcademica\AsistenciaClaseLoteRequest;
use App\Http\Requests\GestionAcademica\AsistenciaClaseRequest;
use App\Http\Requests\GestionAcademica\AsistenciaEstudianteRequest;
use App\Models\Usuarios\Usuario;
use App\Services\GestionAcademica\AsistenciaClaseService;
use App\Services\GestionAcademica\ConsultaAsistenciaClaseService;
use App\Services\GestionAcademica\DocenteHorarioService;
use App\Services\GestionAcademica\HorarioClaseService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Quitar un bloque del horario no pierde su asistencia: sale de «Mi horario», pero sigue en la
 * Consulta de asistencias y en el historial del docente. Tablas creadas a mano en sqlite en memoria.
 */
class AsistenciaDeClaseRetiradaTest extends TestCase
{
    private const DOCENTE = 7;

    protected function setUp(): void
    {
        parent::setUp();

        // MySQL lo trae; el sqlite de algunas versiones de PHP no.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$partes) => implode('', $partes));

        $tabla = fn (string $nombre, array $columnas) => Schema::create($nombre, function (Blueprint $t) use ($columnas) {
            foreach ($columnas as $columna) {
                $t->string($columna)->nullable();
            }
        });
        $tabla('usuarios', ['id_user', 'nombre', 'apellido', 'perfil', 'estado', 'id_curso', 'documento', 'foto_carnet', 'correo']);
        $tabla('perfiles', ['id_perfil', 'tipo']);
        $tabla('nivel_academico', ['id', 'nombre']);
        $tabla('curso', ['id', 'nombre', 'id_nivel', 'modalidad_asistencia']);
        $tabla('dias_semana', ['id', 'nombre', 'abreviatura', 'orden']);
        $tabla('academico_asignatura', ['id', 'nombre', 'codigo', 'abreviatura', 'color', 'activo']);
        $tabla('academico_docente_asignatura', ['id', 'id_docente', 'id_asignatura', 'activo']);
        $tabla('academico_carga_academica', ['id', 'id_docente_asignatura', 'id_docente', 'id_curso', 'activo']);
        $tabla('academico_esquema_horario', ['id', 'nombre', 'id_nivel', 'id_anio_escolar']);
        $tabla('academico_franja_horaria', ['id', 'id_esquema', 'id_dia_semana', 'hora_inicio', 'hora_fin', 'orden', 'asignable', 'color', 'etiqueta']);
        $tabla('academico_asistencia_clase', ['id', 'id_horario_clase', 'fecha', 'estado', 'observacion']);
        $tabla('academico_asistencia_estudiante', ['id', 'id_asistencia_clase', 'id_alumno', 'estado']);
        Schema::create('academico_horario_clase', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_carga_academica')->nullable();
            $t->integer('id_franja_horaria');
            $t->string('tipo');
            $t->string('descripcion')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('usuarios')->insert(['id_user' => self::DOCENTE, 'nombre' => 'Ana', 'apellido' => 'Ruiz']);
        DB::table('curso')->insert(['id' => 1, 'nombre' => 'Primero A']);
        DB::table('dias_semana')->insert(['id' => 1, 'nombre' => 'Lunes', 'orden' => 1]);
        DB::table('academico_asignatura')->insert(['id' => 1, 'nombre' => 'Álgebra', 'activo' => 1]);
        DB::table('academico_docente_asignatura')->insert(['id' => 1, 'id_docente' => self::DOCENTE, 'id_asignatura' => 1, 'activo' => 1]);
        DB::table('academico_carga_academica')->insert(['id' => 1, 'id_docente_asignatura' => 1, 'id_curso' => 1, 'activo' => 1]);
        DB::table('academico_esquema_horario')->insert(['id' => 1, 'nombre' => 'Primaria', 'id_anio_escolar' => 1]);
        foreach ([1 => '07:00:00', 2 => '08:00:00'] as $id => $hora) {
            DB::table('academico_franja_horaria')->insert(['id' => $id, 'id_esquema' => 1, 'id_dia_semana' => 1, 'hora_inicio' => $hora, 'hora_fin' => '09:00:00', 'orden' => $id, 'asignable' => 1]);
            DB::table('academico_horario_clase')->insert(['id' => $id, 'id_carga_academica' => 1, 'id_franja_horaria' => $id, 'tipo' => 'CLASE']);
        }
        DB::table('academico_asistencia_clase')->insert(['id' => 1, 'id_horario_clase' => 1, 'fecha' => '2026-12-07', 'estado' => 'DICTADA']);
    }

    private function horario(bool $historial = false): array
    {
        $r = app(DocenteHorarioService::class)->misHorarios(self::DOCENTE, $historial);
        $this->assertFalse($r['error']);

        return collect($r['data'])->map(fn ($b) => [$b['id'], (bool) ($b['retirado'] ?? false)])->all();
    }

    public function test_la_clase_retirada_sale_del_horario_y_queda_en_consulta_e_historial(): void
    {
        $this->assertFalse(app(HorarioClaseService::class)->eliminarHorarios([1])['error']);

        $this->assertSame([[2, false]], $this->horario());
        $this->assertSame([[2, false], [1, true]], $this->horario(historial: true));

        $consulta = app(ConsultaAsistenciaClaseService::class)->listar([]);
        $this->assertFalse($consulta['error'], $consulta['message']);
        $this->assertStringContainsString('Primero A', json_encode($consulta['data']));
    }

    public function test_el_excel_no_mezcla_la_clase_desactivada_con_la_que_tomo_su_hora(): void
    {
        DB::table('academico_carga_academica')->update(['activo' => 0]);
        DB::table('curso')->insert(['id' => 2, 'nombre' => 'Segundo B']);
        DB::table('academico_carga_academica')->insert(['id' => 2, 'id_docente_asignatura' => 1, 'id_curso' => 2, 'activo' => 1]);
        $this->assertFalse(app(HorarioClaseService::class)->añadirHorarioClase(['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 2])['error']);

        // Como lo pide HorarioExcelService.
        $bloques = app(HorarioClaseService::class)->verHorario(self::DOCENTE, null, null, null, false, true)['data'];
        $this->assertSame([2], $bloques->pluck('id_carga_academica')->all());
    }

    public function test_un_docente_solo_escribe_la_asistencia_de_sus_clases(): void
    {
        $servicio = app(AsistenciaClaseService::class);

        $this->assertNull($servicio->rechazoSiEsAjena(self::DOCENTE, [1, 2]));
        $this->assertNull($servicio->rechazoSiEsAjena(self::DOCENTE, idsSesion: [1]));
        $this->assertSame(403, $servicio->rechazoSiEsAjena(8, [1])['status']);
        $this->assertSame(403, $servicio->rechazoSiEsAjena(8, idsSesion: [1])['status']);
        $this->assertSame(403, $servicio->rechazoSiEsAjena(self::DOCENTE, [1, 99])['status']);
        $this->assertSame(403, $servicio->rechazoSiEsAjena(self::DOCENTE)['status']);

        // Una clase que ya no está en su horario sigue siendo suya.
        app(HorarioClaseService::class)->eliminarHorarios([1]);
        $this->assertNull($servicio->rechazoSiEsAjena(self::DOCENTE, [1]));
    }

    public static function rutasDeAsistencia(): array
    {
        $estudiantes = [['id_alumno' => 5, 'estado' => 'AUSENTE']];

        return [
            'crear clase' => ['crearAsistenciaClase', AsistenciaClaseRequest::class, ['id_horario_clase' => 2, 'fecha' => '2026-12-14', 'estado' => 'DICTADA']],
            'actualizar clase' => ['actualizarAsistenciaClase', AsistenciaClaseRequest::class, ['id' => 1, 'estado' => 'CANCELADA']],
            'guardar lote' => ['guardarAsistenciaClaseLote', AsistenciaClaseLoteRequest::class, ['ids_horario_clase' => [1], 'fecha' => '2026-12-07', 'estado' => 'CANCELADA']],
            'crear estudiantes' => ['crearAsistenciaEstudiantes', AsistenciaEstudianteRequest::class, ['id_asistencia_clase' => 1, 'estudiantes' => $estudiantes]],
            'ver estudiantes de una clase' => ['verAsistenciasEstudiantes', Request::class, ['id_horario_clase' => 1, 'fecha' => '2026-12-07']],
            'lista del curso' => ['verEstudiantesClase', Request::class, ['id_horario_clase' => 1]],
            'ver estudiantes de una sesión' => ['verAsistenciasEstudiantes', Request::class, ['id_clase' => 1]],
            'ver un estudiante sin decir la clase' => ['verAsistenciasEstudiantes', Request::class, ['id_estudiante' => 5]],
            'eliminar estudiantes' => ['eliminarAsistenciaEstudiante', Request::class, ['ids' => [1]]],
        ];
    }

    #[DataProvider('rutasDeAsistencia')]
    public function test_cada_ruta_rechaza_la_clase_de_otro_docente(string $metodo, string $clase, array $datos): void
    {
        DB::table('academico_asistencia_estudiante')->insert(['id' => 1, 'id_asistencia_clase' => 1, 'id_alumno' => 5, 'estado' => 'TARDE']);
        $antes = [DB::table('academico_asistencia_clase')->get(), DB::table('academico_asistencia_estudiante')->get()];

        $peticion = $this->peticion($clase, $datos, 8);
        if ($peticion instanceof FormRequest) {
            $peticion->setValidator(Validator::make($datos, array_fill_keys(array_keys($datos), 'required')));
        }

        $this->assertSame(403, app(GestionAcademicaController::class)->{$metodo}($peticion)->getStatusCode());
        $this->assertEquals($antes, [DB::table('academico_asistencia_clase')->get(), DB::table('academico_asistencia_estudiante')->get()]);
    }

    private function peticion(string $clase, array $datos, int $idUsuario, array $opciones = []): Request
    {
        $peticion = $clase::create('/', 'POST', $datos);
        $peticion->setUserResolver(fn () => (new Usuario)->forceFill(['id_user' => $idUsuario]));
        $peticion->attributes->set((new ReflectionClassConstant(PermisosPerfil::class, 'ATRIBUTO'))->getValue(), array_fill_keys($opciones, true));

        return $peticion;
    }

    public function test_el_docente_ve_solo_sus_sesiones_aunque_pida_todo_su_horario(): void
    {
        // Como el historial: sus clases, una reunión general (3) y un receso sintético (id negativo).
        DB::table('academico_horario_clase')->insert(['id' => 3, 'id_carga_academica' => null, 'id_franja_horaria' => 2, 'tipo' => 'REUNION']);
        $datos = ['id_horario_clase' => [1, 2, 3, -4], 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31'];
        $sesiones = fn (int $usuario, array $opciones = []) => array_column(
            app(GestionAcademicaController::class)->verAsistenciasClase($this->peticion(Request::class, $datos, $usuario, $opciones))->getData(true)['data'] ?? [],
            'id_horario_clase',
        );

        $this->assertEquals([1], $sesiones(self::DOCENTE));
        $this->assertEquals([], $sesiones(8));
        $this->assertEquals([1], $sesiones(8, [Permiso::GESTION_ACADEMICA]));
    }

    public function test_la_lista_trae_solo_los_estudiantes_activos_del_curso_y_sin_datos_de_mas(): void
    {
        DB::table('perfiles')->insert(['id_perfil' => 16, 'tipo' => 'ESTUDIANTE']);
        $estudiante = fn (int $id, string $nombre, int $curso, string $estado = 'activo') => [
            'id_user' => $id, 'nombre' => $nombre, 'perfil' => 16, 'estado' => $estado, 'id_curso' => $curso, 'correo' => 'x@x.co',
        ];
        DB::table('usuarios')->insert([$estudiante(21, 'Zoe', 1), $estudiante(22, 'Beto', 1), $estudiante(23, 'Otro curso', 2), $estudiante(24, 'Retirado', 1, 'inactivo')]);

        $r = app(GestionAcademicaController::class)->verEstudiantesClase($this->peticion(Request::class, ['id_horario_clase' => 1], self::DOCENTE))->getData(true);

        $this->assertSame(['Beto', 'Zoe'], array_column($r['data'], 'nombre'));
        $this->assertSame(['id_user', 'nombre', 'apellido', 'documento', 'foto'], array_keys($r['data'][0]));
    }

    public function test_una_clase_sin_tomar_responde_una_lista_vacia_y_no_un_error(): void
    {
        $controller = app(GestionAcademicaController::class);
        $datos = ['id_horario_clase' => 2, 'fecha' => '2026-12-07'];

        foreach (['verAsistenciasClase', 'verAsistenciasEstudiantes'] as $metodo) {
            $r = $controller->{$metodo}($this->peticion(Request::class, $datos, self::DOCENTE));
            $this->assertSame([200, []], [$r->getStatusCode(), $r->getData(true)['data']]);
        }
    }

    public function test_el_docente_ve_los_estudiantes_de_su_clase(): void
    {
        DB::table('academico_asistencia_estudiante')->insert(['id' => 1, 'id_asistencia_clase' => 1, 'id_alumno' => 5, 'estado' => 'TARDE']);

        $r = app(GestionAcademicaController::class)->verAsistenciasEstudiantes($this->peticion(Request::class, ['id_horario_clase' => 1, 'fecha' => '2026-12-07'], self::DOCENTE));

        $this->assertSame(200, $r->getStatusCode());
        $this->assertCount(1, $r->getData(true)['data']);
    }

    public function test_el_historial_incluye_las_clases_de_una_carga_desactivada(): void
    {
        DB::table('academico_carga_academica')->update(['activo' => 0]);

        $this->assertSame([], $this->horario());
        $this->assertSame([[1, true], [2, true]], $this->horario(historial: true));
    }
}
