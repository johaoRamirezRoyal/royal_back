<?php

namespace App\Services\GestionAcademica;

use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\AsistenciaClase;
use App\Models\GestionAcademica\AsistenciaEstudiante;
use App\Models\GestionAcademica\CargaAcademica;
use App\Models\GestionAcademica\HorarioClase;
use App\Services\Service;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;

class AsistenciaClaseService extends Service
{
    /** Mensaje de rechazo si alguno de los horarios es de un curso con asistencia diaria; null si todos son por clase. */
    private function rechazoPorModalidadDiaria(array $idsHorarioClase): ?string
    {
        $diarios = Cursos::where('modalidad_asistencia', Cursos::MODALIDAD_DIARIA)
            ->whereIn('id', DB::table('academico_horario_clase as hc')
                ->join('academico_carga_academica as ca', 'ca.id', '=', 'hc.id_carga_academica')
                ->whereIn('hc.id', $idsHorarioClase)
                ->select('ca.id_curso'))
            ->pluck('nombre');

        return $diarios->isEmpty() ? null : 'El curso '.$diarios->first().' toma la asistencia diaria con su director de grupo; no se registra por clase';
    }

    /** De esos bloques, los del docente; también los que ya no están en su horario: conservan su asistencia. */
    public function bloquesPropios(int $idDocente, array $idsHorarioClase): array
    {
        return HorarioClase::withTrashed()
            ->whereIn('id', $idsHorarioClase)
            ->whereIn('id_carga_academica', CargaAcademica::deDocente($idDocente)->pluck('id'))
            ->pluck('id')->all();
    }

    /**
     * Rechazo si alguna clase no es del docente, o null si todas lo son (ver bloquesPropios). Las clases van por bloque o por sesión tomada.
     */
    public function rechazoSiEsAjena(int $idDocente, array $idsHorarioClase = [], array $idsSesion = []): ?array
    {
        $ids = AsistenciaClase::whereIn('id', $idsSesion)->pluck('id_horario_clase')
            ->concat($idsHorarioClase)->map(fn ($id) => (int) $id)->unique();

        return $ids->isNotEmpty() && count($this->bloquesPropios($idDocente, $ids->all())) === $ids->count()
            ? null
            : ['error' => true, 'message' => 'Solo puedes ver y registrar la asistencia de tus propias clases.', 'data' => [], 'status' => 403];
    }

    /** Estudiantes activos del curso de una clase, con lo justo para tomar su asistencia. */
    public function estudiantesDeClase(int $idHorarioClase): array
    {
        $idCurso = HorarioClase::withTrashed()->with('cargaAcademica')->find($idHorarioClase)?->cargaAcademica?->id_curso;

        if (! $idCurso) {
            return ['error' => true, 'message' => 'La clase no existe o no es de un curso.', 'data' => [], 'status' => 404];
        }

        return ['error' => false, 'message' => 'Estudiantes obtenidos correctamente', 'data' => AsistenciaDiariaService::estudiantesDelCurso($idCurso)
            ->orderBy('nombre')->orderBy('apellido')
            // `foto` como en la asistencia diaria: el front usa una sola lista para las dos modalidades.
            ->get(['id_user', 'nombre', 'apellido', 'documento', 'foto_carnet as foto'])];
    }

