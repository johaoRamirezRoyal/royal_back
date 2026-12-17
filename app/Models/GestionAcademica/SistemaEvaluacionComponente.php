<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/** Componente de un sistema de evaluación (PCP, Evaluación final...): porcentaje, el mínimo de notas (opcional) y, si las define la institución, sus notas fijas (`notas_fijas`: descripciones; null = las crea el docente). No se borra: se desactiva. */
class SistemaEvaluacionComponente extends Model
{
    /** Cómo se resume el componente: por ahora, el promedio de sus notas (ver CalculoCuantitativo). */
    public const PROMEDIO = 'PROMEDIO';

    protected $table = 'academico_sistema_evaluacion_componente';

    protected $fillable = ['id_sistema', 'nombre', 'abreviatura', 'descripcion', 'porcentaje', 'minimo_notas', 'notas_fijas', 'calculo', 'orden', 'activo'];

    protected $casts = ['activo' => 'boolean', 'orden' => 'integer', 'minimo_notas' => 'integer', 'notas_fijas' => 'array', 'id_sistema' => 'integer'];
}
