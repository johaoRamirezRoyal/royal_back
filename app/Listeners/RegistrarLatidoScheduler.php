<?php

namespace App\Listeners;

use App\Services\TareasProgramadas\AlertasTareasProgramadas;
use Illuminate\Console\Events\CommandStarting;

/**
 * Cada `schedule:run` (cada minuto, lo dispare el timer del servidor o el cron del hosting) deja
 * un latido: si deja de llegar, las peticiones a la API avisan por correo (ver
 * AlertasTareasProgramadas). Va en CommandStarting y no en las tareas porque hay minutos sin
 * ninguna tarea que correr.
 */
class RegistrarLatidoScheduler
{
    public function __construct(private AlertasTareasProgramadas $alertas) {}

    public function handle(CommandStarting $evento): void
    {
        if ($evento->command === 'schedule:run') {
            $this->alertas->latido();
        }
    }
}
