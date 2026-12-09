<?php

namespace Tests\Feature\Hikvision;

use App\Support\Permiso;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Documentos\ColegioDePrueba;
use Tests\TestCase;

/**
 * Buscador y orden de la tabla del reporte de asistencia (GET /api/asistencia-gestion con s,
 * sort y dir). Antes el backend descartaba esos parámetros y la tabla filtraba solo la página
 * visible, sin ver el nombre. Contra la ruta real con sesión JWT (colegio de prueba en SQLite).
 */
class ListadoAsistenciaGestionTest extends TestCase
{
    use ColegioDePrueba;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararColegio();
        Schema::table('usuarios', function (Blueprint $t) {
            $t->string('apellido')->nullable();
            $t->string('documento')->nullable();
            $t->integer('id_nivel')->nullable();
            $t->string('estado')->default('activo'); // faltantes del día
        });
        Schema::create('asistencia_gestion', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_user');
            $t->date('fecha_asistencia');
            $t->time('hora_asistencia')->nullable();
            $t->time('hora_salida')->nullable();
            $t->text('observacion')->nullable();
            $t->boolean('revocado')->default(false);
        });
        // La puntualidad (atributo de cada fila) consulta los horarios: tablas vacías bastan.
        Schema::create('asistencia_horarios_estandar', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('grupo_id')->nullable();
            $t->boolean('activo')->default(true);
            $t->text('dias_habiles')->nullable();
        });
        Schema::create('asistencia_puntualidad_bandas', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_horario');
            $t->integer('orden')->default(0);
        });
        (fn () => self::$horariosCache = null)->call(new \App\Models\AsistenciaGestion\AsistenciaGestion());

        DB::table('cron_opciones')->insert(['id' => Permiso::ASISTENCIA_TRABAJADORES, 'id_modulo' => 1]);
        DB::table('cron_permisos')->insert(['id_perfil' => 10, 'id_opcion' => Permiso::ASISTENCIA_TRABAJADORES, 'activo' => 1]);
        DB::table('usuarios')->where('id_user', 2)->update(['nombre' => 'Ana', 'apellido' => 'Pérez Ruiz', 'documento' => '1110']);
        DB::table('usuarios')->where('id_user', 4)->update(['nombre' => 'Luis', 'apellido' => 'Gómez', 'documento' => '2220']);
        DB::table('asistencia_gestion')->insert([
            ['id_user' => 4, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:40:00'],
            ['id_user' => 2, 'fecha_asistencia' => '2026-11-10', 'hora_asistencia' => '06:58:00'],
            ['id_user' => 4, 'fecha_asistencia' => '2026-11-11', 'hora_asistencia' => '07:05:00'],
        ]);
    }

    /** ids de usuario de las filas, en el orden en que llegan. */
    private function listar(string $query): array
    {
        $respuesta = $this->como($this->jwt(1))->getJson("/api/asistencia-gestion?{$query}")->assertOk();

        return array_column($respuesta->json('data.data'), 'id_user');
    }

    // Tildes y mayúsculas las resuelve la intercalación de MySQL (usuarios: latin1_swedish_ci,
    // "perez" encuentra "Pérez"); SQLite no la imita, así que aquí se prueba el orden de las palabras.
    public function test_el_buscador_filtra_por_palabras_del_nombre_sobre_todos_los_registros(): void
    {
        $this->assertSame([2], $this->listar('s=' . urlencode('ruiz ana')));
        $this->assertSame([4, 4], $this->listar('s=luis'));
    }

    public function test_el_buscador_encuentra_por_documento(): void
    {
        $this->assertSame([2], $this->listar('s=1110'));
    }

    public function test_ordena_por_trabajador_y_por_puntualidad_en_el_servidor(): void
    {
        $this->assertSame([2, 4, 4], $this->listar('sort=id_user&dir=asc'));
        // Puntualidad = hora de entrada: la más tarde primero.
        $this->assertSame(['07:40:00', '07:05:00', '06:58:00'], array_map(
            fn ($fila) => substr($fila['hora_asistencia'], -8),
            $this->como($this->jwt(1))->getJson('/api/asistencia-gestion?sort=puntualidad&dir=desc')->json('data.data'),
        ));
    }

    public function test_un_orden_que_no_esta_en_la_lista_se_rechaza(): void
    {
        $this->como($this->jwt(1))->getJson('/api/asistencia-gestion?sort=observacion')->assertStatus(422);
    }

    public function test_el_parte_del_dia_no_cambia_con_el_buscador(): void
    {
        DB::table('asistencia_gestion')->insert(['id_user' => 2, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '06:59:00']);

        $respuesta = $this->como($this->jwt(1))->getJson('/api/asistencia-gestion?fecha=2026-11-09&s=luis')->assertOk();

        $this->assertSame([4], array_column($respuesta->json('data.data'), 'id_user')); // la tabla sí se filtra
        $this->assertSame(2, $respuesta->json('data.resumen.llegaron')); // el día completo
    }
}
