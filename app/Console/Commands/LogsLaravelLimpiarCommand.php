<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Mantiene acotada la carpeta storage/logs. Con LOG_STACK=single, laravel.log es un único archivo
 * que crece para siempre (y borrarlo por antigüedad no sirve: se escribe a cada rato). Así que:
 *
 * 1. Rota los logs de canal `single` (laravel.log): lo mueve a historial/laravel-AAAA-MM-DD.log y
 *    Laravel crea uno nuevo en la siguiente escritura. Uno vacío no se rota.
 * 2. Archiva: mueve a storage/logs/historial/ (con la misma subcarpeta: mail/ → historial/mail/)
 *    los archivos con fecha de días anteriores, así en storage/logs solo quedan los de hoy. El de
 *    hoy de un canal daily (cron-AAAA-MM-DD.log) sigue en uso y no se mueve.
 * 3. Borra los archivos con fecha en el nombre (<nombre>-AAAA-MM-DD.log, los rotados aquí y los de
 *    los canales `daily`) más viejos que su retención: la `days` de su canal daily (cron: 30,
 *    mail: 14) o, si no tiene canal, --dias (por defecto LOG_DAILY_DAYS, 14).
 *
 * Solo toca archivos .log dentro de storage/logs y con fecha en el nombre: nunca un log en uso ni
 * otro archivo. Qué rotar y cuánto guardar sale de config/logging.php.
 */
class LogsLaravelLimpiarCommand extends Command
{
    protected $signature = 'logs-laravel:limpiar {--dias= : Días que se guardan los logs rotados sin canal propio (por defecto LOG_DAILY_DAYS)}';

    protected $description = 'Rota laravel.log (canal single), archiva los logs de días anteriores en storage/logs/historial y borra los más viejos que su retención';

    private const HISTORIAL = 'historial';

    public function handle(): int
    {
        $dias = (int) ($this->option('dias') ?? config('logging.channels.daily.days', 14));
        if ($dias < 1) {
            $this->error('--dias tiene que ser al menos 1.');

            return self::FAILURE;
        }

        $carpeta = realpath(storage_path('logs'));
        if ($carpeta === false) {
            $this->info('No hay carpeta de logs.');

            return self::SUCCESS;
        }

        $rotados = $this->rotar($carpeta);
        $archivados = $this->archivarAnteriores($carpeta);
        $borrados = $this->borrarVencidos($carpeta, $dias);
        $this->info("Logs rotados: {$rotados} · archivados: {$archivados} · borrados: {$borrados}");

        return self::SUCCESS;
    }

    /** Mueve los logs de canal `single` (dentro de la carpeta) a historial/<nombre>-AAAA-MM-DD.log. */
    private function rotar(string $carpeta): int
    {
        $rotados = 0;
        $rutas = collect(config('logging.channels'))
            ->filter(fn ($canal) => ($canal['driver'] ?? null) === 'single' && isset($canal['path']))
            ->pluck('path')
            ->unique();

        foreach ($rutas as $ruta) {
            if (! is_file($ruta) || is_link($ruta) || filesize($ruta) === 0 || ! $this->dentro($carpeta, $ruta)) {
                continue;
            }

            $base = $this->carpetaHistorial($carpeta, $ruta) . '/' . pathinfo($ruta, PATHINFO_FILENAME) . '-' . now()->format('Y-m-d');
            $destino = is_file("{$base}.log") ? $base . '-' . now()->format('His') . '.log' : "{$base}.log";

            if (@rename($ruta, $destino)) {
                $rotados++;
            } else {
                $this->warn('No se pudo rotar ' . basename($ruta));
            }
        }

        return $rotados;
    }

    /** Mueve a historial/ los <nombre>-AAAA-MM-DD[-HHMMSS].log de antes de hoy que aún no están ahí. */
    private function archivarAnteriores(string $carpeta): int
    {
        $historial = $carpeta . DIRECTORY_SEPARATOR . self::HISTORIAL;
        $hoy = now()->format('Y-m-d');
        $archivados = 0;
        // Primero la lista y después los movimientos: no mover mientras se recorre la carpeta.
        $archivos = iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($carpeta, \FilesystemIterator::SKIP_DOTS)), false);

        foreach ($archivos as $archivo) {
            $ruta = $archivo->getPathname();
            if (! $archivo->isFile() || $archivo->isLink() || str_starts_with($ruta, $historial . DIRECTORY_SEPARATOR)
                || ! preg_match('/^.+-(\d{4}-\d{2}-\d{2})(?:-\d{6})?\.log$/', $archivo->getFilename(), $m)
                || $m[1] >= $hoy) {
                continue; // sin fecha (en uso), el de hoy, otro archivo o ya archivado
            }

            $destino = $this->carpetaHistorial($carpeta, $ruta) . '/' . $archivo->getFilename();
            if (is_file($destino)) {
                $this->warn('Ya hay uno igual en historial, no se mueve ' . $archivo->getFilename());

                continue;
            }

            if (@rename($ruta, $destino)) {
                $archivados++;
            } else {
                $this->warn('No se pudo archivar ' . $archivo->getFilename());
            }
        }

        return $archivados;
    }

    /** historial/ con la misma subcarpeta que tiene `$ruta` dentro de storage/logs (la crea si falta). */
    private function carpetaHistorial(string $carpeta, string $ruta): string
    {
        $relativa = substr((string) realpath(dirname($ruta)), strlen($carpeta));
        $destino = $carpeta . DIRECTORY_SEPARATOR . self::HISTORIAL . $relativa;
        if (! is_dir($destino)) {
            @mkdir($destino, 0775, true);
        }

        return $destino;
    }

    /** Borra los <nombre>-AAAA-MM-DD[-HHMMSS].log más viejos que la retención de su nombre. */
    private function borrarVencidos(string $carpeta, int $dias): int
    {
        // Retención de cada canal daily, por su nombre de archivo (cron => 30, mail => 14...).
        $retenciones = collect(config('logging.channels'))
            ->filter(fn ($canal) => ($canal['driver'] ?? null) === 'daily' && isset($canal['path']))
            ->mapWithKeys(fn ($canal) => [pathinfo($canal['path'], PATHINFO_FILENAME) => (int) ($canal['days'] ?? $dias)]);

        $hoy = now()->startOfDay();
        $borrados = 0;
        $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($carpeta, \FilesystemIterator::SKIP_DOTS));

        foreach ($archivos as $archivo) {
            if (! $archivo->isFile() || $archivo->isLink()
                || ! preg_match('/^(.+)-(\d{4}-\d{2}-\d{2})(?:-\d{6})?\.log$/', $archivo->getFilename(), $m)) {
                continue; // en uso (sin fecha) u otro archivo: no se toca
            }

            $fecha = Carbon::createFromFormat('!Y-m-d', $m[2]);
            $retencion = $retenciones[$m[1]] ?? $dias;
            if ($fecha === false || $fecha->greaterThanOrEqualTo($hoy->copy()->subDays($retencion))) {
                continue;
            }

            if (@unlink($archivo->getPathname())) {
                $borrados++;
            } else {
                $this->warn('No se pudo borrar ' . $archivo->getFilename());
            }
        }

        return $borrados;
    }

    private function dentro(string $carpeta, string $ruta): bool
    {
        $real = realpath(dirname($ruta));

        return $real !== false && ($real === $carpeta || str_starts_with($real, $carpeta . DIRECTORY_SEPARATOR));
    }
}
