<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;

/** Nota (columna) que el docente crea en un componente de su planilla: "Nota 1" + su descripción y fecha opcional. Con calificaciones no se borra: se desactiva. */
class Actividad extends Model
{
    protected $table = 'academico_actividad';

    protected $fillable = ['id_planilla', 'id_componente', 'nombre', 'descripcion', 'fecha', 'orden', 'activo'];

    protected $casts = ['activo' => 'boolean', 'orden' => 'integer', 'id_planilla' => 'integer', 'id_componente' => 'integer', 'fecha' => 'date:Y-m-d'];
}
