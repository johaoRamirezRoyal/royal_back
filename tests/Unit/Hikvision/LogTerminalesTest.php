<?php

namespace Tests\Unit\Hikvision;

use App\Support\LogTerminales;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Los eventos de las terminales van aparte de laravel.log, en una carpeta por colegio. */
class LogTerminalesTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/log-terminales-' . uniqid();
        $this->app->useStoragePath($this->storage);
        // Caché estática de canales: otra prueba pudo haber creado uno con otra ruta.
        (fn () => self::$canales = [])->call(new LogTerminales());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function archivo(string $carpeta): string
    {
        return "{$this->storage}/logs/terminales/{$carpeta}/terminales-" . now()->format('Y-m-d') . '.log';
    }

    public function test_cada_colegio_escribe_en_su_carpeta(): void
    {
        config(['database.default' => 'sami_hebreo']);
        LogTerminales::colegio()->info('[hikvision-notification] evento hebreo');

        config(['database.default' => 'mysql']);
        LogTerminales::colegio()->info('[hikvision-notification] evento royal');

        LogTerminales::sinColegio()->warning('[hikvision-notification] petición rechazada');

        $this->assertStringContainsString('evento hebreo', File::get($this->archivo('sami_hebreo')));
        $this->assertStringContainsString('evento royal', File::get($this->archivo('royal')));
        $this->assertStringNotContainsString('evento hebreo', File::get($this->archivo('royal')));
        $this->assertStringContainsString('petición rechazada', File::get($this->archivo('sin-colegio')));
        $this->assertFileDoesNotExist("{$this->storage}/logs/laravel.log");
    }

    public function test_sin_el_canal_en_la_config_sigue_escribiendo(): void
    {
        // Caché de config vieja en el servidor: el canal `terminales` no existe.
        config(['logging.channels.terminales' => null, 'database.default' => 'mysql']);

        LogTerminales::colegio()->info('[hikvision-notification] con config vieja');

        $this->assertStringContainsString('con config vieja', File::get($this->archivo('royal')));
    }
}
