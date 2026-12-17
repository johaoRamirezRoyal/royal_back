<?php

namespace Tests\Feature\GestionAcademica;

use App\Models\AnioEscolar\PeriodoAcademico;
use App\Models\Areas\Cursos;
use App\Services\GestionAcademica\NotasCuantitativasService;
use App\Services\GestionAcademica\NotasService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Escritura de la planilla numérica contra una base SQLite en memoria (nunca la BD local): guardar en
 * bloque con historial, todo o nada, el 409 de una columna quitada y quitar notas en lote. Solo se
 * crean las tablas y columnas que el servicio toca; la planilla se inserta ya hecha (su configuración
 * congelada), sin pasar por la creación.
 */
class PlanillaCuantitativaTest extends TestCase
{
    private const DOCENTE = 10;

    private const CURSO = 1;

    private const ASIGNATURA = 7;

    private const PERIODO = 3;

    private const E1 = 21;

    private const E2 = 22;

    private NotasCuantitativasService $s;

    /** Actividades: A1 y A2 en el componente 1 (50 %), B1 en el 2 (50 %). */
    private int $a1;

    private int $a2;

    private int $b1;

    private int $planilla;

    protected function setUp(): void
    {
        parent::setUp();
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
        config([
            'database.connections.pruebas' => $sqlite,
            'database.connections.admin_management' => $sqlite,
            'database.default' => 'pruebas',
            'cache.default' => 'array',
        ]);
        DB::purge('pruebas');
        DB::purge('admin_management');
        // Salvaguarda: estas pruebas crean tablas; jamás sobre una base real.
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        $this->esquema();
        $this->datos();
        $this->s = app(NotasCuantitativasService::class);
    }

