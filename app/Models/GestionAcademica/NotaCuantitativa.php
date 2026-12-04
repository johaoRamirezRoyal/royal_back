<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/** Nota de un estudiante en una actividad. Sin fila = pendiente (nunca un cero). */
class NotaCuantitativa extends Model
{
    protected $table = 'academico_nota_cuantitativa';

    protected $fillable = ['id_actividad', 'id_estudiante', 'id_curso', 'valor', 'id_docente'];

    protected $casts = ['id_actividad' => 'integer', 'id_estudiante' => 'integer', 'id_curso' => 'integer'];
}
