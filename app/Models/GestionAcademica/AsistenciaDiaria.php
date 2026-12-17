<?php

namespace App\Models\GestionAcademica;

use App\Models\Areas\Cursos;
use Illuminate\Database\Eloquent\Model;

/** Asistencia diaria de un curso (un registro por curso y fecha), tomada por su director de grupo. */
class AsistenciaDiaria extends Model
{
    protected $table = 'academico_asistencia_diaria';

    protected $primaryKey = 'id';

    protected $fillable = ['id_curso', 'fecha', 'observacion', 'id_registrador', 'id_modificador'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    public function curso()
    {
        return $this->belongsTo(Cursos::class, 'id_curso', 'id');
    }

    /** Excepciones (AUSENTE, TARDE, PERMISO); los presentes no tienen fila. */
    public function estudiantes()
    {
        return $this->hasMany(AsistenciaDiariaEstudiante::class, 'id_asistencia_diaria', 'id');
    }
}