    private function esquema(): void
    {
        $tabla = fn (string $nombre, \Closure $columnas) => Schema::create($nombre, function (Blueprint $t) use ($columnas) {
            $t->id();
            $columnas($t);
        });
        Schema::create('perfiles', fn (Blueprint $t) => [$t->integer('id_perfil')->primary(), $t->string('tipo')]);
        Schema::create('usuarios', fn (Blueprint $t) => [
            $t->integer('id_user')->primary(), $t->string('user')->nullable(), $t->string('nombre'), $t->string('apellido'),
            $t->string('documento')->nullable(), $t->string('foto_carnet')->nullable(), $t->integer('id_curso')->nullable(),
            $t->string('estado'), $t->integer('perfil'),
        ]);
        $tabla('nivel_academico', fn (Blueprint $t) => [$t->string('nombre'), $t->string('metodo_calificacion'), $t->integer('id_sistema_evaluacion')->nullable()]);
        $tabla('academico_grado', fn (Blueprint $t) => [$t->string('nombre'), $t->string('tipo_evaluacion')->default('REFERENTES'), $t->integer('orden')->default(0)]);
        $tabla('curso', fn (Blueprint $t) => [$t->string('nombre'), $t->integer('id_nivel'), $t->integer('id_grado')->nullable(), $t->integer('id_director')->nullable(), $t->boolean('activo')]);
        $tabla('periodo_academico', fn (Blueprint $t) => [$t->string('nombre'), $t->date('fecha_inicio'), $t->date('fecha_fin'), $t->date('fecha_limite_notas')->nullable(), $t->integer('id_anio_escolar')->nullable()]);
        $tabla('academico_asignatura', fn (Blueprint $t) => $t->string('nombre'));
        $tabla('academico_docente_asignatura', fn (Blueprint $t) => [$t->integer('id_docente'), $t->integer('id_asignatura'), $t->boolean('activo')]);
        $tabla('academico_carga_academica', fn (Blueprint $t) => [$t->integer('id_docente_asignatura'), $t->integer('id_curso'), $t->boolean('activo')]);
        foreach (['academico_valoracion_referente', 'academico_valoracion_descriptiva'] as $t) {
            $tabla($t, fn (Blueprint $t) => [$t->integer('id_curso'), $t->integer('id_periodo_academico'), $t->integer('id_estudiante'), $t->integer('id_referente')->nullable()]);
        }
        $tabla('firmas', fn (Blueprint $t) => [$t->integer('id_user'), $t->string('url')->nullable(), $t->boolean('activo')]);
        $tabla('academico_observacion_general', fn (Blueprint $t) => [$t->integer('id_curso'), $t->integer('id_periodo_academico'), $t->integer('id_estudiante'), $t->text('observacion')->nullable(), $t->integer('id_docente')->nullable(), $t->timestamps()]);
        // Lo que lee el cierre (fotosDelCurso): referentes (ninguno en un nivel solo numérico), asistencia, año y boletines.
        $tabla('academico_referente', fn (Blueprint $t) => [$t->integer('id_grado'), $t->integer('id_periodo_academico'), $t->integer('id_asignatura'), $t->integer('id_proposito'), $t->integer('id_padre')->nullable(), $t->text('descripcion'), $t->integer('orden')->default(0)]);
        $tabla('academico_observacion_referente', fn (Blueprint $t) => [$t->integer('id_estudiante'), $t->integer('id_referente'), $t->text('observacion')]);
        $tabla('academico_proposito', fn (Blueprint $t) => [$t->string('nombre'), $t->text('descripcion')->nullable(), $t->integer('orden')->default(0)]);
        $tabla('configuracion_academica', fn (Blueprint $t) => $t->string('titulo_proposito_boletin')->nullable());
        $tabla('academico_asistencia_clase', fn (Blueprint $t) => [$t->date('fecha'), $t->string('estado')->default('DICTADA')]);
        $tabla('academico_asistencia_diaria', fn (Blueprint $t) => $t->date('fecha'));
        $tabla('academico_asistencia_diaria_estudiante', fn (Blueprint $t) => [$t->integer('id_asistencia_diaria'), $t->integer('id_alumno'), $t->string('estado')]);
        $tabla('academico_asistencia_estudiante', fn (Blueprint $t) => [$t->integer('id_asistencia_clase'), $t->integer('id_alumno'), $t->string('estado')]);
        $tabla('llegadas_tardes', fn (Blueprint $t) => [$t->integer('id_alumno'), $t->date('fecha'), $t->boolean('revocado')->default(false)]);
        $tabla('academico_asistencia_manual', fn (Blueprint $t) => [$t->integer('id_estudiante'), $t->integer('id_periodo_academico'), $t->integer('inasistencias')->nullable(), $t->integer('llegadas_tarde')->nullable(), $t->integer('id_curso')->nullable(), $t->integer('id_usuario')->nullable(), $t->timestamps()]);
        $tabla('anio_escolar', fn (Blueprint $t) => [$t->integer('anio_inicio'), $t->integer('anio_fin'), $t->boolean('activo')->default(false)]);
        $tabla('academico_escala_valoracion_nivel', fn (Blueprint $t) => [$t->integer('id_escala'), $t->integer('id_nivel_academico')]);
        $tabla('academico_boletin', fn (Blueprint $t) => [$t->integer('id_cierre'), $t->integer('id_estudiante'), $t->integer('id_periodo_academico'), $t->integer('id_curso'), $t->text('datos'), $t->timestamps()]);
        $tabla('academico_cierre_periodo', fn (Blueprint $t) => [$t->integer('id_curso'), $t->integer('id_periodo_academico'), $t->integer('id_usuario'), $t->dateTime('fecha')->nullable()]);
        $tabla('academico_sistema_evaluacion_componente', fn (Blueprint $t) => [$t->string('nombre')->nullable(), $t->integer('minimo_notas')->nullable()]);
        $tabla('academico_planilla_cuantitativa', fn (Blueprint $t) => [
            $t->integer('id_curso'), $t->integer('id_asignatura'), $t->integer('id_periodo_academico'), $t->integer('id_sistema'), $t->text('configuracion'), $t->timestamps(),
        ]);
        $tabla('academico_actividad', fn (Blueprint $t) => [
            $t->integer('id_planilla'), $t->integer('id_componente'), $t->string('nombre'), $t->string('descripcion')->nullable(), $t->date('fecha')->nullable(),
            $t->integer('orden')->default(0), $t->boolean('activo')->default(true), $t->timestamps(),
        ]);
        // El unique es el del esquema real: el guardado en bloque hace upsert sobre él.
        $tabla('academico_nota_cuantitativa', fn (Blueprint $t) => [
            $t->integer('id_actividad'), $t->integer('id_estudiante'), $t->integer('id_curso'), $t->decimal('valor', 6, 2), $t->integer('id_docente'), $t->timestamps(),
            $t->unique(['id_actividad', 'id_estudiante']),
        ]);
        $tabla('academico_nota_cuantitativa_historial', fn (Blueprint $t) => [
            $t->integer('id_planilla'), $t->integer('id_estudiante'), $t->integer('id_actividad')->nullable(), $t->string('tipo'),
            $t->decimal('valor_anterior', 6, 2)->nullable(), $t->decimal('valor_nuevo', 6, 2)->nullable(), $t->string('motivo')->nullable(),
            $t->integer('id_usuario'), $t->boolean('fuera_de_plazo')->default(false), $t->timestamp('created_at')->nullable(),
        ]);
        $tabla('academico_escala_valoracion', fn (Blueprint $t) => [$t->string('nombre')->default(''), $t->string('abreviatura')->nullable(), $t->string('equivalencia_nacional')->nullable(), $t->string('descripcion')->nullable(), $t->string('color')->nullable(), $t->integer('orden')->default(0), $t->boolean('activo')->default(true)]);
        $tabla('academico_definitiva_ajuste', fn (Blueprint $t) => [
            $t->integer('id_planilla'), $t->integer('id_estudiante'), $t->decimal('valor', 6, 2), $t->string('motivo'), $t->integer('id_usuario'), $t->timestamps(),
        ]);
    }

