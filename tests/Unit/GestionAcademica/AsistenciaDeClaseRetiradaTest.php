<?php

namespace Tests\Unit\GestionAcademica;

use App\Services\GestionAcademica\ConsultaAsistenciaClaseService;
use App\Services\GestionAcademica\DocenteHorarioService;
use App\Services\GestionAcademica\HorarioClaseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $tabla('usuarios', ['id_user', 'nombre', 'apellido', 'perfil', 'estado', 'id_curso']);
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

    public function test_el_historial_incluye_las_clases_de_una_carga_desactivada(): void
    {
        DB::table('academico_carga_academica')->update(['activo' => 0]);

        $this->assertSame([], $this->horario());
        $this->assertSame([[1, true], [2, true]], $this->horario(historial: true));
    }
}
