<?php

namespace Tests\Unit\Logs;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * logs-laravel:limpiar en una carpeta temporal propia (nunca storage/logs real), con la fecha fija
 * en 2026-12-02 y los canales de config/logging.php apuntando a esa carpeta.
 */
class LogsLaravelLimpiarTest extends TestCase
{
    private string $raiz;

    private string $logs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->raiz = sys_get_temp_dir() . '/omnia-logs-prueba-' . bin2hex(random_bytes(6));
        $this->logs = $this->raiz . '/logs';
        File::ensureDirectoryExists($this->logs . '/mail');
        $this->app->useStoragePath($this->raiz);
        config(['logging.channels' => [
            'single' => ['driver' => 'single', 'path' => "{$this->logs}/laravel.log"],
            'daily' => ['driver' => 'daily', 'path' => "{$this->logs}/laravel.log", 'days' => 14],
            'cron' => ['driver' => 'daily', 'path' => "{$this->logs}/cron.log", 'days' => 30],
            'mail' => ['driver' => 'daily', 'path' => "{$this->logs}/mail/mail.log", 'days' => 14],
            'afuera' => ['driver' => 'single', 'path' => "{$this->raiz}/afuera.log"],
        ]]);
        $this->travelTo('2026-12-02 23:55:00');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->raiz);
        parent::tearDown();
    }

    private function crear(string $relativo, string $contenido = 'línea'): string
    {
        File::put("{$this->raiz}/{$relativo}", $contenido);

        return "{$this->raiz}/{$relativo}";
    }

    public function test_rota_archiva_en_historial_y_borra_lo_vencido_segun_su_canal(): void
    {
        $this->crear('logs/laravel.log', 'errores de hoy');
        $this->crear('logs/laravel-2026-11-18.log'); // 14 días: se archiva y se queda
        $this->crear('logs/laravel-2026-11-17.log'); // 15 días: se borra
        $this->crear('logs/cron-2026-12-02.log');    // el de hoy, en uso: no se mueve
        $this->crear('logs/cron-2026-11-02.log');    // 30 días (su canal): se archiva y se queda
        $this->crear('logs/cron-2026-11-01.log');    // 31 días: se borra
        $this->crear('logs/mail/mail-2026-12-01.log'); // ayer: a historial/mail/
        $this->crear('logs/mail/mail-2026-11-10.log'); // 22 días con retención 14: se borra
        $this->crear('logs/otro-2026-01-01.log');    // sin canal: retención por defecto (14): se borra
        $this->crear('logs/notas.txt');              // no es .log: no se toca
        $this->crear('logs/otro.log');               // sin fecha (en uso): no se toca
        $this->crear('afuera.log', 'fuera de storage/logs');
        $this->crear('viejo-2020-01-01.log');        // fuera de storage/logs: no se toca

        $this->artisan('logs-laravel:limpiar')->expectsOutput('Logs rotados: 1 · archivados: 7 · borrados: 4')->assertSuccessful();

        $h = "{$this->logs}/historial";
        $this->assertFileDoesNotExist("{$this->logs}/laravel.log", 'rotado; Laravel lo crea al escribir');
        $this->assertSame('errores de hoy', File::get("{$h}/laravel-2026-12-02.log"));
        $this->assertFileExists("{$h}/laravel-2026-11-18.log");
        $this->assertFileDoesNotExist("{$this->logs}/laravel-2026-11-18.log");
        $this->assertFileDoesNotExist("{$h}/laravel-2026-11-17.log");
        $this->assertFileExists("{$this->logs}/cron-2026-12-02.log");
        $this->assertFileExists("{$h}/cron-2026-11-02.log");
        $this->assertFileDoesNotExist("{$h}/cron-2026-11-01.log");
        $this->assertFileExists("{$h}/mail/mail-2026-12-01.log");
        $this->assertFileDoesNotExist("{$this->logs}/mail/mail-2026-12-01.log");
        $this->assertFileDoesNotExist("{$h}/mail/mail-2026-11-10.log");
        $this->assertFileDoesNotExist("{$h}/otro-2026-01-01.log");
        $this->assertFileExists("{$this->logs}/notas.txt");
        $this->assertFileExists("{$this->logs}/otro.log");
        $this->assertSame('fuera de storage/logs', File::get("{$this->raiz}/afuera.log"), 'un single fuera de la carpeta no se rota');
        $this->assertFileExists("{$this->raiz}/viejo-2020-01-01.log");
    }

    public function test_dos_veces_el_mismo_dia_no_pisa_lo_rotado(): void
    {
        $this->crear('logs/laravel.log', 'primera');
        $this->artisan('logs-laravel:limpiar')->assertSuccessful();
        $this->crear('logs/laravel.log', 'segunda');
        $this->artisan('logs-laravel:limpiar')->assertSuccessful();

        $this->assertSame('primera', File::get("{$this->logs}/historial/laravel-2026-12-02.log"));
        $this->assertSame('segunda', File::get("{$this->logs}/historial/laravel-2026-12-02-235500.log"));
    }

    public function test_vacio_no_se_rota_y_dias_invalido_falla(): void
    {
        $this->crear('logs/laravel.log', '');
        $this->artisan('logs-laravel:limpiar')->expectsOutput('Logs rotados: 0 · archivados: 0 · borrados: 0')->assertSuccessful();
        $this->assertFileExists("{$this->logs}/laravel.log");

        $this->crear('logs/otro-2026-11-25.log');
        $this->artisan('logs-laravel:limpiar', ['--dias' => 5])->expectsOutput('Logs rotados: 0 · archivados: 1 · borrados: 1')->assertSuccessful();
        $this->artisan('logs-laravel:limpiar', ['--dias' => 0])->assertFailed();
    }

    public function test_esta_programado(): void
    {
        $tarea = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'logs-laravel:limpiar'));

        $this->assertNotNull($tarea);
        $this->assertSame('55 23 * * *', $tarea->expression);
    }
}
