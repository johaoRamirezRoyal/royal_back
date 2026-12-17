<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\EnCadaColegio;
use App\Services\AsistenciaTrabajadores\AsistenciaGestionService;
use Illuminate\Console\Command;

class AvisarLlegadasTardeCommand extends Command
{
    use EnCadaColegio;

    protected $signature = 'asistencia:avisar-llegadas-tarde';

    protected $description = 'Envía los avisos de llegada tarde de trabajadores que llevan unos minutos pendientes, si la entrada sigue siendo tardanza';

    public function handle(AsistenciaGestionService $asistenciaService): int
    {
        return $this->enCadaColegio(fn () => $asistenciaService->avisarLlegadasTardePendientes());
    }
}
