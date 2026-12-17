<?php

namespace App\Http\Controllers\Evaluaciones;

use App\Http\Controllers\Controller;
use App\Services\evaluaciones\EvaluacionesServices;
use App\Services\AnioEscolar\PeriodoServices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Support\Permiso;
use App\Http\Controllers\Concerns\VerificaPermisos;

class EvaluacionesController extends Controller
{
    use VerificaPermisos;

    // 101/102/103 colisionaban en producción con opciones de Gestión Académica (Llegadas
    // Tarde/Asistencia Docentes/Métricas de Asistencia Académica) — ver migración
    // 2026_09_14_150000_seed_opciones_evaluaciones, que creó los IDs reales de Evaluaciones.
    private const OPCION_VER = Permiso::EVALUACIONES_RESULTADOS;
    private const OPCION_ADMIN = Permiso::EVALUACIONES_ADMIN;
    private const OPCION_RESPONDER = Permiso::EVALUACIONES_REALIZAR;

    public function __construct(
        private EvaluacionesServices $evaluacionesServices,
        private PeriodoServices $periodoServices,
    ) {}

    // ─── Catálogo de servicios ──────────────────────────────────

    public function listarServicios(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN, self::OPCION_RESPONDER)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->listarServicios());
    }

    public function crearServicio(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'nombre' => 'required|string|max:150',
            'descripcion' => 'nullable|string',
            'activo' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->crearServicio($validator->validated()));
    }

    public function actualizarServicio(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'nombre' => 'sometimes|string|max:150',
            'descripcion' => 'nullable|string',
            'activo' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->actualizarServicio($id, $validator->validated()));
    }

    public function eliminarServicio(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->eliminarServicio($id));
    }

    // ─── Tipos de pregunta ─────────────────────────────────────

    public function listarTiposPregunta(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->listarTiposPregunta());
    }

    public function crearTipoPregunta(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'nombre' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->crearTipoPregunta(trim($request->input('nombre'))));
    }

    public function crearOpcionTipoPregunta(Request $request, int $idTipo): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'texto' => 'required|string|max:255',
            'valor' => 'sometimes|numeric',
            'orden' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->crearOpcionTipoPregunta($idTipo, $validator->validated()));
    }

    public function actualizarOpcionTipoPregunta(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'texto' => 'sometimes|string|max:255',
            'valor' => 'sometimes|numeric',
            'orden' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->actualizarOpcionTipoPregunta($id, $validator->validated()));
    }

    public function eliminarOpcionTipoPregunta(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->eliminarOpcionTipoPregunta($id));
    }

    // ─── Evaluaciones ──────────────────────────────────────────

    public function listar(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->paginatedResponse(
            $this->evaluacionesServices->listar($request->only([
                'id_servicio', 'activo', 's', 'per-page', 'con_respuestas',
            ]), $request->user())
        );
    }

    // Catálogo de solo lectura (numero/fechas de periodo, año escolar) — sin gate: lo usan
    // tanto las pantallas administrativas como el autoservicio "Mis resultados" para armar
    // sus filtros de periodo/año escolar (mismo criterio que misResultados más abajo). La
    // lógica vive en PeriodoServices (App\Services\AnioEscolar) porque `periodos` es un
    // catálogo del dominio año académico, no algo propio de Evaluaciones — este endpoint
    // solo expone ese servicio bajo la ruta que ya consume el frontend del módulo.
    public function listarPeriodos(Request $request): JsonResponse
    {
        return $this->apiResponse($this->periodoServices->listar($request->only(['activo'])));
    }

    public function obtenerPorId(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN, self::OPCION_RESPONDER)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->obtenerPorId($id));
    }

    public function crear(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'titulo' => 'required|string|max:255',
            'descripcion' => 'nullable|string',
            'id_servicio' => 'required|integer|exists:evaluaciones_servicios,id',
            'activo' => 'sometimes|integer',
            'es_satisfaccion' => 'sometimes|boolean',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date|after_or_equal:fecha_inicio',
            'niveles' => 'sometimes|array',
            'niveles.*' => 'integer|exists:nivel,id',
            'perfiles' => 'sometimes|array',
            'perfiles.*' => 'integer|exists:perfiles,id_perfil',
            'secciones' => 'sometimes|array',
            'secciones.*.titulo' => 'required_with:secciones|string|max:255',
            'secciones.*.descripcion' => 'nullable|string',
            'secciones.*.porcentaje' => 'required_with:secciones|numeric|min:0|max:100',
            'secciones.*.permite_no_aplica' => 'sometimes|integer',
            'secciones.*.orden' => 'nullable|integer',
            'secciones.*.preguntas' => 'sometimes|array',
            'secciones.*.preguntas.*.id_tipo_pregunta' => 'required_with:secciones.*.preguntas|integer|exists:evaluaciones_tipos_pregunta,id',
            'secciones.*.preguntas.*.texto' => 'required_with:secciones.*.preguntas|string|max:500',
            'secciones.*.preguntas.*.obligatoria' => 'sometimes|integer',
            'secciones.*.preguntas.*.permite_comentario' => 'sometimes|integer',
            'secciones.*.preguntas.*.permite_no_aplica' => 'sometimes|integer',
            'secciones.*.preguntas.*.opciones' => 'sometimes|array',
            'secciones.*.preguntas.*.opciones.*.texto' => 'required_with:secciones.*.preguntas.*.opciones|string|max:255',
            'secciones.*.preguntas.*.opciones.*.valor' => 'required_with:secciones.*.preguntas.*.opciones|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        $datos = $validator->validated();
        $datos['id_user'] = $request->user()->id_user;

        return $this->apiResponse($this->evaluacionesServices->crear($datos));
    }

    public function actualizar(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'titulo' => 'sometimes|string|max:255',
            'descripcion' => 'nullable|string',
            'id_servicio' => 'sometimes|integer|exists:evaluaciones_servicios,id',
            'activo' => 'sometimes|integer',
            'es_satisfaccion' => 'sometimes|boolean',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date|after_or_equal:fecha_inicio',
            'niveles' => 'sometimes|array',
            'niveles.*' => 'integer|exists:nivel,id',
            'perfiles' => 'sometimes|array',
            'perfiles.*' => 'integer|exists:perfiles,id_perfil',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->actualizar($id, $validator->validated()));
    }

    public function eliminar(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->eliminar($id));
    }

    public function toggleActivo(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->toggleActivo($id));
    }

    public function duplicar(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->duplicar($id, $request->user()->id_user));
    }

    public function obtenerEvaluables(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN, self::OPCION_RESPONDER)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->obtenerEvaluables($id, $request->user()));
    }

    /** Info básica + foto de un usuario evaluable/evaluado, para el encabezado de Realizar/Resultados. */
    public function obtenerUsuarioEvaluado(Request $request, int $idUsuario): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN, self::OPCION_RESPONDER, self::OPCION_VER)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->obtenerUsuarioEvaluado($idUsuario));
    }

    public function misEvaluaciones(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_RESPONDER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->listarDisponiblesParaCoordinador($request->user()));
    }

    // Autoservicio, sin sinAcceso() — mismo criterio que misResultados más abajo: cualquier
    // usuario cuyo perfil+nivel califiquen para una evaluación de satisfacción puede verla
    // y autoresponderla, sin necesidad de los permisos 101/102/103.
    public function misEncuestasSatisfaccion(Request $request): JsonResponse
    {
        return $this->apiResponse($this->evaluacionesServices->misEncuestasSatisfaccion($request->user()));
    }

    // Lógica en PeriodoServices (App\Services\AnioEscolar) — mismo motivo que listarPeriodos
    // más arriba: "cuál es el periodo vigente" es un concepto de año académico, no propio
    // de Evaluaciones, aunque este módulo sea uno de sus consumidores.
    public function periodoActivo(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN, self::OPCION_RESPONDER)) {
            return $rechazo;
        }

        return $this->apiResponse($this->periodoServices->periodoActivo());
    }

    // ─── Secciones ─────────────────────────────────────────────

    public function crearSeccion(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'titulo' => 'required|string|max:255',
            'descripcion' => 'nullable|string',
            'porcentaje' => 'required|numeric|min:0|max:100',
            'permite_no_aplica' => 'sometimes|integer',
            'orden' => 'nullable|integer',
            'activo' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->crearSeccion($idEvaluacion, $validator->validated()));
    }

    public function actualizarSeccion(Request $request, int $idSeccion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'titulo' => 'sometimes|string|max:255',
            'descripcion' => 'nullable|string',
            'porcentaje' => 'sometimes|numeric|min:0|max:100',
            'permite_no_aplica' => 'sometimes|integer',
            'orden' => 'nullable|integer',
            'activo' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->actualizarSeccion($idSeccion, $validator->validated()));
    }

    public function eliminarSeccion(Request $request, int $idSeccion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->eliminarSeccion($idSeccion));
    }

    // ─── Preguntas ─────────────────────────────────────────────

    public function crearPregunta(Request $request, int $idSeccion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'id_tipo_pregunta' => 'required|integer|exists:evaluaciones_tipos_pregunta,id',
            'texto' => 'required|string|max:500',
            'obligatoria' => 'sometimes|integer',
            'permite_comentario' => 'sometimes|integer',
            'permite_no_aplica' => 'sometimes|integer',
            'orden' => 'nullable|integer',
            'opciones' => 'sometimes|array',
            'opciones.*.texto' => 'required_with:opciones|string|max:255',
            'opciones.*.valor' => 'required_with:opciones|numeric',
            'opciones.*.orden' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->crearPregunta($idSeccion, $validator->validated()));
    }

    public function actualizarPregunta(Request $request, int $idPregunta): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'id_tipo_pregunta' => 'sometimes|integer|exists:evaluaciones_tipos_pregunta,id',
            'texto' => 'sometimes|string|max:500',
            'obligatoria' => 'sometimes|integer',
            'permite_comentario' => 'sometimes|integer',
            'permite_no_aplica' => 'sometimes|integer',
            'orden' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->actualizarPregunta($idPregunta, $validator->validated()));
    }

    public function eliminarPregunta(Request $request, int $idPregunta): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->eliminarPregunta($idPregunta));
    }

    public function reordenarPreguntas(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'secciones' => 'required|array|min:1',
            'secciones.*.id' => 'required|integer|distinct',
            'secciones.*.preguntas' => 'required|array|min:1',
            'secciones.*.preguntas.*' => 'integer|distinct',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->reordenarPreguntas($idEvaluacion, $request->input('secciones')));
    }

    // ─── Opciones ──────────────────────────────────────────────

    public function crearOpcion(Request $request, int $idPregunta): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'texto' => 'required|string|max:255',
            'valor' => 'required|numeric',
            'orden' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->crearOpcion($idPregunta, $validator->validated()));
    }

    public function actualizarOpcion(Request $request, int $idOpcion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'texto' => 'sometimes|string|max:255',
            'valor' => 'sometimes|numeric',
            'orden' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse($this->evaluacionesServices->actualizarOpcion($idOpcion, $validator->validated()));
    }

    public function eliminarOpcion(Request $request, int $idOpcion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->eliminarOpcion($idOpcion));
    }

    // ─── Respuestas ────────────────────────────────────────────

    public function enviarRespuesta(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_RESPONDER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'anonima' => 'sometimes|integer',
            'id_evaluado' => 'nullable|integer|exists:usuarios,id_user',
            'id_nivel' => 'nullable|integer|exists:nivel,id',
            'id_periodo' => 'required|integer|exists:periodos,id',
            'id_anio_escolar' => 'nullable|integer|exists:anio_escolar,id',
            'respuestas' => 'required|array|min:1',
            'respuestas.*.id_pregunta' => 'required|integer|exists:evaluaciones_preguntas,id',
            'respuestas.*.id_opcion' => 'nullable|integer|exists:evaluaciones_opciones_pregunta,id',
            'respuestas.*.valor_texto' => 'nullable|string',
            'respuestas.*.comentario' => 'nullable|string',
            'respuestas.*.no_aplica' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse(
            $this->evaluacionesServices->enviarRespuesta(
                $idEvaluacion,
                $request->user(),
                $validator->validated()
            )
        );
    }

    public function guardarBorrador(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_RESPONDER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'anonima' => 'sometimes|integer',
            'id_evaluado' => 'nullable|integer|exists:usuarios,id_user',
            'id_nivel' => 'nullable|integer|exists:nivel,id',
            'id_periodo' => 'required|integer|exists:periodos,id',
            'id_anio_escolar' => 'nullable|integer|exists:anio_escolar,id',
            'id_seccion' => 'required|integer|exists:evaluaciones_secciones,id',
            'respuestas' => 'required|array|min:1',
            'respuestas.*.id_pregunta' => 'required|integer|exists:evaluaciones_preguntas,id',
            'respuestas.*.id_opcion' => 'nullable|integer|exists:evaluaciones_opciones_pregunta,id',
            'respuestas.*.valor_texto' => 'nullable|string',
            'respuestas.*.comentario' => 'nullable|string',
            'respuestas.*.no_aplica' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse(
            $this->evaluacionesServices->guardarBorradorSeccion($idEvaluacion, $request->user(), $validator->validated())
        );
    }

    public function obtenerBorrador(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_RESPONDER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $idPeriodo = (int) $request->query('id_periodo');
        if (!$idPeriodo) {
            return response()->json(['error' => true, 'message' => 'id_periodo es requerido'], 422);
        }
        $idEvaluado = $request->query('id_evaluado') !== null ? (int) $request->query('id_evaluado') : null;

        return $this->apiResponse(
            $this->evaluacionesServices->obtenerBorrador($idEvaluacion, $request->user(), $idEvaluado, $idPeriodo)
        );
    }

    public function actualizarRespuesta(Request $request, int $idRespuesta): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_RESPONDER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        $validator = Validator::make($request->all(), [
            'respuestas' => 'required|array|min:1',
            'respuestas.*.id_pregunta' => 'required|integer|exists:evaluaciones_preguntas,id',
            'respuestas.*.id_opcion' => 'nullable|integer|exists:evaluaciones_opciones_pregunta,id',
            'respuestas.*.valor_texto' => 'nullable|string',
            'respuestas.*.comentario' => 'nullable|string',
            'respuestas.*.no_aplica' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => true, 'message' => $validator->errors()->first()], 422);
        }

        return $this->apiResponse(
            $this->evaluacionesServices->actualizarRespuesta($idRespuesta, $request->user(), $validator->validated())
        );
    }

    public function reenviarCorreo(Request $request, int $idRespuesta): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_RESPONDER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->reenviarCorreo($idRespuesta, $request->user()));
    }

    // Sin gate por opción a nivel de controller: el propio evaluado (usuario común, sin
    // 101/102/103) también debe poder ver el PDF de su propia evaluación — el acceso real
    // se resuelve en EvaluacionesServices::puedeVerRespuesta (admin pleno, coordinador de su
    // mismo nivel, o el evaluado consultando su propio resultado).
    public function descargarPdf(Request $request, int $idRespuesta)
    {
        $resultado = $this->evaluacionesServices->generarPdf($idRespuesta, $request->user());

        if ($resultado['error']) {
            return response()->json(['error' => true, 'message' => $resultado['message']], $resultado['status'] ?? 422);
        }

        return response($resultado['data']['contenido'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $resultado['data']['nombre'] . '"',
        ]);
    }

    public function listarRespuestas(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN, self::OPCION_RESPONDER)) {
            return $rechazo;
        }

        return $this->paginatedResponse(
            $this->evaluacionesServices->listarRespuestas($idEvaluacion, $request->only([
                'anonima', 'per-page', 's', 'id_periodo', 'id_anio_escolar', 'perfil', 'id_nivel',
            ]), $request->user())
        );
    }

    // Autoservicio: evaluaciones que el usuario autenticado recibió (es el evaluado). Sin
    // gate por opción — cualquier usuario puede ver sus propios resultados (mismo criterio
    // que otras rutas self-scoped del sistema, ver frontend AGENTS.md).
    public function misResultados(Request $request): JsonResponse
    {
        return $this->apiResponse(
            $this->evaluacionesServices->misResultados($request->user(), $request->only(['id_periodo', 'id_anio_escolar']))
        );
    }

    // Mismo criterio que descargarPdf: sin gate por opción, el evaluado también puede
    // consultar su propia respuesta — ver EvaluacionesServices::puedeVerRespuesta.
    public function obtenerRespuesta(Request $request, int $idRespuesta): JsonResponse
    {
        return $this->apiResponse($this->evaluacionesServices->obtenerRespuesta($idRespuesta, $request->user()));
    }

    // ─── Resultados ────────────────────────────────────────────

    public function calcularResultados(Request $request, int $idEvaluacion): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_VER, self::OPCION_ADMIN)) {
            return $rechazo;
        }

        return $this->apiResponse($this->evaluacionesServices->calcularResultados($idEvaluacion));
    }
}