    private function datos(): void
    {
        DB::table('perfiles')->insert([['id_perfil' => 1, 'tipo' => 'DOCENTE'], ['id_perfil' => 2, 'tipo' => 'ESTUDIANTE']]);
        DB::table('usuarios')->insert([
            ['id_user' => self::DOCENTE, 'nombre' => 'Docente', 'apellido' => 'Prueba', 'id_curso' => null, 'estado' => 'activo', 'perfil' => 1],
            ['id_user' => self::E1, 'nombre' => 'Ana', 'apellido' => 'Arias', 'id_curso' => self::CURSO, 'estado' => 'activo', 'perfil' => 2],
            ['id_user' => self::E2, 'nombre' => 'Beto', 'apellido' => 'Bravo', 'id_curso' => self::CURSO, 'estado' => 'activo', 'perfil' => 2],
        ]);
        // Sin sistema vivo (su tabla la crea la prueba que lo usa): la planilla trae su configuración.
        DB::table('nivel_academico')->insert(['id' => 1, 'nombre' => 'Media', 'metodo_calificacion' => 'CUANTITATIVA', 'id_sistema_evaluacion' => null]);
        DB::table('academico_grado')->insert(['id' => 1, 'nombre' => 'Décimo']);
        DB::table('curso')->insert(['id' => self::CURSO, 'nombre' => 'Décimo A', 'id_nivel' => 1, 'id_grado' => 1, 'activo' => true]);
        DB::table('periodo_academico')->insert(['id' => self::PERIODO, 'nombre' => 'Periodo', 'fecha_inicio' => now()->subMonth()->toDateString(), 'fecha_fin' => now()->addMonth()->toDateString()]);
        DB::table('academico_asignatura')->insert(['id' => self::ASIGNATURA, 'nombre' => 'Matemáticas']);
        DB::table('academico_docente_asignatura')->insert(['id' => 1, 'id_docente' => self::DOCENTE, 'id_asignatura' => self::ASIGNATURA, 'activo' => true]);
        DB::table('academico_carga_academica')->insert(['id_docente_asignatura' => 1, 'id_curso' => self::CURSO, 'activo' => true]);
        DB::table('academico_sistema_evaluacion_componente')->insert([['id' => 1, 'minimo_notas' => null], ['id' => 2, 'minimo_notas' => null]]);

        // Configuración congelada como la deja fotoConfiguracion: escala 1–5 con un decimal, en centésimas.
        $config = [
            'sistema' => ['id' => 1, 'nombre' => 'SIEE'], 'minima' => 100, 'maxima' => 500, 'decimales' => 1, 'redondeo' => 'MITAD_ARRIBA',
            'componentes' => [
                ['id' => 1, 'nombre' => 'Procesos', 'abreviatura' => 'P', 'porcentaje' => 5000, 'minimo_notas' => null, 'notas_fijas' => null],
                ['id' => 2, 'nombre' => 'Fija', 'abreviatura' => 'F', 'porcentaje' => 5000, 'minimo_notas' => null, 'notas_fijas' => ['Examen']],
            ],
            'rangos' => [
                ['id_escala' => 1, 'desde' => 100, 'nombre' => 'Bajo', 'abreviatura' => 'BJ', 'color' => null],
                ['id_escala' => 2, 'desde' => 300, 'nombre' => 'Alto', 'abreviatura' => 'AL', 'color' => null],
            ],
        ];
        $this->planilla = DB::table('academico_planilla_cuantitativa')->insertGetId([
            'id_curso' => self::CURSO, 'id_asignatura' => self::ASIGNATURA, 'id_periodo_academico' => self::PERIODO, 'id_sistema' => 1, 'configuracion' => json_encode($config),
        ]);
        $actividad = fn (int $comp, string $nombre, int $orden) => DB::table('academico_actividad')->insertGetId(['id_planilla' => $this->planilla, 'id_componente' => $comp, 'nombre' => $nombre, 'descripcion' => $nombre, 'orden' => $orden, 'activo' => true]);
        $this->a1 = $actividad(1, 'Nota 1', 1);
        $this->a2 = $actividad(1, 'Nota 2', 2);
        $this->b1 = $actividad(2, 'Nota 1', 3);
    }

    private function guardar(array $celdas): array
    {
        return $this->s->guardarPlanilla(self::DOCENTE, self::CURSO, self::PERIODO, self::ASIGNATURA,
            array_map(fn ($c) => ['id_estudiante' => $c[0], 'id_actividad' => $c[1], 'valor' => $c[2]], $celdas));
    }

