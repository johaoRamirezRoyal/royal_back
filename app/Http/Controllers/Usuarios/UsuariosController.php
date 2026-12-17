<?php

namespace App\Http\Controllers\Usuarios;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Concerns\VerificaPermisos;
use App\Http\Controllers\Controller;
use App\Http\Requests\Usuarios\ActualizarUsuarioRequest;
use App\Http\Requests\Usuarios\RegistrarUsuarioRequest;
use App\Http\Resources\Usuarios\UsuarioInscripcionResource;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\Niveles\NivelesServices;
use App\Services\Perfiles\PerfilesServices;
use App\Services\Usuarios\PermisosPerfil;
use App\Services\Usuarios\UsuariosServices;
use App\Support\Permiso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class UsuariosController extends Controller
{
    use VerificaPermisos;

    // Opción "/users" (2) en el frontend: gatea crear/editar usuarios y cambiar su
    // estado. Sin este chequeo, cualquier autenticado podía crear un usuario con
    // cualquier perfil (incluido Super Admin) o desactivar cuentas ajenas con un POST/PUT
    // directo, sin tener la opción otorgada.
    private const OPCION_USUARIOS = Permiso::USUARIOS;

    protected $service_usuarios;

    protected $service_perfiles;

    protected $service_niveles;

    public function __construct(UsuariosServices $usuariosServices, PerfilesServices $perfilesServices, NivelesServices $nivelesServices)
    {
        $this->service_usuarios = $usuariosServices;
        $this->service_perfiles = $perfilesServices;
        $this->service_niveles = $nivelesServices;
    }

    /**
     * 403 si quien no es Super Admin intenta asignar ese perfil o modificar una cuenta que lo tiene:
     * cambiarle el correo o la contraseña equivale a entrar con ella.
     */
    private function soloSuperAdmin(Request $request, array $idsUsuarios = []): ?JsonResponse
    {
        if ($this->esSuperAdmin($request)) {
            return null;
        }

        $toca = (int) $request->input('perfil') === Permiso::PERFIL_SUPER_ADMIN
            || Usuario::whereIn('id_user', $idsUsuarios)->where('perfil', Permiso::PERFIL_SUPER_ADMIN)->exists();

        return $toca ? $this->error('Solo un Super Admin puede asignar ese perfil o modificar a otro Super Admin', 403) : null;
    }

    private function esSuperAdmin(Request $request): bool
    {
        return (int) $request->user()->perfil === Permiso::PERFIL_SUPER_ADMIN;
    }

    // GET /usuarios/all/activos — select de responsable al agregar una compra al inventario
    public function mostrarTodosUsuariosActivos(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::COMPRAS_GESTION, Permiso::COMPRAS_VENTAS)) {
            return $rechazo;
        }

        return response()->json(
            $this->service_usuarios->mostrarTodosUsuariosActivos(),
            200
        );
    }

    // GET /usuariosPaginados
    public function mostrarTodosUsuariosActivoPaginado(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS)) {
            return $rechazo;
        }

        $per_page = $request->input('per-page', 10);
        $response = $this->service_usuarios->mostrarTodosUsuariosActivoPaginado($per_page);

        if ($response['error']) {
            return $this->error($response['message']);
        }

        return $this->paginatedResponse($response);
    }

    public function mostrarTodosUsuariosPaginado(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS, Permiso::BIBLIOTECA)) {
            return $rechazo;
        }

        $per_page = $request->input('per-page', 10);
        $response = $this->service_usuarios->mostrarTodosUsuariosPaginado($per_page, auth()->id());

        if ($response['error']) {
            return $this->error($response['message']);
        }

        return $this->paginatedResponse($response);
    }

    public function mostrarUsuariosPaginados(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, ...Permiso::LISTAR_USUARIOS)) {
            return $rechazo;
        }

        $per_page = $request->input('per-page', 10);
        $perfil_filtro = $request->input('perfiles');

        // ?tipos[]=ESTUDIANTE: por tipo de perfil (perfiles.tipo), que no cambia de un colegio
        // a otro. Con perfiles[] y tipos[] a la vez, solo los perfiles que cumplen ambos.
        $tipos = array_filter(array_map(fn ($t) => TipoPerfil::tryFrom((string) $t), (array) $request->input('tipos', [])));
        if ($tipos) {
            $idsTipo = Perfil::idsDeTipo(...$tipos);
            $perfil_filtro = $perfil_filtro ? array_values(array_intersect(array_map('intval', (array) $perfil_filtro), $idsTipo)) : $idsTipo;
            // Ningún perfil de ese tipo: un filtro imposible, no "sin filtro" (hay usuarios
            // legacy con perfil 0, por eso -1).
            $perfil_filtro = $perfil_filtro ?: [-1];
        }
        $nivel_filtro = $request->input('niveles');
        $curso_filtro = $request->input('cursos');
        $busqueda = $request->input('s', $request->input('busqueda'));
        $estado = $request->input('estado');
        $sort = $request->input('sort', 'nombre');
        $dir = $request->input('dir', 'asc');

        $response = $this->service_usuarios->mostrarUsuariosPaginados(
            (int) $per_page,
            $perfil_filtro,
            $nivel_filtro,
            $busqueda,
            $estado,
            $sort,
            $dir,
            $curso_filtro,
            auth()->id(),
            // Teléfonos y correos de los acudientes: solo para la ficha de Enfermería.
            conAcudientes: PermisosPerfil::tiene($request, Permiso::ENFERMERIA_ATENCIONES),
        );

        if ($response['error']) {
            return $this->error($response['message']);
        }

        return $this->paginatedResponse($response);
    }

    public function mostrarTodosUsuarios(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS)) {
            return $rechazo;
        }

        return response()->json(
            $this->service_usuarios->mostrarTodosUsuarios(),
            200
        );
    }

    // GET /usuarios/select — listado liviano (id_user, nom_user, documento, perfil) para
    // poblar selects; trabajadores + estudiantes, excluye Proveedor (17) y Acudiente (6).
    public function usuariosSelectInventario(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, ...Permiso::ELEGIR_RESPONSABLE)) {
            return $rechazo;
        }

        return response()->json(
            $this->service_usuarios->usuariosSelectInventario(),
            200
        );
    }

    public function filtrarUsuarios(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS)) {
            return $rechazo;
        }

        $datos = $request->all();
        $search = $request->input('s', '');
        $sort = $request->input('sort', '');
        $dir = $request->input('dir', 'asc');
        $per_page = $request->input('per-page', 10);

        Log::debug('Datos de filtro de usuarios', $datos);

        $filtro = $this->service_usuarios->filtrarUsuarios($datos, $search, $sort, $dir, $per_page);

        if ($filtro['error']) {
            return response()->json([
                'error' => true,
                'message' => $filtro['message'],
            ], 500);
        }

        return response()->json([
            'error' => false,
            'data' => json_decode(json_encode($filtro['data'], JSON_INVALID_UTF8_SUBSTITUTE)),
        ], 200);
    }

    /**
     * Opciones (cron_opciones.id) del perfil del usuario autenticado, en una sola lista: el
     * frontend la pide una vez por sesión en vez de una petición por opción. Solo las propias,
     * nunca las de otro perfil.
     */
    public function misPermisos(Request $request)
    {
        return response()->json([
            'error' => false,
            'data' => PermisosPerfil::opciones($request),
        ], 200);
    }

    /** La ficha propia (la usan Trámites, Permisos y Certificados) o, con «Usuarios», la de cualquiera. */
    public function mostrarInfoUsuarioId(Request $request, $id)
    {
        if ((int) $id !== (int) $request->user()->id_user && ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS))) {
            return $rechazo;
        }

        $usuario_id = $id;

        if (empty($usuario_id)) {
            return response()->json([
                'error' => true,
                'message' => 'Debe agregar el ID del usuario',
            ], 400);
        }

        $response = $this->service_usuarios->mostrarInfoUsuarioId($usuario_id);

        if ($response['error']) {
            return response()->json([
                'error' => true,
                'message' => 'Usuario no encontrado',
            ], 404);
        }

        return response()->json([
            'error' => false,
            'message' => 'Usuario encontrado',
            // Binarios que no van en un JSON (daban 500); la firma tiene su propia ruta.
            'data' => $response['usuario']->makeHidden(['foto_digital', 'firma_digital']),
        ]);
    }

    public function agregarUsuario(RegistrarUsuarioRequest $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS) ?? $this->soloSuperAdmin($request)) {
            return $rechazo;
        }

        $data = $request->toUsuarioFormatCreate();

        // La tabla legacy requiere estos campos en algunos entornos; si el
        // frontend no los envía, los rellenamos antes del insert.
        $data['fechareg'] = $data['fechareg'] ?? now();
        $data['user_log'] = auth('api')->id() ?? $data['user_log'] ?? 1;

        $response = $this->service_usuarios->agregarUsuario($data);

        if ($response['error']) {
            Log::error('Error creando usuario', ['message' => $response['message'], 'data' => $data]);

            return response()->json([
                'error' => true,
                'message' => $response['message'],
            ], 500);
        }

        return response()->json([
            'error' => false,
            'message' => 'Usuario agregado',
            'data' => $response['usuario'],
        ]);
    }

    public function actualizarUsuarios(ActualizarUsuarioRequest $request, $id)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS) ?? $this->soloSuperAdmin($request, [$id])) {
            return $rechazo;
        }

        $usuario_id = $id;
        $data = $request->toUsuarioFormatCreate();

        if (empty($usuario_id)) {
            return response()->json([
                'error' => true,
                'message' => 'Debes insertar el id del usuario',
            ]);
        }

        $response = $this->service_usuarios->actualizarUsuarios($usuario_id, $data);

        if ($response['error']) {
            return response()->json([
                'error' => true,
                'message' => $response['message'],
            ]);
        }

        return response()->json([
            'error' => false,
            'message' => 'Usuario actualizado',
            'data' => $response['usuario'],
        ]);
    }

    public function actualizarEstadoUsuarios(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS)) {
            return $rechazo;
        }

        $ids = $request->input('ids', []);
        $estado = $request->input('estado', 'activo');

        if (empty($ids) || ! is_array($ids)) {
            return response()->json([
                'error' => true,
                'message' => 'Debes proporcionar un array de IDs de usuarios a cambiar el estado',
                400,
            ]);
        }

        if ($rechazo = $this->soloSuperAdmin($request, $ids)) {
            return $rechazo;
        }

        $response = $this->service_usuarios->actualizarEstadoUsuarios($ids, $estado);

        if ($response['error']) {
            return response()->json([
                'error' => true,
                'message' => $response['message'],
                500,
            ]);
        }

        return response()->json([
            'error' => $response['error'],
            'message' => $response['message'],
        ], 200);
    }

    // ===================== NIVELES ========================
    public function mostrarTodosNiveles(Request $request)
    {
        $response = $this->service_niveles->mostrarTodosNiveles($request->boolean('solo_academicos'));

        if ($response['error']) {
            return response()->json([
                'error' => true,
                'message' => $response['message'],
            ], 404);
        }

        return response()->json([
            'error' => false,
            'data' => $response['data'],
        ], 200);
    }

    public function mostrarTodosNivelesAcademicos()
    {
        $response = $this->service_niveles->mostrarTodosNivelesAcademicos();

        if ($response['error']) {
            return response()->json([
                'error' => true,
                'message' => $response['message'],
            ], 404);
        }

        return response()->json([
            'error' => false,
            'data' => $response['data'],
        ], 200);
    }

    // ==================== PERFILES ========================
    public function mostrarTodosPerfiles()
    {
        $response = $this->service_perfiles->mostrarTodosPerfiles();

        if ($response['error']) {
            return response()->json([
                'error' => true,
                'message' => $response['data'],
            ], 404);
        }

        return response()->json([
            'error' => false,
            'data' => $response['data'],
        ], 200);
    }

    public function mostrarUsuariosConInscripciones(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, ...Permiso::ADMISIONES_PERSONAL)) {
            return $rechazo;
        }

        $per_page = $request->input('per-page', 10);
        $response = $this->service_usuarios->mostrarUsuariosConInscripciones($per_page);

        if ($response['error']) {
            return $this->error($response['message']);
        }

        return $this->paginatedResponse(
            $response,
            UsuarioInscripcionResource::class
        );
    }

    // GET /usuarios/firma
    public function verFirma(Request $request)
    {
        $id_user = $request->user()->id_user;

        $response = $this->service_usuarios->verFirmaUsuario($id_user);

        return response()->json(['firma_url' => $response['firma_url'] ?? null]);
    }

    // POST /usuarios/firma (multipart, campo firma)
    public function subirFirma(Request $request)
    {
        // Solo PNG/JPG: la firma se incrusta en PDFs (pdf-lib en la historia clínica del frontend,
        // TCPDF en el reporte de inventario), que no manejan otros formatos. Misma regla que FORMATOS_FIRMA en MiFirmaModal.tsx (frontend).
        $request->validate(
            ['firma' => 'required|file|mimes:png,jpg,jpeg'],
            ['firma.mimes' => 'La firma debe ser una imagen PNG o JPG.']
        );

        $id_user = $request->user()->id_user;
        $response = $this->service_usuarios->subirFirmaUsuario($id_user, $request->file('firma'));

        if ($response['error']) {
            return response()->json(['error' => true, 'message' => $response['message']], 400);
        }

        return response()->json(['firma_url' => $response['firma_url']]);
    }

    // POST /usuarios/importar — creación masiva desde Excel, ver UsuariosServices::importarExcel.
    public function importarUsuarios(Request $request)
    {
        if ($rechazo = $this->sinAcceso($request, self::OPCION_USUARIOS) ?? $this->soloSuperAdmin($request)) {
            return $rechazo;
        }

        $request->validate([
            'archivo' => 'required|file|mimes:xlsx,xls,csv|max:5120',
            'perfil' => ['required', 'integer', Rule::exists('perfiles', 'id_perfil')],
        ]);

        $response = $this->service_usuarios->importarExcel(
            $request->file('archivo')->getRealPath(),
            (int) $request->perfil,
            $request->user()->id_user,
            $this->esSuperAdmin($request),
        );

        return response()->json($response);
    }
}
