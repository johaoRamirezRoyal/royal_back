<?php

namespace App\Console\Commands;

use App\Services\FotosCurso\CacheFotosCurso;
use Illuminate\Console\Command;

/**
 * Borra de la caché del servidor las miniaturas de fotos del curso guardadas hace más de N días
 * (CacheFotosCurso::limpiar). Una sola raíz para todos los colegios: no recorre colegios.
 */
class FotosCursoLimpiarCacheCommand extends Command
{
    protected $signature = 'fotos-curso:limpiar-cache {--dias= : Días de retención (por defecto cloudinary.cache_fotos_curso.dias)}';

    protected $description = 'Borra las miniaturas de fotos del curso guardadas en el servidor hace más de N días';

    public function handle(): int
    {
        $dias = (int) ($this->option('dias') ?? config('cloudinary.cache_fotos_curso.dias', 30));
        if ($dias < 1) {
            $this->error('--dias tiene que ser al menos 1.');

            return self::FAILURE;
        }

        $this->info('Archivos borrados: ' . CacheFotosCurso::limpiar($dias));

        return self::SUCCESS;
    }
}
