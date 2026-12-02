<?php

namespace App\Http\Controllers\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Controller;
use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\ActaEstudiante;
use App\Services\GestionAcademica\ActasEstudianteService;
use App\Services\GestionAcademica\CargaAcademicaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\Permiso;
use App\Http\Controllers\Concerns\VerificaPermisos;
use App\Services\Usuarios\PermisosPerfil;

/**
 * Registro de actas de estudiantes. Lectura (listado, conteo, gráficas): opción 136 o 137
 * (todas); un docente (perfil 3/14) sin ellas, solo las que él solicitó; u opción 138 (las de
 * los estudiantes de los cursos del docente); o la 229, todas las de un estudiante (`id_estudiante`)
 * y los filtros, para la pestaña de la hoja de vida.
 * Escritura (crear/editar/eliminar): opción 137. Ver ActasEstudianteService.
 */
class ActasEstudianteController extends Controller
{
    use VerificaPermisos;

    private const OPCION_VER = Permiso::ACTAS_VER;

    private const OPCION_GESTIONAR = Permiso::ACTAS_GESTIONAR;

    private const OPCION_MIS_ESTUDIANTES = Permiso::ACTAS_MIS_ESTUDIANTES;

    public function __construct(
        private ActasEstudianteService $service,
        private CargaAcademicaService $cargaAcademica,
    ) {}

    /**
     * Lectura: con 136/137 ve todas. Con la 138, las de los estudiantes de sus cursos (carga
     * académica activa y el curso que dirige) más las que solicitó. Un docente (perfil 3/14) sin
     * ninguna ve las que solicitó (`id_docente_solicita`) y, si es director de grupo, las de los
     * estudiantes de su curso. Sin nada de eso, rechaza.
     */
    private function sinLectura(Request $request): ?JsonResponse
    {
        // La 229 «Hoja de vida — Consultar actas» ve todas, pero solo las de un estudiante y el
        // catálogo de filtros (pestaña de la hoja de vida); no abre el registro de actas.
        $hojaDeVida = PermisosPerfil::tiene($request, Permiso::HOJA_DE_VIDA_ACTAS) && $request->isMethod('GET')
            && ($request->filled('id_estudiante') || $request->route()?->getActionMethod() === 'filtros');

        if ($hojaDeVida || PermisosPerfil::tiene($request, self::OPCION_VER) || PermisosPerfil::tiene($request, self::OPCION_GESTIONAR)) {
            $this->service->limitarACursos(null);

            return null;
        }

        // 138 antes que el perfil: si no, un docente con la 138 caía en "solo las que solicitó".
        if (PermisosPerfil::tiene($request, self::OPCION_MIS_ESTUDIANTES)) {
            $cursos = $this->cargaAcademica->obtenerCursosDocente($request->user()->id_user)['data'] ?? [];
            $this->service->limitarACursos(collect($cursos)->pluck('id')->all(), $request->user()->id_user);

            return null;
        }

        // Docente sin opciones: las que solicitó más las de los estudiantes del curso que dirige
        // ([] si no dirige ninguno = solo las solicitadas; ver ActasEstudianteService::limitarACursos).
        if ($request->user()->esTipo(TipoPerfil::DOCENTE)) {
            $dirigidos = Cursos::where('id_director', $request->user()->id_user)->where('activo', 1)->pluck('id')->all();
            $this->service->limitarACursos($dirigidos, $request->user()->id_user);

            return null;
        }

        return $this->error('No tienes permiso para esta acción', 403);
    }

    private const FILTROS = ['id_anio_escolar', 'id_periodo_academico', 'id_nivel', 'id_curso', 'id_estudiante', 'tipo', 'id_docente_solicita', 'asociacion'];

    /** Listado con el contrato de DataTable remoto (page, per-page, s, sort, dir) + FILTROS; `agrupar=1` = una fila por estudiante. */
    public function index(Request $request)
    {
        if ($rechazo = $this->sinLectura($request)) {
            return $rechazo;
        }

        return $this->apiResponse($this->service->listar(
            filtros: $request->only(self::FILTROS),
            pagina: (int) $request->input('page', 1),
            porPagina: (int) $request->input('per-page', $request->input('per_page', 20)),
            busqueda: $request->input('s'),
            orden: $request->input('sort'),
            direccion: $request->input('dir'),
            agrupar: $request->boolean('agrupar'),
        ));
    }

    public function filtros(Request $request)
    {
        if ($rechazo = $this->sinLectura($request)) {
            return $rechazo;
        }

        return $this->apiResponse($this->service->filtros());
    }

    public function estadisticas(Request $request)
    {
        if ($rechazo = $this->sinLectura($request)) {
            return $rechazo;
        }

        return $this->apiResponse($this->service->estadisticas($request->only(self::FILTROS)));
    }

    /** ?id_estudiante=&fecha=Y-m-d[&excluir_id=] — actas de diálogo formativo en ese periodo. */
    public function conteo(Request $request)
    {
        if ($rechazo = $this->sinLectura($request)) {
            return $rechazo;
        }

        $datos = $request->validate([
            'id_estudiante' => 'required|integer',
            'fecha' => 'required|date_format:Y-m-d',
            'excluir_id' => 'nullable|integer',
        ]);

        return $this->apiResponse($this->service->conteo(
            (int) $datos['id_estudiante'],
            $datos['fecha'],
            isset($datos['excluir_id']) ? (int) $datos['excluir_id'] : null,
        ));
    }

    private function validar(Request $request): array
    {
        return $request->validate([
            'id_estudiante' => 'required|integer|exists:usuarios,id_user',
            'fecha' => 'required|date_format:Y-m-d',
            'tipo' => ['required', Rule::in(ActaEstudiante::TIPOS)],
            'asunto' => 'required|string|max:200',
            'observacion' => 'nullable|string|max:2000',
            'id_docente_solicita' => 'nullable|integer',
        ], [
            'asunto.required' => 'Escribe el asunto del acta.',
        ]);
    }

    /** Body: { "actas": [ { id_estudiante, fecha, tipo, asunto, observacion, id_docente_solicita? }, ... ] } — hasta 50, todo o nada. */
    public function store(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_GESTIONAR)) {
            return $rechazo;
        }

        $datos = $request->validate([
            'actas' => 'required|array|min:1|max:50',
            'actas.*.id_estudiante' => 'required|integer|exists:usuarios,id_user',
            'actas.*.fecha' => 'required|date_format:Y-m-d',
            'actas.*.tipo' => ['required', Rule::in(ActaEstudiante::TIPOS)],
            'actas.*.asunto' => 'required|string|max:200',
            'actas.*.observacion' => 'nullable|string|max:2000',
            'actas.*.id_docente_solicita' => 'nullable|integer',
        ], [
            'actas.*.asunto.required' => 'Escribe el asunto de cada acta.',
        ]);

        return $this->apiResponse($this->service->crear($datos['actas'], $request->user()->id_user));
    }

    public function update(Request $request, int $id)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_GESTIONAR)) {
            return $rechazo;
        }

        return $this->apiResponse($this->service->actualizar($id, $this->validar($request)));
    }

    public function destroy(Request $request, int $id)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_GESTIONAR)) {
            return $rechazo;
        }

        return $this->apiResponse($this->service->eliminar($id));
    }
}
