<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/** Ajuste de coordinación a la definitiva de un estudiante en una planilla cuantitativa. Final = ajuste ?? calculada. */
class DefinitivaAjuste extends Model
{
    protected $table = 'academico_definitiva_ajuste';

    protected $fillable = ['id_planilla', 'id_estudiante', 'valor', 'motivo', 'id_usuario'];

    protected $casts = ['id_planilla' => 'integer', 'id_estudiante' => 'integer', 'id_usuario' => 'integer'];
}
