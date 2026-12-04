<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/** Cada cambio de una nota numérica (o de un ajuste): solo se inserta. */
class NotaCuantitativaHistorial extends Model
{
    public const NOTA = 'NOTA';
    public const AJUSTE = 'AJUSTE';

    public const UPDATED_AT = null;

    protected $table = 'academico_nota_cuantitativa_historial';

    protected $fillable = ['id_planilla', 'id_estudiante', 'id_actividad', 'tipo', 'valor_anterior', 'valor_nuevo', 'motivo', 'id_usuario', 'fuera_de_plazo'];

    protected $casts = ['fuera_de_plazo' => 'boolean'];
}
