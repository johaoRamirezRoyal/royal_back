<?php

namespace App\Support;

use App\Services\AdminManagement\BasesDatosService;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

/**
 * Log de los eventos que mandan las terminales Hikvision (webhook /pushNotification), aparte de
 * laravel.log y en una carpeta por colegio: storage/logs/terminales/<colegio>/terminales-AAAA-MM-DD.log.
 * <colegio> es la carpeta de la base en uso (mysql → royal; las demás, su connection). Lo que
 * pasa antes de saber de qué colegio es (petición rechazada, IP de varios colegios) va a
 * terminales/sin-colegio/. La retención es la del canal `terminales` de config/logging.php, que
 * logs-laravel:limpiar lee por el nombre del archivo.
 */
final class LogTerminales
{
    /** @var array<string, LoggerInterface> */
    private static array $canales = [];

    /** El colegio de la base en uso: el middleware hikvision.device ya la eligió. */
    public static function colegio(): LoggerInterface
    {
        return self::canal(BasesDatosService::carpetaPorDefecto((string) config('database.default')));
    }

    public static function sinColegio(): LoggerInterface
    {
        return self::canal('sin-colegio');
    }

    private static function canal(string $carpeta): LoggerInterface
    {
        // Con valores propios si el canal no está en la config (caché de config vieja en el
        // servidor): un log que no se puede crear no debe tumbar el webhook y perder la marcación.
        return self::$canales[$carpeta] ??= Log::build(array_merge(
            ['driver' => 'daily', 'level' => 'info', 'days' => 30],
            (array) config('logging.channels.terminales'),
            ['path' => storage_path("logs/terminales/{$carpeta}/terminales.log")],
        ));
    }
}
