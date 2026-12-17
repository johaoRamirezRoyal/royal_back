<?php

namespace Tests\Feature\Hikvision;

use App\Support\Permiso;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Documentos\ColegioDePrueba;
use Tests\TestCase;

/**
 * Borrar una asistencia y editar su observación piden la opción 63 en la ruta (antes cualquier
 * sesión podía borrar su propia llegada tarde). Contra los endpoints reales, con sesión por JWT
 * en el colegio de prueba (SQLite en memoria). Usuario 1: perfil 10 (con la 63); usuario 2:
 * docente sin opciones.
 */
class PermisosAsistenciaGestionTest extends TestCase
{
    use ColegioDePrueba;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararColegio();
        Schema::create('asistencia_gestion', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_user');
            $t->date('fecha_asistencia');
            $t->time('hora_asistencia')->nullable();
            $t->text('observacion')->nullable();
        });
        DB::table('cron_opciones')->insert(['id' => Permiso::ASISTENCIA_TRABAJADORES, 'id_modulo' => 1]);
        DB::table('cron_permisos')->insert(['id_perfil' => 10, 'id_opcion' => Permiso::ASISTENCIA_TRABAJADORES, 'activo' => 1]);
        DB::table('asistencia_gestion')->insert(['id' => 1, 'id_user' => 2, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:40:00']);
    }

    public function test_sin_la_opcion_63_no_se_borra_ni_se_edita_una_asistencia(): void
    {
        $this->como($this->jwt(2))->deleteJson('/api/asistencia-gestion', ['ids' => [1]])->assertForbidden();
        $this->como($this->jwt(2))->putJson('/api/asistencia-gestion/1', ['observacion' => 'x'])->assertForbidden();

        $this->assertDatabaseHas('asistencia_gestion', ['id' => 1, 'observacion' => null]);
    }

    public function test_con_la_opcion_63_si_se_borra(): void
    {
        $this->como($this->jwt(1))->deleteJson('/api/asistencia-gestion', ['ids' => [1]])->assertOk();

        $this->assertDatabaseMissing('asistencia_gestion', ['id' => 1]);
    }
}
