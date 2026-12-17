<?php

namespace App\Services\AsistenciaTrabajadores;

use App\Services\Usuarios\PermisosPerfil;
use App\Enums\TipoPerfil;
use App\Models\Usuarios\Perfil;
use App\Enums\Mails;
use Carbon\Carbon;
use App\Models\AsistenciaGestion\AsistenciaGestion;
use App\Models\AsistenciaGestion\AsistenciaGestionMarcacion;
use App\Models\AsistenciaGestion\ConfiguracionAsistencia;
use App\Models\Usuarios\Usuario;
use App\Services\Hikvisionattendance\hikvisionattendanceService;
use App\Services\MailService;
use App\Services\Service;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Support\Permiso;

class AsistenciaGestionService extends Service
{
    public function __construct(
        private MailService $mailService,
    ) {}

    // Perfiles que NO se guardan en asistencia_gestion (excluidos del registro automático y del cálculo de faltantes)
    public const TIPOS_EXCLUIDOS_ASISTENCIA = [TipoPerfil::ESTUDIANTE, TipoPerfil::PROVEEDOR, TipoPerfil::EGRESADO, TipoPerfil::ACUDIENTE];

    // Fila única de configuración global (ver migración create_configuracion_asistencia_table).
    private const ID_CONFIG = 1;

    private const OBSERVACION_SALIDA_AUTOMATICA = 'Salida marcada automáticamente';

    // Aviso de llegada tarde (ver notificarLlegadaTarde): los perfiles con la opción 163
    // (todo el colegio) y los de Coordinación de nivel (155, acotado al nivel del trabajador).

    // Director administrativo: ve la asistencia y recibe el aviso de llegada tarde de estos
    // niveles (fijo, no depende de su propio id_nivel).
    public const NIVELES_DIRECTOR_ADMINISTRATIVO = [1, 6];

    // Tope de destinatarios del aviso de llegada tarde: un solo correo a un grupo enorme
    // dispararía el límite del proveedor (ver el incidente de rate-limit de Noticias) — por
    // encima de esto se omite ese correo y se registra en logs.
    private const MAX_DESTINATARIOS_LLEGADA_TARDE = 30;

    // Una marcación de la terminal que llega con más atraso que esto no dispara avisos de
    // tardanza (trabajadores aquí; estudiantes en HikvisionController). Ver notificarLlegadaTarde.
    public const MINUTOS_MAXIMOS_ATRASO_AVISO = 120;

    // Espera antes de enviar el aviso de llegada tarde de un trabajador, por si llega una
    // marcación anterior de otra terminal que estaba sin red (ver programarAvisoLlegadaTarde).
    public const MINUTOS_ESPERA_AVISO_LLEGADA_TARDE = 5;

    // Columnas por las que la tabla del reporte puede ordenar (sort=<clave del frontend>).
    // "puntualidad" es un atributo calculado (franja del horario): se ordena por la hora de
    // entrada, que es de donde sale. "id_user" es la columna Trabajador: por su nombre.
    public const ORDENES_LISTADO = [
        'id_user' => 'trabajador',
        'fecha_asistencia' => 'fecha_asistencia',
        'puntualidad' => 'hora_asistencia',
    ];

    // Nombres de los Person Group de Hikvision (mismos groupId que hikvisionattendanceService::GRUPO_*).
    private const GRUPO_LABEL_POR_GROUP_ID = [
        2 => 'Admin. Dept.',
        8 => 'Estudiantes',
        9 => 'Profesores',
        10 => 'Trabajadores',
    ];

    /**
     * Nombre del departamento/grupo Hikvision al que pertenece un perfil, reutilizando la
     * misma asignación perfil→groupId que ya usa la integración con el dispositivo (no
     * se duplica esa lógica, solo la traducción final a texto legible).
     */
    private function grupoLabel(int $perfil): string
    {
        $groupId = hikvisionattendanceService::grupoDePerfil($perfil);

        return self::GRUPO_LABEL_POR_GROUP_ID[$groupId] ?? 'Sin departamento';
    }

