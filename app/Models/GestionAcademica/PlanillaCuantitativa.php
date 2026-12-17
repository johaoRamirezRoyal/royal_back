<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/**
 * Planilla de notas numéricas de un curso, una asignatura y un periodo. `configuracion` es la foto
 * del sistema de evaluación al crearla (ver NotasCuantitativasService::fotoConfiguracion): cambiar
 * después el sistema no la toca si ya tiene calificaciones (ver actualizarSinCalificar).
 */
class PlanillaCuantitativa extends Model
{
    protected $table = 'academico_planilla_cuantitativa';

    protected $fillable = ['id_curso', 'id_asignatura', 'id_periodo_academico', 'id_sistema', 'configuracion'];

    protected $casts = ['configuracion' => 'array', 'id_curso' => 'integer', 'id_asignatura' => 'integer', 'id_periodo_academico' => 'integer', 'id_sistema' => 'integer'];
}