    private function valor(int $estudiante, int $actividad): ?string
    {
        return DB::table('academico_nota_cuantitativa')->where(['id_estudiante' => $estudiante, 'id_actividad' => $actividad])->value('valor');
    }

    private function historial(): int
    {
        return DB::table('academico_nota_cuantitativa_historial')->where('id_planilla', $this->planilla)->count();
    }

    public function test_guarda_en_bloque_con_historial_y_cambia_o_borra_celdas(): void
    {
        $r = $this->guardar([
            [self::E1, $this->a1, '4'], [self::E1, $this->a2, '4'], [self::E1, $this->b1, '4'],
            [self::E2, $this->a1, '2'], [self::E2, $this->a2, '3.5'], [self::E2, $this->b1, '5'],
        ]);
        $this->assertFalse($r['error'], $r['message']);
        $this->assertSame('6 notas guardadas', $r['message']);
        $this->assertSame(6, DB::table('academico_nota_cuantitativa')->count());
        $this->assertSame(6, $this->historial());
        $this->assertSame(0, DB::table('academico_nota_cuantitativa')->whereNull('created_at')->count());
        $this->assertSame(0, DB::table('academico_nota_cuantitativa_historial')->whereNull('created_at')->count());
        $e1 = collect($r['data']['estudiantes'])->firstWhere('id_user', self::E1)['resultado'];
        $this->assertSame('COMPLETA', $e1['estado']);
        $this->assertEquals(4, $e1['definitiva']);

        // Repetir lo mismo no escribe nada.
        $this->assertSame('No había cambios que guardar', $this->guardar([[self::E1, $this->a1, '4']])['message']);
        $this->assertSame(6, $this->historial());

        // Cambiar una y borrar otra (valor null): la nota cambia, la otra desaparece, dos filas de historial.
        $r = $this->guardar([[self::E1, $this->a1, '3'], [self::E2, $this->a2, null]]);
        $this->assertSame('2 notas guardadas', $r['message']);
        $this->assertEquals(3, $this->valor(self::E1, $this->a1));
        $this->assertNull($this->valor(self::E2, $this->a2));
        $this->assertSame(8, $this->historial());
        $borrada = DB::table('academico_nota_cuantitativa_historial')->where(['id_estudiante' => self::E2, 'id_actividad' => $this->a2])->orderByDesc('id')->first();
        $this->assertEquals(3.5, $borrada->valor_anterior);
        $this->assertNull($borrada->valor_nuevo);
        $this->assertSame('PARCIAL', collect($r['data']['estudiantes'])->firstWhere('id_user', self::E2)['resultado']['estado']);
    }

    public function test_todo_o_nada_y_409_si_la_columna_ya_no_esta(): void
    {
        // Una nota fuera de la escala: no se guarda ninguna.
        $r = $this->guardar([[self::E1, $this->a1, '4'], [self::E2, $this->a1, '7']]);
        $this->assertTrue($r['error']);
        $this->assertSame(0, DB::table('academico_nota_cuantitativa')->count());

        // Otro docente quitó la columna: 409 y nada guardado (el frontend recarga conservando lo escrito).
        DB::table('academico_actividad')->where('id', $this->a2)->update(['activo' => false]);
        $r = $this->guardar([[self::E1, $this->a1, '4'], [self::E1, $this->a2, '4']]);
        $this->assertTrue($r['error']);
        $this->assertSame(409, $r['status']);
        $this->assertSame(0, DB::table('academico_nota_cuantitativa')->count());
        $this->assertSame(0, $this->historial());
    }