    public function agregarAsistenciaClase(array $data): array
    {
        if ($rechazo = $this->rechazoPorModalidadDiaria([$data['id_horario_clase'] ?? 0])) {
            return ['error' => true, 'message' => $rechazo, 'data' => [], 'status' => 422];
        }

        try {
            $asistencia_clase = AsistenciaClase::create($data);
            if (!$asistencia_clase) {
                return [
                    'error' => true,
                    'message' => 'No se ha podido crear la asistencia',
                    'data' => []
                ];
            }

            return [
                'error' => false,
                'message' => 'Asistencia creada correctamente',
                'data' => $asistencia_clase->toArray()
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al crear la asistencia');

            return [
                'error' => true,
                'message' => 'Error en el servidor al crear la asistencia',
                'data' => []
            ];
        }
    }

    public function verAsistenciaClase(
        int|array $id_horario_clase,
        ?string $fecha = null,
        ?string $fecha_inicio = null,
        ?string $fecha_fin = null
    ): array {
        try {

            if (!is_null($fecha)) {
                Carbon::createFromFormat('Y-m-d', $fecha);
            }

            if (!is_null($fecha_inicio)) {
                Carbon::createFromFormat('Y-m-d', $fecha_inicio);
            }

            if (!is_null($fecha_fin)) {
                Carbon::createFromFormat('Y-m-d', $fecha_fin);

                if (is_null($fecha_inicio)) {
                    return [
                        'error' => true,
                        'message' => 'fecha_fin requiere fecha_inicio.',
                        'data' => []
                    ];
                }

                if ($fecha_fin < $fecha_inicio) {
                    return [
                        'error' => true,
                        'message' => 'fecha_fin debe ser mayor o igual a fecha_inicio.',
                        'data' => []
                    ];
                }
            }

            $asistencias = AsistenciaClase::with('horarioClase')
                ->when(is_array($id_horario_clase), function ($query) use ($id_horario_clase) {
                    $query->whereIn('id_horario_clase', $id_horario_clase);
                }, function ($query) use ($id_horario_clase) {
                    $query->where('id_horario_clase', $id_horario_clase);
                })
                ->when(filled($fecha), function ($query) use ($fecha) {
                    $query->whereDate('fecha', $fecha);
                })
                ->when(filled($fecha_inicio) && filled($fecha_fin), function ($query) use ($fecha_inicio, $fecha_fin) {
                    $query->whereBetween('fecha', [$fecha_inicio, $fecha_fin]);
                })
                ->get();

            if ($asistencias->isEmpty()) {
                return [
                    'error' => true,
                    'message' => 'No se encontraron asistencias',
                    'data' => []
                ];
            }

            return [
                'error' => false,
                'message' => 'Asistencias obtenidas.',
                'data' => $asistencias->toArray()
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener las asistencias: ');

            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener las asistencias',
                'data' => []
            ];
        }
    }

    public function actualizarAsistenciaClase(array $data): array
    {
        DB::beginTransaction();

        try {
            $asistencia = AsistenciaClase::find($data['id']);

            if (!$asistencia) {
                DB::rollBack();

                return [
                    'error' => true,
                    'message' => 'No se encontró la asistencia.',
                    'data' => []
                ];
            }

            $asistencia->update([
                'estado'      => $data['estado'] ?? $asistencia->estado,
                'observacion' => $data['observacion'] ?? $asistencia->observacion,
            ]);

            DB::commit();

            return [
                'error' => false,
                'message' => 'Asistencia actualizada correctamente.',
                'data' => $asistencia->fresh()
            ];
        } catch (Exception $e) {
            DB::rollBack();

            $this->sendError($e, 'Error al actualizar la asistencia');

            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar la asistencia.',
                'data' => []
            ];
        }
    }

    /**
     * Registra en una sola transacción la sesión de clase (estado/observación) y las
     * excepciones de alumnos de CADA franja de un bloque fusionado (dos o más franjas
     * seguidas de la misma clase, ver agruparRunsPorDia en el frontend) — todas quedan con
     * el mismo estado y las mismas excepciones, así el bloque se sigue viendo fusionado en
     * el calendario (que exige estado idéntico entre franjas consecutivas para fusionarlas).
     * `id_horario_clase` con sesión existente (mismo par horario+fecha, ver la unique de
     * academico_asistencia_clase) se actualiza en vez de duplicarse.
     */
    public function guardarLote(
        array $idsHorarioClase,
        string $fecha,
        string $estado,
        ?string $observacion,
        array $estudiantes = []
    ): array {
        if ($rechazo = $this->rechazoPorModalidadDiaria($idsHorarioClase)) {
            return ['error' => true, 'message' => $rechazo, 'data' => [], 'status' => 422];
        }

        DB::beginTransaction();

        try {
            $asistencias = [];
            foreach (array_unique($idsHorarioClase) as $idHorarioClase) {
                $asistencia = AsistenciaClase::firstOrNew([
                    'id_horario_clase' => $idHorarioClase,
                    'fecha' => $fecha,
                ]);
                $asistencia->estado = $estado;
                $asistencia->observacion = $observacion;
                $asistencia->save();
                $asistencias[] = $asistencia;
            }

            $idsAsistencia = collect($asistencias)->pluck('id');
            AsistenciaEstudiante::whereIn('id_asistencia_clase', $idsAsistencia)->delete();

            if (!empty($estudiantes)) {
                $insert = [];
                foreach ($idsAsistencia as $idAsistencia) {
                    foreach ($estudiantes as $estudiante) {
                        $insert[] = [
                            'id_alumno' => $estudiante['id_alumno'],
                            'id_asistencia_clase' => $idAsistencia,
                            'estado' => $estudiante['estado'],
                            'observacion' => $estudiante['observacion'] ?? null,
                        ];
                    }
                }
                AsistenciaEstudiante::insert($insert);
            }

            DB::commit();

            return [
                'error' => false,
                'message' => 'Asistencia guardada correctamente.',
                'data' => collect($asistencias)->map->fresh()->toArray(),
            ];
        } catch (Exception $e) {
            DB::rollBack();

            $this->sendError($e, 'Error al guardar la asistencia del bloque');

            return [
                'error' => true,
                'message' => 'Error en el servidor al guardar la asistencia.',
                'data' => []
            ];
        }
    }
}
