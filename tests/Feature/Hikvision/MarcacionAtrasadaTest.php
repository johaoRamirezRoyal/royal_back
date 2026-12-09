<?php

namespace Tests\Feature\Hikvision;

use App\Http\Controllers\Hikvision\HikvisionController;
use App\Models\AsistenciaGestion\AsistenciaGestion;
use App\Services\AsistenciaTrabajadores\AsistenciaGestionService;
use App\Services\MailService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Terminal sin red que envía sus eventos horas después (2026-11-09): la entrada es la
 * marcación más temprana del día y la salida la más tardía, lleguen en el orden que lleguen.
 * Tablas mínimas en sqlite en memoria; nunca toca una base real.
 */
class MarcacionAtrasadaTest extends TestCase
{
    private AsistenciaGestionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Corre los tests con `composer run test` (limpia la caché de config).');

        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id_user');
            $t->integer('perfil')->nullable();
            $t->string('nombre')->nullable();
            $t->string('apellido')->nullable();
            $t->string('documento')->nullable();
            $t->string('correo')->nullable();
            $t->integer('id_nivel')->nullable();
        });
        Schema::create('asistencia_horarios_estandar', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('grupo_id')->nullable();
            $t->boolean('activo')->default(true);
            $t->text('dias_habiles')->nullable();
            $t->time('hora_minima_salida')->nullable();
            $t->time('hora_salida_esperada')->nullable();
            $t->time('hora_cierre_automatico')->nullable();
            $t->boolean('notificar_trabajador')->default(false);
            $t->boolean('notificar_rh')->default(false);
        });
        Schema::create('asistencia_puntualidad_bandas', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_horario');
            $t->integer('orden')->default(0);
            $t->string('nombre')->nullable();
            $t->time('hora_desde')->nullable();
            $t->time('hora_hasta')->nullable();
        });
        Schema::create('configuracion_asistencia', function (Blueprint $t) {
            $t->increments('id');
            $t->boolean('notificar_llegada_tarde')->default(false);
            $t->boolean('notificar_llegada_tarde_trabajador')->default(false);
            $t->boolean('notificar_recursos_humanos')->default(false);
            $t->boolean('notificar_coordinador_nivel')->default(false);
            $t->time('hora_minima_salida_defecto')->nullable();
        });
        Schema::create('asistencia_gestion', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_user');
            $t->date('fecha_asistencia');
            $t->time('hora_asistencia')->nullable();
            $t->time('hora_salida')->nullable();
            $t->text('observacion')->nullable();
            $t->boolean('revocado')->default(false);
            $t->string('correo_llegada_tarde', 20)->nullable();
            $t->dateTime('correo_llegada_tarde_at')->nullable();
            $t->integer('QR')->default(0);
            $t->dateTime('fechareg')->nullable();
            $t->unique(['id_user', 'fecha_asistencia']);
        });
        // El cast 'date' guarda "Y-m-d H:i:s"; MySQL lo trunca a la fecha en una columna DATE,
        // sqlite no. Sin esto, buscar por fecha no encuentra la fila.
        DB::statement("CREATE TRIGGER fecha_solo_dia AFTER INSERT ON asistencia_gestion BEGIN
            UPDATE asistencia_gestion SET fecha_asistencia = date(NEW.fecha_asistencia) WHERE id = NEW.id; END");
        Schema::create('asistencia_gestion_marcaciones', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_asistencia');
            $t->time('hora');
        });

        // El grupo de Hikvision (y con él el horario) sale del tipo de perfil y de la opción 171.
        Schema::create('perfiles', function (Blueprint $t) {
            $t->increments('id_perfil');
            $t->string('tipo')->nullable();
        });
        Schema::create('cron_modulos', fn (Blueprint $t) => $t->increments('id'));
        Schema::create('cron_opciones', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_modulo');
        });
        Schema::create('cron_permisos', function (Blueprint $t) {
            $t->integer('id_opcion');
            $t->integer('id_perfil');
            $t->boolean('activo')->default(true);
        });
        DB::table('perfiles')->insert(['id_perfil' => 3, 'tipo' => 'DOCENTE']);
        (fn () => self::$gruposPorPerfil = [])->call(new \App\Services\Hikvisionattendance\hikvisionattendanceService());

        DB::table('usuarios')->insert(['id_user' => 2943, 'perfil' => 3]);
        DB::table('asistencia_horarios_estandar')->insert([
            'grupo_id' => null,
            'activo' => true,
            'dias_habiles' => json_encode([1, 2, 3, 4, 5, 6, 7]),
            'hora_minima_salida' => '12:00:00',
        ]);

        // Caché estática de horarios del modelo: otra prueba pudo haberla llenado.
        (fn () => self::$horariosCache = null)->call(new AsistenciaGestion());

        $this->service = app(AsistenciaGestionService::class);
    }

    private function fila(): AsistenciaGestion
    {
        return AsistenciaGestion::where('id_user', 2943)->where('fecha_asistencia', '2026-11-09')->firstOrFail();
    }

    public function test_una_marcacion_anterior_que_llega_despues_pasa_a_ser_la_entrada(): void
    {
        // Llega primero la de la tarde, luego la de la mañana (orden invertido).
        $this->service->registrarMarcacion(2943, '2026-11-09', '13:40:46');
        $this->service->registrarMarcacion(2943, '2026-11-09', '06:22:49');

        $fila = $this->fila();
        $this->assertSame('06:22:49', $fila->hora_asistencia->format('H:i:s'));
        // La entrada que se reemplazó sigue contando: como es después de la hora mínima, es la salida.
        $this->assertSame('13:40:46', $fila->hora_salida?->format('H:i:s'));
    }

    public function test_en_orden_cronologico_la_entrada_y_la_salida_no_cambian(): void
    {
        $this->service->registrarMarcacion(2943, '2026-11-09', '06:22:49');
        $this->service->registrarMarcacion(2943, '2026-11-09', '13:40:46');
        $this->service->registrarMarcacion(2943, '2026-11-09', '10:00:00'); // antes de la hora mínima: solo marcación

        $fila = $this->fila();
        $this->assertSame('06:22:49', $fila->hora_asistencia->format('H:i:s'));
        $this->assertSame('13:40:46', $fila->hora_salida?->format('H:i:s'));
        $this->assertSame(2, DB::table('asistencia_gestion_marcaciones')->count());
    }

    /**
     * Aviso de llegada tarde solo al trabajador, con una banda "Tarde" desde las 07:15:01.
     * El servicio se vuelve a resolver para que use el MailService falso.
     *
     * @param  array<int, string>  $asuntos  asuntos de los correos que se esperan, en orden
     */
    private function conAvisoDeTardanza(array $asuntos): void
    {
        DB::table('usuarios')->where('id_user', 2943)->update(['nombre' => 'Ana', 'correo' => 'ana@example.com']);
        DB::table('configuracion_asistencia')->insert(['notificar_llegada_tarde' => true, 'notificar_llegada_tarde_trabajador' => true]);
        DB::table('asistencia_puntualidad_bandas')->insert([
            ['id_horario' => 1, 'orden' => 1, 'nombre' => 'A tiempo', 'hora_desde' => null, 'hora_hasta' => '07:15:00'],
            ['id_horario' => 1, 'orden' => 2, 'nombre' => 'Tarde', 'hora_desde' => '07:15:01', 'hora_hasta' => null],
        ]);

        $mail = $this->mock(MailService::class);
        foreach ($asuntos as $asunto) {
            $mail->shouldReceive('sendGeneric')->once()->withArgs(fn ($to, $titulo) => $titulo === $asunto)->andReturn(['error' => false]);
        }
        if ($asuntos === []) {
            $mail->shouldNotReceive('sendGeneric');
        }

        $this->service = app(AsistenciaGestionService::class);
    }

    public function test_el_aviso_de_tardanza_sale_pasada_la_espera(): void
    {
        $this->conAvisoDeTardanza(['Llegada tarde registrada']);
        Carbon::setTestNow('2026-11-09 07:30:30');

        $this->service->registrarMarcacion(2943, '2026-11-09', '07:30:00');
        $this->assertSame('pendiente', $this->fila()->correo_llegada_tarde);

        $this->service->avisarLlegadasTardePendientes(); // aún dentro de la espera: no sale
        $this->assertSame('pendiente', $this->fila()->correo_llegada_tarde);

        Carbon::setTestNow('2026-11-09 07:36:00');
        $this->service->avisarLlegadasTardePendientes();
        $this->assertSame('enviado', $this->fila()->correo_llegada_tarde);
    }

    public function test_una_marcacion_anterior_dentro_de_la_espera_cancela_el_aviso(): void
    {
        $this->conAvisoDeTardanza([]);
        Carbon::setTestNow('2026-11-09 07:30:30');

        $this->service->registrarMarcacion(2943, '2026-11-09', '07:30:00');
        // Otra terminal que estaba sin red manda la de las 06:55.
        $this->service->registrarMarcacion(2943, '2026-11-09', '06:55:00');

        Carbon::setTestNow('2026-11-09 07:36:00');
        $this->service->avisarLlegadasTardePendientes();
        $this->assertNull($this->fila()->correo_llegada_tarde);
    }

    public function test_una_marcacion_anterior_despues_del_aviso_manda_la_correccion(): void
    {
        $this->conAvisoDeTardanza(['Llegada tarde registrada', 'Corrección: tu llegada no fue tarde']);
        Carbon::setTestNow('2026-11-09 07:30:30');

        $this->service->registrarMarcacion(2943, '2026-11-09', '07:30:00');
        Carbon::setTestNow('2026-11-09 07:36:00');
        $this->service->avisarLlegadasTardePendientes();

        Carbon::setTestNow('2026-11-09 09:00:00');
        $this->service->registrarMarcacion(2943, '2026-11-09', '06:55:00');
        $this->app->terminate(); // la corrección sale después de responder

        $this->assertSame('corregido', $this->fila()->correo_llegada_tarde);
    }

    public function test_un_aviso_atascado_mas_de_2_horas_no_se_envia(): void
    {
        $this->conAvisoDeTardanza([]);
        Carbon::setTestNow('2026-11-09 07:30:30');
        $this->service->registrarMarcacion(2943, '2026-11-09', '07:30:00');

        // El scheduler estuvo detenido: la siguiente corrida es 3 h después.
        Carbon::setTestNow('2026-11-09 10:30:30');
        $this->service->avisarLlegadasTardePendientes();

        $this->assertSame('atrasado', $this->fila()->correo_llegada_tarde);
    }

    public function test_si_otra_peticion_crea_la_fila_a_la_vez_la_marcacion_no_se_pierde(): void
    {
        // Simula la carrera: justo después de que esta petición ve "no hay fila", otra
        // terminal crea la de las 07:30. Esta (06:55) choca con ella en firstOrCreate.
        $creada = false;
        DB::listen(function ($query) use (&$creada) {
            if (!$creada && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'asistencia_gestion')) {
                $creada = true;
                DB::table('asistencia_gestion')->insert(['id_user' => 2943, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:30:00']);
            }
        });

        $this->service->registrarMarcacion(2943, '2026-11-09', '06:55:00');

        $this->assertTrue($creada);
        $this->assertSame('06:55:00', $this->fila()->hora_asistencia->format('H:i:s'));
    }

    public function test_el_cierre_automatico_no_deja_la_salida_antes_de_la_entrada(): void
    {
        $this->conAvisoDeTardanza([]); // sin correos: el horario no avisa al trabajador ni a RH
        DB::table('asistencia_horarios_estandar')->update(['hora_salida_esperada' => '16:00:00', 'hora_cierre_automatico' => '17:00:00']);
        DB::table('usuarios')->insert(['id_user' => 2944, 'perfil' => 3]);
        DB::table('asistencia_gestion')->insert([
            ['id_user' => 2943, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:00:00'],
            ['id_user' => 2944, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '17:20:00'], // turno de tarde
        ]);
        Carbon::setTestNow('2026-11-09 17:30:00');

        $this->service->cerrarAsistenciasVencidas();

        $salida = fn (int $id) => DB::table('asistencia_gestion')->where('id_user', $id)->value('hora_salida');
        $this->assertSame('16:00:00', $salida(2943));
        $this->assertNull($salida(2944));
    }

    public function test_el_top_de_tardanzas_usa_las_franjas_del_horario(): void
    {
        $this->conAvisoDeTardanza([]); // "Tarde" desde las 07:15:01
        DB::table('usuarios')->insert(['id_user' => 2944, 'perfil' => 3, 'nombre' => 'Luis']);
        DB::table('asistencia_gestion')->insert([
            ['id_user' => 2943, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:10:00'], // a tiempo
            ['id_user' => 2944, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:30:00'],
            ['id_user' => 2944, 'fecha_asistencia' => '2026-11-10', 'hora_asistencia' => '07:40:00'],
        ]);
        DB::table('asistencia_gestion')->where('id_user', 2944)->where('hora_asistencia', '07:40:00')->update(['revocado' => true]);

        $top = $this->service->topUsuariosLlegadasTarde(['fecha_desde' => '2026-11-01'])['data'];

        $this->assertSame([['id_user' => 2944, 'nombre' => 'Luis', 'perfil' => 3, 'total_llegadas_tarde' => 1]], $top->all());
    }

    public function test_una_marcacion_real_reemplaza_la_salida_automatica_aunque_sea_anterior(): void
    {
        DB::table('asistencia_gestion')->insert([
            'id_user' => 2943, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:00:00',
            'hora_salida' => '16:00:00', 'observacion' => 'Salida marcada automáticamente: el usuario no registró su salida antes de la hora esperada (16:00).',
        ]);

        // Al día siguiente llegan las salidas reales que la terminal tenía guardadas.
        $this->service->registrarMarcacion(2943, '2026-11-09', '15:00:00');
        $this->service->registrarMarcacion(2943, '2026-11-09', '14:00:00'); // ya no es automática: no la pisa

        $fila = $this->fila();
        $this->assertSame('15:00:00', $fila->hora_salida?->format('H:i:s'));
        $this->assertNull($fila->observacion);
    }

    public function test_la_hora_minima_de_salida_es_la_del_dia_de_la_marcacion(): void
    {
        // Horario de lunes a viernes con salida desde las 12:00; los fines de semana, el valor
        // por defecto (09:00). 2026-11-06 es viernes y 2026-11-07, sábado.
        DB::table('asistencia_horarios_estandar')->update(['dias_habiles' => json_encode([1, 2, 3, 4, 5])]);
        DB::table('configuracion_asistencia')->insert(['hora_minima_salida_defecto' => '09:00:00']);
        Carbon::setTestNow('2026-11-07 08:00:00');

        $this->service->registrarMarcacion(2943, '2026-11-06', '07:00:00');
        $this->service->registrarMarcacion(2943, '2026-11-06', '10:00:00'); // salió a una diligencia

        $this->assertNull(AsistenciaGestion::where('id_user', 2943)->value('hora_salida'));
    }

    public function test_un_evento_de_hace_mas_de_7_dias_se_descarta_y_no_se_registra_hoy(): void
    {
        Carbon::setTestNow('2026-11-20 10:30:00');
        $controller = (new \ReflectionClass(HikvisionController::class))->newInstanceWithoutConstructor();
        $momento = fn (?string $dateTime) => (fn () => $this->momentoDelEvento($dateTime, 2943))->call($controller);

        $this->assertNull($momento('2026-11-09T06:55:00-05:00')); // terminal sin red 11 días
        $this->assertSame('2026-11-17 06:55:00', $momento('2026-11-17T06:55:00-05:00')?->toDateTimeString());
        // Reloj reiniciado (corte de luz): el evento es en vivo, vale la hora del servidor.
        $this->assertSame('2026-11-20 10:30:00', $momento('2000-01-01T00:05:00-05:00')?->toDateTimeString());
    }

    public function test_un_aviso_que_ya_reclamo_otra_corrida_no_se_vuelve_a_enviar(): void
    {
        $this->conAvisoDeTardanza([]);
        Carbon::setTestNow('2026-11-09 07:30:30');
        $this->service->registrarMarcacion(2943, '2026-11-09', '07:30:00');
        // Otra corrida (correo lento, venció el bloqueo) ya lo tomó y lo está enviando.
        DB::table('asistencia_gestion')->update(['correo_llegada_tarde_at' => '2026-11-09 07:36:00']);

        Carbon::setTestNow('2026-11-09 07:46:00');
        $this->service->avisarLlegadasTardePendientes();

        $this->assertSame('pendiente', $this->fila()->correo_llegada_tarde);
    }

    public function test_si_la_entrada_cambia_mientras_sale_el_aviso_se_manda_la_correccion(): void
    {
        $this->conAvisoDeTardanza([]);
        $mail = $this->mock(MailService::class);
        // Mientras sale el aviso llega la marcación de las 06:55 de otra terminal.
        $mail->shouldReceive('sendGeneric')->once()->withArgs(fn ($to, $titulo) => $titulo === 'Llegada tarde registrada')
            ->andReturnUsing(function () {
                DB::table('asistencia_gestion')->update(['hora_asistencia' => '06:55:00']);

                return ['error' => false];
            });
        $mail->shouldReceive('sendGeneric')->once()->withArgs(fn ($to, $titulo) => $titulo === 'Corrección: tu llegada no fue tarde')->andReturn(['error' => false]);
        $this->service = app(AsistenciaGestionService::class);

        Carbon::setTestNow('2026-11-09 07:30:30');
        $this->service->registrarMarcacion(2943, '2026-11-09', '07:30:00');
        Carbon::setTestNow('2026-11-09 07:36:00');
        $this->service->avisarLlegadasTardePendientes();

        $this->assertSame('corregido', $this->fila()->correo_llegada_tarde);
    }

    public function test_el_cierre_automatico_no_pisa_una_salida_real_que_llega_mientras_corre(): void
    {
        $this->conAvisoDeTardanza([]); // ningún correo: la fila ya no está abierta cuando le toca
        DB::table('asistencia_horarios_estandar')->update([
            'hora_salida_esperada' => '16:00:00', 'hora_cierre_automatico' => '17:00:00', 'notificar_trabajador' => true,
        ]);
        DB::table('asistencia_gestion')->insert(['id_user' => 2943, 'fecha_asistencia' => '2026-11-09', 'hora_asistencia' => '07:00:00']);
        Carbon::setTestNow('2026-11-09 17:05:00');

        // Justo después de que el cierre lee las filas abiertas, llega la salida real de las 17:02.
        $llego = false;
        DB::listen(function ($query) use (&$llego) {
            if (!$llego && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"hora_salida" is null')) {
                $llego = true;
                DB::table('asistencia_gestion')->update(['hora_salida' => '17:02:00']);
            }
        });

        $this->service->cerrarAsistenciasVencidas();

        $this->assertTrue($llego);
        $fila = $this->fila();
        $this->assertSame('17:02:00', $fila->hora_salida?->format('H:i:s'));
        $this->assertNull($fila->observacion);
    }
}