    /** Bloque numérico del boletín (fase 5): componentes, definitiva, desempeño y "—" si falta. */
    public function test_bloque_del_boletin(): void
    {
        DB::table('academico_escala_valoracion')->insert([['id' => 1, 'equivalencia_nacional' => 'BAJO'], ['id' => 2, 'equivalencia_nacional' => 'ALTO']]);
        $this->guardar([[self::E1, $this->a1, '4'], [self::E1, $this->a2, '3'], [self::E1, $this->b1, '5'], [self::E2, $this->a1, '2']]);

        $curso = Cursos::find(self::CURSO);
        $periodo = PeriodoAcademico::find(self::PERIODO);
        $r = NotasCuantitativasService::paraBoletin($curso, $periodo, [self::E1, self::E2]);

        $b = $r[self::E1]['bloque'];
        $this->assertEquals(['nombre' => 'SIEE', 'minima' => 1, 'maxima' => 5, 'decimales' => 1], $b['sistema']);
        $this->assertSame(['Bajo', 'Alto'], array_column($b['rangos'], 'nombre'));
        $this->assertSame('ALTO', $b['rangos'][1]['equivalencia_nacional']);
        $mate = $b['asignaturas'][0];
        $this->assertSame('Matemáticas', $mate['asignatura']);
        $this->assertSame('Docente Prueba', $mate['docente']);
        $this->assertEquals([3.5, 5], array_column($mate['componentes'], 'promedio'));
        $this->assertEquals([50, 50], array_column($mate['componentes'], 'porcentaje'));
        $this->assertEquals(4.3, $mate['definitiva']); // (3,5 + 5) / 2 = 4,25 → un decimal, mitad hacia arriba
        $this->assertSame('COMPLETA', $mate['estado']);
        $this->assertSame('Alto', $mate['desempeno']['nombre']);
        $this->assertSame(0, $r[self::E1]['sin_definitiva']);

        // E2 solo tiene una nota: sin definitiva (el boletín muestra "—") y cuenta para el aviso del cierre.
        $e2 = $r[self::E2]['bloque']['asignaturas'][0];
        $this->assertNull($e2['definitiva']);
        $this->assertSame('PARCIAL', $e2['estado']);
        $this->assertNull($e2['desempeno']);
        $this->assertSame(1, $r[self::E2]['sin_definitiva']);
    }

    /**
     * Cierre de un nivel solo numérico (fase 5): sin plan que aprobar, foto tipo CUANTITATIVA con el
     * bloque numérico, aviso de definitivas pendientes (no impide), nada se califica cerrado, y al
     * reabrir se borran las fotos.
     */
    public function test_cierre_de_un_nivel_solo_numerico(): void
    {
        $this->guardar([[self::E1, $this->a1, '4'], [self::E1, $this->a2, '4'], [self::E1, $this->b1, '4']]);
        $notas = app(NotasService::class);
        $coord = ['id' => self::DOCENTE, 'gestiona' => false, 'aprueba' => true, 'niveles' => null];

        // Sin parte cualitativa, el director escribe la observación y la asistencia del boletín en la vista numérica.
        DB::table('curso')->where('id', self::CURSO)->update(['id_director' => self::DOCENTE]);
        $r = $notas->guardarObservaciones(self::DOCENTE, self::CURSO, self::PERIODO, [['id_estudiante' => self::E1, 'observacion' => 'Muy bien.']]);
        $this->assertFalse($r['error'], $r['message']);
        $r = $notas->guardarAsistenciaManual($coord, self::CURSO, self::PERIODO, [['id_estudiante' => self::E1, 'inasistencias' => 2, 'llegadas_tarde' => null]]);
        $this->assertFalse($r['error'], $r['message']);
        $v = $this->s->vistaCurso($coord, self::CURSO, self::PERIODO);
        $this->assertArrayHasKey('data', $v, $v['message']);
        $v = $v['data'];
        $this->assertTrue($v['puede']['observar']);
        $this->assertTrue($v['puede']['asistencia']);
        $this->assertSame('Muy bien.', $v['estudiantes'][0]['observacion']);
        $this->assertSame(2, $v['estudiantes'][0]['asistencia']['inasistencias']);

        $this->assertTrue($notas->cerrar(['id' => self::DOCENTE, 'gestiona' => false, 'aprueba' => false, 'niveles' => []], self::CURSO, self::PERIODO)['error']);

        $r = $notas->cerrar($coord, self::CURSO, self::PERIODO);
        $this->assertFalse($r['error'], $r['message']);
        // E2 no tiene notas: una definitiva pendiente, que no impide cerrar.
        $this->assertSame('Periodo cerrado: 2 boletines guardados. Quedaron 1 definitiva pendiente (por estudiante y asignatura).', $r['message']);

        $b = $notas->boletinesDelCurso(self::CURSO, self::PERIODO);
        $this->assertArrayHasKey('data', $b, $b['message']);
        $fotos = collect($b['data']['boletines'])->keyBy('id_estudiante');
        $e1 = $fotos[self::E1]['datos'];
        $this->assertSame('CUANTITATIVA', $e1['tipo']);
        $this->assertArrayNotHasKey('propositos', $e1);
        $this->assertSame('Muy bien.', $e1['observacion_general']);
        $this->assertSame(1, $e1['numero_lista']);
        $this->assertSame(2, $e1['inasistencias']);
        $this->assertEquals(4, $e1['cuantitativa']['asignaturas'][0]['definitiva']);
        $this->assertNull($fotos[self::E2]['datos']['cuantitativa']['asignaturas'][0]['definitiva']);

        // Cerrado: ni notas ni otro cierre.
        $this->assertTrue($this->guardar([[self::E2, $this->a1, '3']])['error']);
        $this->assertTrue($notas->cerrar($coord, self::CURSO, self::PERIODO)['error']);
        $this->assertFalse($this->s->vistaCurso($coord, self::CURSO, self::PERIODO)['data']['puede']['observar']);
        $this->assertTrue($notas->guardarObservaciones(self::DOCENTE, self::CURSO, self::PERIODO, [['id_estudiante' => self::E1, 'observacion' => 'Otra.']])['error']);

        $this->assertFalse($notas->reabrirCierre($coord, self::CURSO, self::PERIODO)['error']);
        $this->assertSame(0, DB::table('academico_cierre_periodo')->count());
    }

