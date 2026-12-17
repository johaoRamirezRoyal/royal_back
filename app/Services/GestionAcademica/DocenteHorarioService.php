<?php

namespace App\Services\GestionAcademica;

use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\CargaAcademica;
use App\Models\GestionAcademica\DocenteAsignatura;
use App\Models\GestionAcademica\EsquemaHorario;
use App\Models\GestionAcademica\FranjaHoraria;
use App\Models\GestionAcademica\HorarioClase;
use App\Models\Usuarios\Usuario;
use App\Services\Service;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Autoservicio de horario: el propio docente arma su horario eligiendo, para cada
 * asignatura que ya tiene asignada, en qué curso y en qué franja disponible del esquema
 * de ese curso la va a dictar. Todos los métodos reciben $id_docente ya resuelto por el
 * controller desde $request->user()->id_user — nunca de un parámetro que venga del
 * cliente, para que el auto-scoping sea real y no solo cosmético en el frontend.
 */
class DocenteHorarioService extends Service
{
    public function __construct(
        private CargaAcademicaService $cargaAcademicaService,
        private HorarioClaseService $horarioClaseService,
    ) {}

    public function verMenu(int $id_docente, int $id_anio_escolar): array
    {
        try {
            $asignaturasDocente = DocenteAsignatura::with('asignatura')
                ->where('id_docente', $id_docente)
                ->where('activo', 1)
                ->get()
                ->filter(fn ($da) => $da->asignatura?->activo)
                // Por nombre, no en el orden en que se le asignaron al docente.
                ->sortBy(fn ($da) => Str::lower(Str::ascii($da->asignatura->nombre)))
                ->values();

            // Cursos del/los nivel(es) académico(s) del docente. usuarios.id_nivel/id_nivel_2
            // viven en `nivel` (clasificación general del usuario), pero curso.id_nivel apunta
            // a nivel_academico desde
            // 2026_08_25_030000_migrate_curso_and_esquema_nivel_to_nivel_academico — hay que
            // puentear por nivel_nivel_academico para comparar en la misma numeración. Sin
            // nivel asignado (id_nivel=0 en usuarios) o sin nivel académico vinculado se
            // trata igual que "sin cursos", no como "todos los niveles" — fail-closed igual que
            // el resto del autoservicio. Un docente con `id_nivel_2` (ej. Primaria +
            // Bachillerato) ve los cursos de ambos, no solo el nivel principal.
            $docente = Usuario::with(['nivelRelacion', 'nivel2Relacion'])->find($id_docente);
            $idsNivelAcademico = collect([$docente?->nivelRelacion, $docente?->nivel2Relacion])
                ->flatMap(fn ($nivel) => $this->idsNivelAcademicoParaNivel($nivel))
                ->unique()
                ->values()
                ->all();

            if ($asignaturasDocente->isEmpty() || empty($idsNivelAcademico)) {
                return [
                    'error' => false,
                    'message' => 'Menú de horario obtenido correctamente.',
                    'data' => ['cursos' => []],
                ];
            }

            // Orden académico (nivel → grado → sección), no alfabético: por nombre salía
            // "Cuarto, Primero, Quinto, Segundo…".
            $cursos = Cursos::ordenarPorGrado(Cursos::with('nivel:id,nombre')
                ->where('activo', 1)
                ->whereIn('id_nivel', $idsNivelAcademico)
                ->get());

            if ($cursos->isEmpty()) {
                return [
                    'error' => false,
                    'message' => 'Menú de horario obtenido correctamente.',
                    'data' => ['cursos' => []],
                ];
            }

            $idsDocenteAsignatura = $asignaturasDocente->pluck('id');

            $cargasExistentes = CargaAcademica::whereIn('id_docente_asignatura', $idsDocenteAsignatura)
                ->whereIn('id_curso', $cursos->pluck('id'))
                ->get()
                ->keyBy(fn ($c) => "{$c->id_curso}-{$c->id_docente_asignatura}");

            $horariosPorCarga = HorarioClase::whereIn('id_carga_academica', $cargasExistentes->pluck('id'))
                ->whereHas('franjaHoraria.esquema', function ($q) use ($id_anio_escolar) {
                    $q->where('id_anio_escolar', $id_anio_escolar);
                })
                ->with('franjaHoraria.diaSemana')
                ->get()
                ->keyBy('id_carga_academica');

            // Esquema del curso = el de su nivel en este año (mismo criterio que
            // FranjaHorariaService); el frontend agrupa el menú por esquema.
            $esquemasPorNivel = EsquemaHorario::whereIn('id_nivel', $cursos->pluck('id_nivel')->unique())
                ->where('id_anio_escolar', $id_anio_escolar)
                ->get(['id', 'nombre', 'id_nivel'])
                ->keyBy('id_nivel');

            $cursosData = $cursos->map(function ($curso) use ($asignaturasDocente, $cargasExistentes, $horariosPorCarga, $esquemasPorNivel) {
                $esquema = $esquemasPorNivel->get($curso->id_nivel);

                return [
                    'id' => $curso->id,
                    'nombre' => $curso->nombre,
                    'nivel' => $curso->nivel ? ['id' => $curso->nivel->id, 'nombre' => $curso->nivel->nombre] : null,
                    'esquema' => $esquema ? ['id' => $esquema->id, 'nombre' => $esquema->nombre] : null,
                    // Sin las desactivadas en ese curso: reservar() las rechaza.
                    'asignaturas' => $asignaturasDocente->reject(
                        fn ($da) => ! ($cargasExistentes->get("{$curso->id}-{$da->id}")->activo ?? true)
                    )->map(function ($da) use ($curso, $cargasExistentes, $horariosPorCarga) {
                        $carga = $cargasExistentes->get("{$curso->id}-{$da->id}");
                        $horario = $carga ? $horariosPorCarga->get($carga->id) : null;

                        return [
                            'id' => $da->asignatura->id,
                            'nombre' => $da->asignatura->nombre,
                            'abreviatura' => $da->asignatura->abreviatura,
                            'color' => $da->asignatura->color,
                            'id_docente_asignatura' => $da->id,
                            'id_carga_academica' => $carga->id ?? null,
                            'reservado' => $horario !== null,
                            'franja' => $horario ? [
                                'id' => $horario->franjaHoraria->id,
                                'dia' => $horario->franjaHoraria->diaSemana->nombre,
                                'hora_inicio' => $horario->franjaHoraria->hora_inicio,
                                'hora_fin' => $horario->franjaHoraria->hora_fin,
                            ] : null,
                        ];
                    })->values(),
                ];
            })->filter(fn ($curso) => $curso['asignaturas']->isNotEmpty())->values();

            return [
                'error' => false,
                'message' => 'Menú de horario obtenido correctamente.',
                'data' => ['cursos' => $cursosData],
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener el menú de horario');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener el menú de horario.',
                'data' => [],
            ];
        }
    }

