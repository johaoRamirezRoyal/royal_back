<?php

namespace App\Models\GestionAcademica;

use App\Models\Usuarios\Usuario;
use Illuminate\Database\Eloquent\Model;

class AsistenciaDiariaEstudiante extends Model
{
    protected $table = 'academico_asistencia_diaria_estudiante';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $fillable = ['id_asistencia_diaria', 'id_alumno', 'estado', 'observacion'];

    public function asistenciaDiaria()
    {
        return $this->belongsTo(AsistenciaDiaria::class, 'id_asistencia_diaria', 'id');
    }

    public function alumno()
    {
        return $this->belongsTo(Usuario::class, 'id_alumno', 'id_user');
    }
}
