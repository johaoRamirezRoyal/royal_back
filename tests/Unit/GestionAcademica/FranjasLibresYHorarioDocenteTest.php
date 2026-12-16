<?php

namespace Tests\Unit\GestionAcademica;

use App\Services\GestionAcademica\FranjaHorariaService;
use App\Services\GestionAcademica\HorarioClaseService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Franjas libres de FranjaHorariaService::verFranjasHorarias y esquemas del docente, con los dos
 * caminos de una carga: por asignatura y "suelta" (id_docente directo). Tablas creadas a mano en
 * sqlite en memoria, solo con las columnas que usan las consultas.
 */
class FranjasLibresYHorarioDocenteTest extends TestCase
{
    private const DOCENTE = 7;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('dias_semana', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
            $t->string('abreviatura');
            $t->integer('orden');
        });
        Schema::create('academico_esquema_horario', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_anio_escolar');
        });
        Schema::create('academico_franja_horaria', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_esquema');
            $t->integer('id_dia_semana');
            $t->string('hora_inicio');
            $t->string('hora_fin');
            $t->boolean('asignable')->default(true);
        });
        Schema::create('academico_docente_asignatura', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_docente');
        });
        Schema::create('academico_carga_academica', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_curso');
            $t->integer('id_docente_asignatura')->nullable();
            $t->integer('id_docente')->nullable();
            $t->boolean('activo')->default(true);
        });
        Schema::create('academico_horario_clase', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_carga_academica')->nullable();
            $t->integer('id_franja_horaria');
            $t->string('tipo')->default('CLASE');
            $t->softDeletes();
        });

        DB::table('dias_semana')->insert(['id' => 1, 'nombre' => 'Lunes', 'abreviatura' => 'Lun', 'orden' => 1]);
        DB::table('academico_esquema_horario')->insert([['id' => 1, 'id_anio_escolar' => 1], ['id' => 2, 'id_anio_escolar' => 1], ['id' => 3, 'id_anio_escolar' => 2]]);
        $franja = fn (int $id, int $esquema, string $ini, string $fin) => [
            'id' => $id, 'id_esquema' => $esquema, 'id_dia_semana' => 1, 'hora_inicio' => $ini, 'hora_fin' => $fin,
        ];
        DB::table('academico_franja_horaria')->insert([
            $franja(1, 1, '07:00:00', '08:00:00'),
            $franja(2, 1, '08:00:00', '09:00:00'),
            $franja(3, 1, '09:00:00', '10:00:00'),
            $franja(4, 1, '10:00:00', '11:00:00'),
            $franja(5, 1, '11:00:00', '12:00:00'),
            $franja(6, 1, '12:00:00', '13:00:00'),
            $franja(20, 2, '07:30:00', '08:00:00'), // otro esquema: se cruza con la 1
            $franja(30, 3, '12:00:00', '13:00:00'), // otro año: no bloquea la 6
        ]);
        DB::table('academico_docente_asignatura')->insert([['id' => 10, 'id_docente' => self::DOCENTE], ['id' => 11, 'id_docente' => 8]]);
        DB::table('academico_carga_academica')->insert([
            ['id' => 1, 'id_curso' => 1, 'id_docente_asignatura' => 10, 'id_docente' => null], // docente, curso 1
            ['id' => 2, 'id_curso' => 2, 'id_docente_asignatura' => null, 'id_docente' => self::DOCENTE], // docente, suelta
            ['id' => 3, 'id_curso' => 1, 'id_docente_asignatura' => 11, 'id_docente' => null], // otro docente, curso 1
            ['id' => 4, 'id_curso' => 9, 'id_docente_asignatura' => 11, 'id_docente' => null], // ajena
        ]);
        DB::table('academico_horario_clase')->insert([
            ['id_carga_academica' => 1, 'id_franja_horaria' => 20],
            ['id_carga_academica' => 2, 'id_franja_horaria' => 2],
            ['id_carga_academica' => 3, 'id_franja_horaria' => 3],
            ['id_carga_academica' => 4, 'id_franja_horaria' => 4],
            ['id_carga_academica' => 1, 'id_franja_horaria' => 30],
        ]);
        // Bloque general: la franja 5 queda reservada para todo el esquema.
        DB::table('academico_horario_clase')->insert(['id_carga_academica' => null, 'id_franja_horaria' => 5, 'tipo' => 'REUNION']);
    }

    private function libres(?int $idCurso = null, ?int $idCarga = null, ?int $idDocente = null): array
    {
        $r = (new FranjaHorariaService)->verFranjasHorarias(1, $idCurso, null, null, true, $idCarga, $idDocente);

        return array_column($r['data'], 'id');
    }

    public function test_con_carga_excluye_lo_del_curso_y_lo_del_docente_por_hora_real(): void
    {
        $this->assertSame([4, 6], $this->libres(idCarga: 1));
    }

    public function test_con_curso_y_docente_sueltos_excluye_lo_de_ambos(): void
    {
        $this->assertSame([4, 6], $this->libres(idCurso: 1, idDocente: self::DOCENTE));
    }

    public function test_solo_curso_no_excluye_lo_del_docente_en_otros_cursos(): void
    {
        $this->assertSame([2, 4, 6], $this->libres(idCurso: 1));
    }

    public function test_la_clase_de_una_carga_desactivada_no_ocupa_la_franja(): void
    {
        DB::table('academico_carga_academica')->where('id', 3)->update(['activo' => 0]); // tenía la franja 3

        $this->assertSame([3, 4, 6], $this->libres(idCarga: 1));
        // Sin curso ni docente: solo la 1 y la 6 no tienen ninguna clase; la 3 queda libre.
        $this->assertSame([1, 3, 6], $this->libres());
    }

    public function test_un_bloque_retirado_deja_libre_su_franja(): void
    {
        DB::table('academico_horario_clase')->where('id_franja_horaria', 3)->update(['deleted_at' => now()]);

        $this->assertSame([3, 4, 6], $this->libres(idCarga: 1));
    }

    public function test_docente_sin_cargas_tiene_todo_libre(): void
    {
        $this->assertSame([1, 2, 3, 4, 6], $this->libres(idDocente: 99));
    }

    public function test_la_lista_completa_dice_que_franja_tiene_un_bloque_general(): void
    {
        $franjas = collect((new FranjaHorariaService)->verFranjasHorarias(1)['data'])->keyBy('id');

        $this->assertSame('REUNION', $franjas[5]['bloque_general']['tipo']);
        $this->assertNull($franjas[3]['bloque_general']);
    }

    public function test_esquemas_del_docente_por_los_dos_caminos(): void
    {
        $ids = app(HorarioClaseService::class)->esquemasDelDocente(self::DOCENTE)->map(fn ($id) => (int) $id)->sort()->values()->all();

        $this->assertSame([1, 2, 3], $ids);
    }
}
