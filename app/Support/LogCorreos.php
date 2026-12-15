<?php

namespace App\Support;

use App\Services\AdminManagement\BasesDatosService;
use Illuminate\Support\Facades\Log;

/**
 * Log de los envíos de correo, aparte de laravel.log: storage/logs/correos-AAAA-MM-DD.log (canal
 * `correos`). Los días anteriores los pasa logs-laravel:limpiar a storage/logs/historial/. Cada
 * línea lleva el colegio de la base en uso. Nunca el cuerpo del correo: puede traer códigos y enlaces
 * de acceso. Nunca lanza: si el archivo no se puede escribir, un correo ya enviado no debe darse por
 * fallido ni reintentarse (la cola de Admisiones lo mandaría otra vez).
 */
final class LogCorreos
{
    /** @param  array<string, mixed>  $datos */
    public static function escribir(string $nivel, string $mensaje, array $datos = []): void
    {
        $colegio = BasesDatosService::carpetaPorDefecto((string) config('database.default'));

        try {
            Log::channel('correos')->log($nivel, $mensaje, ['colegio' => $colegio] + $datos);
        } catch (\Throwable $e) {
            error_log("No se pudo escribir el log de correos: {$e->getMessage()}");
        }
    }
}
