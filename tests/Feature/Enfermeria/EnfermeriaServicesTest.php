<?php

namespace Tests\Feature\Enfermeria;

use App\Services\Enfermeria\EnfermeriaServices;
use App\Services\MailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Reglas de Enfermería que la UI muestra tal cual (2026-12-03): el estado del correo al
 * acudiente, no borrar categorías con atenciones y el ranking de cursos de Métricas.
 * Tablas mínimas en sqlite en memoria; el correo es un mock, nunca sale nada.
 */
class EnfermeriaServicesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Corre los tests con `composer run test` (limpia la caché de config).');

        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id_user');
            $t->string('nombre')->nullable();
            $t->string('apellido')->nullable();
            $t->string('documento')->nullable();
            $t->string('correo')->nullable();
            $t->integer('id_curso')->nullable();
        });
        Schema::create('curso', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
        });
        Schema::create('estudiantes_padres', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_estudiante');
            $t->integer('id_acudiente');
            $t->integer('activo')->default(1);
        });
        Schema::create('enfermeria_categoria', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre');
            $t->string('tratamiento_sugerido')->nullable();
            $t->integer('activo')->default(1);
            $t->integer('id_log')->nullable();
            $t->dateTime('fechareg')->nullable();
        });
        Schema::create('enfermeria_atencion', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_user');
            $t->integer('motivo');
            $t->text('tratamiento')->nullable();
            $t->integer('envio')->nullable();
            $t->integer('enviado')->default(0);
            $t->integer('envio_tardio')->default(0);
            $t->integer('id_log')->nullable();
            $t->dateTime('fechareg')->nullable();
        });

        DB::table('curso')->insert([['id' => 1, 'nombre' => 'Primero A'], ['id' => 2, 'nombre' => 'Segundo A']]);
        DB::table('usuarios')->insert([
            ['id_user' => 10, 'nombre' => 'Ana', 'apellido' => 'Ruiz', 'documento' => '100', 'correo' => null, 'id_curso' => 1],
            ['id_user' => 11, 'nombre' => 'Luis', 'apellido' => 'Gil', 'documento' => '101', 'correo' => null, 'id_curso' => 1],
            ['id_user' => 12, 'nombre' => 'Eva', 'apellido' => 'Paz', 'documento' => '102', 'correo' => null, 'id_curso' => 2],
            ['id_user' => 20, 'nombre' => 'Mamá', 'apellido' => 'Gil', 'documento' => '200', 'correo' => 'mama@example.com', 'id_curso' => null],
        ]);
        DB::table('estudiantes_padres')->insert(['id_estudiante' => 11, 'id_acudiente' => 20, 'activo' => 1]);
        DB::table('enfermeria_categoria')->insert([['id' => 1, 'nombre' => 'Dolor de cabeza'], ['id' => 2, 'nombre' => 'Sin usar']]);
    }

    private function atencion(int $idUser, string $fecha = '2026-11-10 08:00:00', int $envio = 0): int
    {
        return DB::table('enfermeria_atencion')->insertGetId([
            'id_user' => $idUser, 'motivo' => 1, 'envio' => $envio, 'enviado' => 0, 'envio_tardio' => 0, 'fechareg' => $fecha,
        ]);
    }

    private function servicio(?callable $correo = null): EnfermeriaServices
    {
        $this->mock(MailService::class, $correo ?? fn (MockInterface $m) => $m->shouldNotReceive('sendGeneric'));

        return app(EnfermeriaServices::class);
    }

    public function test_reenviar_sin_acudiente_con_correo_queda_como_no_enviado(): void
    {
        $id = $this->atencion(10);

        $r = $this->servicio()->reenviarCorreo($id);

        // La UI muestra el mensaje como error cuando enviado = 0; antes decía "Correo reenviado".
        $this->assertSame(0, $r['data']['enviado']);
        $this->assertSame(1, $r['data']['envio']);
        $this->assertSame(1, $r['data']['envio_tardio']);
        $this->assertStringContainsString('No se pudo enviar', $r['message']);
    }

    public function test_reenviar_con_acudiente_con_correo_queda_enviado(): void
    {
        $id = $this->atencion(11);

        $r = $this->servicio(fn (MockInterface $m) => $m->shouldReceive('sendGeneric')
            ->once()
            ->withArgs(fn ($para) => $para === ['mama@example.com'])
            ->andReturn(['error' => false]))->reenviarCorreo($id);

        $this->assertSame(1, $r['data']['enviado']);
    }

    public function test_no_se_puede_eliminar_una_categoria_con_atenciones(): void
    {
        $this->atencion(10);
        $servicio = $this->servicio();

        $this->assertTrue($servicio->eliminarCategoria(1)['error']);
        $this->assertTrue(DB::table('enfermeria_categoria')->where('id', 1)->exists());

        $this->assertFalse($servicio->eliminarCategoria(2)['error']);
        $this->assertFalse(DB::table('enfermeria_categoria')->where('id', 2)->exists());
    }

    public function test_ultima_por_estudiante_da_una_fila_por_estudiante_con_su_total(): void
    {
        $this->atencion(10, '2026-11-02 08:00:00');
        $ultimaAna = $this->atencion(10, '2026-11-20 09:00:00');
        $this->atencion(10, '2026-10-01 08:00:00'); // fuera del rango: ni cuenta ni puede ser la última
        $ultimaEva = $this->atencion(12, '2026-11-05 10:00:00');

        $filas = collect($this->servicio()->obtenerAtenciones(fechaDesde: '2026-11-01', fechaHasta: '2026-11-30', ultimaPorEstudiante: true)['data']->items());

        $this->assertEqualsCanonicalizing([$ultimaAna, $ultimaEva], $filas->pluck('id')->all());
        $this->assertSame(2, (int) $filas->firstWhere('id', $ultimaAna)->total_atenciones);
        $this->assertSame(1, (int) $filas->firstWhere('id', $ultimaEva)->total_atenciones);
    }

    public function test_la_busqueda_encuentra_por_tratamiento_sin_salirse_del_estudiante(): void
    {
        DB::table('enfermeria_atencion')->insert([
            ['id_user' => 10, 'motivo' => 1, 'tratamiento' => 'Fiebre alta, reposo', 'fechareg' => '2026-11-10 08:00:00'],
            ['id_user' => 10, 'motivo' => 1, 'tratamiento' => 'Raspón', 'fechareg' => '2026-11-11 08:00:00'],
            ['id_user' => 12, 'motivo' => 1, 'tratamiento' => 'Fiebre', 'fechareg' => '2026-11-12 08:00:00'],
        ]);

        // El historial de Ana busca "fiebre": solo su atención con fiebre, no la de Eva.
        $filas = $this->servicio()->obtenerAtenciones(search: 'fiebre', idEstudiante: 10)['data']->items();

        $this->assertCount(1, $filas);
        $this->assertSame('Fiebre alta, reposo', $filas[0]->tratamiento);
    }

    public function test_cursos_con_mas_atenciones_cuenta_atenciones_y_estudiantes_del_rango(): void
    {
        $this->atencion(10);
        $this->atencion(10);
        $this->atencion(11);
        $this->atencion(12);
        $this->atencion(12, '2026-10-01 08:00:00'); // fuera del rango

        $data = $this->servicio()->cursosConMasAtenciones('2026-11-01', '2026-11-30', 10)['data'];

        $this->assertSame([
            ['curso_id' => 1, 'curso_nombre' => 'Primero A', 'total_atenciones' => 3, 'estudiantes_atendidos' => 2],
            ['curso_id' => 2, 'curso_nombre' => 'Segundo A', 'total_atenciones' => 1, 'estudiantes_atendidos' => 1],
        ], $data);
    }
}
