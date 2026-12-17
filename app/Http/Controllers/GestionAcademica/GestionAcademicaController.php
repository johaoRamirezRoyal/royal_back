<?php

namespace App\Http\Controllers\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Controller;
use App\Http\Requests\GestionAcademica\AsignaturaRequest;
use App\Http\Requests\GestionAcademica\AreaAcademicaRequest;
use App\Http\Requests\GestionAcademica\CargaAcademicaRequest;
use App\Http\Requests\GestionAcademica\DocenteAsignaturaRequest;
use App\Http\Requests\GestionAcademica\EsquemaHorarioRequest;
use App\Http\Requests\GestionAcademica\FranjaHorariaRequest;
use App\Http\Requests\GestionAcademica\MiHorarioRequest;
use App\Http\Requests\GestionAcademica\AsistenciaClaseRequest;
use App\Http\Requests\GestionAcademica\AsistenciaClaseLoteRequest;
use App\Http\Requests\GestionAcademica\AsistenciaEstudianteRequest;
use App\Http\Requests\GestionAcademica\HorarioClaseRequest;
use App\Models\GestionAcademica\AsistenciaEstudiante;
use App\Services\AnioEscolar\AnioEscolarServices;
use App\Services\GestionAcademica\GestionAcademicaService;
use App\Services\Usuarios\PermisosPerfil;
use Illuminate\Http\Request;
use App\Support\Permiso;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class GestionAcademicaController extends Controller implements HasMiddleware
{
    // Opción "Gestión Académica" (99): todo el controller. Ningún endpoint —ni los de
    // lectura— se consume fuera de las páginas que gatea esta opción.
    private const OPCION_GESTION_ACADEMICA = Permiso::GESTION_ACADEMICA;

    // "Docente" (3) y "Docente ICT" (14): mismo autoservicio.
    private const TIPOS_DOCENTE = [TipoPerfil::DOCENTE];

    // Autoservicio del docente sin la 99: SUS clases, SU horario y métricas (restringidas a
    // sus cursos en AsistenciaEstudianteService::metricasPorCurso). No incluye Configuración
    // académica ni Llegadas tarde. verFranjasHorarias es de lectura y lo necesita "apartar
    // horario". Un método nuevo de autoservicio va aquí Y en su ruta (perfil:3,perfil:14).
    private const METODOS_DOCENTE = [
        'verAsistenciasClase', 'verEstudiantesClase', 'crearAsistenciaClase', 'actualizarAsistenciaClase', 'guardarAsistenciaClaseLote',
        'verAsistenciasEstudiantes', 'crearAsistenciaEstudiantes', 'eliminarAsistenciaEstudiante',
        'verMiMenuHorario', 'verMiHorario', 'reservarMiHorario', 'actualizarDescripcionMiHorario', 'eliminarMiHorario', 'exportarMiHorario',
        'verMetricasAsistencia', 'obtenerMisCursos', 'verFranjasHorarias',
    ];

    /** Mismas reglas que sus rutas: el controller no depende de que la ruta las tenga. */
    public static function middleware(): array
    {
        $soloDocente = array_values(array_diff(self::METODOS_DOCENTE, ['verMetricasAsistencia']));

        return [
            new Middleware(Permiso::ruta([self::OPCION_GESTION_ACADEMICA]), except: self::METODOS_DOCENTE),
            new Middleware(Permiso::ruta([self::OPCION_GESTION_ACADEMICA], self::TIPOS_DOCENTE), only: $soloDocente),
            // Vicerrector/Directivo Docente: solo lectura del dashboard de métricas (102).
            new Middleware(
                Permiso::ruta([self::OPCION_GESTION_ACADEMICA, Permiso::METRICAS_ASISTENCIA_ACADEMICA], self::TIPOS_DOCENTE),
                only: ['verMetricasAsistencia'],
            ),
        ];
    }

    public function __construct(
        private GestionAcademicaService $service,
        private AnioEscolarServices $anioEscolarService,
    ) {
    }

    public function listarAsignaturas(Request $request)
    {
        $nombre = $request->input('nombre', null);
        $codigo = $request->input('codigo', null);
        $abreviatura = $request->input('abreviatura', null);
        $estado = $request->input('estado', null);
        $idArea = $request->input('id_area', null);

        $response = $this->service->asignatura()->mostrarAsignaturasFiltradas($nombre, $codigo, $abreviatura, $estado, $idArea);

        return $this->apiResponse($response);
    }

    public function listarAreasAcademicas(Request $request)
    {
        $nombre = $request->input('nombre', null);
        $estado = $request->input('estado', null);

        $response = $this->service->areaAcademica()->mostrarAreasFiltradas($nombre, $estado);

        return $this->apiResponse($response);
    }

    public function obtenerAreaAcademica(int $id)
    {
        return $this->apiResponse($this->service->areaAcademica()->obtenerPorId($id));
    }

    public function crearAreaAcademica(AreaAcademicaRequest $request)
    {
        $body = $request->validated();

        $response = $this->service->areaAcademica()->crear($body);

        return $this->apiResponse($response);
    }

    public function actualizarAreaAcademica(AreaAcademicaRequest $request)
    {
        $body = $request->validated();
        $id = $request->input('id');

        $response = $this->service->areaAcademica()->actualizar($id, $body);

        return $this->apiResponse($response);
    }

    public function eliminarAreaAcademica(Request $request)
    {
        $ids = $request->input('ids', []);

        return $this->apiResponse($this->service->areaAcademica()->eliminar($ids));
    }

    public function obtenerAsignatura(int $id)
    {
        return $this->apiResponse($this->service->asignatura()->obtenerPorId($id));
    }

    public function crearAsignatura(AsignaturaRequest $request)
    {
        $body = $request->validated();

        $response = $this->service->asignatura()->crear($body);

        return $this->apiResponse($response);
    }

    public function actualizarAsignatura(AsignaturaRequest $request)
    {
        $body = $request->validated();
        $id = $request->input('id');

        $response = $this->service->asignatura()->actualizar($id, $body);

        return $this->apiResponse($response);
    }

    public function eliminarAsignatura(Request $request)
    {
        $ids = $request->input('ids', []);

        return $this->apiResponse($this->service->asignatura()->eliminar($ids));
    }

    public function listarDocentesAsignaturas(Request $request)
    {
        $usuario = $request->input('usuario', null);
        $asignatura = $request->input('asignatura', null);
        $search = $request->input('s', null);
        $perpage = $request->input('per-page', 10);

        $response = $this->service->docenteAsignatura()->listarDocentesAsignaturas($usuario, $asignatura, $search, $perpage);

        return $this->paginatedResponse($response);
    }

    public function asignarAsignaturasDocente(DocenteAsignaturaRequest $request)
    {
        $body = $request->validated();

        $response = $this->service->docenteAsignatura()->asignarAsignaturasDocente($body['id_user'], $body['asignaturas']);

        return $this->apiResponse($response);
    }

    public function eliminarAsignaturasDocente(Request $request)
    {
        $ids = $request->input('ids');

        $response = $this->service->docenteAsignatura()->eliminarAsignaturasDocente($ids);

        return $this->apiResponse($response);
    }

    public function listarCargaAcademica(Request $request)
    {
        $id_docente = $request->input('id_docente');
        $id_curso = $request->input('id_curso', null);
        $id_asignatura = $request->input('id_asignatura', null);
        $estado = $request->input('estado', 1);

        $response = $this->service->cargaAcademica()->listarCargaAcademicaDocente($id_docente, $estado, $id_curso, $id_asignatura);

        return $this->apiResponse($response);
    }

    public function crearCargaAcademica(CargaAcademicaRequest $request)
    {
        $body = $request->validated();
        $response = $this->service->cargaAcademica()->añadirCargaAcademicaDocente($body['id_curso'], $body['id_docente_asignatura']);
        return $this->apiResponse($response);
    }

    public function cambiarEstadoCargaAcademica(Request $request)
    {
        $ids = $request->input('ids');
        $estado = $request->input('estado', 0);

        $response = $estado
            ? $this->service->horarioClase()->activarCargas($ids)
            : $this->service->cargaAcademica()->cambiarEstadoCargaAcademica($ids, $estado);

        return $this->apiResponse($response);
    }

    public function verFranjasHorarias(Request $request)
    {
        $id_esquema = $request->input('id_esquema');
        $id_curso = $request->input('id_curso');
        $id_anio_escolar = $request->input('id_anio_escolar');
        $id_dia_semana = $request->input('id_dia_semana');
        $disponible = $request->boolean('disponible');
        $id_carga_academica = $request->input('id_carga_academica');
        $id_docente = $request->input('id_docente');

        return $this->apiResponse($this->service->franjaHoraria()->verFranjasHorarias($id_esquema, $id_curso, $id_anio_escolar, $id_dia_semana, $disponible, $id_carga_academica, $id_docente));
    }

    public function listarEsquemasHorario(Request $request)
    {
        $id_anio_escolar = $request->input('id_anio_escolar');
        $id_nivel = $request->input('id_nivel');

        return $this->apiResponse($this->service->esquemaHorario()->listarEsquemas($id_anio_escolar, $id_nivel));
    }

    public function crearEsquemaHorario(EsquemaHorarioRequest $request)
    {
        return $this->apiResponse($this->service->esquemaHorario()->crearEsquema($request->validated()));
    }

    public function actualizarEsquemaHorario(EsquemaHorarioRequest $request)
    {
        $body = $request->validated();
        $id = $body['id'];
        unset($body['id']);

        return $this->apiResponse($this->service->esquemaHorario()->actualizarEsquema($id, $body));
    }

    public function eliminarEsquemaHorario(Request $request)
    {
        return $this->apiResponse($this->service->esquemaHorario()->eliminarEsquema($request->input('ids', [])));
    }

    public function verMiMenuHorario(Request $request)
    {
        $id_anio_escolar = $request->input('id_anio_escolar');

        return $this->apiResponse($this->service->docenteHorario()->verMenu($request->user()->id_user, $id_anio_escolar));
    }

    public function verMiHorario(Request $request)
    {
        return $this->apiResponse($this->service->docenteHorario()->misHorarios($request->user()->id_user, $request->boolean('historial')));
    }

    public function reservarMiHorario(MiHorarioRequest $request)
    {
        $body = $request->validated();

        return $this->apiResponse($this->service->docenteHorario()->reservar(
            $request->user()->id_user,
            $body['id_curso'],
            $body['id_asignatura'],
            $body['id_franja_horaria'],
            $body['id_anio_escolar'],
            $body['descripcion'] ?? null,
        ));
    }

    public function actualizarDescripcionMiHorario(MiHorarioRequest $request)
    {
        $body = $request->validated();

        return $this->apiResponse($this->service->docenteHorario()->actualizarDescripcion(
            $request->user()->id_user,
            $body['id'],
            $body['descripcion'] ?? null,
        ));
    }

    public function eliminarMiHorario(MiHorarioRequest $request)
    {
        return $this->apiResponse($this->service->docenteHorario()->eliminar($request->user()->id_user, $request->input('ids', [])));
    }

    /** Descarga el .xlsx del horario propio (mismo docente autenticado que verMiHorario). */
    public function exportarMiHorario(Request $request)
    {
        return $this->responderXlsx($this->service->horarioExcel()->exportarDocente($request->user()->id_user, $this->idsEsquemaExport($request)));
    }

    public function crearFranjaHoraria(FranjaHorariaRequest $request)
    {
        return $this->apiResponse($this->service->franjaHoraria()->añadirFranjaHoraria($request->all()));
    }

    public function crearFranjasHorariasEnLote(FranjaHorariaRequest $request)
    {
        return $this->apiResponse($this->service->franjaHoraria()->añadirFranjasHorariasEnLote($request->all()));
    }

    public function copiarFranjasDia(FranjaHorariaRequest $request)
    {
        $body = $request->validated();
        return $this->apiResponse($this->service->franjaHoraria()->copiarFranjasDeDia(
            $body['id_esquema'],
            $body['id_dia_origen'],
            $body['ids_dias_destino'],
        ));
    }

    public function actualizarTipoFranjaHoraria(FranjaHorariaRequest $request)
    {
        $body = $request->validated();
        return $this->apiResponse($this->service->franjaHoraria()->actualizarFranjaHoraria($body['ids'], $body['id_esquema'] ?? null));
    }

    public function actualizarOrdenFranjasHorarias(FranjaHorariaRequest $request)
    {
        return $this->apiResponse($this->service->franjaHoraria()->actualizarOrdenFranjasHorarias($request->input('franjas')));
    }

    public function actualizarHorarioFranja(FranjaHorariaRequest $request)
    {
        $body = $request->validated();
        return $this->apiResponse($this->service->franjaHoraria()->actualizarHorarioFranja(
            $body['id'],
            $body['hora_inicio'] ?? null,
            $body['hora_fin'] ?? null,
            $body['asignable'] ?? null,
            $body['color'] ?? null,
            $body['etiqueta'] ?? null,
            $body['aplicar_todos_dias'] ?? null,
        ));
    }

    public function eliminarFranjaHoraria(FranjaHorariaRequest $request)
    {
        return $this->apiResponse($this->service->franjaHoraria()->eliminarFranjaHoraria($request->input('ids')));
    }

    public function moverFranjaADia(FranjaHorariaRequest $request)
    {
        $body = $request->validated();
        return $this->apiResponse($this->service->franjaHoraria()->moverFranjaADia($body['id'], $body['id_dia_semana']));
    }

    public function quitarNoAsignableDeOtrosDias(FranjaHorariaRequest $request)
    {
        $body = $request->validated();
        return $this->apiResponse($this->service->franjaHoraria()->quitarNoAsignableDeOtrosDias($body['id']));
    }

    public function verHorario(Request $request)
    {
        $id_docente = $request->input('id_docente');
        $id_curso = $request->input('id_curso');
        $id_asignatura = $request->input('id_asignatura');
        $id_dia_semana = $request->input('id_dia_semana');
        $incluir_no_asignables = $request->boolean('incluir_no_asignables');

        return $this->apiResponse($this->service->horarioClase()->verHorario($id_docente, $id_curso, $id_asignatura, $id_dia_semana, $incluir_no_asignables));
    }

    public function crearHorarioClase(HorarioClaseRequest $request)
    {
        return $this->apiResponse($this->service->horarioClase()->añadirHorarioClase($request->all()));
    }

    public function eliminarHorarios(HorarioClaseRequest $request)
    {
        return $this->apiResponse($this->service->horarioClase()->eliminarHorarios($request->input('ids')));
    }

    /** Descarga el .xlsx del horario de UN docente (admin, desde Configuración académica > Horario). */
    public function exportarHorarioDocente(Request $request)
    {
        return $this->responderXlsx($this->service->horarioExcel()->exportarDocente($request->integer('id_docente'), $this->idsEsquemaExport($request)));
    }

    /** Descarga un único .xlsx con una hoja por docente (los que tengan bloques de horario). */
    public function exportarHorariosTodosLosDocentes(Request $request)
    {
        return $this->responderXlsx($this->service->horarioExcel()->exportarTodosLosDocentes($this->idsEsquemaExport($request)));
    }

    /** id_esquema[] opcional de los endpoints de exportación — null = todos los esquemas. */
    private function idsEsquemaExport(Request $request): ?array
    {
        return $request->has('id_esquema') ? array_map('intval', (array) $request->input('id_esquema')) : null;
    }

    /** Mismo patrón de descarga binaria que BibliotecaController::generarPazYSalvoPdf, para .xlsx en vez de .pdf. */
    private function responderXlsx(array $response)
    {
        if ($response['error']) {
            return $this->apiResponse($response);
        }

        return response($response['data']['contenido'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$response['data']['nombre_archivo'].'"',
        ]);
    }

    public function verAsistenciasClase(Request $request)
    {
        $id_horario_clase = $request->input('id_horario_clase');
        $fecha = $request->input('fecha');
        $fecha_inicio = $request->input('fecha_inicio');
        $fecha_fin = $request->input('fecha_fin');

        // Se filtra en vez de rechazar: el historial pide todo su horario, con recesos y reuniones.
        if (! PermisosPerfil::tiene($request, self::OPCION_GESTION_ACADEMICA)) {
            $id_horario_clase = $this->service->asistenciaClase()->bloquesPropios($request->user()->id_user, (array) $id_horario_clase);
        }

        return $this->apiResponse($this->service->asistenciaClase()->verAsistenciaClase(
            $id_horario_clase,
            $fecha,
            $fecha_inicio,
            $fecha_fin
        ));
    }

    public function verEstudiantesClase(Request $request)
    {
        $id = (int) $request->validate(['id_horario_clase' => ['required', 'integer']])['id_horario_clase'];

        return $this->apiResponse($this->rechazoAsistenciaAjena($request, [$id]) ?? $this->service->asistenciaClase()->estudiantesDeClase($id));
    }

    /** Sin Gestión Académica, un docente solo ve y escribe la asistencia de sus clases. */
    private function rechazoAsistenciaAjena(Request $request, array $idsHorarioClase = [], array $idsSesion = []): ?array
    {
        return PermisosPerfil::tiene($request, self::OPCION_GESTION_ACADEMICA)
            ? null
            : $this->service->asistenciaClase()->rechazoSiEsAjena($request->user()->id_user, $idsHorarioClase, $idsSesion);
    }

    public function crearAsistenciaClase(AsistenciaClaseRequest $request)
    {
        return $this->apiResponse($this->rechazoAsistenciaAjena($request, [$request->input('id_horario_clase')]) ?? $this->service->asistenciaClase()->agregarAsistenciaClase($request->all()));
    }

    public function actualizarAsistenciaClase(AsistenciaClaseRequest $request)
    {
        return $this->apiResponse($this->rechazoAsistenciaAjena($request, idsSesion: [$request->input('id')]) ?? $this->service->asistenciaClase()->actualizarAsistenciaClase($request->all()));
    }

    public function guardarAsistenciaClaseLote(AsistenciaClaseLoteRequest $request)
    {
        $validated = $request->validated();

        return $this->apiResponse($this->rechazoAsistenciaAjena($request, $validated['ids_horario_clase']) ?? $this->service->asistenciaClase()->guardarLote(
            $validated['ids_horario_clase'],
            $validated['fecha'],
            $validated['estado'],
            $validated['observacion'] ?? null,
            $validated['estudiantes'] ?? [],
        ));
    }

    public function verAsistenciasEstudiantes(Request $request)
    {
        // Un docente tiene que decir de qué clase suya: sin ella, las de un estudiante o curso entero no son solo suyas.
        $rechazo = $this->rechazoAsistenciaAjena(
            $request,
            array_filter([$request->input('id_horario_clase')]),
            array_filter([$request->input('id_clase')]),
        );

        return $this->apiResponse($rechazo ?? $this->service->asistenciaEstudiante()->verAsistenciaEstudiantesFiltrada(
            id_estudiante:    $request->input('id_estudiante'),
            id_curso:         $request->input('id_curso'),
            fecha:            $request->input('fecha'),
            id_clase:         $request->input('id_clase'),
            id_horario_clase: $request->input('id_horario_clase'),
        ));
    }

    public function crearAsistenciaEstudiantes(AsistenciaEstudianteRequest $request)
    {
        $validated = $request->validated();

        return $this->apiResponse($this->rechazoAsistenciaAjena($request, idsSesion: [$validated['id_asistencia_clase']]) ?? $this->service->asistenciaEstudiante()->agregarAsistenciaEstudiantes(
            $validated['estudiantes'],
            $validated['id_asistencia_clase'],
        ));
    }

    /**
     * Cursos donde el docente autenticado tiene carga académica — para el filtro de curso
     * del dashboard de Métricas de Asistencia (ver AttendanceMetrics en el frontend), que
     * de otra forma lista TODOS los cursos vía /api/cursos/all.
     */
    public function obtenerMisCursos(Request $request)
    {
        return $this->apiResponse($this->service->cargaAcademica()->obtenerCursosDocente($request->user()->id_user));
    }

    public function verMetricasAsistencia(Request $request)
    {
        // Docente sin acceso completo (opción 99): restringido server-side a sus propios
        // cursos (ver AsistenciaEstudianteService::metricasPorCurso) — no basta con
        // ocultar el selector de curso en el frontend, cualquiera podría pedir otro
        // id_curso directo contra la API.
        $tieneAccesoCompleto = PermisosPerfil::tiene($request, self::OPCION_GESTION_ACADEMICA);
        $idDocenteScope = (!$tieneAccesoCompleto && $request->user()->esTipo(TipoPerfil::DOCENTE))
            ? $request->user()->id_user
            : null;

        return $this->apiResponse($this->service->asistenciaEstudiante()->metricasPorCurso(
            fecha_inicio: $request->input('fecha_inicio'),
            fecha_fin:    $request->input('fecha_fin'),
            id_curso:     $request->input('id_curso'),
            id_docente_scope: $idDocenteScope,
        ));
    }

    public function eliminarAsistenciaEstudiante(Request $request)
    {
        $ids = (array) $request->input('ids', []);
        $idsSesion = AsistenciaEstudiante::whereIn('id', $ids)->pluck('id_asistencia_clase')->all();

        return $this->apiResponse($this->rechazoAsistenciaAjena($request, idsSesion: $idsSesion)
            ?? $this->service->asistenciaEstudiante()->eliminarAsistenciaEstudiante($ids));
    }

    public function obtenerConfiguracionCalendario()
    {
        return $this->apiResponse($this->anioEscolarService->obtenerConfiguracionCalendario());
    }

    public function actualizarConfiguracionCalendario(Request $request)
    {
        $request->validate([
            'tipo_calendario' => 'required|in:A,B',
        ]);

        return $this->apiResponse($this->anioEscolarService->actualizarConfiguracionCalendario($request->input('tipo_calendario')));
    }

    public function crearAnioEscolarManual(Request $request)
    {
        $request->validate([
            'anio_inicio' => 'required|integer|min:2000|max:2100',
        ]);

        return $this->apiResponse($this->anioEscolarService->crearAnioEscolarManual((int) $request->input('anio_inicio')));
    }

    public function actualizarEstadoAnioEscolar(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|exists:anio_escolar,id',
            'activo' => 'required|boolean',
        ]);

        return $this->apiResponse($this->anioEscolarService->actualizarEstadoAnioEscolar(
            (int) $request->input('id'),
            (bool) $request->input('activo'),
        ));
    }
}