    /**
     * Pública y estática: también la usa NotasService para el nivel del coordinador / asistente.
     *
     * @return array<int, int>
     */
    public static function idsNivelAcademicoParaNivel(?\App\Models\Usuarios\Nivel $nivel): array
    {
        // Un nivel de usuario abarca uno o varios niveles académicos (Preescolar → Prejardín y
        // Educación preescolar; Secundaria → Básica secundaria y Media): Configuración académica →
        // Niveles académicos (tabla nivel_nivel_academico).
        return $nivel
            ? DB::table('nivel_nivel_academico')->where('id_nivel', $nivel->id)->pluck('id_nivel_academico')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    public function reservar(int $id_docente, int $id_curso, int $id_asignatura, int $id_franja_horaria, int $id_anio_escolar, ?string $descripcion = null): array
    {
        try {
            $docenteAsignatura = DocenteAsignatura::where('id_docente', $id_docente)
                ->where('id_asignatura', $id_asignatura)
                ->where('activo', 1)
                ->first();

            if (!$docenteAsignatura) {
                return [
                    'error' => true,
                    'message' => 'No tienes esta asignatura asignada.',
                    'data' => []
                ];
            }

            $curso = Cursos::find($id_curso);

            if (!$curso) {
                return [
                    'error' => true,
                    'message' => 'El curso no existe.',
                    'data' => []
                ];
            }

            $franja = FranjaHoraria::with('esquema')->find($id_franja_horaria);

            if (!$franja || !$franja->esquema) {
                return [
                    'error' => true,
                    'message' => 'La franja horaria no existe.',
                    'data' => []
                ];
            }

            if ($franja->esquema->id_nivel != $curso->id_nivel || $franja->esquema->id_anio_escolar != $id_anio_escolar) {
                return [
                    'error' => true,
                    'message' => 'Esa franja horaria no pertenece al esquema de este curso.',
                    'data' => []
                ];
            }

            $resultadoCarga = $this->cargaAcademicaService->añadirCargaAcademicaDocente(
                $id_curso,
                $docenteAsignatura->id,
                silentIfExists: true,
            );

            if ($resultadoCarga['error']) {
                return $resultadoCarga;
            }

            $carga = CargaAcademica::with('docenteAsignatura')->find($resultadoCarga['data']['id']);

            // Reservar sobre una carga desactivada guardaría un bloque que nadie ve.
            $errorDisponibilidad = $carga->activo
                ? $this->horarioClaseService->franjaDisponibleParaCarga($franja, $carga)
                : 'Este curso está desactivado para esa asignatura. Pide que lo activen en Carga académica.';

            if ($errorDisponibilidad) {
                return [
                    'error' => true,
                    'message' => $errorDisponibilidad,
                    'data' => []
                ];
            }

            $horario = HorarioClase::ubicar([
                'id_carga_academica' => $carga->id,
                'id_franja_horaria' => $id_franja_horaria,
                'tipo' => 'CLASE',
                'descripcion' => $descripcion,
            ]);

            return [
                'error' => false,
                'message' => 'Horario reservado correctamente.',
                'data' => $horario->load([
                    'cargaAcademica.curso',
                    'cargaAcademica.docenteAsignatura.asignatura',
                    'franjaHoraria.diaSemana',
                ]),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al reservar el horario');
            return [
                'error' => true,
                'message' => 'Error en el servidor al reservar el horario.',
                'data' => []
            ];
        }
    }

    /**
     * @param  bool  $historial  Agrega las clases que ya no están en su horario (bloque retirado, o
     *                           carga o asignatura desactivada), con retirado=true: las necesita
     *                           para ver la asistencia que tomó en ellas.
     */
    public function misHorarios(int $id_docente, bool $historial = false): array
    {
        if ($historial) {
            return $this->misHorariosConRetirados($id_docente);
        }

        // incluirNoAsignables=true: el docente también ve los recesos/almuerzos globales
        // del esquema junto a sus clases, sin que un admin tenga que recrearlos a mano
        // como HorarioClase (ver HorarioClaseService::mezclarFranjasNoAsignables).
        return $this->horarioClaseService->verHorario($id_docente, null, null, null, true);
    }

    private function misHorariosConRetirados(int $idDocente): array
    {
        $vigentes = $this->misHorarios($idDocente);
        $todos = $this->horarioClaseService->verHorario($idDocente, null, null, null, incluirInactivos: true, incluirRetirados: true);

        if ($vigentes['error'] || $todos['error']) {
            return $vigentes['error'] ? $vigentes : $todos;
        }

        $retirados = collect($todos['data'])
            ->whereNotIn('id', collect($vigentes['data'])->pluck('id'))
            ->each(fn (HorarioClase $bloque) => $bloque->setAttribute('retirado', true));

        return [...$vigentes, 'data' => collect($vigentes['data'])->concat($retirados)->values()];
    }

    public function actualizarDescripcion(int $id_docente, int $id, ?string $descripcion): array
    {
        try {
            $horario = HorarioClase::with('cargaAcademica.docenteAsignatura')->find($id);

            if (!$horario) {
                return [
                    'error' => true,
                    'message' => 'El horario no existe.',
                    'data' => []
                ];
            }

            if (($horario->cargaAcademica?->id_docente_efectivo ?? null) != $id_docente) {
                return [
                    'error' => true,
                    'message' => 'No puedes editar un horario que no es tuyo.',
                    'data' => []
                ];
            }

            $horario->update(['descripcion' => $descripcion]);

            return [
                'error' => false,
                'message' => 'Descripción actualizada correctamente.',
                'data' => $horario
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al actualizar la descripción del horario');
            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar la descripción.',
                'data' => []
            ];
        }
    }

    public function eliminar(int $id_docente, array $ids): array
    {
        try {
            $horarios = HorarioClase::whereIn('id', $ids)
                ->with('cargaAcademica.docenteAsignatura')
                ->get();

            if ($horarios->isEmpty()) {
                return [
                    'error' => true,
                    'message' => 'No se encontraron horarios para eliminar.',
                    'data' => []
                ];
            }

            $noPropios = $horarios->filter(
                fn ($h) => ($h->cargaAcademica?->id_docente_efectivo ?? null) != $id_docente
            );

            if ($noPropios->isNotEmpty()) {
                return [
                    'error' => true,
                    'message' => 'No puedes eliminar horarios que no son tuyos.',
                    'data' => []
                ];
            }

            $eliminados = HorarioClase::quitar($ids);

            return [
                'error' => false,
                'message' => "Se eliminaron {$eliminados} horario(s) correctamente.",
                'data' => []
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al eliminar tus horarios');
            return [
                'error' => true,
                'message' => 'Error en el servidor al eliminar tus horarios.',
                'data' => []
            ];
        }
    }
}
