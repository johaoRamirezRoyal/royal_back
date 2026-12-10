<?php

namespace App\Http\Controllers\Carnets;

use App\Http\Controllers\Concerns\VerificaPermisos;
use App\Http\Controllers\Controller;
use App\Services\Carnets\CarnetService;
use App\Services\Cursos\CursosServices;
use App\Services\GestionAcademica\NotasService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Solicitudes de carnet. Pedir (opción 147): el propio carnet, o el de un estudiante del curso
 * que dirige. Reportar (opción 230): el de cualquier estudiante. Ver y responder (opción 144):
 * quien administra Carnets.
 */
class CarnetSolicitudController extends Controller
{
    use VerificaPermisos;

    public function __construct(
        private CarnetService $carnets,
        private CursosServices $cursos,
    ) {}

    /** POST /api/carnets/solicitudes { tipo, observacion?, id_user? } — sin id_user, la propia. */
    public function store(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::CARNETS_SOLICITAR, Permiso::CARNETS_REPORTAR)) {
            return $rechazo;
        }

        $data = $request->validate([
            'tipo' => ['required', Rule::in(CarnetService::TIPOS_SOLICITUD)],
            // Con "Otro" el tipo no dice nada: hay que describir el motivo.
            'observacion' => ['nullable', 'required_if:tipo,OTRO', 'string', 'max:255'],
            'id_user' => ['nullable', 'integer'],
        ], [
            'tipo.required' => 'Elige el tipo de solicitud',
            'tipo.in' => 'El tipo de solicitud no es válido',
            'observacion.required_if' => 'Con el tipo «Otro», describe el motivo de la solicitud',
        ]);

        $yo = $request->user()->id_user;
        $para = (int) ($data['id_user'] ?? $yo);

        if ($para === $yo) {
            // El propio: solo con la 147 (la 230 es para estudiantes).
            if ($rechazo = $this->sinAcceso($request, Permiso::CARNETS_SOLICITAR)) {
                return $rechazo;
            }
        } elseif (PermisosPerfil::tiene($request, Permiso::CARNETS_REPORTAR)) {
            // Reportar carnets (230): cualquier estudiante activo.
            if (! $this->carnets->esEstudiante($para)) {
                return $this->error('Solo se reportan carnets de estudiantes activos', 422);
            }
        } elseif (! PermisosPerfil::tiene($request, Permiso::CARNETS_SOLICITAR) || ! $this->cursos->estudiantesDeMiCurso($yo, [$para])) {
            // Director de grupo (147): solo un estudiante de su curso.
            return $this->error('Solo puedes pedir tu carnet o el de un estudiante del curso que diriges', 403);
        }

        $resultado = $this->carnets->solicitar($para, $data['tipo'], $data['observacion'] ?? null, $yo);
        // Si quien reporta también cobra esa reposición, el front le ofrece confirmar el pago enseguida.
        if (! $resultado['error']) {
            $resultado['data']['puede_confirmar_pago'] = $this->puedeConfirmarPago($request, $resultado['data']['id']);
        }

        return $this->apiResponse($resultado);
    }

    /** GET /api/carnets/solicitudes/mias — seguimiento de las solicitudes del carnet propio. */
    public function mias(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::CARNETS_SOLICITAR)) {
            return $rechazo;
        }

        return $this->apiResponse($this->carnets->seguimiento([$request->user()->id_user]));
    }

    /** GET /api/carnets/solicitudes/mi-curso — seguimiento de las de los estudiantes del curso que dirige. */
    public function miCurso(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::CARNETS_SOLICITAR)) {
            return $rechazo;
        }

        $estudiantes = $this->cursos->estudiantesDeMiCurso($request->user()->id_user, null);

        return $this->apiResponse($estudiantes ? $this->carnets->seguimiento($estudiantes) : ['error' => false, 'message' => 'No diriges ningún curso', 'data' => []]);
    }

    /**
     * GET /api/carnets/reportar?cursos[]=&s=&page=&per-page= (230): estudiantes activos con su
     * carnet y la solicitud pendiente, para elegir a quién reportar.
     */
    public function estudiantes(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'cursos' => 'nullable|array',
            'cursos.*' => 'integer',
            's' => 'nullable|string|max:100',
            'sort' => 'nullable|string',
            'dir' => 'nullable|string',
        ]);
        $filtros['tipo'] = 'estudiantes';
        $filtros['per_page'] = min((int) $request->input('per-page', 10), 100);

        return $this->paginatedResponse($this->carnets->listar($filtros));
    }

    /** GET /api/carnets/solicitudes/reportadas (230): seguimiento de las que pidió el usuario en sesión. */
    public function reportadas(Request $request): JsonResponse
    {
        return $this->apiResponse($this->carnets->seguimiento(null, 50, $request->user()->id_user));
    }

    /** GET /api/carnets/pagos?desde=AAAA-MM-DD&hasta=AAAA-MM-DD (144): pagos y exenciones del rango, para la relación en PDF. */
    public function pagos(Request $request): JsonResponse
    {
        $data = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ], [
            'desde.required' => 'Elige desde qué fecha',
            'hasta.required' => 'Elige hasta qué fecha',
            'hasta.after_or_equal' => 'La fecha final no puede ser anterior a la inicial',
        ]);

        return $this->apiResponse($this->carnets->pagosRegistrados($data['desde'], $data['hasta']));
    }

    /** GET /api/carnets/valor-reposicion (144, 147 o 230): el valor estándar; null si aún no se definió. */
    public function valor(): JsonResponse
    {
        return $this->apiResponse(['error' => false, 'message' => 'Valor de la reposición', 'data' => ['valor' => $this->carnets->valorReposicion()]]);
    }

    /** PUT /api/carnets/valor-reposicion { valor } (144). */
    public function cambiarValor(Request $request): JsonResponse
    {
        // Mínimo 1: una reposición que no se cobra se exenta (con motivo), no se deja en $0.
        $data = $request->validate(['valor' => ['required', 'integer', 'min:1', 'max:10000000']], [
            'valor.required' => 'Escribe el valor de la reposición',
            'valor.integer' => 'El valor debe ser un número entero, sin puntos ni signos',
            'valor.min' => 'El valor debe ser mayor que cero. Para no cobrar una reposición, exéntala.',
        ]);

        return $this->apiResponse($this->carnets->cambiarValorReposicion((int) $data['valor']));
    }

    /**
     * Niveles en que el usuario confirma pagos: null = todos (232); con solo la 231, los de su
     * usuario (id_nivel / id_nivel_2, como en Notas).
     */
    private function nivelesDePago(Request $request): ?array
    {
        return PermisosPerfil::tiene($request, Permiso::CARNETS_PAGOS_TODOS)
            ? null
            : app(NotasService::class)->nivelesDeUsuario($request->user()->id_user);
    }

    /** ¿El usuario confirma el pago de esa solicitud? 232, o 231 si el estudiante es de su nivel. */
    private function puedeConfirmarPago(Request $request, int $idSolicitud): bool
    {
        if (! PermisosPerfil::tiene($request, Permiso::CARNETS_PAGOS_NIVEL, Permiso::CARNETS_PAGOS_TODOS)) {
            return false;
        }
        $niveles = $this->nivelesDePago($request);

        return $niveles === null || in_array($this->carnets->nivelDeSolicitud($idSolicitud), $niveles, true);
    }

    /** GET /api/carnets/solicitudes/por-pagar (231 o 232): reposiciones pendientes de pago de sus niveles. */
    public function porPagar(Request $request): JsonResponse
    {
        $niveles = $this->nivelesDePago($request);
        // Con la 231 y sin nivel académico (p. ej. nivel "Administrativo"), la lista saldría vacía y
        // parecería que no hay nada por cobrar: se dice por qué.
        if ($niveles === []) {
            return $this->error('Tu usuario no tiene un nivel académico asignado (Preescolar, Primaria o Secundaria). Pide que te lo asignen para ver las reposiciones de tu nivel.', 422);
        }

        return $this->apiResponse($this->carnets->porPagar($niveles));
    }

    /** PUT /api/carnets/solicitudes/{id}/pago { pago: PAGADO|EXENTO, recibo?, motivo? } (231 o 232, quien recibe el pago). */
    public function pago(Request $request, int $id): JsonResponse
    {
        if (! $this->puedeConfirmarPago($request, $id)) {
            return $this->error('Esa reposición es de un estudiante de otro nivel', 403);
        }

        $data = $request->validate([
            'pago' => ['required', Rule::in(['PAGADO', 'EXENTO'])],
            'recibo' => ['nullable', 'required_if:pago,PAGADO', 'string', 'max:60'],
            'motivo' => ['nullable', 'required_if:pago,EXENTO', 'string', 'max:255'],
        ], [
            'recibo.required_if' => 'Escribe el número del recibo de pago',
            'motivo.required_if' => 'Escribe por qué esta reposición no se cobra',
        ]);

        return $this->apiResponse($this->carnets->registrarPago($id, $data['pago'], $data['recibo'] ?? null, $data['motivo'] ?? null, $request->user()->id_user));
    }

    /** GET /api/carnets/solicitudes?estado=PENDIENTE|ATENDIDA|RECHAZADA&page=&per-page= (144). */
    public function index(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::CARNETS)) {
            return $rechazo;
        }

        $estado = in_array($request->input('estado'), ['PENDIENTE', 'ATENDIDA', 'RECHAZADA'], true) ? $request->input('estado') : null;

        return $this->paginatedResponse($this->carnets->solicitudes($estado, (int) $request->input('per-page', 20)));
    }

    /** PUT /api/carnets/solicitudes/{id} { estado: ATENDIDA|RECHAZADA, respuesta? } (144). */
    public function responder(Request $request, int $id): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::CARNETS)) {
            return $rechazo;
        }

        $data = $request->validate([
            'estado' => ['required', Rule::in(['ATENDIDA', 'RECHAZADA'])],
            'respuesta' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->apiResponse($this->carnets->responderSolicitud($id, $data['estado'], $data['respuesta'] ?? null, $request->user()->id_user));
    }
}
