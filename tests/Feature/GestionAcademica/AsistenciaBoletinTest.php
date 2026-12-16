<?php

namespace Tests\Feature\GestionAcademica;

use App\Models\AnioEscolar\PeriodoAcademico;
use App\Services\GestionAcademica\NotasService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Las llegadas tarde del boletín salen de la asistencia por clase y la diaria, un día cuenta una
 * sola vez, y las de portería no se suman. Tablas mínimas en sqlite en memoria.
 */
class AsistenciaBoletinTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.pruebas' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'pruebas',
        ]);
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        foreach (['clase' => 'academico_asistencia_estudiante', 'diaria' => 'academico_asistencia_diaria_estudiante'] as $tipo => $tabla) {
            Schema::create("academico_asistencia_{$tipo}", function (Blueprint $t) use ($tipo) {
                $t->increments('id');
                $t->date('fecha');
                if ($tipo === 'clase') {
                    $t->string('estado')->default('DICTADA');
                }
            });
            Schema::create($tabla, function (Blueprint $t) use ($tipo) {
                $t->integer("id_asistencia_{$tipo}");
                $t->integer('id_alumno');
                $t->string('estado');
            });
        }
        Schema::create('academico_asistencia_manual', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_estudiante');
            $t->integer('id_periodo_academico');
            $t->integer('inasistencias')->nullable();
            $t->integer('llegadas_tarde')->nullable();
        });
        Schema::create('llegadas_tardes', function (Blueprint $t) {
            $t->integer('id_alumno');
            $t->date('fecha');
            $t->boolean('revocado')->default(false);
        });
    }

    private function marcar(string $tipo, int $alumno, string $fecha, string $estado, array $clase = []): void
    {
        $id = DB::table("academico_asistencia_{$tipo}")->insertGetId(['fecha' => $fecha] + $clase);
        DB::table($tipo === 'clase' ? 'academico_asistencia_estudiante' : 'academico_asistencia_diaria_estudiante')
            ->insert(["id_asistencia_{$tipo}" => $id, 'id_alumno' => $alumno, 'estado' => $estado]);
    }

    public function test_cuenta_las_tardanzas_de_la_asistencia_por_dia_y_sin_porteria(): void
    {
        $this->marcar('clase', 10, '2026-11-18', 'TARDE');
        $this->marcar('clase', 10, '2026-11-18', 'TARDE');  // otra clase del mismo día
        $this->marcar('diaria', 10, '2026-11-18', 'TARDE'); // y la diaria: sigue siendo un día
        $this->marcar('diaria', 10, '2026-11-19', 'TARDE');
        $this->marcar('clase', 10, '2026-11-20', 'AUSENTE');
        $this->marcar('clase', 10, '2026-11-13', 'TARDE');  // otro periodo
        // Clase que no se dictó: sus marcas no cuentan.
        $this->marcar('clase', 10, '2026-11-24', 'TARDE', ['estado' => 'REPROGRAMADA']);
        $this->marcar('clase', 10, '2026-11-25', 'AUSENTE', ['estado' => 'REPROGRAMADA']);
        $this->marcar('clase', 20, '2026-11-18', 'TARDE');
        DB::table('academico_asistencia_manual')->insert(['id_estudiante' => 20, 'id_periodo_academico' => 3, 'llegadas_tarde' => 5]);
        DB::table('llegadas_tardes')->insert([
            ['id_alumno' => 10, 'fecha' => '2026-11-23'],
            ['id_alumno' => 30, 'fecha' => '2026-11-23'],
        ]);

        $periodo = (new PeriodoAcademico)->forceFill(['id' => 3, 'fecha_inicio' => '2026-11-17', 'fecha_fin' => '2027-03-05']);
        $asistencia = (new ReflectionMethod(NotasService::class, 'asistenciaDe'))
            ->invoke(app(NotasService::class), collect([10, 20, 30]), $periodo);

        $this->assertSame(2, $asistencia[10]['llegadas_tarde']);
        $this->assertSame(1, $asistencia[10]['inasistencias']);
        $this->assertSame(5, $asistencia[20]['llegadas_tarde'], 'Lo escrito a mano manda.');
        $this->assertSame(1, $asistencia[20]['llegadas_registradas']);
        $this->assertNull($asistencia[30]['llegadas_registradas'], 'Solo portería: no hay registros de asistencia.');
    }
}