    public function test_registro_de_boletines_dice_quien_cierra_y_que_falta(): void
    {
        $notas = app(NotasService::class);
        $coord = ['id' => self::DOCENTE, 'gestiona' => false, 'aprueba' => true, 'niveles' => null];
        $curso = function (array $actor) use ($notas) {
            $r = $notas->registroBoletines($actor, null, self::PERIODO);
            $this->assertArrayHasKey('data', $r, $r['message']);

            return collect($r['data']['cursos'])->firstWhere('id', self::CURSO);
        };

        // El registro elige el periodo dentro del año vigente.
        DB::table('anio_escolar')->insert(['id' => 1, 'anio_inicio' => 2026, 'anio_fin' => 2027, 'activo' => true]);
        DB::table('periodo_academico')->update(['id_anio_escolar' => 1]);

        $c = $curso($coord);
        $this->assertTrue($c['puede']);
        $this->assertNull($c['cierre']);
        // La planilla abierta sin ninguna nota no cuenta como calificada: aviso, no bloqueo.
        $sinNotas = ['texto' => 'Ninguna nota numérica en el periodo: el cierre del nivel lo salta', 'bloquea' => false];
        $sinObservacion = ['texto' => '2 estudiantes sin observación general', 'bloquea' => false];
        $this->assertSame([$sinNotas, $sinObservacion], $c['pendientes']);
        $this->guardar([[self::E1, $this->a1, '4']]);
        $this->assertSame([$sinObservacion], $curso($coord)['pendientes']);
        $this->assertFalse($curso(['aprueba' => false] + $coord)['puede']);
        $this->assertFalse($curso(['niveles' => [99]] + $coord)['puede'], '154 de otro nivel');

        $this->assertFalse($notas->cerrar($coord, self::CURSO, self::PERIODO)['error']);
        $c = $curso($coord);
        $this->assertSame(2, $c['cierre']['boletines']);
        $this->assertSame([], $c['pendientes']);
    }

    public function test_cerrar_el_nivel_salta_el_curso_sin_notas_aunque_su_planilla_este_abierta(): void
    {
        Schema::create('academico_referente_plan', fn (Blueprint $t) => [$t->id(), $t->integer('id_grado'), $t->integer('id_periodo_academico'), $t->string('estado')]);
        $coord = ['id' => self::DOCENTE, 'gestiona' => false, 'aprueba' => true, 'niveles' => null];
        $cerrar = fn () => app(NotasService::class)->cerrarNivel($coord, 1, self::PERIODO);

        $cerrar();
        $this->assertSame(0, DB::table('academico_boletin')->count());

        // Las notas de una columna quitada no cuentan.
        $this->guardar([[self::E1, $this->a1, '4']]);
        DB::table('academico_actividad')->where('id', $this->a1)->update(['activo' => false]);
        $cerrar();
        $this->assertSame(0, DB::table('academico_boletin')->count());

        // Un ajuste de coordinación sí cuenta.
        DB::table('academico_definitiva_ajuste')->insert(['id_planilla' => $this->planilla, 'id_estudiante' => self::E1, 'valor' => '4', 'motivo' => 'x', 'id_usuario' => self::DOCENTE]);
        $this->assertFalse($cerrar()['error']);
        $this->assertSame(2, DB::table('academico_boletin')->count());
    }

    /** Un cierre que entra entre la validación y la escritura: ya con la planilla bloqueada, no se escribe nada. */
    public function test_un_cierre_simultaneo_impide_guardar_notas_y_ajustes(): void
    {
        $coord = ['id' => self::DOCENTE, 'gestiona' => false, 'aprueba' => true, 'niveles' => null];
        $acciones = [
            fn () => $this->guardar([[self::E1, $this->a1, '4']]),
            fn () => $this->s->crearActividades(self::DOCENTE, self::CURSO, self::PERIODO, self::ASIGNATURA, 1, [['descripcion' => 'Taller']]),
            fn () => $this->s->quitarActividades(self::DOCENTE, self::CURSO, self::PERIODO, self::ASIGNATURA, [$this->a1]),
            fn () => $this->s->ajustar($coord, self::CURSO, self::PERIODO, self::ASIGNATURA, self::E1, '4', 'motivo'),
        ];
        $armado = false;
        DB::listen(function ($q) use (&$armado) {
            // La consulta que bloquea la planilla es la primera dentro de la transacción.
            if ($armado && DB::transactionLevel() > 0 && str_contains($q->sql, 'academico_planilla_cuantitativa')) {
                $armado = false;
                DB::table('academico_cierre_periodo')->insert(['id_curso' => self::CURSO, 'id_periodo_academico' => self::PERIODO, 'id_usuario' => self::DOCENTE]);
            }
        });

        foreach ($acciones as $i => $accion) {
            DB::table('academico_cierre_periodo')->delete();
            $armado = true;
            $r = $accion();
            $this->assertFalse($armado, "acción {$i}: no bloqueó la planilla");
            $this->assertTrue($r['error'], "acción {$i}");
            $this->assertStringContainsString('ya cerró este periodo', $r['message']);
        }
        $this->assertSame(0, $this->historial());
        $this->assertSame(3, DB::table('academico_actividad')->where('activo', true)->count());
    }

