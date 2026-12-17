<?php

namespace Tests\Unit\GestionAcademica;

use App\Models\GestionAcademica\AsistenciaClase;
use App\Services\GestionAcademica\DocenteHorarioService;
use App\Services\GestionAcademica\FranjaHorariaService;
use App\Services\GestionAcademica\HorarioClaseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * HorarioClaseService::añadirHorarioClase: qué carga se usa según el tipo de bloque y por qué se
 * rechaza. Tablas creadas a mano en sqlite en memoria, solo con las columnas que se usan.
 */
class CrearHorarioClaseTest extends TestCase
{
    private const DOCENTE = 7;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('academico_esquema_horario', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_anio_escolar');
        });
        Schema::create('academico_franja_horaria', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_esquema')->default(1);
            $t->integer('id_dia_semana')->default(1);
            $t->string('hora_inicio');
            $t->string('hora_fin');
            $t->boolean('asignable')->default(true);
            $t->string('etiqueta')->nullable();
        });
        Schema::create('academico_asignatura', function (Blueprint $t) {
            $t->increments('id');
            $t->boolean('activo')->default(true);
        });
        Schema::create('academico_docente_asignatura', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_docente');
            $t->integer('id_asignatura');
        });
        Schema::create('academico_carga_academica', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_curso');
            $t->integer('id_docente_asignatura')->nullable();
            $t->integer('id_docente')->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });
        Schema::create('academico_horario_clase', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_carga_academica')->nullable();
            $t->integer('id_franja_horaria');
            $t->string('tipo')->nullable();
            $t->string('descripcion')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['id_carga_academica', 'id_franja_horaria']);
        });
        Schema::create('academico_asistencia_clase', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_horario_clase');
            $t->date('fecha');
            $t->string('estado')->default('DICTADA');
            $t->string('observacion')->nullable();
        });

        DB::table('academico_esquema_horario')->insert(['id' => 1, 'id_anio_escolar' => 1]);
        DB::table('academico_franja_horaria')->insert([
            ['id' => 1, 'hora_inicio' => '07:00:00', 'hora_fin' => '08:00:00', 'asignable' => 1, 'etiqueta' => null],
            ['id' => 2, 'hora_inicio' => '08:00:00', 'hora_fin' => '09:00:00', 'asignable' => 0, 'etiqueta' => 'Receso'],
            ['id' => 3, 'hora_inicio' => '09:00:00', 'hora_fin' => '10:00:00', 'asignable' => 1, 'etiqueta' => null], // con clase de la carga 1
        ]);
        DB::table('academico_asignatura')->insert([['id' => 1, 'activo' => 1], ['id' => 2, 'activo' => 0]]);
        DB::table('academico_docente_asignatura')->insert([
            ['id' => 10, 'id_docente' => self::DOCENTE, 'id_asignatura' => 1],
            ['id' => 11, 'id_docente' => self::DOCENTE, 'id_asignatura' => 2],
        ]);
        DB::table('academico_carga_academica')->insert([
            ['id' => 1, 'id_curso' => 1, 'id_docente_asignatura' => 10, 'activo' => 1],
            ['id' => 2, 'id_curso' => 2, 'id_docente_asignatura' => 10, 'activo' => 0], // carga desactivada
            ['id' => 3, 'id_curso' => 3, 'id_docente_asignatura' => 11, 'activo' => 1], // asignatura desactivada
        ]);
        DB::table('academico_horario_clase')->insert(['id' => 1, 'id_carga_academica' => 1, 'id_franja_horaria' => 3, 'tipo' => 'CLASE']);
    }

    private function crear(array $data): array
    {
        return app(HorarioClaseService::class)->añadirHorarioClase($data);
    }

    public static function rechazos(): array
    {
        return [
            'franja inexistente' => [['id_franja_horaria' => 99, 'tipo' => 'CLASE', 'id_carga_academica' => 1], 'La franja horaria no existe.'],
            'franja no asignable' => [['id_franja_horaria' => 2, 'tipo' => 'CLASE', 'id_carga_academica' => 1], 'Esta franja horaria no es asignable (Receso).'],
            'clase sin carga ni curso' => [['id_franja_horaria' => 1, 'tipo' => 'CLASE'], 'Debe indicar la carga académica, o un curso y un docente para un horario suelto.'],
            'clase suelta sin docente' => [['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_curso' => 1], 'Debe indicar la carga académica, o un curso y un docente para un horario suelto.'],
            'clase con carga inexistente' => [['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 99], 'La carga académica no existe.'],
            'clase con carga desactivada' => [['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 2], 'No se puede definir una clase de una carga académica desactivada.'],
            'clase con asignatura desactivada' => [['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 3], 'No se puede definir una clase de una asignatura desactivada.'],
            'otro tipo con carga inexistente' => [['id_franja_horaria' => 1, 'tipo' => 'REUNION', 'id_carga_academica' => 99], 'La carga académica no existe.'],
            'otro tipo con carga desactivada' => [['id_franja_horaria' => 1, 'tipo' => 'REUNION', 'id_carga_academica' => 2], 'No se puede asignar el bloque a una carga académica desactivada.'],
            'curso ocupado' => [['id_franja_horaria' => 3, 'tipo' => 'CLASE', 'id_curso' => 1, 'id_docente' => 8], 'El curso ya tiene una actividad asignada en esa franja horaria.'],
            'docente ocupado' => [['id_franja_horaria' => 3, 'tipo' => 'CLASE', 'id_curso' => 5, 'id_docente' => self::DOCENTE], 'El docente ya tiene una actividad asignada en esa franja horaria.'],
            'bloque general en franja ocupada' => [['id_franja_horaria' => 3, 'tipo' => 'REUNION'], 'La franja horaria ya tiene una actividad asignada.'],
        ];
    }

    #[DataProvider('rechazos')]
    public function test_rechaza(array $data, string $mensaje): void
    {
        $r = $this->crear($data);

        $this->assertTrue($r['error']);
        $this->assertSame($mensaje, $r['message']);
        $this->assertSame(1, DB::table('academico_horario_clase')->count());
    }

    public function test_quitar_retira_el_bloque_con_asistencia_y_al_volver_a_ubicarlo_lo_recupera(): void
    {
        DB::table('academico_asistencia_clase')->insert(['id' => 1, 'id_horario_clase' => 1, 'fecha' => '2026-12-01']);
        DB::table('academico_horario_clase')->insert(['id' => 2, 'id_carga_academica' => 1, 'id_franja_horaria' => 1, 'tipo' => 'CLASE']); // sin asistencia
        $servicio = app(HorarioClaseService::class);

        $this->assertFalse($servicio->eliminarHorarios([1, 2])['error']);
        $this->assertSoftDeleted('academico_horario_clase', ['id' => 1]);
        $this->assertDatabaseMissing('academico_horario_clase', ['id' => 2]);
        $this->assertSame(1, AsistenciaClase::with('horarioClase')->find(1)->horarioClase->id);

        // Ya no está en el horario: quitarlo otra vez no encuentra nada y no lo borra.
        $this->assertTrue($servicio->eliminarHorarios([1])['error']);
        $this->assertSoftDeleted('academico_horario_clase', ['id' => 1]);

        // La misma clase en la misma franja: el mismo bloque, con su asistencia.
        $this->assertFalse($this->crear(['id_franja_horaria' => 3, 'tipo' => 'CLASE', 'id_carga_academica' => 1])['error']);
        $this->assertNotSoftDeleted('academico_horario_clase', ['id' => 1]);
        $this->assertSame(1, DB::table('academico_horario_clase')->count());
    }

    public function test_un_bloque_retirado_deja_libre_su_franja(): void
    {
        DB::table('academico_horario_clase')->update(['deleted_at' => now()]);

        $this->assertFalse($this->crear(['id_franja_horaria' => 3, 'tipo' => 'CLASE', 'id_curso' => 1, 'id_docente' => 8])['error']);
    }

    public function test_una_franja_con_clases_o_con_asistencia_no_se_elimina_ni_se_mueve(): void
    {
        $franjas = app(FranjaHorariaService::class);
        $this->assertStringContainsString('Quítalas primero', $franjas->eliminarFranjaHoraria([3])['message']);

        DB::table('academico_horario_clase')->update(['deleted_at' => now()]);
        $this->assertSame('Esta franja tiene asistencia registrada y no se puede eliminar.', $franjas->eliminarFranjaHoraria([3])['message']);
        $this->assertSame('Esta franja tiene asistencia registrada y no se puede mover a otro día.', $franjas->moverFranjaADia(3, 2)['message']);
        $this->assertFalse($franjas->eliminarFranjaHoraria([1])['error']);
    }

    public function test_el_docente_no_quita_bloques_ajenos(): void
    {
        $this->assertTrue(app(DocenteHorarioService::class)->eliminar(8, [1])['error']);
        $this->assertNotSoftDeleted('academico_horario_clase', ['id' => 1]);
    }

    private function tablasParaActivar(): void
    {
        Schema::create('curso', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
        });
        Schema::create('dias_semana', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
        });
        Schema::create('anio_escolar', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('anio_inicio');
            $t->integer('anio_fin');
            $t->boolean('activo')->default(true);
        });
        Schema::create('configuracion_academica', function (Blueprint $t) {
            $t->increments('id');
            $t->string('tipo_calendario')->default('B');
        });
        DB::table('curso')->insert([['id' => 1, 'nombre' => 'Primero A'], ['id' => 2, 'nombre' => 'Segundo A']]);
        DB::table('dias_semana')->insert(['id' => 1, 'nombre' => 'Lunes']);
        DB::table('anio_escolar')->insert(['id' => 1, 'anio_inicio' => 2026, 'anio_fin' => 2027]);
    }

    private function activar(array $ids): array
    {
        return app(HorarioClaseService::class)->activarCargas($ids);
    }

    public function test_al_activar_se_retira_el_bloque_cuya_hora_ya_tomo_otra_clase(): void
    {
        $this->tablasParaActivar();
        DB::table('academico_asistencia_clase')->insert(['id' => 1, 'id_horario_clase' => 1, 'fecha' => '2026-12-01']);
        DB::table('academico_horario_clase')->insert(['id' => 2, 'id_carga_academica' => 1, 'id_franja_horaria' => 1, 'tipo' => 'CLASE']);
        DB::table('academico_carga_academica')->where('id', 1)->update(['activo' => 0]); // franjas 1 y 3

        // Otro docente toma la franja 3 en el mismo curso.
        $this->assertFalse($this->crear(['id_franja_horaria' => 3, 'tipo' => 'CLASE', 'id_curso' => 1, 'id_docente' => 8])['error']);

        $r = $this->activar([1]);
        $this->assertFalse($r['error']);
        $this->assertSame(['Primero A (Lunes 09:00)'], $r['data']);
        $this->assertDatabaseHas('academico_carga_academica', ['id' => 1, 'activo' => 1]);
        $this->assertSoftDeleted('academico_horario_clase', ['id' => 1]); // conserva su asistencia
        $this->assertNotSoftDeleted('academico_horario_clase', ['id' => 2]); // esta sí cabía
    }

    public function test_el_docente_no_reserva_sobre_una_carga_desactivada(): void
    {
        $this->tablasParaActivar();
        Schema::table('curso', fn (Blueprint $t) => $t->integer('id_nivel')->default(1));
        Schema::table('academico_esquema_horario', fn (Blueprint $t) => $t->integer('id_nivel')->default(1));
        Schema::table('academico_docente_asignatura', fn (Blueprint $t) => $t->boolean('activo')->default(true));

        // Curso 2 + asignatura 1 = carga 2, desactivada.
        $r = app(DocenteHorarioService::class)->reservar(self::DOCENTE, 2, 1, 1, 1);

        $this->assertTrue($r['error']);
        $this->assertStringContainsString('está desactivado', $r['message']);
        $this->assertSame(1, DB::table('academico_horario_clase')->count());
    }

    public function test_activa_si_su_franja_sigue_libre(): void
    {
        $this->tablasParaActivar();
        DB::table('academico_carga_academica')->where('id', 1)->update(['activo' => 0]);

        $this->assertFalse($this->activar([1])['error']);
        $this->assertDatabaseHas('academico_carga_academica', ['id' => 1, 'activo' => 1]);
    }

    public function test_al_activar_dos_cargas_que_se_cruzan_solo_queda_el_bloque_de_la_primera(): void
    {
        $this->tablasParaActivar();
        DB::table('academico_carga_academica')->where('id', 1)->update(['activo' => 0]);
        // La 2 es del mismo docente, en otro curso, a la misma hora.
        DB::table('academico_horario_clase')->insert(['id' => 2, 'id_carga_academica' => 2, 'id_franja_horaria' => 3, 'tipo' => 'CLASE']);

        $this->assertSame(['Segundo A (Lunes 09:00)'], $this->activar([1, 2])['data']);
        $this->assertSame([1], DB::table('academico_horario_clase')->pluck('id')->all());
    }

    public function test_un_cruce_de_un_anio_anterior_no_impide_activar(): void
    {
        $this->tablasParaActivar();
        DB::table('anio_escolar')->update(['activo' => 0]);
        DB::table('anio_escolar')->insert(['id' => 2, 'anio_inicio' => 2027, 'anio_fin' => 2028]);
        DB::table('academico_horario_clase')->insert(['id_carga_academica' => 2, 'id_franja_horaria' => 3, 'tipo' => 'CLASE']);

        $this->assertSame([], $this->activar([2])['data']);
        $this->assertNotSoftDeleted('academico_horario_clase', ['id_carga_academica' => 2]);
    }

    public function test_crea_clase_con_su_carga(): void
    {
        $this->assertFalse($this->crear(['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 1])['error']);
        $this->assertDatabaseHas('academico_horario_clase', ['id_franja_horaria' => 1, 'id_carga_academica' => 1, 'tipo' => 'CLASE']);
    }

    public function test_clase_suelta_crea_la_carga_y_luego_la_reutiliza(): void
    {
        $suelta = ['tipo' => 'CLASE', 'id_curso' => 5, 'id_docente' => 8];
        $this->assertFalse($this->crear(['id_franja_horaria' => 1] + $suelta)['error']);
        $this->assertFalse($this->crear(['id_franja_horaria' => 3] + $suelta)['error']);

        $cargas = DB::table('academico_carga_academica')->where('id_curso', 5)->where('id_docente', 8)->pluck('id');
        $this->assertCount(1, $cargas);
        $this->assertSame(2, DB::table('academico_horario_clase')->where('id_carga_academica', $cargas[0])->count());
    }

    public function test_bloque_general_se_guarda_sin_carga(): void
    {
        $this->assertFalse($this->crear(['id_franja_horaria' => 1, 'tipo' => 'REUNION', 'id_carga_academica' => null])['error']);
        $this->assertDatabaseHas('academico_horario_clase', ['id_franja_horaria' => 1, 'id_carga_academica' => null, 'tipo' => 'REUNION']);
    }

    public function test_bloque_general_reserva_la_franja_para_todo_el_esquema(): void
    {
        $this->assertFalse($this->crear(['id_franja_horaria' => 1, 'tipo' => 'REUNION'])['error']);

        $r = $this->crear(['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 1]);
        $this->assertTrue($r['error']);
        $this->assertSame('Esta franja está reservada para todo el esquema.', $r['message']);

        // Al quitarlo, la franja vuelve a quedar disponible.
        DB::table('academico_horario_clase')->whereNull('id_carga_academica')->delete();
        $this->assertFalse($this->crear(['id_franja_horaria' => 1, 'tipo' => 'CLASE', 'id_carga_academica' => 1])['error']);
    }

    public function test_otro_tipo_con_carga_admite_una_asignatura_desactivada(): void
    {
        $this->assertFalse($this->crear(['id_franja_horaria' => 1, 'tipo' => 'REUNION', 'id_carga_academica' => 3])['error']);
    }
}
