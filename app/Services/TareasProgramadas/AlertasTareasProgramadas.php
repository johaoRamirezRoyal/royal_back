<?php

namespace App\Services\TareasProgramadas;

use App\Enums\Mails;
use App\Mail\GenericMail;
use App\Services\MailService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Avisa por correo (grupo SISTEMAS_TAREAS de Correos institucionales, en la base principal) cuando:
 *  - una tarea programada falla o termina con un código distinto de 0, y otra vez cuando vuelve a
 *    terminar bien (RegistrarTareaProgramada);
 *  - el scheduler deja de correr. Él mismo no puede avisarlo, así que `schedule:run` deja un latido
 *    cada minuto (RegistrarLatidoScheduler) y las peticiones a la API revisan que no tenga más de
 *    MINUTOS_SIN_LATIDO (middleware RevisarLatidoScheduler). Si el servidor entero está caído,
 *    nadie avisa: eso solo lo ve un monitor externo.
 *
 * Un correo por problema: lo avisado se recuerda en la caché hasta que se resuelve. Esa caché es
 * la `file`, no la de BD: es del servidor, no del colegio de la petición.
 */
class AlertasTareasProgramadas
{
    public const MINUTOS_SIN_LATIDO = 10;

    private const MINUTOS_ENTRE_REVISIONES = 5;

    /** Los destinatarios se leen siempre de la base principal: el scheduler es uno para todos los colegios. */
    private const CONEXION_DESTINATARIOS = 'mysql';

    private const CLAVE_LATIDO = 'tareas-programadas:latido';

    private const CLAVE_DETENIDO = 'tareas-programadas:detenido-avisado';

    private const CLAVE_REVISADO = 'tareas-programadas:latido-revisado';

    public function __construct(private MailService $mail) {}

    private function cache(): Repository
    {
        return Cache::store('file');
    }

    /** Lo llama cada `schedule:run` (cada minuto). Si se había avisado que estaba detenido, avisa que volvió. */
    public function latido(): void
    {
        $this->cache()->forever(self::CLAVE_LATIDO, now()->getTimestamp());

        if ($this->cache()->pull(self::CLAVE_DETENIDO) !== null) {
            $this->enviar(
                'Las tareas programadas volvieron a correr',
                'El scheduler de OMNIA (php artisan schedule:run) volvió a correr el '.now()->format('Y-m-d H:i').'.'
                ."\n\nLas tareas que debían correr mientras estuvo detenido no se recuperan solas: revisa el log de cron (storage/logs/cron-AAAA-MM-DD.log)."
            );
        }
    }

    /** Lo llaman las peticiones a la API; revisa como mucho cada MINUTOS_ENTRE_REVISIONES. */
    public function revisarLatido(): void
    {
        $cache = $this->cache();

        // shortcut: el add() de la caché file no es atómico; dos peticiones simultáneas pueden revisar a la vez y mandar el correo dos veces. Si pasa, usar Cache::lock.
        if (! $cache->add(self::CLAVE_REVISADO, true, now()->addMinutes(self::MINUTOS_ENTRE_REVISIONES))) {
            return;
        }

        $ultimo = $cache->get(self::CLAVE_LATIDO);

        // Sin ningún latido (desarrollo local, scheduler aún no instalado, caché recién vaciada) no hay con qué comparar.
        if ($ultimo === null || $cache->has(self::CLAVE_DETENIDO)) {
            return;
        }

        $minutos = intdiv(now()->getTimestamp() - (int) $ultimo, 60);

        if ($minutos < self::MINUTOS_SIN_LATIDO) {
            return;
        }

        $cache->forever(self::CLAVE_DETENIDO, true);
        $this->enviar(
            'Las tareas programadas dejaron de correr',
            "El scheduler de OMNIA (php artisan schedule:run) no corre desde hace {$minutos} minutos (última vez: "
            .now()->setTimestamp((int) $ultimo)->format('Y-m-d H:i').').'
            ."\n\nMientras siga así no se cierran las asistencias vencidas, no se envían las noticias, no se corrige el reloj de las terminales Hikvision ni corre ninguna otra tarea programada."
            ."\n\nRevisa en el servidor el timer royal-back-scheduler (systemctl list-timers royal-back-scheduler.timer) o el cron del hosting. Se avisará cuando vuelva a correr."
        );
    }

    /** Resultado de una tarea: `$error` null si terminó bien; si no, qué pasó. */
    public function tareaTermino(string $tarea, ?string $error): void
    {
        $clave = 'tareas-programadas:falla:'.$tarea;

        if ($error === null) {
            if ($this->cache()->pull($clave) !== null) {
                $this->enviar("Volvió a funcionar la tarea {$tarea}", "La tarea programada {$tarea} volvió a terminar bien el ".now()->format('Y-m-d H:i').'.');
            }

            return;
        }

        if ($this->cache()->has($clave)) {
            return;
        }

        $this->cache()->forever($clave, true);
        $this->enviar(
            "Falló la tarea programada {$tarea}",
            "La tarea programada {$tarea} falló el ".now()->format('Y-m-d H:i').":\n{$error}"
            ."\n\nDetalle en storage/logs/cron-AAAA-MM-DD.log y laravel.log. No se volverá a avisar de esta tarea hasta que vuelva a terminar bien."
        );
    }

    /** Un correo que no sale queda en el log de cron; no se reintenta (ya quedó marcado como avisado). */
    private function enviar(string $titulo, string $contenido): void
    {
        try {
            $destinatarios = Mails::SISTEMAS_TAREAS->recipients(self::CONEXION_DESTINATARIOS);

            if ($destinatarios === []) {
                Log::channel('cron')->warning("Aviso sin destinatarios (grupo SISTEMAS_TAREAS vacío): {$titulo}");

                return;
            }

            $this->mail->send($destinatarios, new GenericMail($titulo, $contenido, null));
        } catch (\Throwable $e) {
            Log::channel('cron')->error("No se pudo enviar el aviso \"{$titulo}\": ".$e->getMessage());
        }
    }
}
