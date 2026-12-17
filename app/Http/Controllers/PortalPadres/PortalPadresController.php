<?php

namespace App\Http\Controllers\PortalPadres;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Controller;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Models\Usuarios\Usuario;
use App\Services\Estudiantes\VinculacionAcudienteService;
use App\Services\FotosCurso\FotosCursoService;
use App\Services\LlegadasTardeEstudiantes\LlegadasTarde;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Portal para padres: autoservicio de un usuario de tipo ACUDIENTE, sin opción en
 * /permisos (igual que "Mis llegadas tarde"). Todo se resuelve a SUS hijos activos en
 * `estudiantes_padres` a partir del usuario autenticado; un id de estudiante que mande el
 * cliente se valida contra ese vínculo antes de usarlo. Solo sale lo que el padre ve: ni
 * documento, ni observaciones, ni la nota libre del personal, ni soportes ni correos.
 */
class PortalPadresController extends Controller
{
    public function __construct(
        private VinculacionAcudienteService $vinculacion,
        private LlegadasTarde $llegadasTarde,
        private FotosCursoService $fotosCurso,
    ) {
    }

    public function hijos(Request $request)
    {
        if (! $request->user()->esTipo(TipoPerfil::ACUDIENTE)) {
            return $this->error('El portal para padres es solo para acudientes', 403);
        }

        $response = $this->vinculacion->estudiantesVinculados($request->user()->id_user);

        if ($response['error']) {
            return $this->error($response['message']);
        }

        $hijos = array_map(
            fn (array $hijo) => array_intersect_key($hijo, array_flip(['id_user', 'nombre', 'apellido', 'curso'])),
            $response['data'],
        );

        return $this->success($response['message'], $hijos);
    }

    /**
     * La semana del portal: historial completo de llegadas tarde (el listado del acudiente en
     * /llegadas-tarde deja solo la última por hijo) y las excepciones de asistencia en clases
     * dictadas (ausente, tarde, permiso).
     */
    public function semana(Request $request, int $idEstudiante)
    {
        if ($rechazo = $this->sinVinculo($request, $idEstudiante)) {
            return $rechazo;
        }

        $response = $this->llegadasTarde->obtenerLlegadasTarde(null, $idEstudiante);

        if ($response['error']) {
            return $this->error($response['message']);
        }

        $llegadas = array_map(fn ($r) => [
            'id' => $r['id'],
            'fecha' => $r['fecha'],
            'hora' => $r['hora'],
            'justificada' => (bool) ($r['justificada'] ?? false),
            'revocado' => (bool) ($r['revocado'] ?? false),
            'limite_alcanzado' => (bool) ($r['limite_alcanzado'] ?? false),
            'total_periodo' => (int) ($r['total_llegadas_tarde_periodo'] ?? 0),
            'periodo' => $r['periodo_academico']['nombre'] ?? null,
        ], collect($response['data']['registros'] ?? [])->toArray());

        $asistencias = DB::table('academico_asistencia_estudiante as ae')
            ->join('academico_asistencia_clase as ac', 'ac.id', '=', 'ae.id_asistencia_clase')
            ->join('academico_horario_clase as hc', 'hc.id', '=', 'ac.id_horario_clase')
            ->join('academico_franja_horaria as f', 'f.id', '=', 'hc.id_franja_horaria')
            ->join('academico_carga_academica as ca', 'ca.id', '=', 'hc.id_carga_academica')
            ->leftJoin('academico_docente_asignatura as da', 'da.id', '=', 'ca.id_docente_asignatura')
            ->leftJoin('academico_asignatura as a', 'a.id', '=', 'da.id_asignatura')
            ->where('ae.id_alumno', $idEstudiante)
            ->where('ac.estado', 'DICTADA')
            ->orderByDesc('ac.fecha')
            ->orderBy('f.hora_inicio')
            ->get(['ae.id', 'ac.fecha', 'ae.estado', 'a.nombre as asignatura', 'f.hora_inicio as hora']);

        // Asistencia diaria del director (cursos DIARIA): una novedad por día, antes de las clases (hora 00:00).
        // id negativo para no chocar con los de las clases; `diaria` lo distingue en la pantalla.
        $diarias = DB::table('academico_asistencia_diaria_estudiante as de')
            ->join('academico_asistencia_diaria as d', 'd.id', '=', 'de.id_asistencia_diaria')
            ->where('de.id_alumno', $idEstudiante)
            ->get(['de.id', 'd.fecha', 'de.estado'])
            ->map(fn ($r) => (object) ['id' => -$r->id, 'fecha' => $r->fecha, 'estado' => $r->estado, 'asignatura' => null, 'hora' => '00:00:00', 'diaria' => true]);

        $asistencias = $asistencias->concat($diarias)->sortBy([['fecha', 'desc'], ['hora', 'asc']])->values();

        // Las fotos del curso no van aquí: se piden por mes (fotos) para no traer el año entero.
        return $this->success('Semana obtenida correctamente', [
            'llegadas' => $llegadas,
            'asistencias' => $asistencias,
        ]);
    }

    /**
     * GET /hijos/{id}/fotos?mes=YYYY-MM | ?q=texto — fotos del curso ACTUAL del hijo en el año
     * escolar activo: las de un mes (semana y carrusel) o una búsqueda (calendario).
     */
    public function fotos(Request $request, int $idEstudiante)
    {
        if ($rechazo = $this->sinVinculo($request, $idEstudiante)) {
            return $rechazo;
        }

        $data = $request->validate([
            'mes' => ['required_without:q', 'nullable', 'date_format:Y-m'],
            'q' => ['nullable', 'string', 'max:80'],
        ], ['mes.date_format' => 'El mes no es válido', 'mes.required_without' => 'Indica el mes o el texto a buscar']);

        $idCurso = $this->cursoDe($idEstudiante);
        if (! $idCurso) {
            return $this->success('Sin curso', []);
        }

        $publicaciones = filled($data['q'] ?? null)
            ? $this->fotosCurso->buscar($idCurso, $data['q'])
            : $this->fotosCurso->delMes($idCurso, $data['mes']);

        return $this->success('Fotos obtenidas correctamente', $publicaciones->values());
    }

    /** GET /hijos/{id}/fotos/calendario — por día, cuántas fotos hay y la portada; y el total del año. */
    public function calendarioFotos(Request $request, int $idEstudiante)
    {
        if ($rechazo = $this->sinVinculo($request, $idEstudiante)) {
            return $rechazo;
        }

        $idCurso = $this->cursoDe($idEstudiante);

        return $this->success('Calendario obtenido correctamente', $idCurso ? $this->fotosCurso->calendario($idCurso) : ['dias' => [], 'total' => 0]);
    }

    /** null si el usuario es acudiente y el estudiante es su hijo activo; si no, la respuesta de error. */
    private function sinVinculo(Request $request, int $idEstudiante): ?\Illuminate\Http\JsonResponse
    {
        if (! $request->user()->esTipo(TipoPerfil::ACUDIENTE)) {
            return $this->error('El portal para padres es solo para acudientes', 403);
        }

        $esHijo = EstudiantesPadre::where('id_acudiente', $request->user()->id_user)
            ->where('id_estudiante', $idEstudiante)
            ->where('activo', 1)
            ->exists();

        return $esHijo ? null : $this->error('Ese estudiante no está vinculado a tu cuenta', 404);
    }

    /** Curso actual del estudiante (las fotos son las de su curso de hoy). */
    private function cursoDe(int $idEstudiante): ?int
    {
        $idCurso = Usuario::where('id_user', $idEstudiante)->value('id_curso');

        return $idCurso ? (int) $idCurso : null;
    }
}
