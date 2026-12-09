<?php

namespace App\Listeners;

use App\Services\TareasProgramadas\AlertasTareasProgramadas;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Deja en el log `cron` (storage/logs/cron-AAAA-MM-DD.log) cada tarea que corre `schedule:run`:
 * cuándo empezó, cuánto tardó y con qué código terminó, o si falló u se omitió. Sirve para
 * comprobar que el cron del servidor está llamando al scheduler: con él andando hay líneas al
 * menos cada 15 minutos (asistencia:cerrar-vencidas); si no hay, el cron no corre.
 *
 * Escucha los eventos que Laravel ya emite en schedule:run; no toca routes/console.php.
 */
class RegistrarTareaProgramada
{
    public function __construct(private AlertasTareasProgramadas $alertas) {}

    public function handle(ScheduledTaskStarting|ScheduledTaskFinished|ScheduledTaskFailed|ScheduledTaskSkipped $evento): void
    {
        $tarea = self::nombre($evento->task);
        $log = Log::channel('cron');

        // Correo si falla (una vez, hasta que vuelva a terminar bien): ver AlertasTareasProgramadas.
        if ($evento instanceof ScheduledTaskFinished) {
            $codigo = $evento->task->exitCode;
            $this->alertas->tareaTermino($tarea, $codigo === 0 || $codigo === null ? null : "Terminó con código {$codigo}.");
        } elseif ($evento instanceof ScheduledTaskFailed) {
            $this->alertas->tareaTermino($tarea, class_basename($evento->exception).': '.Str::limit($evento->exception->getMessage(), 200));
        }

        match (true) {
            $evento instanceof ScheduledTaskStarting => $log->info("Empieza {$tarea}"),
            $evento instanceof ScheduledTaskFinished => $evento->task->exitCode === 0 || $evento->task->exitCode === null
                ? $log->info(sprintf('Termina %s en %.2f s (código %s)', $tarea, $evento->runtime, $evento->task->exitCode ?? '-'))
                : $log->warning(sprintf('Termina CON ERROR %s en %.2f s (código %d)', $tarea, $evento->runtime, $evento->task->exitCode)),
            // Solo la clase y el comienzo del mensaje: no volcar al log de cron datos de la excepción.
            $evento instanceof ScheduledTaskFailed => $log->error(sprintf('FALLA %s: %s: %s', $tarea, class_basename($evento->exception), Str::limit($evento->exception->getMessage(), 200))),
            $evento instanceof ScheduledTaskSkipped => $log->info("Se omite {$tarea} (su condición no se cumplió)"),
        };
    }

    /** "asistencia:cerrar-vencidas", sin la ruta del binario de PHP ni la de artisan. */
    private static function nombre(Event $tarea): string
    {
        if ($tarea->description) {
            return $tarea->description;
        }

        return trim(preg_replace("#^.*?['\"]?artisan['\"]?\s+#", '', (string) $tarea->command) ?: (string) $tarea->command);
    }
}
