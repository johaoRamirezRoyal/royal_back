<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/** Desde qué nota empieza un desempeño en un sistema de evaluación (el límite superior es el inicio del siguiente). */
class SistemaEvaluacionRango extends Model
{
    protected $table = 'academico_sistema_evaluacion_rango';

    protected $fillable = ['id_sistema', 'id_escala', 'desde'];

    protected $casts = ['id_sistema' => 'integer', 'id_escala' => 'integer'];
}
