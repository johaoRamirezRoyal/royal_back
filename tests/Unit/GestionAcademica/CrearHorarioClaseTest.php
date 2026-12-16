<?php

namespace Tests\Unit\GestionAcademica;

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
