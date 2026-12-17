<?php

namespace App\Models\AsistenciaGestion;

use App\Models\Usuarios\Usuario;
use App\Services\Hikvisionattendance\hikvisionattendanceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AsistenciaGestion extends Model
{
    // Fallback cuando ninguna institución configuró horarios/bandas todavía (ver
    // getPuntualidadAttribute) — mismos cortes que existían antes de que la puntualidad
    // fuera configurable.
    public const HORA_LIMITE_PUNTUALIDAD = '07:15:00';
    public const HORA_INICIO_JUSTO_A_TIEMPO = '07:00:00';

    // Cache en memoria por request: los horarios/bandas activos se piden una sola vez
    // sin importar cuántas filas de AsistenciaGestion se serialicen en la misma respuesta.
    // Por colegio: los comandos programados recorren todas las bases en un mismo proceso
    // (EnCadaColegio) y sin la clave aplicaban los horarios del primer colegio a los demás.
    /** @var array<string, Collection>|null */
    private static ?array $horariosCache = null;

    protected $table = 'asistencia_gestion';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'id_user',
        'fecha_asistencia',
        'hora_asistencia',
        'hora_salida',
        'observacion',
        'revocado',
        'correo_llegada_tarde',
        'correo_llegada_tarde_at',
        'fechareg',
        'QR',
    ];

    protected $casts = [
        'fecha_asistencia' => 'date',
        'hora_asistencia' => 'date:H:i:s',
        'hora_salida' => 'date:H:i:s',
        'revocado' => 'boolean',
        'correo_llegada_tarde_at' => 'datetime',
        'fechareg' => 'datetime',
    ];

    protected $appends = ['puntualidad', 'estado', 'es_tardanza'];

    public function getPuntualidadAttribute(): ?string
    {
        if (!$this->hora_asistencia) {
            return null;
        }

        $hora = $this->hora_asistencia->format('H:i:s');
        $grupoId = $this->usuario ? hikvisionattendanceService::grupoDePerfil($this->usuario->perfil) : null;
        // Con el día de ESTE registro, no el de hoy: si no, un mismo registro cambiaba de
        // banda según el día en que se consultara el reporte (ver horarioAplicable).
        $horario = self::horarioAplicable($grupoId, $this->fecha_asistencia);

        if (!$horario) {
            return match (true) {
                $hora > self::HORA_LIMITE_PUNTUALIDAD => 'atrasado',
                $hora >= self::HORA_INICIO_JUSTO_A_TIEMPO => 'Justo a tiempo',
                default => 'a tiempo',
            };
        }

        foreach ($horario->bandas as $banda) {
            $desdeOk = $banda->hora_desde === null || $hora >= $banda->hora_desde;
            $hastaOk = $banda->hora_hasta === null || $hora <= $banda->hora_hasta;

            if ($desdeOk && $hastaOk) {
                return $banda->nombre;
            }
        }

        return null;
    }

    /**
     * true si la banda de puntualidad de esta llegada es una tardanza. Las bandas son texto
     * libre definido por RH (no hay un flag propio), así que por convención cuenta como
     * tardanza toda banda cuyo nombre contenga "atras" o "tard" ("Atrasado", "Tarde",
     * "Tardío"...) — el fallback sin horario configurado ya se llama "atrasado". Una llegada
     * revocada no cuenta.
     */
    public function esTardanza(): bool
    {
        return !$this->revocado && $this->es_tardanza;
    }

    /** Banda de tardanza según su nombre, sin mirar si fue revocada (la revocación la maneja esTardanza()). */
    public function getEsTardanzaAttribute(): bool
    {
        $banda = mb_strtolower((string) $this->puntualidad);

        return $banda !== '' && (str_contains($banda, 'atras') || str_contains($banda, 'tard'));
    }

    /**
     * Horario activo del grupo dado, o el horario global (grupo_id null) si no hay uno
     * específico, que además incluya el día de la semana actual en `dias_habiles`. Un
     * horario que no cubre hoy (ej. Lun-Vie un sábado) no aplica, aunque esté activo y
     * coincida el grupo — cae al fallback de horarioAplicable() == null (ver
     * getPuntualidadAttribute). Público: también lo usa
     * AsistenciaGestionService::cerrarAsistenciasVencidas() para saber la hora de salida
     * esperada de cada usuario con marcación abierta.
     */
    public static function horarioAplicable(?int $grupoId, ?\Carbon\CarbonInterface $fecha = null): ?AsistenciaHorario
    {
        $horarios = self::$horariosCache[DB::getDefaultConnection()]
            ??= AsistenciaHorario::with('bandas')->where('activo', true)->get();

        // `$fecha` = día del registro que se evalúa; sin él (marcar salida, cierre automático)
        // el horario que aplica es el de hoy.
        $diaHoy = (int) ($fecha ?? now())->isoWeekday();

        $horariosDeHoy = $horarios->filter(
            fn (AsistenciaHorario $horario) => in_array($diaHoy, $horario->dias_habiles ?? [], true)
        );

        return $horariosDeHoy->firstWhere('grupo_id', $grupoId)
            ?? $horariosDeHoy->firstWhere('grupo_id', null);
    }

    // Toda fila en esta tabla es, por definición, una llegada registrada.
    // Las inasistencias no viven aquí: ver AsistenciaGestionService::obtenerFaltantesDelDia().
    public function getEstadoAttribute(): string
    {
        return 'llegada';
    }

    public function usuario()
    {
        return $this->belongsTo(Usuario::class, 'id_user', 'id_user');
    }

    public function marcaciones()
    {
        return $this->hasMany(AsistenciaGestionMarcacion::class, 'id_asistencia');
    }

    public function scopeFechaDesde(Builder $query, string $fecha): Builder
    {
        return $query->where('fecha_asistencia', '>=', $fecha);
    }

    public function scopeFechaHasta(Builder $query, string $fecha): Builder
    {
        return $query->where('fecha_asistencia', '<=', $fecha);
    }

    public function scopePorUsuario(Builder $query, int $idUsuario): Builder
    {
        return $query->where('id_user', $idUsuario);
    }

    public function scopePorNivel(Builder $query, int|array $idNivel): Builder
    {
        return $query->whereHas('usuario', fn (Builder $q) => $q->whereIn('id_nivel', (array) $idNivel));
    }

    public function scopeDelDia(Builder $query, ?string $fecha = null): Builder
    {
        return $query->where('fecha_asistencia', $fecha ?? now()->toDateString());
    }
}
