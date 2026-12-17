<?php

namespace App\Services\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\AsistenciaDiaria;
use App\Models\GestionAcademica\AsistenciaDiariaEstudiante;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\Service;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Asistencia diaria por director de grupo: un registro por curso y fecha (unique en BD), solo
 * para cursos con `modalidad_asistencia = DIARIA`. Como la de clase, guarda solo excepciones
 * (AUSENTE, TARDE, PERMISO). `$esAdmin` = quien tiene la opción 99 (superadmin): sin
 * restricción de curso, fecha ni director.
 */
class AsistenciaDiariaService extends Service
{
    private function falla(string $mensaje, int $status = 422): array
    {
        return ['error' => true, 'message' => $mensaje, 'data' => [], 'status' => $status];
    }

    /** Estudiantes activos del curso (mismo criterio que consulta y métricas: usuarios.id_curso hoy). */
    public static function estudiantesDelCurso(int $idCurso): Builder
    {
        return Usuario::where('id_curso', $idCurso)
            ->whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))
            ->where('estado', 'activo');
    }

    /** Valida modalidad, fecha y quién puede escribir; devuelve el error o null si todo está bien. */
    private function rechazo(Cursos $curso, string $fecha, int $idUsuario, bool $esAdmin): ?array
    {
        if ($curso->modalidad_asistencia !== Cursos::MODALIDAD_DIARIA) {
            return $this->falla('Este curso toma la asistencia por clase, no diaria');
        }

        $hoy = Carbon::today()->toDateString();
        if ($fecha > $hoy) {
            return $this->falla('No se puede registrar asistencia de una fecha futura');
        }

        if ($esAdmin) {
            return null;
        }

        if (! $curso->id_director) {
            return $this->falla('El curso no tiene director de grupo asignado');
        }
        if ((int) $curso->id_director !== $idUsuario) {
            return $this->falla('Solo el director de grupo puede tomar la asistencia de este curso', 403);
        }
        if ($fecha !== $hoy) {
            return $this->falla('El director solo puede registrar la asistencia del día de hoy', 403);
        }

        return null;
    }

    /** Cursos DIARIA que puede tomar el usuario (los que dirige; todos si es admin), con si hoy ya se tomó. */
    public function misCursos(int $idUsuario, bool $esAdmin): array
    {
        try {
            $hoy = Carbon::today()->toDateString();
            $cursos = Cursos::with(['nivel:id,nombre', 'director:id_user,nombre,apellido'])
                ->where('modalidad_asistencia', Cursos::MODALIDAD_DIARIA)
                ->where('activo', 1)
                ->when(! $esAdmin, fn ($q) => $q->where('id_director', $idUsuario))
                ->get(['id', 'nombre', 'id_nivel', 'id_director', 'id_grado']);

            $tomadas = AsistenciaDiaria::where('fecha', $hoy)->whereIn('id_curso', $cursos->pluck('id'))->pluck('id_curso')->all();

            $data = Cursos::ordenarPorGrado($cursos)->map(fn ($c) => [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'nivel' => $c->nivel?->nombre,
                'director' => $c->director ? trim($c->director->nombre.' '.$c->director->apellido) : null,
                'tomada_hoy' => in_array($c->id, $tomadas, true),
            ])->values();

            return ['error' => false, 'message' => 'Cursos obtenidos correctamente', 'data' => $data];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Tomas diarias entre dos fechas de los cursos que el usuario puede tomar (los mismos de
     * misCursos: DIARIA, activos, que dirige; todos si es admin), con las excepciones contadas.
     * Alimenta el «Historial» de Tomar asistencia: el director no tiene la consulta (132).
     */
    public function historial(string $fechaInicio, string $fechaFin, int $idUsuario, bool $esAdmin): array
    {
        try {
            $data = AsistenciaDiaria::query()
                ->join('curso', 'curso.id', '=', 'academico_asistencia_diaria.id_curso')
                ->where('curso.modalidad_asistencia', Cursos::MODALIDAD_DIARIA)
                ->where('curso.activo', 1)
                ->when(! $esAdmin, fn ($q) => $q->where('curso.id_director', $idUsuario))
                ->whereBetween('academico_asistencia_diaria.fecha', [$fechaInicio, $fechaFin])
                ->select(['academico_asistencia_diaria.id', 'academico_asistencia_diaria.fecha', 'academico_asistencia_diaria.id_curso', 'curso.nombre as curso'])
                ->withCount([
                    'estudiantes as ausentes' => fn ($q) => $q->where('estado', 'AUSENTE'),
                    'estudiantes as tardes' => fn ($q) => $q->where('estado', 'TARDE'),
                    'estudiantes as permisos' => fn ($q) => $q->where('estado', 'PERMISO'),
                ])
                ->orderBy('academico_asistencia_diaria.fecha')->orderBy('curso.nombre')
                ->get()
                ->map(fn ($f) => [
                    'id' => $f->id,
                    'fecha' => $f->fecha->toDateString(),
                    'id_curso' => $f->id_curso,
                    'curso' => $f->curso,
                    'ausentes' => $f->ausentes,
                    'tardes' => $f->tardes,
                    'permisos' => $f->permisos,
                ]);

            return ['error' => false, 'message' => 'Historial obtenido correctamente', 'data' => $data];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Estudiantes del curso con su excepción de ese día (si ya se tomó) y si hay registro. */
    public function roster(int $idCurso, string $fecha, int $idUsuario, bool $esAdmin): array
    {
        try {
            $curso = Cursos::find($idCurso);
            if (! $curso) {
                return $this->falla('Curso no encontrado', 404);
            }
            if ($curso->modalidad_asistencia !== Cursos::MODALIDAD_DIARIA) {
                return $this->falla('Este curso toma la asistencia por clase, no diaria');
            }
            if (! $esAdmin && (int) $curso->id_director !== $idUsuario) {
                return $this->falla('Solo el director de grupo puede ver la asistencia de este curso', 403);
            }

            $registro = AsistenciaDiaria::with('estudiantes:id,id_asistencia_diaria,id_alumno,estado,observacion')
                ->where(['id_curso' => $idCurso, 'fecha' => $fecha])->first();
            $excepciones = $registro?->estudiantes->keyBy('id_alumno') ?? collect();

            $estudiantes = self::estudiantesDelCurso($idCurso)
                ->orderByRaw('TRIM(apellido), TRIM(nombre)')
                ->get(['id_user', 'nombre', 'apellido', 'documento', 'foto_carnet'])
                ->map(fn ($e) => [
                    'id_user' => $e->id_user,
                    'nombre' => $e->nombre,
                    'apellido' => $e->apellido,
                    'documento' => $e->documento,
                    // `foto` como en /usuarios/paginados: el front usa una sola lista para las dos modalidades.
                    'foto' => $e->foto_carnet,
                    'estado' => $excepciones->get($e->id_user)?->estado,
                    'observacion' => $excepciones->get($e->id_user)?->observacion,
                ]);

            return ['error' => false, 'message' => 'Listado obtenido correctamente', 'data' => [
                'curso' => ['id' => $curso->id, 'nombre' => $curso->nombre],
                'fecha' => $fecha,
                'tomada' => (bool) $registro,
                'observacion' => $registro?->observacion,
                'editable' => $this->rechazo($curso, $fecha, $idUsuario, $esAdmin) === null,
                'estudiantes' => $estudiantes,
            ]];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Crea o actualiza (mismo curso y fecha) la asistencia diaria y reemplaza sus excepciones, en una
     * sola transacción. `$estudiantes`: [{id_alumno, estado, observacion?}] solo con las excepciones.
     */
    public function guardar(int $idCurso, string $fecha, ?string $observacion, array $estudiantes, int $idUsuario, bool $esAdmin): array
    {
        try {
            $curso = Cursos::find($idCurso);
            if (! $curso) {
                return $this->falla('Curso no encontrado', 404);
            }
            if ($rechazo = $this->rechazo($curso, $fecha, $idUsuario, $esAdmin)) {
                return $rechazo;
            }

            $idsCurso = self::estudiantesDelCurso($idCurso)->pluck('id_user')->all();
            $porAlumno = collect($estudiantes)->keyBy('id_alumno'); // sin duplicados de estudiante
            if ($porAlumno->keys()->diff($idsCurso)->isNotEmpty()) {
                return $this->falla('Hay estudiantes que no pertenecen a este curso');
            }

            $registro = DB::transaction(function () use ($idCurso, $fecha, $observacion, $porAlumno, $idUsuario) {
                $registro = AsistenciaDiaria::firstOrNew(['id_curso' => $idCurso, 'fecha' => $fecha]);
                $registro->exists ? $registro->id_modificador = $idUsuario : $registro->id_registrador = $idUsuario;
                $registro->observacion = $observacion;
                $registro->save();

                AsistenciaDiariaEstudiante::where('id_asistencia_diaria', $registro->id)->delete();
                if ($porAlumno->isNotEmpty()) {
                    AsistenciaDiariaEstudiante::insert($porAlumno->map(fn ($e) => [
                        'id_asistencia_diaria' => $registro->id,
                        'id_alumno' => $e['id_alumno'],
                        'estado' => $e['estado'],
                        'observacion' => $e['observacion'] ?? null,
                    ])->values()->all());
                }

                return $registro;
            });

            return ['error' => false, 'message' => 'Asistencia diaria guardada correctamente', 'data' => $registro->fresh()];
        } catch (Throwable $e) {
            // Dos peticiones a la vez para el mismo curso y fecha: la unique de BD frena la segunda.
            if (str_contains($e->getMessage(), 'uq_asistencia_diaria_curso_fecha')) {
                return $this->falla('La asistencia de este curso y fecha ya fue registrada; recarga para verla', 409);
            }

            return ['error' => true, 'message' => 'Error en el servidor al guardar la asistencia diaria'];
        }
    }

    /**
     * Consulta paginada de asistencias diarias: fecha_inicio, fecha_fin, id_curso, id_nivel, id_director.
     * Una fila por curso y fecha, con las excepciones contadas por estado.
     */
    public function listar(array $filtros, int $pagina, int $porPagina): array
    {
        try {
            $paginador = AsistenciaDiaria::query()
                ->join('curso', 'curso.id', '=', 'academico_asistencia_diaria.id_curso')
                ->leftJoin('usuarios as dir', 'dir.id_user', '=', 'curso.id_director')
                ->when($filtros['fecha_inicio'] ?? null, fn ($q, $v) => $q->where('academico_asistencia_diaria.fecha', '>=', $v))
                ->when($filtros['fecha_fin'] ?? null, fn ($q, $v) => $q->where('academico_asistencia_diaria.fecha', '<=', $v))
                ->when($filtros['s'] ?? null, fn ($q, $v) => $q->where('curso.nombre', 'like', "%{$v}%"))
                ->when($filtros['id_curso'] ?? null, fn ($q, $v) => $q->where('curso.id', $v))
                ->when($filtros['id_nivel'] ?? null, fn ($q, $v) => $q->where('curso.id_nivel', $v))
                ->when($filtros['id_director'] ?? null, fn ($q, $v) => $q->where('curso.id_director', $v))
                ->select([
                    'academico_asistencia_diaria.id', 'academico_asistencia_diaria.fecha', 'academico_asistencia_diaria.id_curso',
                    'curso.nombre as curso', 'dir.nombre as director_nombre', 'dir.apellido as director_apellido',
                ])
                ->withCount([
                    'estudiantes as ausentes' => fn ($q) => $q->where('estado', 'AUSENTE'),
                    'estudiantes as tardes' => fn ($q) => $q->where('estado', 'TARDE'),
                    'estudiantes as permisos' => fn ($q) => $q->where('estado', 'PERMISO'),
                ])
                ->orderByDesc('academico_asistencia_diaria.fecha')->orderBy('curso.nombre')
                ->paginate($porPagina, ['*'], 'page', $pagina);

            $total = $this->estudiantesPorCurso($paginador->getCollection()->pluck('id_curso')->unique()->all());
            $paginador->getCollection()->transform(fn ($f) => [
                'id' => $f->id,
                'fecha' => $f->fecha->toDateString(),
                'id_curso' => $f->id_curso,
                'curso' => $f->curso,
                'director' => trim(($f->director_nombre ?? '').' '.($f->director_apellido ?? '')) ?: null,
                'total_estudiantes' => $total[$f->id_curso] ?? 0,
                'ausentes' => $f->ausentes,
                'tardes' => $f->tardes,
                'permisos' => $f->permisos,
            ]);

            return ['error' => false, 'message' => 'Asistencias diarias obtenidas correctamente', 'data' => $paginador];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Excepciones por estudiante de un registro diario. */
    public function detalle(int $id): array
    {
        try {
            $registro = AsistenciaDiaria::with(['curso:id,nombre', 'estudiantes.alumno:id_user,nombre,apellido'])->find($id);
            if (! $registro) {
                return $this->falla('Asistencia diaria no encontrada', 404);
            }

            return ['error' => false, 'message' => 'Detalle obtenido correctamente', 'data' => [
                'id' => $registro->id,
                'fecha' => $registro->fecha->toDateString(),
                'curso' => $registro->curso?->nombre,
                'observacion' => $registro->observacion,
                'total_estudiantes' => $this->estudiantesPorCurso([$registro->id_curso])[$registro->id_curso] ?? 0,
                'estudiantes' => $registro->estudiantes->map(fn ($e) => [
                    'id_user' => $e->id_alumno,
                    'nombre' => trim(($e->alumno?->nombre ?? '').' '.($e->alumno?->apellido ?? '')),
                    'estado' => $e->estado,
                    'observacion' => $e->observacion,
                ])->values(),
            ]];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** @return array<int,int> estudiantes activos hoy por curso. */
    private function estudiantesPorCurso(array $idsCurso): array
    {
        return Usuario::whereIn('id_curso', $idsCurso)
            ->whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))
            ->where('estado', 'activo')
            ->selectRaw('id_curso, count(*) as n')->groupBy('id_curso')->pluck('n', 'id_curso')->all();
    }

    /** Cursos que cambiarían y cuántos ya tienen esa modalidad (para confirmar antes de aplicar al nivel). */
    public function previaNivel(int $idNivel, string $modalidad): array
    {
        $cursos = Cursos::where('id_nivel', $idNivel)->where('activo', 1);

        return ['error' => false, 'message' => 'Cursos afectados', 'data' => [
            'total' => (clone $cursos)->count(),
            'ya_tienen' => (clone $cursos)->where('modalidad_asistencia', $modalidad)->count(),
            'sin_director' => $modalidad === Cursos::MODALIDAD_DIARIA ? (clone $cursos)->whereNull('id_director')->count() : 0,
        ]];
    }

    /** Aplica la modalidad a todos los cursos activos del nivel. Los cambios individuales posteriores no afectan al resto. */
    public function aplicarNivel(int $idNivel, string $modalidad): array
    {
        try {
            $afectados = Cursos::where('id_nivel', $idNivel)->where('activo', 1)
                ->where('modalidad_asistencia', '!=', $modalidad)
                ->update(['modalidad_asistencia' => $modalidad]);

            return ['error' => false, 'message' => $afectados === 1 ? 'Se actualizó 1 curso' : "Se actualizaron {$afectados} cursos", 'data' => ['actualizados' => $afectados]];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function cambiarCurso(int $idCurso, string $modalidad): array
    {
        try {
            $curso = Cursos::find($idCurso);
            if (! $curso) {
                return $this->falla('Curso no encontrado', 404);
            }
            $curso->update(['modalidad_asistencia' => $modalidad]);

            return ['error' => false, 'message' => 'Modalidad de asistencia actualizada', 'data' => ['id' => $curso->id, 'modalidad_asistencia' => $modalidad]];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }
}
