<?php

namespace App\Models\GestionAcademica;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sistema de evaluación numérica (notas cuantitativas): escala, decimales, redondeo, componentes y
 * rangos de desempeño. Lo usan los niveles con nivel_academico.id_sistema_evaluacion. No se borra:
 * se desactiva. Ver NotasCuantitativasService.
 */
class SistemaEvaluacion extends Model
{
    public const MITAD_ARRIBA = 'MITAD_ARRIBA';
    public const TRUNCAR = 'TRUNCAR';
    public const REDONDEOS = [self::MITAD_ARRIBA, self::TRUNCAR];

    protected $table = 'academico_sistema_evaluacion';

    protected $fillable = ['nombre', 'nota_minima', 'nota_maxima', 'decimales', 'redondeo', 'activo'];

    protected $casts = ['activo' => 'boolean', 'decimales' => 'integer'];

    public function componentes(): HasMany
    {
        return $this->hasMany(SistemaEvaluacionComponente::class, 'id_sistema')->orderBy('orden')->orderBy('id');
    }

    public function rangos(): HasMany
    {
        return $this->hasMany(SistemaEvaluacionRango::class, 'id_sistema')->orderBy('desde');
    }
}
