<?php

namespace App\Models\Carnets;

use Illuminate\Database\Eloquent\Model;

/** Configuración de Carnets (fila única): por ahora, el valor estándar de la reposición. */
class ConfiguracionCarnets extends Model
{
    public const ID_CONFIG = 1;

    protected $table = 'configuracion_carnets';

    public $timestamps = false;

    protected $fillable = ['valor_reposicion', 'fecha_updated'];

    protected $casts = ['valor_reposicion' => 'integer'];

    /** `firstOrCreate`, como ConfiguracionReservas::actual: la fila puede no existir si la migración ya había corrido. */
    public static function actual(): self
    {
        return self::firstOrCreate(['id' => self::ID_CONFIG]);
    }
}
