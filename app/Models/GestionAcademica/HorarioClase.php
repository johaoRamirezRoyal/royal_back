<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class HorarioClase extends Model
{
    protected $table = 'academico_horario_clase';

    protected $primaryKey = 'id';

    protected $fillable = [
        'id_carga_academica',
        'id_franja_horaria',
        'tipo',
        'descripcion',
    ];

    public function cargaAcademica()
    {
        return $this->belongsTo(CargaAcademica::class, 'id_carga_academica', 'id');
    }

    /**
     * Los bloques que ocupan su franja: los generales (sin carga) y los de una carga activa. El de
     * una carga desactivada se conserva con su asistencia, pero no se ve ni ocupa la hora.
     *
     * @param  array<int>  $cargasPorActivar  Cargas desactivadas que se cuentan como activas.
     */
    public function scopeQueOcupa(Builder $query, array $cargasPorActivar = []): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('id_carga_academica')
            ->orWhereIn('id_carga_academica', $cargasPorActivar)
            ->orWhereHas('cargaAcademica', fn ($q2) => $q2->where('activo', 1)));
    }

    public function franjaHoraria()
    {
        return $this->belongsTo(FranjaHoraria::class, 'id_franja_horaria', 'id');
    }
}