    public function test_al_abrir_una_planilla_sin_calificar_toma_la_configuracion_vigente(): void
    {
        Schema::create('academico_sistema_evaluacion', fn (Blueprint $t) => [
            $t->id(), $t->string('nombre'), $t->decimal('nota_minima', 6, 2), $t->decimal('nota_maxima', 6, 2), $t->integer('decimales'), $t->string('redondeo'), $t->boolean('activo'),
        ]);
        Schema::create('academico_sistema_evaluacion_rango', fn (Blueprint $t) => [$t->id(), $t->integer('id_sistema'), $t->integer('id_escala'), $t->decimal('desde', 6, 2)]);
        Schema::drop('academico_sistema_evaluacion_componente');
        Schema::create('academico_sistema_evaluacion_componente', fn (Blueprint $t) => [
            $t->id(), $t->integer('id_sistema'), $t->string('nombre'), $t->string('abreviatura')->nullable(), $t->decimal('porcentaje', 5, 2),
            $t->integer('minimo_notas')->nullable(), $t->text('notas_fijas')->nullable(), $t->integer('orden'), $t->boolean('activo'),
        ]);
        DB::table('nivel_academico')->update(['id_sistema_evaluacion' => 1]);
        DB::table('academico_sistema_evaluacion')->insert(['id' => 1, 'nombre' => 'SIEE', 'nota_minima' => 1, 'nota_maxima' => 5, 'decimales' => 1, 'redondeo' => 'MITAD_ARRIBA', 'activo' => true]);
        DB::table('academico_escala_valoracion')->insert([['id' => 1, 'nombre' => 'Bajo'], ['id' => 2, 'nombre' => 'Alto']]);
        DB::table('academico_sistema_evaluacion_rango')->insert([['id_sistema' => 1, 'id_escala' => 1, 'desde' => 1], ['id_sistema' => 1, 'id_escala' => 2, 'desde' => 3]]);
        DB::table('academico_sistema_evaluacion_componente')->insert([
            ['id' => 1, 'id_sistema' => 1, 'nombre' => 'Procesos', 'porcentaje' => 70, 'notas_fijas' => null, 'orden' => 1, 'activo' => true],
            ['id' => 2, 'id_sistema' => 1, 'nombre' => 'Fija', 'porcentaje' => 30, 'notas_fijas' => '["Examen","Proyecto"]', 'orden' => 2, 'activo' => true],
        ]);
        $abrir = function () {
            $r = $this->s->planilla(self::DOCENTE, self::CURSO, self::PERIODO, self::ASIGNATURA);
            $this->assertFalse($r['error'], $r['message']);

            return collect($r['data']['componentes'])->keyBy('id');
        };

        // El docente la tenía abierta de antes: su primera nota ya se guarda con la configuración vigente.
        $porcentaje = fn () => json_decode(DB::table('academico_planilla_cuantitativa')->value('configuracion'), true)['componentes'][0]['porcentaje'];
        DB::beginTransaction();
        $this->assertFalse($this->guardar([[self::E1, $this->a1, '4']])['error']);
        $this->assertSame(7000, $porcentaje());
        DB::rollBack();
        // Igual con un ajuste de coordinación.
        DB::beginTransaction();
        $coord = ['id' => self::DOCENTE, 'gestiona' => false, 'aprueba' => true, 'niveles' => null];
        $this->assertFalse($this->s->ajustar($coord, self::CURSO, self::PERIODO, self::ASIGNATURA, self::E1, '4', 'motivo')['error']);
        $this->assertSame(7000, $porcentaje());
        DB::rollBack();

        // Sin calificar: porcentajes y notas fijas nuevos; las columnas del docente siguen.
        $c = $abrir();
        $this->assertEquals([70, 30], [$c[1]['porcentaje'], $c[2]['porcentaje']]);
        $this->assertSame([$this->a1, $this->a2], $c[1]['actividades']->pluck('id')->all());
        $this->assertSame(['Examen', 'Proyecto'], $c[2]['actividades']->pluck('descripcion')->all());
        // Abrir de nuevo sin cambios no la toca.
        $this->assertEquals($c[2]['actividades'], $abrir()[2]['actividades']);

        // Con una nota, la configuración queda fija.
        $this->assertFalse($this->guardar([[self::E1, $this->a1, '4']])['error']);
        DB::table('academico_sistema_evaluacion_componente')->where('id', 1)->update(['porcentaje' => 60]);
        DB::table('academico_sistema_evaluacion_componente')->where('id', 2)->update(['porcentaje' => 40]);
        $this->assertEquals(70, $abrir()[1]['porcentaje']);

        // Sin calificar de nuevo, el componente del docente pasa a fijo: se le avisa qué columnas se ocultaron.
        DB::table('academico_nota_cuantitativa')->delete();
        DB::table('academico_nota_cuantitativa_historial')->delete();
        $ocultas = fn () => $this->s->planilla(self::DOCENTE, self::CURSO, self::PERIODO, self::ASIGNATURA)['data']['notas_ocultas'];
        $this->assertSame([], $ocultas());
        DB::table('academico_sistema_evaluacion_componente')->where('id', 1)->update(['notas_fijas' => '["Única"]']);
        $this->assertSame([
            ['descripcion' => 'Nota 1', 'componente' => 'Procesos'], ['descripcion' => 'Nota 2', 'componente' => 'Procesos'],
        ], $ocultas());
        // Si el componente vuelve a ser del docente, sus columnas reaparecen.
        $fijas = fn (?string $notas) => DB::table('academico_sistema_evaluacion_componente')->where('id', 1)->update(['notas_fijas' => $notas]);
        $fijas(null);
        $this->assertSame([$this->a1, $this->a2], $abrir()[1]['actividades']->pluck('id')->all());
        $this->assertSame([], $ocultas());
        $fijas('["Única"]');
        // El aviso se va al empezar a calificar.
        $r = $this->guardar([[self::E1, $abrir()[1]['actividades'][0]['id'], '4']]);
        $this->assertFalse($r['error'], $r['message']);
        $this->assertSame([], $r['data']['notas_ocultas']);
    }