    /**
     * Registro manual de una asistencia completa (entrada y, opcional, salida) — para corregir
     * un olvido del dispositivo. Queda marcada con QR = 2 ("Registro manual") y con una
     * observación que dice quién la registró. Respeta el índice único usuario+fecha: si ya hay
     * una asistencia ese día no la pisa (hay que editarla o eliminarla). El correo de llegada
     * tarde solo se envía si la fecha es hoy — un registro retroactivo no debe disparar avisos.
     */
    public function registrarAsistenciaManual(array $datos, string $registradoPor): array
    {
        try {
            $usuario = Usuario::select('id_user', 'perfil')->find($datos['id_user']);

            if (!$usuario) {
                return ['error' => true, 'message' => 'El usuario no existe.', 'data' => null];
            }

            if (in_array((int) $usuario->perfil, Perfil::idsDeTipo(...self::TIPOS_EXCLUIDOS_ASISTENCIA), true)) {
                return ['error' => true, 'message' => 'Este perfil no registra asistencia.', 'data' => null];
            }

            $conSegundos = fn (?string $hora) => $hora === null ? null : (strlen($hora) === 5 ? $hora . ':00' : $hora);
            $nota = "Registro manual por {$registradoPor}";
            $observacion = !empty($datos['observacion']) ? "{$nota}: {$datos['observacion']}" : $nota;

            $asistencia = AsistenciaGestion::firstOrCreate(
                ['id_user' => $datos['id_user'], 'fecha_asistencia' => $datos['fecha_asistencia']],
                [
                    'hora_asistencia' => $conSegundos($datos['hora_asistencia']),
                    'hora_salida' => $conSegundos($datos['hora_salida'] ?? null),
                    'observacion' => $observacion,
                    'QR' => 2,
                    'fechareg' => now(),
                ]
            );

            if (!$asistencia->wasRecentlyCreated) {
                return [
                    'error' => true,
                    'message' => 'Ya existe una asistencia de este trabajador en esa fecha. Edítala o elimínala antes de registrarla de nuevo.',
                    'data' => null,
                ];
            }

            if ($asistencia->fecha_asistencia->isToday()) {
                $this->programarAvisoLlegadaTarde($asistencia);
            }

            return [
                'error' => false,
                'message' => 'Asistencia registrada manualmente',
                'data' => $asistencia->toArray(),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al registrar asistencia manual');
            return [
                'error' => true,
                'message' => 'Error en el servidor al registrar la asistencia manual',
                'data' => null,
            ];
        }
    }

    /**
     * Registra la marcación del día (entrada o salida) a partir de un evento de
     * marcación biométrica genérico (el dispositivo ya no distingue entrada/salida por
     * sí mismo — cada evento es solo "este usuario se marcó a esta hora"). El tipo se
     * resuelve con un typecheck sobre el estado del día, no sobre lo que reporte el
     * dispositivo:
     *   - Sin entrada registrada hoy -> esta marcación es la entrada.
     *   - Con entrada -> queda en asistencia_gestion_marcaciones y, si es desde la hora
     *     mínima de salida y posterior a la salida actual, pasa a ser la salida (la salida
     *     es la ÚLTIMA marcación del día: salir a una diligencia y volver no la deja fija).
     */
    /**
     * Hora mínima para marcar salida: el campo hora_minima_salida del horario aplicable al
     * usuario (mismo AsistenciaGestion::horarioAplicable() que ya usan la puntualidad y el
     * cierre automático — no se hardcodea un corte global, cada grupo tiene el suyo). Si el
     * usuario no existe o ningún horario aplica a su grupo/día, cae al valor global de
     * configuracion_asistencia (editable desde Configuración de asistencia).
     */
    private function horaMinimaSalidaParaUsuario(int $idUsuario, string $fecha): string
    {
        $usuario = Usuario::find($idUsuario);
        $grupoId = $usuario ? hikvisionattendanceService::grupoDePerfil($usuario->perfil) : null;
        // El horario del día de la marcación, no el de hoy: un evento del viernes que llega el
        // sábado (terminal sin red) se evaluaba con el horario del sábado.
        $horario = AsistenciaGestion::horarioAplicable($grupoId, Carbon::parse($fecha));

        return $horario->hora_minima_salida
            ?? ConfiguracionAsistencia::find(self::ID_CONFIG)?->hora_minima_salida_defecto
            ?? '09:00:00';
    }

    /** Valores de la columna `QR` (método de marcación). */
    public const METODO_TERMINAL = 0;
    public const METODO_QR = 1;

    // QR de la pantalla de portería: cambia cada VENTANA_QR segundos y se acepta durante
    // VENTANAS_VALIDAS_QR ventanas (la actual y las anteriores), unos 90 s en total.
    private const VENTANA_QR = 30;
    private const VENTANAS_VALIDAS_QR = 3;
    // Pase de quien escaneó sin sesión: tiempo para iniciar sesión (clave + OTP por correo).
    private const VIGENCIA_PASE_QR = 600;

    /**
     * Token del QR de la pantalla: "{ventana}.{firma}". La firma incluye la base del colegio,
     * así un QR de un colegio no sirve en otro. Sin estado: nada que guardar ni limpiar.
     */
    public function tokenQr(): array
    {
        $ventana = intdiv(time(), self::VENTANA_QR);

        return [
            'token' => $ventana . '.' . $this->firma('asistencia-qr', $ventana),
            'segundos_restantes' => self::VENTANA_QR - (time() % self::VENTANA_QR),
        ];
    }

    public function tokenQrValido(string $token): bool
    {
        [$ventana, $firma] = array_pad(explode('.', $token, 2), 2, '');
        if (!ctype_digit($ventana) || $firma === '') return false;

        $edad = intdiv(time(), self::VENTANA_QR) - (int) $ventana;

        return $edad >= 0 && $edad < self::VENTANAS_VALIDAS_QR
            && hash_equals($this->firma('asistencia-qr', (int) $ventana), $firma);
    }

    /**
     * Pase para marcar después de iniciar sesión: quien escanea sin sesión pierde el token
     * (~90 s) mientras escribe la clave o el OTP. El QR se valida al escanear y el pase firma
     * ese momento, que es la hora que se registra. Vale VIGENCIA_PASE_QR segundos.
     */
    public function paseQr(string $token): ?string
    {
        if (!$this->tokenQrValido($token)) return null;

        // Nonce: dos escaneos en el mismo segundo no deben dar el mismo pase (es de un solo uso).
        $escaneo = time() . '.' . bin2hex(random_bytes(8));

        return $escaneo . '.' . $this->firma('asistencia-qr-pase', $escaneo);
    }

    /** Momento del escaneo si el pase es válido y sigue vigente. */
    public function momentoPaseQr(string $pase): ?\Carbon\Carbon
    {
        [$segundo, $nonce, $firma] = array_pad(explode('.', $pase, 3), 3, '');
        if ($firma === '') return null; // lo demás alterado lo rechaza hash_equals

        $edad = time() - (int) $segundo;
        if ($edad < 0 || $edad > self::VIGENCIA_PASE_QR || !hash_equals($this->firma('asistencia-qr-pase', $segundo . '.' . $nonce), $firma)) return null;

        return \Carbon\Carbon::createFromTimestamp((int) $segundo, config('app.timezone'));
    }

    /**
     * Un pase marca una sola vez: reenviado por chat no sirve para nadie más. False si ya se
     * usó. El registro dura lo que la vigencia del pase; después vence solo.
     */
    public function consumirPaseQr(string $pase): bool
    {
        return \Illuminate\Support\Facades\Cache::add('asistencia-qr-pase:' . config('database.default') . ':' . $pase, true, self::VIGENCIA_PASE_QR + 60);
    }

    /** HMAC con la base del colegio: un QR o pase de un colegio no sirve en otro. La etiqueta separa token de pase. */
    private function firma(string $etiqueta, string|int $dato): string
    {
        return substr(hash_hmac('sha256', $etiqueta . '|' . config('database.default') . '|' . $dato, (string) config('app.key')), 0, 32);
    }

    public function registrarMarcacion(int $idUsuario, string $fecha, string $hora, int $metodo = self::METODO_TERMINAL): array
    {
        try {
            $asistencia = AsistenciaGestion::where('id_user', $idUsuario)
                ->where('fecha_asistencia', $fecha)
                ->first();

            if ($asistencia === null) {
                // firstOrCreate(): si choca con el índice único usuario+fecha reconsulta en
                // vez de fallar, así dos pushes casi simultáneos no duplican la fila.
                $asistencia = AsistenciaGestion::firstOrCreate(
                    ['id_user' => $idUsuario, 'fecha_asistencia' => $fecha],
                    ['hora_asistencia' => $hora, 'fechareg' => now(), 'QR' => $metodo]
                );

                if ($asistencia->wasRecentlyCreated) {
                    $this->programarAvisoLlegadaTarde($asistencia);

                    return [
                        'error' => false,
                        'message' => 'Entrada registrada correctamente',
                        'data' => array_merge($asistencia->toArray(), ['tipo' => 'Entry']),
                    ];
                }
                // Otra petición creó la fila un instante antes (dos terminales mandando a la
                // vez): esta marcación no se descarta, sigue como con una fila ya existente
                // (puede ser anterior a esa entrada, o la salida).
            }

            // La entrada es la marcación MÁS TEMPRANA del día, no la primera en llegar: una
            // terminal sin red envía sus eventos después, y uno atrasado puede ser anterior a
            // la entrada ya guardada. Esta pasa a ser la entrada y la anterior sigue como una
            // marcación más (puede ser la salida). Atómico, igual que la salida.
            $entradaGuardada = $asistencia->hora_asistencia?->format('H:i:s');
            if ($entradaGuardada !== null && $hora < $entradaGuardada) {
                $adelantada = AsistenciaGestion::where('id', $asistencia->id)
                    ->where('hora_asistencia', '>', $hora)
                    ->update(['hora_asistencia' => $hora]);

                if ($adelantada > 0) {
                    Log::info('Entrada adelantada por una marcación anterior que llegó después', [
                        'id_asistencia' => $asistencia->id,
                        'entrada_anterior' => $entradaGuardada,
                        'entrada_nueva' => $hora,
                    ]);

                    // Ya se avisó la tardanza de la entrada vieja y la nueva llega a tiempo. Si el
                    // aviso sigue 'pendiente' no hace falta: avisarLlegadasTardePendientes() relee la entrada.
                    $asistencia->refresh();
                    if ($asistencia->correo_llegada_tarde === 'enviado' && !$asistencia->esTardanza()) {
                        $this->corregirAvisoLlegadaTardeDespuesDeResponder($asistencia, $entradaGuardada);
                    }

                    $hora = $entradaGuardada;
                }
            }

            AsistenciaGestionMarcacion::create(['id_asistencia' => $asistencia->id, 'hora' => $hora]);

            $horaMinimaSalida = $this->horaMinimaSalidaParaUsuario($idUsuario, $fecha);

            if ($hora < $horaMinimaSalida) {
                return [
                    'error' => false,
                    'message' => 'La salida no se puede marcar antes de las ' . $horaMinimaSalida,
                    'data' => null,
                ];
            }

            // Atómico: solo reemplaza una salida anterior a esta marcación, así un evento
            // que llegue desordenado no pisa una salida posterior. Excepción: la salida que puso
            // el cierre automático la reemplaza cualquier marcación real, aunque sea anterior
            // (salió a las 15:00 y el cierre puso las 16:00 esperadas antes de que llegara el
            // evento). En el mismo UPDATE se borra su nota, para que otra marcación simultánea
            // no la tome todavía por automática.
            $notaAutomatica = self::OBSERVACION_SALIDA_AUTOMATICA . '%';
            $actualizado = AsistenciaGestion::where('id', $asistencia->id)
                ->where(fn ($q) => $q->whereNull('hora_salida')
                    ->orWhere('hora_salida', '<', $hora)
                    ->orWhere('observacion', 'like', $notaAutomatica))
                ->update([
                    'hora_salida' => $hora,
                    'observacion' => DB::raw("CASE WHEN observacion LIKE '{$notaAutomatica}' THEN NULL ELSE observacion END"),
                ]);

            if ($actualizado === 0) {
                return [
                    'error' => false,
                    'message' => 'La salida registrada ya es posterior a esta marcación',
                    'data' => null,
                ];
            }

            $asistencia->refresh();

            return [
                'error' => false,
                'message' => 'Salida registrada correctamente',
                'data' => array_merge($asistencia->toArray(), ['tipo' => 'Exit']),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al registrar marcación de asistencia');
            return [
                'error' => true,
                'message' => 'Error en el servidor al registrar la marcación',
                'data' => null,
            ];
        }
    }

    public function obtenerAsistencia(array $filtros): array
    {
        try {
            $query = AsistenciaGestion::with('usuario');

            if (!empty($filtros['id_usuario'])) {
                $query->porUsuario($filtros['id_usuario']);
            }

            if (!empty($filtros['id_nivel'])) {
                $query->porNivel($filtros['id_nivel']);
            }

            if (!empty($filtros['fecha_desde'])) {
                $query->fechaDesde($filtros['fecha_desde']);
            }

            if (!empty($filtros['fecha_hasta'])) {
                $query->fechaHasta($filtros['fecha_hasta']);
            }

            if (!empty($filtros['fecha'])) {
                $query->delDia($filtros['fecha']);
            }

            if (!empty($filtros['hora_desde'])) {
                $query->where('hora_asistencia', '>=', $filtros['hora_desde']);
            }

            if (!empty($filtros['hora_hasta'])) {
                $query->where('hora_asistencia', '<=', $filtros['hora_hasta']);
            }

            // Las cifras del día (resumen) son del día completo, antes del buscador: si no, al
            // escribir un nombre "Llegaron" bajaba a 1 mientras "Faltan" seguía en 172.
            $filtrada = clone $query;

            // Buscador de la tabla, sobre todos los registros y no solo la página (el respaldo del
            // frontend filtraba la página visible y no veía el nombre, que viene dentro de
            // `usuario`). Cada palabra debe estar en el nombre, el apellido o el documento:
            // "perez ana" encuentra a Ana Pérez.
            $palabras = preg_split('/\s+/', trim((string) ($filtros['s'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($palabras) {
                $query->whereHas('usuario', function ($q) use ($palabras) {
                    foreach ($palabras as $palabra) {
                        $patron = '%' . addcslashes($palabra, '%_\\') . '%';
                        $q->where(fn ($w) => $w->where('nombre', 'like', $patron)
                            ->orWhere('apellido', 'like', $patron)
                            ->orWhere('documento', 'like', $patron));
                    }
                });
            }

            $perPage = $filtros['per_page'] ?? 50;
            $dir = ($filtros['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
            $orden = self::ORDENES_LISTADO[$filtros['sort'] ?? ''] ?? null;

            if ($orden === 'trabajador') {
                $nombre = fn (string $columna) => Usuario::select($columna)->whereColumn('usuarios.id_user', 'asistencia_gestion.id_user')->limit(1);
                $query->orderBy($nombre('nombre'), $dir)->orderBy($nombre('apellido'), $dir);
            } elseif ($orden !== null) {
                $query->orderBy($orden, $dir);
            }

            $resultados = $query->orderBy('fecha_asistencia', 'desc')
                ->orderBy('hora_asistencia', 'desc')
                ->paginate($perPage);

            $data = $resultados->toArray();

            foreach ($data['data'] as &$fila) {
                if (isset($fila['usuario']['perfil'])) {
                    $fila['usuario']['grupo'] = $this->grupoLabel((int) $fila['usuario']['perfil']);
                }
            }
            unset($fila);

            // "Faltó" solo tiene sentido para un día puntual: sin una fecha exacta no
            // hay un único universo de usuarios esperados contra el cual comparar.
            if (!empty($filtros['fecha'])) {
                $data['faltantes'] = $this->obtenerFaltantesDelDia(
                    $filtros['fecha'],
                    $filtros['id_nivel'] ?? null,
                    $filtros['id_usuario'] ?? null
                );

                // Cifras del día (todas las páginas, mismos filtros salvo el buscador). La tardanza
                // sale de las bandas del horario (atributo calculado, no una columna), así que se
                // cuenta en PHP: acotado a un solo día, son a lo sumo unos cientos de filas.
                $delDia = $filtrada->get();
                $data['resumen'] = [
                    'llegaron' => $delDia->count(),
                    'tarde' => $delDia->filter(fn (AsistenciaGestion $a) => $a->esTardanza())->count(),
                ];
            }

            return [
                'error' => false,
                'message' => 'Asistencia obtenida correctamente',
                'data' => $data,
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener asistencia');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener asistencia',
                'data' => null,
            ];
        }
    }


    /**
     * El aviso de tardanza no sale en el momento: queda 'pendiente' y lo envía
     * avisarLlegadasTardePendientes() pasados MINUTOS_ESPERA_AVISO_LLEGADA_TARDE. Si en ese
     * rato llega una marcación anterior (otra terminal que estaba sin red), la entrada se
     * corrige y el aviso ya no sale. Un fallo aquí nunca debe afectar el registro.
     */
    private function programarAvisoLlegadaTarde(AsistenciaGestion $asistencia): void
    {
        try {
            if (ConfiguracionAsistencia::find(self::ID_CONFIG)?->notificar_llegada_tarde && $asistencia->esTardanza()) {
                $asistencia->update(['correo_llegada_tarde' => 'pendiente']);
            }
        } catch (\Throwable $e) {
            Log::error('Error al programar el aviso de llegada tarde', [
                'id_asistencia' => $asistencia->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Envía los avisos de llegada tarde que llevan MINUTOS_ESPERA_AVISO_LLEGADA_TARDE en
     * 'pendiente' (ver programarAvisoLlegadaTarde). Lo corre cada minuto el comando
     * asistencia:avisar-llegadas-tarde, en la base de cada colegio.
     */
    public function avisarLlegadasTardePendientes(): array
    {
        try {
            // Pendientes que se quedaron atascados (scheduler detenido, bloqueo vivo tras un
            // proceso caído): no se avisan, un "llegaste tarde" horas después confunde más de
            // lo que ayuda. Mismo criterio y estado que la marcación que llega con atraso.
            AsistenciaGestion::where('correo_llegada_tarde', 'pendiente')
                ->where('fechareg', '<', now()->subMinutes(self::MINUTOS_MAXIMOS_ATRASO_AVISO))
                ->update(['correo_llegada_tarde' => 'atrasado', 'correo_llegada_tarde_at' => now()]);

            $pendientes = AsistenciaGestion::where('correo_llegada_tarde', 'pendiente')
                ->whereNull('correo_llegada_tarde_at')
                ->where('fechareg', '<=', now()->subMinutes(self::MINUTOS_ESPERA_AVISO_LLEGADA_TARDE))
                ->get();

            foreach ($pendientes as $asistencia) {
                // Se reclama antes de enviar: si el correo está lento, la corrida dura más que el
                // bloqueo de withoutOverlapping y arranca otra que lee los mismos pendientes. Solo
                // una de las dos logra este UPDATE. Si el proceso muere a mitad del envío, el aviso
                // queda reclamado y a las 2 h pasa a 'atrasado' (arriba).
                $reclamado = AsistenciaGestion::where('id', $asistencia->id)
                    ->where('correo_llegada_tarde', 'pendiente')
                    ->whereNull('correo_llegada_tarde_at')
                    ->update(['correo_llegada_tarde_at' => now()]);
                if ($reclamado === 0) {
                    continue;
                }

                try {
                    $this->notificarLlegadaTarde($asistencia);
                } catch (\Throwable $e) {
                    Log::error('Error al notificar llegada tarde de trabajador', [
                        'id_asistencia' => $asistencia->id,
                        'error' => $e->getMessage(),
                    ]);
                    // Sin 'pendiente': no se reintenta cada minuto.
                    $asistencia->update(['correo_llegada_tarde' => 'fallido', 'correo_llegada_tarde_at' => now()]);
                }
            }

            return [
                'error' => false,
                'message' => count($pendientes) . ' aviso(s) de llegada tarde procesado(s)',
                'data' => null,
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al enviar los avisos de llegada tarde pendientes');
            return [
                'error' => true,
                'message' => 'Error en el servidor al enviar los avisos de llegada tarde pendientes',
                'data' => null,
            ];
        }
    }

    /**
     * Aviso por correo de una entrada tarde recién registrada (ver la config en
     * configuracion_asistencia): al propio trabajador y, en un solo correo, a Recursos
     * Humanos y/o al coordinador del mismo nivel del trabajador (cada uno un toggle
     * independiente, ya no un selector libre de perfiles). El coordinador se resuelve con
     * Usuario::correosPorPerfilesYNivel, el mismo mecanismo que ya usan
     * PermisosLicenciasServices y ProcesoCompra\SolicitudesServices para enrutar avisos al
     * coordinador de nivel — Recursos Humanos, en cambio, no se acota por nivel (es
     * transversal a todo el colegio).
     */
    private function notificarLlegadaTarde(AsistenciaGestion $asistencia): void
    {
        // La entrada de la BD, no la de cuando se programó el aviso: una marcación anterior
        // que llegó en la espera pudo haberla corregido.
        $asistencia->refresh()->load('usuario');
        $config = ConfiguracionAsistencia::find(self::ID_CONFIG);
        $usuario = $asistencia->usuario;

        // Ya no hay aviso que dar (se apagó, o la entrada dejó de ser tardanza): "—" en el reporte.
        if (!$config?->notificar_llegada_tarde || !$usuario || !$asistencia->esTardanza()) {
            $asistencia->update(['correo_llegada_tarde' => null, 'correo_llegada_tarde_at' => null]);
            return;
        }

        $fecha = $asistencia->fecha_asistencia->toDateString();
        $hora = substr((string) $asistencia->hora_asistencia->format('H:i:s'), 0, 5);
        $nombre = trim("{$usuario->nombre} {$usuario->apellido}");

        // Marcación de la terminal que llegó con mucho atraso (la terminal estuvo sin red y
        // mandó sus eventos después): la tardanza queda registrada, pero un "llegaste tarde"
        // horas después confunde más de lo que ayuda. `fechareg` es cuándo llegó el evento.
        // Solo terminal: un registro manual o por QR se crea en el momento.
        $atrasoMinutos = $asistencia->fechareg
            ? (int) Carbon::parse("{$fecha} {$asistencia->hora_asistencia->format('H:i:s')}")->diffInMinutes($asistencia->fechareg, false)
            : 0;
        if ((int) $asistencia->QR === self::METODO_TERMINAL && $atrasoMinutos > self::MINUTOS_MAXIMOS_ATRASO_AVISO) {
            Log::info('Aviso de llegada tarde omitido: la marcación llegó con atraso', [
                'id_asistencia' => $asistencia->id,
                'atrasoMinutos' => $atrasoMinutos,
            ]);
            $asistencia->update(['correo_llegada_tarde' => 'atrasado', 'correo_llegada_tarde_at' => now()]);
            return;
        }

        $correosDestino = $this->destinatariosAvisoLlegadaTarde($usuario, $config);
        $enviaTrabajador = $config->notificar_llegada_tarde_trabajador && $usuario->correo;
        $entradaAvisada = $asistencia->hora_asistencia->format('H:i:s');

        $resultados = [];

        if ($enviaTrabajador) {
            $resultados[] = $this->mailService->sendGeneric(
                $usuario->correo,
                'Llegada tarde registrada',
                "Hola {$nombre},\n\nTe recordamos la importancia de cumplir con la jornada laboral para el correcto funcionamiento de nuestra institución.\n\nSi estás ingresando fuera de tu horario, te invitamos a ajustar tu llegada. Nota: Si cuentas con un permiso parcial o previo autorizado, por favor haz caso omiso de este aviso.\n\n¡Tu puntualidad cuenta!"
            );
        }

        if ($correosDestino) {
            $resultados[] = $this->mailService->sendGeneric(
                $correosDestino,
                "Llegada tarde: {$nombre}",
                "{$nombre} (documento {$usuario->documento}) registró su llegada el {$fecha} a las {$hora}, fuera del horario de puntualidad ({$asistencia->puntualidad})."
            );
        }

        // Persistido para la columna "Correo" del reporte: 'omitido' si no hubo a quién avisar.
        $estado = match (true) {
            empty($resultados) => 'omitido',
            collect($resultados)->contains(fn ($r) => $r['error'] ?? true) => 'fallido',
            default => 'enviado',
        };
        $asistencia->update(['correo_llegada_tarde' => $estado, 'correo_llegada_tarde_at' => now()]);

        // Mientras salía el correo (segundos) pudo llegar una marcación anterior que deja la
        // entrada a tiempo. registrarMarcacion() no corrigió porque aún estaba 'pendiente'.
        // Aquí, no en app()->terminating(): en el comando, al terminar, la base en uso ya no es la
        // de este colegio (EnCadaColegio la restaura).
        if ($estado === 'enviado' && !$asistencia->refresh()->esTardanza()) {
            try {
                $this->corregirAvisoLlegadaTarde($asistencia, $entradaAvisada);
            } catch (\Throwable $e) {
                Log::error('Error al corregir el aviso de llegada tarde', ['id_asistencia' => $asistencia->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Correos (sin el del trabajador) a los que va el aviso de llegada tarde según la
     * configuración. Vacío si pasan del tope de destinatarios.
     *
     * @return array<int, string>
     */
    private function destinatariosAvisoLlegadaTarde(Usuario $usuario, ConfiguracionAsistencia $config): array
    {
        $correosDestino = [];

        if ($config->notificar_recursos_humanos) {
            $correosRH = Usuario::where('estado', 'activo')
                ->whereIn('perfil', PermisosPerfil::perfilesCon(Permiso::AVISO_LLEGADAS_TARDE_TRABAJADORES))
                ->where('id_user', '!=', $usuario->id_user)
                ->whereNotNull('correo')
                ->pluck('correo')
                ->all();

            if ($correosRH) {
                $correosDestino = array_merge($correosDestino, $correosRH);
            }
        }

        if ($config->notificar_coordinador_nivel) {
            $correosCoordinador = array_diff(
                Usuario::correosPorPerfilesYNivel(PermisosPerfil::perfilesCon(Permiso::COORDINACION_NIVEL), $usuario->id_nivel, soloActivos: true),
                [$usuario->correo],
            );

            if ($correosCoordinador) {
                $correosDestino = array_merge($correosDestino, $correosCoordinador);
            }
        }

        if ($config->notificar_coordinador_nivel && in_array((int) $usuario->id_nivel, self::NIVELES_DIRECTOR_ADMINISTRATIVO, true)) {
            $correosDirector = array_diff(
                Usuario::where('estado', 'activo')
                    ->whereIn('perfil', PermisosPerfil::perfilesCon(Permiso::DIRECCION_ADMINISTRATIVA))
                    ->whereNotNull('correo')
                    ->pluck('correo')
                    ->all(),
                [$usuario->correo],
            );

            if ($correosDirector) {
                $correosDestino = array_merge($correosDestino, $correosDirector);
            }
        }

        $correosDestino = array_values(array_unique($correosDestino));

        if (count($correosDestino) > self::MAX_DESTINATARIOS_LLEGADA_TARDE) {
            Log::warning('Aviso de llegada tarde omitido: demasiados destinatarios', [
                'id_nivel' => $usuario->id_nivel,
                'destinatarios' => count($correosDestino),
            ]);
            $correosDestino = [];
        }

        return $correosDestino;
    }

    /**
     * Ya se avisó una llegada tarde y después llegó una marcación anterior (otra terminal
     * que estaba sin red) que la deja a tiempo: se les escribe a los mismos destinatarios
     * para que ignoren el aviso. Después de responder, como los demás correos.
     */
    private function corregirAvisoLlegadaTardeDespuesDeResponder(AsistenciaGestion $asistencia, string $entradaAvisada): void
    {
        app()->terminating(function () use ($asistencia, $entradaAvisada) {
            try {
                $this->corregirAvisoLlegadaTarde($asistencia, $entradaAvisada);
            } catch (\Throwable $e) {
                Log::error('Error al corregir el aviso de llegada tarde', [
                    'id_asistencia' => $asistencia->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    private function corregirAvisoLlegadaTarde(AsistenciaGestion $asistencia, string $entradaAvisada): void
    {
        $config = ConfiguracionAsistencia::find(self::ID_CONFIG);
        $usuario = $asistencia->usuario;

        if (!$config || !$usuario) {
            return;
        }

        // Se reclama antes de enviar: la marcación (registrarMarcacion) y el comando que acaba
        // de mandar el aviso (notificarLlegadaTarde) pueden detectar el cambio a la vez, y solo
        // uno debe mandar la corrección.
        $reclamada = AsistenciaGestion::where('id', $asistencia->id)
            ->where('correo_llegada_tarde', 'enviado')
            ->update(['correo_llegada_tarde' => 'corregido', 'correo_llegada_tarde_at' => now()]);
        if ($reclamada === 0) {
            return;
        }

        $nombre = trim("{$usuario->nombre} {$usuario->apellido}");
        $fecha = $asistencia->fecha_asistencia->toDateString();
        $antes = substr($entradaAvisada, 0, 5);
        $ahora = substr((string) $asistencia->hora_asistencia->format('H:i:s'), 0, 5);
        $correosDestino = $this->destinatariosAvisoLlegadaTarde($usuario, $config);

        $resultados = [];

        if ($config->notificar_llegada_tarde_trabajador && $usuario->correo) {
            $resultados[] = $this->mailService->sendGeneric(
                $usuario->correo,
                'Corrección: tu llegada no fue tarde',
                "Hola {$nombre},\n\nTe escribimos por el aviso de llegada tarde del {$fecha}. La terminal envió con retraso una marcación tuya anterior: tu entrada quedó registrada a las {$ahora}, dentro del horario.\n\nPor favor ignora el aviso anterior. Disculpa la confusión."
            );
        }

        if ($correosDestino) {
            $resultados[] = $this->mailService->sendGeneric(
                $correosDestino,
                "Corrección de llegada tarde: {$nombre}",
                "{$nombre} (documento {$usuario->documento}) no llegó tarde el {$fecha}. La entrada que se avisó ({$antes}) se corrigió a las {$ahora}, cuando llegó una marcación anterior que la terminal había enviado con retraso. Por favor ignora el aviso anterior."
            );
        }

        // Si no salió o algún correo falló, vuelve a 'enviado': el reporte no dice "corregido" a
        // quien no se le avisó.
        if (!$resultados || collect($resultados)->contains(fn ($r) => $r['error'] ?? true)) {
            AsistenciaGestion::where('id', $asistencia->id)->update(['correo_llegada_tarde' => 'enviado']);
        }
    }

    /**
     * Usuarios activos, no excluidos de asistencia_gestion, que no tienen ninguna
     * llegada registrada en la fecha dada. Representan las "faltas" del día: no
     * existe una fila en asistencia_gestion para ellos (a diferencia de una llegada,
     * una falta no deja registro propio, se infiere por ausencia).
     */
    private function obtenerFaltantesDelDia(string $fecha, int|array|null $idNivel, ?int $idUsuario): array
    {
        $idsConAsistencia = AsistenciaGestion::whereDate('fecha_asistencia', $fecha)->pluck('id_user');

        $usuariosFaltantes = Usuario::where('estado', 'activo')
            ->whereNotIn('perfil', Perfil::idsDeTipo(...self::TIPOS_EXCLUIDOS_ASISTENCIA))
            ->whereNotIn('id_user', $idsConAsistencia)
            ->when($idNivel, fn ($q) => $q->whereIn('id_nivel', (array) $idNivel))
            ->when($idUsuario, fn ($q) => $q->where('id_user', $idUsuario))
            ->get(['id_user', 'nombre', 'apellido', 'documento', 'perfil', 'id_nivel']);

        if ($usuariosFaltantes->isEmpty()) {
            return [];
        }

        // Última llegada registrada de cada faltante (cualquier fecha anterior), para dar
        // contexto de cuándo fue la última vez que sí marcó (p. ej. "Última vez: 1 jul").
        $ultimasLlegadas = AsistenciaGestion::whereIn('id_user', $usuariosFaltantes->pluck('id_user'))
            ->selectRaw('id_user, MAX(fecha_asistencia) as ultima_fecha')
            ->groupBy('id_user')
            ->pluck('ultima_fecha', 'id_user');

        return $usuariosFaltantes
            ->map(function ($usuario) use ($fecha, $ultimasLlegadas) {
                $usuario->grupo = $this->grupoLabel((int) $usuario->perfil);

                return [
                    'id' => null,
                    'id_user' => $usuario->id_user,
                    'fecha_asistencia' => $fecha,
                    'hora_asistencia' => null,
                    'fechareg' => null,
                    'puntualidad' => null,
                    'estado' => 'faltó',
                    'ultima_llegada' => $ultimasLlegadas[$usuario->id_user] ?? null,
                    'usuario' => $usuario,
                ];
            })
            ->all();
    }

    public function obtenerDatosGrafica(array $filtros): array
    {
        try {
            $rangoFechas = $this->obtenerRangoFechas($filtros);

            $porDia = DB::table('asistencia_gestion as ag')
                ->join('usuarios as u', 'u.id_user', '=', 'ag.id_user')
                ->select(
                    'ag.fecha_asistencia',
                    DB::raw('COUNT(DISTINCT ag.id_user) as usuarios_unicos'),
                    DB::raw('COUNT(*) as total_marcaciones')
                )
                ->whereBetween('ag.fecha_asistencia', [$rangoFechas['desde'], $rangoFechas['hasta']]);

            if (!empty($filtros['id_perfil'])) {
                $porDia->where('u.perfil', $filtros['id_perfil']);
            }

            if (!empty($filtros['id_usuario'])) {
                $porDia->where('ag.id_user', $filtros['id_usuario']);
            }

            $porDia = $porDia->groupBy('ag.fecha_asistencia')
                ->orderBy('ag.fecha_asistencia')
                ->get();

            $porPerfil = DB::table('asistencia_gestion as ag')
                ->join('usuarios as u', 'u.id_user', '=', 'ag.id_user')
                ->select('u.perfil', DB::raw('COUNT(DISTINCT ag.id_user) as total_usuarios'))
                ->whereBetween('ag.fecha_asistencia', [$rangoFechas['desde'], $rangoFechas['hasta']])
                ->when(!empty($filtros['id_usuario']), fn ($q) => $q->where('ag.id_user', $filtros['id_usuario']))
                ->groupBy('u.perfil')
                ->get();

            $porHora = DB::table('asistencia_gestion')
                ->select(
                    DB::raw('HOUR(hora_asistencia) as hora'),
                    DB::raw('COUNT(*) as total')
                )
                ->whereBetween('fecha_asistencia', [$rangoFechas['desde'], $rangoFechas['hasta']])
                ->when(!empty($filtros['id_usuario']), fn ($q) => $q->where('id_user', $filtros['id_usuario']))
                ->groupBy(DB::raw('HOUR(hora_asistencia)'))
                ->orderBy('hora')
                ->get();

            return [
                'error' => false,
                'message' => 'Datos de gráfica obtenidos correctamente',
                'data' => [
                    'rango' => $rangoFechas,
                    'por_dia' => $porDia,
                    'por_perfil' => $porPerfil,
                    'por_hora' => $porHora,
                ],
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener datos de gráfica');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener datos de gráfica',
                'data' => null,
            ];
        }
    }

    public function topUsuariosLlegadasTarde(array $filtros): array
    {
        try {
            $limite = $filtros['top'] ?? 10;

            // "Tarde" es la misma regla del reporte, el resumen y los avisos: esTardanza(), la
            // franja del horario del grupo, sin las revocadas. Antes se comparaba con la hora
            // límite de los ESTUDIANTES (configuracion_llegadas_tarde) y el top no coincidía con
            // el reporte. Es un atributo calculado, así que se cuenta en PHP, por partes de 500.
            $conteo = [];
            AsistenciaGestion::with('usuario:id_user,nombre,perfil')
                ->select(['id', 'id_user', 'fecha_asistencia', 'hora_asistencia', 'revocado'])
                ->where('revocado', false)
                ->whereNotNull('hora_asistencia')
                ->when(!empty($filtros['id_perfil']), fn ($q) => $q->whereHas('usuario', fn ($u) => $u->where('perfil', $filtros['id_perfil'])))
                ->when(!empty($filtros['id_usuario']), fn ($q) => $q->where('id_user', $filtros['id_usuario']))
                ->when(!empty($filtros['fecha_desde']), fn ($q) => $q->where('fecha_asistencia', '>=', $filtros['fecha_desde']))
                ->when(!empty($filtros['fecha_hasta']), fn ($q) => $q->where('fecha_asistencia', '<=', $filtros['fecha_hasta']))
                ->lazyById(500)
                ->each(function (AsistenciaGestion $asistencia) use (&$conteo) {
                    if (!$asistencia->usuario || !$asistencia->esTardanza()) {
                        return;
                    }

                    $conteo[$asistencia->id_user] ??= [
                        'id_user' => $asistencia->id_user,
                        'nombre' => $asistencia->usuario->nombre,
                        'perfil' => $asistencia->usuario->perfil,
                        'total_llegadas_tarde' => 0,
                    ];
                    $conteo[$asistencia->id_user]['total_llegadas_tarde']++;
                });

            $resultados = collect($conteo)->sortByDesc('total_llegadas_tarde')->take($limite)->values();

            return [
                'error' => false,
                'message' => 'Top de llegadas tardías obtenido',
                'data' => $resultados,
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener top de llegadas tardías');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener top de llegadas tardías',
                'data' => null,
            ];
        }
    }

    public function distribucionHorasLlegada(array $filtros): array
    {
        try {
            $query = DB::table('asistencia_gestion as ag')
                ->join('usuarios as u', 'u.id_user', '=', 'ag.id_user')
                ->select(
                    DB::raw('HOUR(ag.hora_asistencia) as hora'),
                    DB::raw('COUNT(*) as total'),
                    DB::raw('COUNT(DISTINCT ag.id_user) as usuarios_unicos')
                )
                ->groupBy(DB::raw('HOUR(ag.hora_asistencia)'));

            if (!empty($filtros['id_perfil'])) {
                $query->where('u.perfil', $filtros['id_perfil']);
            }

            if (!empty($filtros['id_usuario'])) {
                $query->where('ag.id_user', $filtros['id_usuario']);
            }

            if (!empty($filtros['fecha_desde'])) {
                $query->where('ag.fecha_asistencia', '>=', $filtros['fecha_desde']);
            }

            if (!empty($filtros['fecha_hasta'])) {
                $query->where('ag.fecha_asistencia', '<=', $filtros['fecha_hasta']);
            }

            $resultados = $query->orderBy('hora')->get();

            return [
                'error' => false,
                'message' => 'Distribución de horas obtenida',
                'data' => $resultados,
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener distribución de horas');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener distribución de horas',
                'data' => null,
            ];
        }
    }

    public function eliminarAsistencia(array $ids): array
    {
        try {
            if (empty($ids)) {
                return [
                    'error' => true,
                    'message' => 'No se proporcionaron IDs para eliminar',
                    'data' => null,
                ];
            }

            $eliminados = AsistenciaGestion::whereIn('id', $ids)->delete();

            return [
                'error' => false,
                'message' => "Se eliminaron {$eliminados} registros de asistencia",
                'data' => ['eliminados' => $eliminados],
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al eliminar asistencia');
            return [
                'error' => true,
                'message' => 'Error en el servidor al eliminar asistencia',
                'data' => null,
            ];
        }
    }

    public function actualizarObservacion(int $id, ?string $observacion): array
    {
        try {
            $asistencia = AsistenciaGestion::find($id);

            if (!$asistencia) {
                return [
                    'error' => true,
                    'message' => 'Asistencia no encontrada',
                    'data' => null,
                    'status' => 404,
                ];
            }

            $asistencia->update(['observacion' => $observacion]);

            return [
                'error' => false,
                'message' => 'Observación actualizada',
                'data' => $asistencia->toArray(),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al actualizar observación de asistencia');
            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar observación de asistencia',
                'data' => null,
            ];
        }
    }

    /**
     * Revoca la llegada tarde de un trabajador: el registro de asistencia se conserva
     * (no se borra, la hora real de marcación queda intacta) pero deja de contar en
     * topUsuariosLlegadasTarde() — mismo patrón que
     * LlegadasTardeEstudiantes\LlegadasTarde::revocarLlegadaTarde() para estudiantes. Solo
     * RH y Super Admin pueden llamar esto (ver gate en AsistenciaGestionController). La
     * observación es opcional y, si se manda, reemplaza la existente (para dejar el motivo
     * de la revocación); si no, se conserva la que ya tenía el registro.
     */
    /** Correo al trabajador: su llegada tarde fue revocada y ya no cuenta. */
    private function avisarRevocacion(AsistenciaGestion $asistencia, ?string $observacion): void
    {
        $usuario = $asistencia->usuario;

        if (!$usuario?->correo) {
            Log::info('Aviso de revocación omitido: el trabajador no tiene correo', ['id_asistencia' => $asistencia->id]);
            return;
        }

        $nombre = trim("{$usuario->nombre} {$usuario->apellido}");
        $fecha = $asistencia->fecha_asistencia->toDateString();
        $hora = substr((string) $asistencia->hora_asistencia?->format('H:i:s'), 0, 5);
        $motivo = trim((string) $observacion) !== '' ? "\n\nMotivo: " . trim((string) $observacion) : '';

        // Si falla, MailService::sendGeneric ya lo deja en el log.
        $this->mailService->sendGeneric(
            $usuario->correo,
            'Llegada tarde revocada',
            "Hola {$nombre},\n\nTe informamos que la llegada tarde registrada el {$fecha} a las {$hora} fue revocada. Ya no cuenta como llegada tarde en tu historial.{$motivo}"
        );
    }

    public function revocarLlegadaTarde(int $id, ?string $observacion = null): array
    {
        try {
            $asistencia = AsistenciaGestion::find($id);

            if (!$asistencia) {
                return [
                    'error' => true,
                    'message' => 'Asistencia no encontrada',
                    'data' => null,
                    'status' => 404,
                ];
            }

            if ($asistencia->revocado) {
                return [
                    'error' => false,
                    'message' => 'La llegada tarde ya estaba revocada',
                    'data' => $asistencia->toArray(),
                ];
            }

            // Solo se revoca una tardanza real (el frontend ya oculta la acción en las demás).
            if (!$asistencia->esTardanza()) {
                return [
                    'error' => true,
                    'message' => 'Este registro no es una llegada tarde',
                    'data' => null,
                    'status' => 422,
                ];
            }

            $asistencia->update(array_merge(
                ['revocado' => true],
                $observacion !== null ? ['observacion' => $observacion] : []
            ));

            // Después de responder y fuera del guardado: si el correo falla, la revocación ya quedó.
            app()->terminating(function () use ($asistencia, $observacion) {
                try {
                    $this->avisarRevocacion($asistencia, $observacion);
                } catch (\Throwable $e) {
                    Log::error('Error al avisar la revocación de llegada tarde', [
                        'id_asistencia' => $asistencia->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

            return [
                'error' => false,
                'message' => 'Llegada tarde revocada correctamente',
                'data' => $asistencia->toArray(),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al revocar la llegada tarde');
            return [
                'error' => true,
                'message' => 'Error en el servidor al revocar la llegada tarde',
                'data' => null,
            ];
        }
    }

    /**
     * Cierra automáticamente las asistencias del día que tienen entrada pero no salida y ya
     * pasaron la hora_cierre_automatico del horario aplicable al usuario, por grupo o global
     * si no hay uno específico — pensado para correr periódicamente desde el scheduler (ver
     * CerrarAsistenciasVencidasCommand). El valor que se registra como hora_salida sigue
     * siendo hora_salida_esperada, no la hora de cierre. Sin horario resoluble para el
     * usuario, o sin hora_cierre_automatico configurada en el horario aplicable, esa fila
     * se deja igual (no hay cierre automático).
     */
    public function cerrarAsistenciasVencidas(): array
    {
        try {
            $abiertas = AsistenciaGestion::with('usuario')
                ->where('fecha_asistencia', now()->toDateString())
                ->whereNotNull('hora_asistencia')
                ->whereNull('hora_salida')
                ->get();

            $horaActual = now()->format('H:i:s');
            $cerradas = [];

            foreach ($abiertas as $asistencia) {
                $perfil = $asistencia->usuario?->perfil;
                $grupoId = hikvisionattendanceService::grupoDePerfil($perfil);
                $horario = AsistenciaGestion::horarioAplicable($grupoId);

                // Sin hora_cierre_automatico configurada, el horario no tiene cierre
                // automático: no se cae a hora_salida_esperada como trigger implícito.
                if (!$horario || !$horario->hora_cierre_automatico || $horaActual < $horario->hora_cierre_automatico) {
                    continue;
                }

                // Entró a la hora de salida esperada o después (turno de tarde, un evento): cerrar
                // con esa hora dejaría la salida antes de la entrada y le diría que no marcó su
                // salida. Se deja abierta.
                if ($asistencia->hora_asistencia->format('H:i:s') >= $horario->hora_salida_esperada) {
                    continue;
                }

                $horaEsperada = substr($horario->hora_salida_esperada, 0, 5);

                // Solo si sigue abierta: la lista se leyó al empezar y el ciclo tarda (correos), así
                // que en el camino pudo llegar la salida real, o cerrarla otra corrida. Sin esto se
                // pisaba la salida real y se repetían los correos.
                $cerrada = AsistenciaGestion::where('id', $asistencia->id)
                    ->whereNull('hora_salida')
                    ->update([
                        'hora_salida' => $horario->hora_salida_esperada,
                        'observacion' => self::OBSERVACION_SALIDA_AUTOMATICA . ": el usuario no registró su salida antes de la hora esperada ({$horaEsperada}).",
                    ]);
                if ($cerrada === 0) {
                    continue;
                }

                $usuario = $asistencia->usuario;
                $nombreCompleto = trim(($usuario->nombre ?? '') . ' ' . ($usuario->apellido ?? ''));
                $fecha = $asistencia->fecha_asistencia->format('Y-m-d');

                if ($horario->notificar_trabajador && $usuario?->correo) {
                    $this->mailService->sendGeneric(
                        $usuario->correo,
                        'Salida marcada automáticamente',
                        "Hola {$nombreCompleto},\n\nNo registraste tu salida el {$fecha} antes de la hora esperada ({$horaEsperada}), así que el sistema la marcó automáticamente a esa hora.\n\nSi esto es un error, comunícate con Recursos Humanos."
                    );
                }

                if ($horario->notificar_rh) {
                    $this->mailService->sendGeneric(
                        Mails::RRHH_ASISTENCIA->recipients(),
                        'Salida automática registrada',
                        "El usuario {$nombreCompleto} (documento {$usuario->documento}) no registró su salida el {$fecha} antes de la hora esperada ({$horaEsperada}). El sistema la marcó automáticamente a esa hora."
                    );
                }

                $cerradas[] = ['id_user' => $asistencia->id_user, 'nombre' => $nombreCompleto, 'fecha' => $fecha];
            }

            return [
                'error' => false,
                'message' => count($cerradas) . ' asistencia(s) cerrada(s) automáticamente',
                'data' => ['cerradas' => count($cerradas), 'detalle' => $cerradas],
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al cerrar asistencias vencidas');
            return [
                'error' => true,
                'message' => 'Error en el servidor al cerrar asistencias vencidas',
                'data' => null,
            ];
        }
    }

    private function obtenerRangoFechas(array $filtros): array
    {
        $hasta = $filtros['fecha_hasta'] ?? now()->toDateString();
        $desde = $filtros['fecha_desde'] ?? now()->subDays(30)->toDateString();

        return ['desde' => $desde, 'hasta' => $hasta];
    }
}
