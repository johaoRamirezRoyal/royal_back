<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Un bloque retirado (deleted_at) ya no está en el horario, pero conserva su asistencia. Con
 * DB::table: lo que arma el horario filtra deleted_at; lo que consulta asistencia, no.
 */
class HorarioClase extends Model
{
    use SoftDeletes;

    protected $table = 'academico_horario_clase';

    protected $primaryKey = 'id';

    protected $fillable = [
        'id_carga_academica',
        'id_franja_horaria',
        'tipo',
        'descripcion',
    ];

    /** Crea el bloque o, si esa misma clase se había retirado de esa franja, lo recupera con su asistencia. */
    public static function ubicar(array $datos): self
    {
        $retirado = empty($datos['id_carga_academica']) ? null : self::onlyTrashed()
            ->where('id_carga_academica', $datos['id_carga_academica'])
            ->where('id_franja_horaria', $datos['id_franja_horaria'])
            ->first();

        if (! $retirado) {
            return self::create($datos);
        }

        $retirado->fill(['descripcion' => null, ...$datos])->restore();

        return $retirado;
    }

    /**
     * Quita bloques del horario: borra los que no tienen asistencia y retira los demás. La
     * asistencia se comprueba en el mismo DELETE, para no perder una que se guarde a la vez.
     *
     * @return int Cuántos salieron del horario.
     */
    public static function quitar(array $ids): int
    {
        // whereNull explícito: forceDelete() del builder no aplica el filtro de SoftDeletes.
        $borrados = self::whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('academico_asistencia_clase as ac')
                ->whereColumn('ac.id_horario_clase', 'academico_horario_clase.id'))
            ->forceDelete();

        return $borrados + self::whereIn('id', $ids)->delete();
    }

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