    /** El mensaje indica el único camino posible: escala y rangos se validan uno contra el otro. */
    public function test_cambiar_la_escala_de_un_nivel_con_sistema_explica_como_hacerlo(): void
    {
        Schema::create('academico_sistema_evaluacion', fn (Blueprint $t) => [$t->id(), $t->string('nombre')]);
        Schema::create('academico_sistema_evaluacion_rango', fn (Blueprint $t) => [$t->id(), $t->integer('id_sistema'), $t->integer('id_escala'), $t->decimal('desde', 6, 2)]);
        DB::table('nivel_academico')->update(['id_sistema_evaluacion' => 1]);
        DB::table('academico_sistema_evaluacion')->insert(['id' => 1, 'nombre' => 'SIEE']);
        DB::table('academico_escala_valoracion')->insert(['nombre' => 'Superior', 'activo' => true]);

        $error = NotasCuantitativasService::errorDeCoberturaDeNiveles(null);
        $this->assertStringContainsString('«Superior»', $error);
        $this->assertStringContainsString('deja «Sin sistema» los niveles que lo usan', $error);

        DB::table('nivel_academico')->update(['id_sistema_evaluacion' => null]);
        $this->assertNull(NotasCuantitativasService::errorDeCoberturaDeNiveles(null));
    }

    public function test_quitar_en_lote_desactiva_las_que_tienen_notas_y_borra_las_demas(): void
    {
        $this->guardar([[self::E1, $this->a1, '4']]);
        $quitar = fn (array $ids) => $this->s->quitarActividades(self::DOCENTE, self::CURSO, self::PERIODO, self::ASIGNATURA, $ids);

        // Todo o nada: con una ajena, o con una de componente fijo, no se quita ninguna.
        $this->assertTrue($quitar([$this->a1, 999])['error']);
        $this->assertTrue($quitar([$this->a2, $this->b1])['error']);
        $this->assertSame(3, DB::table('academico_actividad')->where('activo', true)->count());

        $r = $quitar([$this->a1, $this->a2]);
        $this->assertFalse($r['error'], $r['message']);
        $this->assertFalse((bool) DB::table('academico_actividad')->where('id', $this->a1)->value('activo'));
        $this->assertEquals(4, $this->valor(self::E1, $this->a1), 'la nota de una columna desactivada se conserva');
        $this->assertFalse(DB::table('academico_actividad')->where('id', $this->a2)->exists(), 'sin notas se borra');
        $this->assertTrue($quitar([$this->a1])['error'], 'ya quitada');
    }
}
