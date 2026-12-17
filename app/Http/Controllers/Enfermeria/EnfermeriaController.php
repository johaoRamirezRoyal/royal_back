<?php

namespace App\Http\Controllers\Enfermeria;

use App\Http\Controllers\Controller;
use App\Http\Requests\Enfermeria\EnfermeriaAtencionRequest;
use App\Http\Requests\Enfermeria\EnfermeriaCategoriaRequest;
use App\Services\Enfermeria\EnfermeriaServices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\Permiso;
use App\Http\Controllers\Concerns\VerificaPermisos;

class EnfermeriaController extends Controller
{
    use VerificaPermisos;

    // Opciones del frontend (ver AGENTS.md del frontend, "Enfermería"): 54 = /enfermeria/categorias,
    // 57 = /enfermeria/atencion-medica + /listado + /historial (comparten permiso),
    // 64 = /enfermeria/metricas. Este controller respalda las tres, así que a diferencia
    // de GestionAcademicaController no alcanza un único chequeo en el constructor — cada
    // grupo de endpoints gatea la opción que le corresponde.
    private const OPCION_CATEGORIAS = Permiso::ENFERMERIA_CATEGORIAS;
    private const OPCION_ATENCIONES = Permiso::ENFERMERIA_ATENCIONES;
    private const OPCION_METRICAS = Permiso::ENFERMERIA_METRICAS;

    protected EnfermeriaServices $enfermeriaServices;

    /** Filas por página entre 1 y 2000 (lo que pide la exportación a Excel por página). */
    private function porPagina(Request $request): int
    {
        return min(max((int) $request->input('per-page', 15), 1), 2000);
    }

    /** Tope de los rankings de Métricas. */
    private function limite(Request $request): int
    {
        return min(max((int) $request->input('limite', 10), 1), 100);
    }

    public function __construct(
        EnfermeriaServices $enfermeriaServices,
    ) {
        $this->enfermeriaServices = $enfermeriaServices;
    }

    /*
    -------------------------------------------------
    |
    |             CATEGORÍAS
    |
    -------------------------------------------------
    */

    /**
     * GET /api/enfermeria/categorias
     */
    public function obtenerCategorias(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->obtenerCategorias(
            $request->input('search'),
            $this->porPagina($request)
        );

        return $this->paginatedResponse($response);
    }

    /**
     * GET /api/enfermeria/categorias/select
     * Compartido con Atención médica (dropdown de categoría al registrar una atención).
     */
    public function selectCategorias(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS, self::OPCION_ATENCIONES)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->selectCategorias();

        return $this->apiResponse($response);
    }

    /**
     * GET /api/enfermeria/categorias/verificar-nombre?nombre=...&id=...
     */
    public function verificarNombre(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->nombreExiste(
            $request->input('nombre'),
            $request->input('id')
        );

        return $this->apiResponse($response);
    }

    /**
     * POST /api/enfermeria/categorias
     */
    public function crearCategoria(EnfermeriaCategoriaRequest $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->crearCategoria($request->validated() + ['id_log' => $request->user()->id_user]);

        return $this->apiResponse($response);
    }

    /**
     * PUT /api/enfermeria/categorias/{id}
     */
    public function actualizarCategoria(EnfermeriaCategoriaRequest $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->actualizarCategoria($request->validated(), $id);

        return $this->apiResponse($response);
    }

    /**
     * PUT /api/enfermeria/categorias/estado-masivo
     */
    public function cambiarEstadoMasivo(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS)) {
            return $rechazo;
        }

        $datos = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'estado' => 'required|integer|in:0,1',
        ]);

        $response = $this->enfermeriaServices->cambiarEstadoMasivo($datos['ids'], (int) $datos['estado']);

        return $this->apiResponse($response);
    }

    /**
     * DELETE /api/enfermeria/categorias/{id}
     */
    public function eliminarCategoria(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_CATEGORIAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->eliminarCategoria($id);

        return $this->apiResponse($response);
    }

    /*
    -------------------------------------------------
    |
    |             ATENCIONES
    |
    -------------------------------------------------
    */

    /**
     * GET /api/enfermeria/atenciones
     */
    public function obtenerAtenciones(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ATENCIONES)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->obtenerAtenciones(
            $request->input('s') ?? $request->input('search'),
            $request->input('id_estudiante'),
            $request->input('id_categoria'),
            $request->input('fecha_desde'),
            $request->input('fecha_hasta'),
            $this->porPagina($request),
            $request->input('sort'),
            $request->input('dir', 'desc'),
            $request->boolean('ultima_por_estudiante')
        );

        return $this->paginatedResponse($response);
    }

    /**
     * GET /api/enfermeria/atenciones/{id}
     */
    public function obtenerAtencionPorId(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ATENCIONES)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->obtenerAtencionPorId($id);

        return $this->apiResponse($response);
    }

    /**
     * POST /api/enfermeria/atenciones
     */
    public function crearAtencion(EnfermeriaAtencionRequest $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ATENCIONES)) {
            return $rechazo;
        }

        // id_log = quien registra (se muestra como "Registrado por"); sale de la sesión, no del cliente.
        $response = $this->enfermeriaServices->crearAtencion($request->validated() + ['id_log' => $request->user()->id_user]);

        return $this->apiResponse($response);
    }

    /**
     * POST /api/enfermeria/atenciones/{id}/reenviar-correo
     */
    public function reenviarCorreo(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ATENCIONES)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->reenviarCorreo($id);

        return $this->apiResponse($response);
    }

    /**
     * DELETE /api/enfermeria/atenciones/{id}
     */
    public function eliminarAtencion(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_ATENCIONES)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->eliminarAtencion($id);

        return $this->apiResponse($response);
    }

    /*
    -------------------------------------------------
    |
    |             ESTADÍSTICAS (Métricas)
    |
    -------------------------------------------------
    */

    /**
     * GET /api/enfermeria/estadisticas/cursos
     */
    public function cursosConMasAtenciones(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_METRICAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->cursosConMasAtenciones(
            $request->input('fecha_desde'),
            $request->input('fecha_hasta'),
            $this->limite($request)
        );

        return $this->apiResponse($response);
    }

    /**
     * GET /api/enfermeria/estadisticas/estudiantes
     */
    public function estudiantesConMasAtenciones(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_METRICAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->estudiantesConMasAtenciones(
            $request->input('fecha_desde'),
            $request->input('fecha_hasta'),
            $this->limite($request)
        );

        return $this->apiResponse($response);
    }

    /**
     * GET /api/enfermeria/estadisticas/categorias
     */
    public function categoriasMasRegistradas(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_METRICAS)) {
            return $rechazo;
        }

        $response = $this->enfermeriaServices->categoriasMasRegistradas(
            $request->input('fecha_desde'),
            $request->input('fecha_hasta'),
            $this->limite($request)
        );

        return $this->apiResponse($response);
    }
}
