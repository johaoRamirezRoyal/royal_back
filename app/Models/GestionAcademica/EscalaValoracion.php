<?php

namespace App\Models\GestionAcademica;

use App\Models\Usuarios\NivelAcademico;
use Illuminate\Database\Eloquent\Model;

/**
 * Desempeño de la escala (Superior, Alto...): lo eligen los referentes y lo da una nota numérica
 * según los rangos de su sistema de evaluación. Sin niveles = escala general.
 */
class EscalaValoracion extends Model
{
    /** Equivalencia con la escala nacional (Decreto 1290): es del desempeño, no de una nota. */
    public const EQUIVALENCIAS = ['SUPERIOR', 'ALTO', 'BASICO', 'BAJO'];

    protected $table = 'academico_escala_valoracion';

    protected $fillable = ['nombre', 'abreviatura', 'equivalencia_nacional', 'descripcion', 'color', 'orden', 'activo'];

    protected $casts = ['activo' => 'boolean', 'orden' => 'integer'];

    public function niveles()
    {
        return $this->belongsToMany(NivelAcademico::class, 'academico_escala_valoracion_nivel', 'id_escala', 'id_nivel_academico');
    }
}
