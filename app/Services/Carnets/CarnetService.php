<?php

namespace App\Services\Carnets;

use App\Enums\TipoPerfil;
use App\Models\Carnets\Carnet;
use App\Models\Carnets\ConfiguracionCarnets;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\AnioEscolar\AnioEscolarServices;
use App\Services\FileStorageService;
use App\Services\Noticias\CumpleanosImagen;
use App\Services\Service;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Carnets institucionales de estudiantes y trabajadores: listado con su último carnet,
 * emisión (cada impresión es una versión nueva), control de entregas y fotos
 * (`usuarios.foto_carnet`). El código de barras del carnet es el documento (CODE 128, el
 * mismo que lee "Escanear carnets" de Llegadas tarde).
 */
class CarnetService extends Service
{
    /** Acudiente, Proveedor y Egresado no llevan carnet; todo otro perfil es "trabajador". */
    public const TIPOS_SIN_CARNET = [TipoPerfil::ACUDIENTE, TipoPerfil::PROVEEDOR, TipoPerfil::EGRESADO];

    /** @var array<int>|null ids de perfil de estudiante, una vez por servicio (datosCarnet va en un ciclo). */
    private ?array $idsEstudiante = null;

    /** @return array<int> */
    private function idsEstudiante(): array
    {
        return $this->idsEstudiante ??= Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE);
    }

    /** Carpeta de las fotos subidas desde este módulo: solo estas se borran al reemplazarlas. */
    private const CARPETA_FOTOS = 'carnets';

    /** Estados de un carnet impreso que todavía no se entrega (REIMPRESO = versión 2 en adelante). */
    public const POR_ENTREGAR = ['IMPRESO', 'REIMPRESO'];

    /**
     * Tipos que se pueden solicitar (opción 147). Solo se solicita sobre un carnet ya impreso: el
     * primero lo imprime Carnets (144) sin solicitud, así que PRIMERA_VEZ ya no se acepta (sigue
     * en el enum de la tabla para el historial). OTRO exige describir el motivo (lo valida el controller).
     */
    public const TIPOS_SOLICITUD = ['PERDIDA', 'DANO', 'CAMBIO_DATOS', 'OTRO'];

    /** El cobro de cada solicitud, en el seguimiento y en el listado de la 144. */
    private const CAMPOS_PAGO = ['s.valor', 's.pago', 's.pago_recibo', 's.pago_motivo', 's.pago_fecha'];

    /** Desde cada estado, a cuáles se puede pasar a mano. PERDIDO y ANULADO son finales. */
    private const TRANSICIONES = [
        'IMPRESO' => ['ENTREGADO', 'PERDIDO', 'ANULADO'],
        'REIMPRESO' => ['ENTREGADO', 'PERDIDO', 'ANULADO'],
        'ENTREGADO' => ['PERDIDO', 'ANULADO'],
    ];

    public function __construct(
        private FileStorageService $archivos,
        private AnioEscolarServices $anios,
        private CarnetPlantillaService $plantillas,
        private CarnetAvisos $avisos,
    ) {}

    public static function transicionPermitida(string $actual, string $nuevo): bool
    {
        return in_array($nuevo, self::TRANSICIONES[$actual] ?? [], true);
    }

    /**
     * Deja constancia de cada estado por el que pasa un carnet (`carnet_movimientos`): en
     * `carnets` solo queda el último, y con él se perdía, p. ej., quién entregó uno ya anulado.
     */
    private function registrarMovimiento(array $idsCarnet, string $estado, $fecha, ?int $idUsuario, ?string $observacion = null): void
    {
        DB::table('carnet_movimientos')->insert(array_map(fn ($id) => [
            'id_carnet' => $id,
            'estado' => $estado,
            'fecha' => $fecha,
            'id_usuario' => $idUsuario,
            'observacion' => $observacion,
        ], $idsCarnet));
    }

    /** "1.234.567 .JPG" → "1234567": el nombre del archivo, sin extensión ni separadores. */
    public static function documentoDeArchivo(string $nombreArchivo): string
    {
        return preg_replace('/[^0-9A-Za-z]/', '', pathinfo($nombreArchivo, PATHINFO_FILENAME));
    }

    /** Usuarios activos que llevan carnet; `tipo`: estudiantes | trabajadores | null (ambos). */
    private function poblacion(?string $tipo)
    {
        return Usuario::query()
            ->where('usuarios.estado', 'activo')
            ->whereNotIn('usuarios.perfil', Perfil::idsDeTipo(...self::TIPOS_SIN_CARNET))
            ->when($tipo === 'estudiantes', fn ($q) => $q->whereIn('usuarios.perfil', $this->idsEstudiante()))
            ->when($tipo === 'trabajadores', fn ($q) => $q->whereNotIn('usuarios.perfil', $this->idsEstudiante()));
    }

    /** Estudiante activo (lleva carnet): a quien la opción 230 puede reportar. */
    public function esEstudiante(int $idUser): bool
    {
        return $this->poblacion('estudiantes')->where('usuarios.id_user', $idUser)->exists();
    }

    public function listar(array $filtros): array
    {
        try {
            $ultimo = DB::table('carnets')->selectRaw('id_user, MAX(id) AS id_ultimo')->groupBy('id_user');
            // Agrupado: solicitar() comprueba y luego inserta, así que dos reportes simultáneos pueden dejar
            // dos PENDIENTE; sin el groupBy la persona saldría repetida en la tabla.
            $pendiente = DB::table('carnet_solicitudes')->where('estado', 'PENDIENTE')
                ->select(['id_user', DB::raw('MAX(tipo) AS tipo'), DB::raw('MAX(pago) AS pago')])->groupBy('id_user');
            $sort = in_array($filtros['sort'] ?? '', ['nombre', 'apellido', 'documento'], true) ? $filtros['sort'] : 'nombre';
            $dir = strtolower($filtros['dir'] ?? '') === 'desc' ? 'desc' : 'asc';

            $usuarios = $this->poblacion($filtros['tipo'] ?? 'estudiantes')
                ->leftJoinSub($ultimo, 'cu', 'cu.id_user', '=', 'usuarios.id_user')
                ->leftJoin('carnets as c', 'c.id', '=', 'cu.id_ultimo')
                ->leftJoinSub($pendiente, 'sp', 'sp.id_user', '=', 'usuarios.id_user')
                ->select([
                    'usuarios.id_user', 'usuarios.documento', 'usuarios.nombre', 'usuarios.apellido',
                    'usuarios.perfil', 'usuarios.id_nivel', 'usuarios.id_curso', 'usuarios.foto_carnet',
                    'c.id as carnet_id', 'c.version as carnet_version', 'c.estado as carnet_estado',
                    'c.fecha_emision as carnet_fecha_emision', 'c.fecha_entrega as carnet_fecha_entrega',
                    'sp.tipo as solicitud_pendiente', 'sp.pago as solicitud_pago',
                ])
                ->with(['nivelRelacion:id,nombre', 'cursoRelacion:id,nombre'])
                ->when($filtros['cursos'] ?? null, fn ($q, $cursos) => $q->whereIn('usuarios.id_curso', (array) $cursos))
                ->when($filtros['estado_carnet'] ?? null, fn ($q, $estado) => $estado === 'SIN_CARNET'
                    ? $q->whereNull('c.id')
                    : $q->where('c.estado', $estado))
                ->when(! empty($filtros['sin_foto']), fn ($q) => $q->where(fn ($s) => $s->whereNull('usuarios.foto_carnet')->orWhere('usuarios.foto_carnet', '')))
                ->when($filtros['s'] ?? null, function ($q, $busqueda) {
                    foreach (preg_split('/\s+/', trim($busqueda)) as $palabra) {
                        $q->where(fn ($s) => $s->where('usuarios.nombre', 'LIKE', "%$palabra%")
                            ->orWhere('usuarios.apellido', 'LIKE', "%$palabra%")
                            ->orWhere('usuarios.documento', 'LIKE', "%$palabra%"));
                    }
                })
                ->orderBy("usuarios.$sort", $dir)
                ->paginate((int) ($filtros['per_page'] ?? 10));

            $usuarios->getCollection()->transform(fn ($u) => [
                'id_user' => $u->id_user,
                'documento' => $u->documento,
                'nombre' => $u->nombre,
                'apellido' => $u->apellido,
                'detalle' => $this->detalle($u),
                'curso' => $u->cursoRelacion?->nombre,
                'foto' => $u->foto_carnet ?: null,
                'solicitud_pendiente' => $u->solicitud_pendiente,
                'solicitud_pago' => $u->solicitud_pago, // cobro de esa solicitud (POR_PAGAR, PAGADO, EXENTO o null)
                'carnet' => $u->carnet_id ? [
                    'id' => $u->carnet_id,
                    'version' => (int) $u->carnet_version,
                    'estado' => $u->carnet_estado,
                    'fecha_emision' => $u->carnet_fecha_emision,
                    'fecha_entrega' => $u->carnet_fecha_entrega,
                ] : null,
            ]);

            return ['error' => false, 'message' => 'Carnets obtenidos', 'data' => $usuarios];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al listar carnets');

            return ['error' => true, 'message' => 'Error al listar los carnets.'];
        }
    }

    /** Nivel del usuario (Preescolar, Primaria, Administrativo…), estudiante o trabajador: la línea bajo el nombre en el carnet. */
    private function detalle(Usuario $u): ?string
    {
        return $u->nivelRelacion?->nombre;
    }

    /**
     * Lo que se dibuja en el carnet (impreso o digital). `plantillas`: las en uso por tipo
     * (CarnetPlantillaService::enUso); sin plantilla, el frontend usa el diseño por defecto.
     * `nombres`: el nombre en cada formato de plantilla, limpio de datos legados como en cumpleaños.
     */
    private function datosCarnet(Usuario $u, ?Carnet $carnet, ?string $vigencia, array $plantillas): array
    {
        $tipo = in_array((int) $u->perfil, $this->idsEstudiante(), true) ? 'estudiante' : 'trabajador';

        return [
            'id_user' => $u->id_user,
            'nombre' => $u->nombre,
            'apellido' => $u->apellido,
            'nombres' => collect(['completo', 'nombre_apellido', 'primer_nombre'])
                ->mapWithKeys(fn ($f) => [$f => CumpleanosImagen::formatearNombre($u->nombre, $u->apellido, $f)])
                ->all(),
            'documento' => $u->documento,
            'tipo' => $tipo,
            'plantilla' => $plantillas[$tipo] ?? null,
            'detalle' => $this->detalle($u),
            'foto' => $u->foto_carnet ?: null,
            'vigencia' => $vigencia,
            'carnet' => $carnet ? [
                'id' => $carnet->id,
                'version' => $carnet->version,
                'estado' => $carnet->estado,
                'fecha_emision' => $carnet->fecha_emision?->format('Y-m-d H:i:s'),
                'fecha_entrega' => $carnet->fecha_entrega?->format('Y-m-d H:i:s'),
            ] : null,
        ];
    }

    private function vigencia(): ?string
    {
        $anio = $this->anios->obtenerUltimoAnioEscolar()['data'] ?? null;

        return $anio ? "{$anio->anio_inicio} - {$anio->anio_fin}" : null;
    }

    /**
     * Emite (imprime) un carnet nuevo por usuario: versión siguiente, en IMPRESO si es el primero
     * o REIMPRESO si ya tenía uno. El vigente anterior (por entregar o ENTREGADO) queda ANULADO.
     * Todos deben tener foto.
     */
    public function emitir(array $ids, int $idUsuarioEmite, ?array $atender = null, ?string $respuesta = null): array
    {
        $usuarios = $this->usuariosParaImprimir($ids);
        if (is_string($usuarios)) {
            return ['error' => true, 'message' => $usuarios];
        }

        try {
            $ahora = now();
            $carnets = DB::transaction(fn () => $usuarios->mapWithKeys(function ($u) use ($ahora, $idUsuarioEmite) {
                $anterior = Carnet::where('id_user', $u->id_user)->latest('id')->lockForUpdate()->first();

                if ($anterior && in_array($anterior->estado, [...self::POR_ENTREGAR, 'ENTREGADO'], true)) {
                    $observacion = 'Reemplazado por la versión '.($anterior->version + 1);
                    $anterior->update([
                        'estado' => 'ANULADO',
                        'fecha_estado' => $ahora,
                        'observacion' => $observacion,
                        'id_usuario_estado' => $idUsuarioEmite,
                    ]);
                    $this->registrarMovimiento([$anterior->id], 'ANULADO', $ahora, $idUsuarioEmite, $observacion);
                }

                $nuevo = Carnet::create([
                    'id_user' => $u->id_user,
                    'version' => ($anterior?->version ?? 0) + 1,
                    'estado' => $anterior ? 'REIMPRESO' : 'IMPRESO',
                    'fecha_emision' => $ahora,
                    'id_usuario_emite' => $idUsuarioEmite,
                ]);
                $this->registrarMovimiento([$nuevo->id], $nuevo->estado, $ahora, $idUsuarioEmite);

                return [$u->id_user => $nuevo];
            }));

            $this->atenderAlEmitir($usuarios->pluck('id_user')->all(), $atender, $respuesta, $idUsuarioEmite);

            $vigencia = $this->vigencia();
            $plantillas = $this->plantillas->enUso();

            return [
                'error' => false,
                'message' => 'Carnets emitidos',
                'data' => $usuarios->map(fn ($u) => $this->datosCarnet($u, $carnets[$u->id_user], $vigencia, $plantillas))->values(),
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al emitir carnets');

            return ['error' => true, 'message' => 'Error al emitir los carnets.'];
        }
    }

    /**
     * Lo que saldría impreso, sin emitir nada: mismas validaciones y mismos datos que emitir,
     * con `carnet` en null (el dibujo no lo usa).
     */
    /**
     * Lo que saldría impreso, sin emitir. No se bloquea por una reposición por pagar (eso lo hace
     * `emitir`): cada carnet trae `solicitud` (la PENDIENTE de esa persona: id, tipo, pago, valor), para
     * que el modal diga quién tiene el pago pendiente y qué reportes se atienden al imprimir.
     */
    /**
     * Al emitir: deja ATENDIDOS los reportes pendientes de esas personas que quien imprime marcó en el
     * modal (`$atender`, ids de solicitud; vacío = ninguno). Sin `$atender` (cliente anterior), todos.
     * Avisa a quien la pidió. Devuelve los ids atendidos. Separado de emitir para poder probarlo solo.
     *
     * @param  array<int>  $idsUsuario
     * @return array<int>
     */
    public function atenderAlEmitir(array $idsUsuario, ?array $atender, ?string $respuesta, int $idUsuario): array
    {
        $ids = DB::table('carnet_solicitudes')->whereIn('id_user', $idsUsuario)->where('estado', 'PENDIENTE')
            ->when($atender !== null, fn ($q) => $q->whereIn('id', $atender))->pluck('id')->map(fn ($id) => (int) $id)->all();
        DB::table('carnet_solicitudes')->whereIn('id', $ids)
            ->update(['estado' => 'ATENDIDA', 'id_atiende' => $idUsuario, 'fecha_atencion' => now(), 'respuesta' => trim((string) $respuesta) ?: 'Carnet emitido']);
        foreach ($ids as $id) {
            $this->avisos->solicitudRespondida($id);
        }

        return $ids;
    }

    public function vistaPrevia(array $ids): array
    {
        $usuarios = $this->usuariosParaImprimir($ids, bloquearSinPagar: false);
        if (is_string($usuarios)) {
            return ['error' => true, 'message' => $usuarios];
        }

        $vigencia = $this->vigencia();
        $plantillas = $this->plantillas->enUso();
        $pendientes = DB::table('carnet_solicitudes')->whereIn('id_user', $usuarios->pluck('id_user'))->where('estado', 'PENDIENTE')
            ->orderBy('id')->get(['id', 'id_user', 'tipo', 'pago', 'valor'])->keyBy('id_user');

        return [
            'error' => false,
            'message' => 'Vista previa',
            'data' => $usuarios->map(function ($u) use ($vigencia, $plantillas, $pendientes) {
                $s = $pendientes->get($u->id_user);

                return [...$this->datosCarnet($u, null, $vigencia, $plantillas), 'solicitud' => $s ? [
                    'id' => (int) $s->id, 'tipo' => $s->tipo, 'pago' => $s->pago, 'valor' => $s->valor === null ? null : (int) $s->valor,
                ] : null];
            })->values(),
        ];
    }

    /** Usuarios a imprimir en el orden de impresión, o el mensaje de por qué no se puede. Todos deben tener foto. */
    private function usuariosParaImprimir(array $ids, bool $bloquearSinPagar = true): Collection|string
    {
        $usuarios = $this->poblacion(null)
            ->whereIn('id_user', $ids)
            ->with('nivelRelacion:id,nombre')
            ->orderBy('apellido')->orderBy('nombre')
            ->get();

        if ($usuarios->count() !== count(array_unique($ids))) {
            return 'Alguno de los usuarios no existe, está inactivo o no lleva carnet.';
        }

        $sinFoto = $usuarios->filter(fn ($u) => ! $u->foto_carnet);
        if ($sinFoto->isNotEmpty()) {
            return 'Sin foto de carnet: '.$sinFoto->map(fn ($u) => trim("$u->nombre $u->apellido"))->join(', ').'.';
        }

        // Una reposición solicitada no se imprime hasta que su pago esté confirmado o exento.
        $sinPagar = ! $bloquearSinPagar ? [] : DB::table('carnet_solicitudes')->whereIn('id_user', $usuarios->pluck('id_user'))
            ->where('estado', 'PENDIENTE')->where('pago', 'POR_PAGAR')->pluck('id_user')->all();
        if ($sinPagar) {
            return 'Reposición sin pagar: '.$usuarios->whereIn('id_user', $sinPagar)->map(fn ($u) => trim("$u->nombre $u->apellido"))->join(', ')
                .'. Se imprime cuando la asistente de nivel confirme el pago o la exente (Reportes de carnets, «Por pagar»).';
        }

        return $usuarios->toBase();
    }

    /** Entregado, perdido o anulado. Solo sobre el último carnet del usuario. */
    public function cambiarEstado(int $idCarnet, string $estado, ?string $observacion, int $idUsuario): array
    {
        $carnet = Carnet::find($idCarnet);
        if (! $carnet) {
            return ['error' => true, 'message' => 'El carnet no existe.', 'status' => 404];
        }

        if (Carnet::where('id_user', $carnet->id_user)->where('id', '>', $carnet->id)->exists()) {
            return ['error' => true, 'message' => 'Este carnet ya fue reemplazado por una versión más reciente.', 'status' => 422];
        }

        if (! self::transicionPermitida($carnet->estado, $estado)) {
            return ['error' => true, 'message' => "Un carnet {$carnet->estado} no puede pasar a {$estado}.", 'status' => 422];
        }

        $ahora = now();
        DB::transaction(function () use ($carnet, $estado, $observacion, $idUsuario, $ahora) {
            $carnet->update([
                'estado' => $estado,
                'fecha_estado' => $ahora,
                'fecha_entrega' => $estado === 'ENTREGADO' ? $ahora : $carnet->fecha_entrega,
                'observacion' => $observacion,
                'id_usuario_estado' => $idUsuario,
            ]);
            $this->registrarMovimiento([$carnet->id], $estado, $ahora, $idUsuario, $observacion);
        });

        return ['error' => false, 'message' => 'Estado del carnet actualizado', 'data' => $carnet->fresh()];
    }

    /** Entrega en lote: el último carnet de cada usuario, si está por entregar (IMPRESO o REIMPRESO). Los demás se omiten. */
    public function entregar(array $idsUsuario, int $idUsuario): array
    {
        // pluck: MySQL no deja un UPDATE con subconsulta sobre la misma tabla (error 1093).
        $ultimos = DB::table('carnets')->selectRaw('MAX(id) AS id')->whereIn('id_user', $idsUsuario)->groupBy('id_user')->pluck('id');
        $ahora = now();

        $entregados = DB::transaction(function () use ($ultimos, $ahora, $idUsuario) {
            $ids = Carnet::whereIn('id', $ultimos)->whereIn('estado', self::POR_ENTREGAR)->lockForUpdate()->pluck('id')->all();
            Carnet::whereIn('id', $ids)->update([
                'estado' => 'ENTREGADO',
                'fecha_entrega' => $ahora,
                'fecha_estado' => $ahora,
                'id_usuario_estado' => $idUsuario,
            ]);
            $this->registrarMovimiento($ids, 'ENTREGADO', $ahora, $idUsuario);

            return count($ids);
        });

        return ['error' => false, 'message' => "Carnets entregados: $entregados", 'data' => ['entregados' => $entregados]];
    }

    public function historial(int $idUser): array
    {
        $carnets = Carnet::query()
            ->from('carnets as c')
            ->leftJoin('usuarios as e', 'e.id_user', '=', 'c.id_usuario_emite')
            ->leftJoin('usuarios as m', 'm.id_user', '=', 'c.id_usuario_estado')
            ->where('c.id_user', $idUser)
            ->orderByDesc('c.id')
            ->get([
                'c.*',
                DB::raw("TRIM(CONCAT(COALESCE(e.nombre, ''), ' ', COALESCE(e.apellido, ''))) as emitido_por"),
                DB::raw("TRIM(CONCAT(COALESCE(m.nombre, ''), ' ', COALESCE(m.apellido, ''))) as estado_por"),
            ]);

        // Cada estado por el que pasó cada versión, en orden, con quién lo hizo (null si no se sabe).
        $movimientos = DB::table('carnet_movimientos as mv')
            ->leftJoin('usuarios as u', 'u.id_user', '=', 'mv.id_usuario')
            ->whereIn('mv.id_carnet', $carnets->pluck('id'))
            ->orderBy('mv.fecha')->orderBy('mv.id')
            ->get([
                'mv.id_carnet', 'mv.estado', 'mv.fecha', 'mv.observacion',
                DB::raw("NULLIF(TRIM(CONCAT(COALESCE(u.nombre, ''), ' ', COALESCE(u.apellido, ''))), '') as por"),
            ])
            ->groupBy('id_carnet');

        foreach ($carnets as $c) {
            $c->movimientos = ($movimientos[$c->id] ?? collect())
                ->map(fn ($m) => ['estado' => $m->estado, 'fecha' => $m->fecha, 'por' => $m->por, 'observacion' => $m->observacion])
                ->values();
        }

        return ['error' => false, 'message' => 'Historial obtenido', 'data' => $carnets];
    }

    /** Quita la foto de carnet. El archivo solo se borra si lo subió este módulo (las legadas pueden usarse en otra parte). */
    public function eliminarFoto(int $idUser): array
    {
        $usuario = $this->poblacion(null)->find($idUser);
        if (! $usuario) {
            return ['error' => true, 'message' => 'El usuario no existe, está inactivo o no lleva carnet.', 'status' => 404];
        }
        if (! $usuario->foto_carnet) {
            return ['error' => true, 'message' => 'Este usuario no tiene foto de carnet.', 'status' => 422];
        }

        try {
            $anterior = $usuario->foto_carnet;
            $usuario->foto_carnet = null;
            $usuario->save();
            if (str_starts_with($anterior, self::CARPETA_FOTOS.'/')) {
                $this->archivos->eliminar($anterior);
            }

            return ['error' => false, 'message' => 'Foto eliminada', 'data' => null];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al eliminar la foto de carnet');

            return ['error' => true, 'message' => 'No se pudo eliminar la foto.'];
        }
    }

    /** Reemplaza la foto de carnet. Solo borra la anterior si la subió este módulo. */
    public function subirFoto(int $idUser, UploadedFile $archivo): array
    {
        $usuario = $this->poblacion(null)->find($idUser);
        if (! $usuario) {
            return ['error' => true, 'message' => 'El usuario no existe, está inactivo o no lleva carnet.', 'status' => 404];
        }

        try {
            $this->guardarFoto($usuario, $archivo);

            return ['error' => false, 'message' => 'Foto actualizada', 'data' => ['foto' => $usuario->foto_carnet]];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al subir la foto de carnet');

            return ['error' => true, 'message' => 'No se pudo guardar la foto.'];
        }
    }

    private function guardarFoto(Usuario $usuario, UploadedFile $archivo): void
    {
        $anterior = $usuario->foto_carnet;
        $usuario->foto_carnet = $this->archivos->uploadFile($archivo, self::CARPETA_FOTOS)['ruta'];
        $usuario->save();

        // ponytail: las fotos legadas (en la raíz del disco) no se borran; pueden estar en uso en otra parte.
        if ($anterior && str_starts_with($anterior, self::CARPETA_FOTOS.'/')) {
            $this->archivos->eliminar($anterior);
        }
    }

    /**
     * Fotos en lote: cada archivo se llama como el documento del usuario
     * (`1234567.jpg`). Devuelve qué se asignó y qué no se pudo asignar.
     *
     * @param  UploadedFile[]  $archivos
     */
    public function subirFotosLote(array $archivos): array
    {
        $porDocumento = collect($archivos)->keyBy(fn ($a) => self::documentoDeArchivo($a->getClientOriginalName()));
        $usuarios = $this->poblacion(null)->whereIn('documento', $porDocumento->keys())->get()->groupBy('documento');

        $asignadas = [];
        $sinAsignar = [];

        foreach ($porDocumento as $documento => $archivo) {
            $coincidencias = $usuarios->get($documento, collect());

            if ($coincidencias->count() !== 1) {
                $sinAsignar[] = [
                    'archivo' => $archivo->getClientOriginalName(),
                    'motivo' => $coincidencias->isEmpty()
                        ? 'Ningún estudiante o trabajador activo tiene ese documento.'
                        : 'Hay varios usuarios activos con ese documento.',
                ];

                continue;
            }

            $usuario = $coincidencias->first();
            try {
                $this->guardarFoto($usuario, $archivo);
                $asignadas[] = ['archivo' => $archivo->getClientOriginalName(), 'nombre' => trim("$usuario->nombre $usuario->apellido")];
            } catch (\Exception $e) {
                $this->sendError($e, 'Error al subir una foto de carnet en lote');
                $sinAsignar[] = ['archivo' => $archivo->getClientOriginalName(), 'motivo' => 'No se pudo guardar la foto.'];
            }
        }

        return ['error' => false, 'message' => 'Fotos procesadas', 'data' => ['asignadas' => $asignadas, 'sin_asignar' => $sinAsignar]];
    }

    /** Carnet digital del usuario en sesión (null si su perfil no lleva carnet). */
    public function miCarnet(int $idUser): array
    {
        $usuario = $this->poblacion(null)
            ->with('nivelRelacion:id,nombre')
            ->find($idUser);

        if (! $usuario) {
            return ['error' => false, 'message' => 'Este perfil no lleva carnet', 'data' => null];
        }

        $carnet = Carnet::where('id_user', $idUser)->latest('id')->first();
        $datos = $this->datosCarnet($usuario, $carnet, $this->vigencia(), $this->plantillas->enUso());
        // URL directa de la foto (en Cloudinary, ya firmada): el frontend la descarga para armar el
        // PNG del carnet. /api/public no sirve para eso: la redirección con cookie choca con CORS.
        $datos['foto_url'] = $this->archivos->url($datos['foto']);

        return ['error' => false, 'message' => 'Carnet obtenido', 'data' => $datos];
    }

    /**
     * Registra una solicitud de carnet para `$idUser` (quién puede pedirla para quién lo decide el
     * controller). Solo para quien lleva carnet, ya tiene impreso el primero y no tiene otra PENDIENTE.
     */
    public function solicitar(int $idUser, string $tipo, ?string $observacion, int $idSolicita): array
    {
        if (! $this->poblacion(null)->where('id_user', $idUser)->exists()) {
            return ['error' => true, 'message' => 'Ese usuario no lleva carnet', 'status' => 422];
        }
        if (! Carnet::where('id_user', $idUser)->exists()) {
            return ['error' => true, 'message' => 'Aún no se ha impreso su primer carnet: se solicita cuando ya tenga uno', 'status' => 422];
        }
        if (DB::table('carnet_solicitudes')->where('id_user', $idUser)->where('estado', 'PENDIENTE')->exists()) {
            return ['error' => true, 'message' => 'Ya hay una solicitud de carnet pendiente para esta persona', 'status' => 422];
        }
        // Toda reposición se cobra con el valor estándar vigente; sin valor definido no se acepta.
        $valor = ConfiguracionCarnets::actual()->valor_reposicion;
        if ($valor === null) {
            return ['error' => true, 'message' => 'Aún no se ha definido el valor de la reposición del carnet. Quien administra los carnets debe configurarlo.', 'status' => 422];
        }

        $id = DB::table('carnet_solicitudes')->insertGetId([
            'id_user' => $idUser,
            'tipo' => $tipo,
            'observacion' => $observacion ? trim($observacion) : null,
            'estado' => 'PENDIENTE',
            'id_solicita' => $idSolicita,
            'fecha' => now(),
            'valor' => $valor,
            'pago' => 'POR_PAGAR',
        ]);
        $this->avisos->solicitudCreada($id);

        return ['error' => false, 'message' => 'Solicitud de carnet enviada', 'data' => ['id' => $id, 'valor' => $valor]];
    }

    /**
     * Seguimiento: las solicitudes de esas personas (o, con `$idSolicita`, las que pidió ese usuario), la más reciente primero, con su estado, quién
     * la pidió y, si ya se respondió, quién, cuándo y con qué respuesta.
     */
    public function seguimiento(?array $idsUsuario, int $limite = 50, ?int $idSolicita = null): array
    {

        $filas = DB::table('carnet_solicitudes as s')
            ->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')
            ->leftJoin('usuarios as q', 'q.id_user', '=', 's.id_solicita')
            ->leftJoin('usuarios as a', 'a.id_user', '=', 's.id_atiende')
            ->leftJoin('usuarios as pg', 'pg.id_user', '=', 's.id_pago')
            ->when($idsUsuario !== null, fn ($q) => $q->whereIn('s.id_user', $idsUsuario))
            ->when($idSolicita !== null, fn ($q) => $q->where('s.id_solicita', $idSolicita))
            ->orderByDesc('s.fecha')
            ->orderByDesc('s.id')
            ->limit($limite)
            ->get(['s.id', 's.id_user', 's.tipo', 's.observacion', 's.estado', 's.fecha', 's.respuesta', 's.fecha_atencion', 'u.documento', 'c.nombre as curso',
                ...self::CAMPOS_PAGO, self::nombreSql('u', 'nombre'), self::nombreSql('q', 'solicita'), self::nombreSql('a', 'atiende'), self::nombreSql('pg', 'pago_por')]);

        return ['error' => false, 'message' => 'Seguimiento de solicitudes', 'data' => $filas];
    }

    /**
     * Solicitudes de un estado (por defecto las pendientes), con para quién, su curso, quién la
     * pidió y, si ya se respondió, quién y cuándo. Pendientes: la más antigua primero; respondidas:
     * la más reciente primero.
     */
    public function solicitudes(?string $estado, int $porPagina): array
    {
        $estado = $estado ?: 'PENDIENTE';

        $paginador = DB::table('carnet_solicitudes as s')
            ->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')
            ->leftJoin('usuarios as q', 'q.id_user', '=', 's.id_solicita')
            ->leftJoin('usuarios as a', 'a.id_user', '=', 's.id_atiende')
            ->leftJoin('usuarios as pg', 'pg.id_user', '=', 's.id_pago')
            ->where('s.estado', $estado)
            ->when($estado === 'PENDIENTE', fn ($q) => $q->orderBy('s.fecha'), fn ($q) => $q->orderByDesc('s.fecha_atencion'))
            ->select(['s.id', 's.id_user', 's.tipo', 's.observacion', 's.estado', 's.fecha', 's.respuesta', 's.fecha_atencion', 'u.documento', 'c.nombre as curso',
                ...self::CAMPOS_PAGO, self::nombreSql('u', 'nombre'), self::nombreSql('q', 'solicita'), self::nombreSql('a', 'atiende'), self::nombreSql('pg', 'pago_por')])
            ->paginate($porPagina);

        return ['error' => false, 'message' => 'Solicitudes de carnet', 'data' => $paginador];
    }

    /**
     * Reposiciones pendientes por pagar (opciones 231/232), la más antigua primero, con lo que
     * necesita quien cobra. `$niveles` (nivel_academico.id del curso del estudiante): solo esas;
     * null = todas. Un estudiante sin curso solo lo ve quien tiene todos los niveles.
     */
    public function porPagar(?array $niveles): array
    {

        $filas = DB::table('carnet_solicitudes as s')
            ->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')
            ->leftJoin('usuarios as q', 'q.id_user', '=', 's.id_solicita')
            ->where('s.estado', 'PENDIENTE')->where('s.pago', 'POR_PAGAR')
            ->when($niveles !== null, fn ($q) => $q->whereIn('c.id_nivel', $niveles))
            ->orderBy('s.fecha')->orderBy('s.id')
            ->limit(200)
            ->get(['s.id', 's.id_user', 's.tipo', 's.observacion', 's.estado', 's.fecha', 'u.documento', 'c.nombre as curso',
                ...self::CAMPOS_PAGO, self::nombreSql('u', 'nombre'), self::nombreSql('q', 'solicita')]);

        return ['error' => false, 'message' => 'Reposiciones por pagar', 'data' => $filas];
    }

    /**
     * Pagos y exenciones de reposiciones registrados entre dos fechas (por `pago_fecha`, incluidas
     * las dos), del más antiguo al más reciente: para la relación de pagos en PDF (opción 144).
     */
    public function pagosRegistrados(string $desde, string $hasta): array
    {
        $filas = $this->consultaPagos()
            ->whereBetween('s.pago_fecha', ["{$desde} 00:00:00", "{$hasta} 23:59:59"])
            ->orderBy('s.pago_fecha')->orderBy('s.id')
            ->get();

        return ['error' => false, 'message' => 'Pagos de reposiciones', 'data' => $filas];
    }

    /** Pagos y exenciones ya registrados, con lo que llevan la relación de pagos y el comprobante en PDF. */
    private function consultaPagos(): Builder
    {
        return DB::table('carnet_solicitudes as s')
            ->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')
            ->leftJoin('usuarios as pg', 'pg.id_user', '=', 's.id_pago')
            ->whereIn('s.pago', ['PAGADO', 'EXENTO'])
            ->select(['s.id', 's.tipo', ...self::CAMPOS_PAGO, 'u.documento', 'c.nombre as curso',
                self::nombreSql('u', 'nombre'), self::nombreSql('pg', 'pago_por')]);
    }

    /** Nivel académico (curso.id_nivel) del estudiante de la solicitud; null si no tiene curso. */
    public function nivelDeSolicitud(int $id): ?int
    {
        $nivel = DB::table('carnet_solicitudes as s')->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')->where('s.id', $id)->value('c.id_nivel');

        return $nivel === null ? null : (int) $nivel;
    }

    public function valorReposicion(): ?int
    {
        return ConfiguracionCarnets::actual()->valor_reposicion;
    }

    /** Cambia el valor estándar; las solicitudes ya creadas conservan el suyo. */
    public function cambiarValorReposicion(int $valor): array
    {
        ConfiguracionCarnets::actual()->update(['valor_reposicion' => $valor, 'fecha_updated' => now()]);

        return ['error' => false, 'message' => 'Valor de la reposición actualizado', 'data' => ['valor' => $valor]];
    }

    /**
     * Confirma el pago o exenta (con el motivo) una solicitud pendiente que está por pagar. Desde ahí se
     * puede imprimir su carnet. Al pago le asigna el número de su comprobante (CR- más el id de la
     * solicitud: único sin llevar un consecutivo aparte) y devuelve lo que se dibuja en él.
     */
    public function registrarPago(int $id, string $pago, ?string $motivo, int $idUsuario): array
    {
        $total = DB::table('carnet_solicitudes')->where('id', $id)->where('estado', 'PENDIENTE')->where('pago', 'POR_PAGAR')->update([
            'pago' => $pago,
            'pago_recibo' => $pago === 'PAGADO' ? sprintf('CR-%06d', $id) : null,
            'pago_motivo' => $pago === 'EXENTO' ? trim((string) $motivo) : null,
            'pago_fecha' => now(),
            'id_pago' => $idUsuario,
        ]);

        if (! $total) {
            return ['error' => true, 'message' => 'La solicitud no existe, ya fue respondida o no está por pagar', 'status' => 422];
        }
        $this->avisos->pagoRegistrado($id);

        return ['error' => false, 'message' => $pago === 'PAGADO' ? 'Pago confirmado' : 'Reposición exenta', 'data' => $this->consultaPagos()->where('s.id', $id)->first()];
    }

    /** "nombre apellido" de la tabla `$t` como columna `$como`, en las consultas de solicitudes y avisos. */
    public static function nombreSql(string $t, string $como): Expression
    {
        return DB::raw("TRIM(CONCAT(COALESCE({$t}.nombre, ''), ' ', COALESCE({$t}.apellido, ''))) as {$como}");
    }

    /** Atiende (o rechaza) una solicitud pendiente. */
    public function responderSolicitud(int $id, string $estado, ?string $respuesta, int $idUsuario): array
    {
        $pago = DB::table('carnet_solicitudes')->where('id', $id)->where('estado', 'PENDIENTE')->value('pago');
        // Ya pagada, se pagó por un carnet: se atiende imprimiéndolo, no se rechaza.
        if ($estado === 'RECHAZADA' && $pago === 'PAGADO') {
            return ['error' => true, 'message' => 'Esta reposición ya está pagada: no se puede rechazar. Imprime el carnet para atenderla.', 'status' => 422];
        }
        // Todo rechazo exige la razón: es la respuesta que lee quien la pidió (por pagar, exenta o sin cobro).
        if ($estado === 'RECHAZADA' && trim((string) $respuesta) === '') {
            return ['error' => true, 'message' => 'Escribe la razón del rechazo: se le envía a quien hizo el reporte.', 'status' => 422];
        }
        // Atenderla por pagar la cerraría sin cobro y dejaría imprimir: primero el pago o la exención.
        if ($estado === 'ATENDIDA' && $pago === 'POR_PAGAR') {
            return ['error' => true, 'message' => 'Esta reposición está por pagar: primero la asistente de nivel debe confirmar el pago o exentarla.', 'status' => 422];
        }

        // Los controles de arriba leen el pago antes de escribir: la escritura los repite, para que un pago
        // confirmado justo en medio (por la asistente) no termine rechazado, ni una por pagar atendida.
        $total = DB::table('carnet_solicitudes')->where('id', $id)->where('estado', 'PENDIENTE')
            ->when($estado === 'RECHAZADA', fn ($q) => $q->where(fn ($w) => $w->whereNull('pago')->orWhere('pago', '<>', 'PAGADO')))
            ->when($estado === 'ATENDIDA', fn ($q) => $q->where(fn ($w) => $w->whereNull('pago')->orWhere('pago', '<>', 'POR_PAGAR')))
            ->update([
                'estado' => $estado,
                'respuesta' => $respuesta ? trim($respuesta) : null,
                'id_atiende' => $idUsuario,
                'fecha_atencion' => now(),
            ]);

        if ($total) {
            $this->avisos->solicitudRespondida($id);
        } elseif ($estado === 'RECHAZADA' && DB::table('carnet_solicitudes')->where('id', $id)->where('estado', 'PENDIENTE')->where('pago', 'PAGADO')->exists()) {
            return ['error' => true, 'message' => 'Esta reposición se acaba de pagar: no se puede rechazar. Imprime el carnet para atenderla.', 'status' => 422];
        }

        return $total
            ? ['error' => false, 'message' => $estado === 'ATENDIDA' ? 'Solicitud atendida' : 'Solicitud rechazada', 'data' => null]
            : ['error' => true, 'message' => 'La solicitud no existe o ya fue respondida', 'status' => 404];
    }
}
