<?php

namespace Tests\Unit\Scheduling;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * El log `cron` (RegistrarTareaProgramada): una línea por evento del scheduler, con el nombre del
 * comando sin la ruta del binario. No corre schedule:run (ejecutaría las tareas reales): dispara
 * los mismos eventos que él, con tareas armadas por el Schedule de verdad. Log en un temporal.
 */
class RegistrarTareaProgramadaTest extends TestCase
{
    private string $archivo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archivo = sys_get_temp_dir() . '/omnia-cron-prueba-' . bin2hex(random_bytes(6)) . '.log';
        config(['logging.channels.cron' => ['driver' => 'single', 'path' => $this->archivo, 'level' => 'info']]);
        Log::forgetChannel('cron');
    }

    protected function tearDown(): void
    {
        @unlink($this->archivo);
        parent::tearDown();
    }

    public function test_registra_inicio_fin_fallo_y_omision(): void
    {
        $schedule = app(Schedule::class);
        $tarea = $schedule->command('fotos-curso:limpiar-cache');
        $conNombre = $schedule->call(fn () => null)->description('tarea con nombre');

        event(new ScheduledTaskStarting($tarea));
        $tarea->exitCode = 0;
        event(new ScheduledTaskFinished($tarea, 1.234));
        $tarea->exitCode = 1;
        event(new ScheduledTaskFinished($tarea, 0.5));
        event(new ScheduledTaskFailed($tarea, new \RuntimeException('se cayó la conexión ' . str_repeat('x', 500))));
        event(new ScheduledTaskSkipped($conNombre));

        $lineas = array_values(array_filter(explode("\n", (string) file_get_contents($this->archivo))));

        $this->assertCount(5, $lineas);
        $this->assertStringContainsString('.INFO: Empieza fotos-curso:limpiar-cache', $lineas[0]);
        $this->assertStringContainsString('.INFO: Termina fotos-curso:limpiar-cache en 1.23 s (código 0)', $lineas[1]);
        $this->assertStringContainsString('.WARNING: Termina CON ERROR fotos-curso:limpiar-cache en 0.50 s (código 1)', $lineas[2]);
        $this->assertStringContainsString('.ERROR: FALLA fotos-curso:limpiar-cache: RuntimeException: se cayó la conexión', $lineas[3]);
        $this->assertStringContainsString('.INFO: Se omite tarea con nombre', $lineas[4]);

        // Ni la ruta del binario de PHP ni la de artisan; el mensaje del fallo, recortado.
        $this->assertStringNotContainsString(PHP_BINARY, (string) file_get_contents($this->archivo));
        $this->assertStringNotContainsString("'artisan'", (string) file_get_contents($this->archivo));
        $this->assertLessThan(400, strlen($lineas[3]));
    }

    /** Las tareas reales de routes/console.php se nombran por su comando. */
    public function test_nombra_las_tareas_programadas_reales(): void
    {
        $tareas = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'fotos-curso:limpiar-cache'));
        $this->assertCount(1, $tareas, 'la limpieza de la caché de fotos está programada');

        event(new ScheduledTaskStarting($tareas->first()));
        $this->assertStringContainsString('Empieza fotos-curso:limpiar-cache', (string) file_get_contents($this->archivo));
    }
}
