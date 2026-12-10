<?php

namespace App\Services\Carnets;

use App\Enums\TipoPerfil;
use App\Enums\Mails;
use App\Mail\GenericMail;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\GestionAcademica\NotasService;
use App\Services\MailService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Correos de las solicitudes de carnet:
 * - al crearla: a quienes administran los carnets (opción 144), a quienes cobran la reposición (232, o
 *   231 del nivel del estudiante) y, si es de un estudiante, a sus acudientes;
 * - al responderla (atender, rechazar o emitir el carnet): a quien la pidió y a los acudientes; del
 *   rechazo, a la familia solo que se canceló y que no debe pagar (sin la razón);
 * - al confirmar el pago de la reposición o exentarla: a quien la pidió, a los acudientes y a quienes
 *   imprimen (144), que ya pueden imprimirla.
 *
 * Nunca lanzan: la solicitud ya quedó guardada y un aviso que falla (consulta o correo) solo se
 * registra en el log. A los acudientes no les llega la observación (la escribe el personal y puede
 * ser interna), salvo con el tipo «Otro», donde la descripción es el motivo; sí el tipo y la respuesta.
 */
class CarnetAvisos
{
    private const TIPOS = [
        'PERDIDA' => 'Pérdida',
        'DANO' => 'Daño',
        'CAMBIO_DATOS' => 'Cambio de datos (foto, nombre o curso)',
        'OTRO' => 'Otro',
        'PRIMERA_VEZ' => 'Primera vez',
    ];

    public function __construct(private MailService $mail) {}

    /** @var array<int, array{string, int, callable}> avisos por enviar al terminar la petición */
    private array $pendientes = [];

    public function solicitudCreada(int $idSolicitud): void
    {
        $this->despues('creada', $idSolicitud, fn () => $this->avisarCreada($idSolicitud));
    }

    public function solicitudRespondida(int $idSolicitud): void
    {
        $this->despues('respondida', $idSolicitud, fn () => $this->avisarRespondida($idSolicitud));
    }

    public function pagoRegistrado(int $idSolicitud): void
    {
        $this->despues('pago', $idSolicitud, fn () => $this->avisarPago($idSolicitud));
    }

    /**
     * Los correos salen al terminar la petición (`terminating`), ya enviada la respuesta: un SMTP
     * lento no demora la solicitud ni una impresión en lote. Sin worker de colas.
     * Ojo: solo sirve en una petición HTTP. Desde un comando que recorre colegios (EnCadaColegio), al
     * terminar la base en uso ya es otra y los avisos leerían el colegio equivocado: ahí hay que llamar
     * enviarPendientes() antes de cambiar de colegio (ver AsistenciaGestionService).
     */
    private function despues(string $momento, int $idSolicitud, callable $aviso): void
    {
        if (! $this->pendientes) {
            app()->terminating(fn () => $this->enviarPendientes());
        }
        $this->pendientes[] = [$momento, $idSolicitud, $aviso];
    }

    /** Envía los avisos acumulados y vacía la lista (volver a llamarla no repite nada). Los tests la llaman directo. */
    public function enviarPendientes(): void
    {
        $lista = $this->pendientes;
        $this->pendientes = [];
        foreach ($lista as [$momento, $idSolicitud, $aviso]) {
            $this->sinRomper($momento, $idSolicitud, $aviso);
        }
    }

    private function sinRomper(string $momento, int $idSolicitud, callable $aviso): void
    {
        try {
            $aviso();
        } catch (\Throwable $e) {
            Log::error("No se pudo avisar la solicitud de carnet {$momento}", ['id' => $idSolicitud, 'error' => $e->getMessage()]);
        }
    }

    private function avisarCreada(int $idSolicitud): void
    {
        $s = $this->solicitud($idSolicitud);
        if (! $s) {
            return;
        }

        $propia = (int) $s->id_user === (int) $s->id_solicita;
        $quien = $propia ? "{$s->nombre} pidió un carnet nuevo" : "{$s->solicita} pidió un carnet nuevo para {$s->nombre}";
        $contenido = implode("\n", array_filter([
            "{$quien} (documento {$s->documento}" . ($s->curso ? ", {$s->curso}" : '') . ').',
            'Motivo: ' . (self::TIPOS[$s->tipo] ?? $s->tipo) . '.',
            $s->observacion ? "Observación: «{$s->observacion}»" : null,
            $s->valor !== null ? 'Valor de la reposición: ' . $this->pesos($s->valor) . ', por pagar. Se imprime cuando la asistente de nivel confirme el pago o la exente.' : null,
            '',
            'Atiéndela en Carnets institucionales, botón «Solicitudes».',
        ], fn ($l) => $l !== null));

        $administradores = $this->encargados();
        if ($administradores) {
            $this->mail->send($administradores, new GenericMail(
                "Solicitud de carnet: {$s->nombre}", $contenido, $this->url('/carnets'), 'Ver solicitudes',
            ));
        }

        // Quien cobra: todos los niveles (232) o el del estudiante (231). Sin curso, solo la 232.
        if ($s->valor !== null) {
            $deSuNivel = $s->id_nivel === null ? collect() : Usuario::whereIn('perfil', PermisosPerfil::perfilesCon(Permiso::CARNETS_PAGOS_NIVEL))
                ->where('estado', 'activo')->whereNotNull('correo')->get(['id_user', 'correo'])
                ->filter(fn ($u) => in_array((int) $s->id_nivel, app(NotasService::class)->nivelesDeUsuario($u->id_user), true))
                ->pluck('correo');
            $cobran = array_values(array_unique(array_filter([...$this->correosCon(Permiso::CARNETS_PAGOS_TODOS), ...$deSuNivel->all()])));
            if ($cobran) {
                $this->mail->send($cobran, new GenericMail(
                    "Reposición de carnet por cobrar: {$s->nombre}",
                    implode("\n", [
                        "Hay una reposición de carnet por cobrar para {$s->nombre} (documento {$s->documento}" . ($s->curso ? ", {$s->curso}" : '') . ').',
                        'Valor: ' . $this->pesos($s->valor) . '.',
                        '',
                        'Cuando recibas el pago, confírmalo con el número del recibo (o exéntala con el motivo) en Reportes de carnets, pestaña «Por pagar». Hasta entonces no se puede imprimir.',
                    ]),
                    $this->url('/carnets/reportar?tab=por-pagar'), 'Ver reposiciones por pagar',
                ));
            }
        }

        $this->acudientes($s, "Solicitud de carnet de {$s->nombre}", implode("\n", array_filter([
            "Se registró una solicitud de carnet nuevo para {$s->nombre}.",
            // Con «Otro» el tipo no dice nada: la descripción (obligatoria) es el motivo.
            $s->tipo === 'OTRO' && $s->observacion ? "Motivo: {$s->observacion}" : 'Motivo: ' . (self::TIPOS[$s->tipo] ?? $s->tipo) . '.',
            $s->valor !== null ? 'Valor de la reposición: ' . $this->pesos($s->valor) . '. El carnet se imprime cuando la institución confirme el pago.' : null,
            '',
            'Te avisaremos por este medio cuando se atienda.',
        ], fn ($l) => $l !== null)));
    }

    private function avisarRespondida(int $idSolicitud): void
    {
        $s = $this->solicitud($idSolicitud);
        if (! $s || $s->estado === 'PENDIENTE') {
            return;
        }

        $resultado = $s->estado === 'ATENDIDA' ? 'atendida' : 'rechazada';
        $respuesta = $s->respuesta ? "Respuesta: «{$s->respuesta}»" : null;
        $propia = (int) $s->id_user === (int) $s->id_solicita;

        if ($s->correo_solicita && $s->estado_solicita === 'activo') {
            $this->mail->send($s->correo_solicita, new GenericMail(
                "Tu solicitud de carnet fue {$resultado}",
                implode("\n", array_filter([
                    ($propia ? 'Tu solicitud de carnet nuevo' : "La solicitud de carnet que hiciste para {$s->nombre}") . " fue {$resultado}.",
                    $respuesta,
                ])),
            ));
        }

        // Si la pidió el propio estudiante, sus acudientes igual se enteran por aquí. Del rechazo, la familia
        // solo sabe que se canceló y que no debe pagar (se le había dicho el valor): la razón es para quien
        // hizo el reporte.
        if ($s->estado === 'ATENDIDA') {
            $this->acudientes($s, "Solicitud de carnet de {$s->nombre}: {$resultado}", implode("\n", array_filter([
                "La solicitud de carnet nuevo para {$s->nombre} fue {$resultado}.",
                $respuesta,
            ])));
        } else {
            $this->acudientes($s, "Solicitud de carnet de {$s->nombre}: cancelada", implode("\n", [
                "La solicitud de carnet nuevo para {$s->nombre} fue cancelada.",
                'No se debe realizar ningún pago por esta reposición.',
            ]));
        }
    }

    private function avisarPago(int $idSolicitud): void
    {
        $s = $this->solicitud($idSolicitud);
        if (! $s || ! in_array($s->pago, ['PAGADO', 'EXENTO'], true)) {
            return;
        }

        [$titulo, $linea] = $s->pago === 'PAGADO'
            ? ["Pago confirmado: carnet de {$s->nombre}", 'Se confirmó el pago de la reposición del carnet de ' . $s->nombre . ' (' . $this->pesos((int) $s->valor) . ", recibo {$s->pago_recibo})."]
            : ["Reposición sin costo: carnet de {$s->nombre}", "La reposición del carnet de {$s->nombre} no tendrá costo. Motivo: {$s->pago_motivo}"];
        $contenido = $linea . "\nCon esto, la institución ya puede imprimir el carnet nuevo.";

        if ($s->correo_solicita && $s->estado_solicita === 'activo') {
            $this->mail->send($s->correo_solicita, new GenericMail($titulo, $contenido));
        }
        $this->acudientes($s, $titulo, $contenido);

        // Quien imprime ya puede imprimirla.
        $administradores = $this->encargados();
        if ($administradores) {
            $this->mail->send($administradores, new GenericMail(
                "Carnet listo para imprimir: {$s->nombre}",
                $linea . "\nYa puedes imprimir su carnet en Carnets institucionales.",
                $this->url('/carnets'), 'Ir a Carnets',
            ));
        }
    }

    /**
     * El encargado de Carnets institucionales: los correos del grupo «Carnets institucionales» (pantalla
     * Correos institucionales) y los usuarios de perfiles con la 144 otorgada. El grupo cubre al que
     * administra los carnets como Super Admin, que no cuenta en perfilesCon.
     */
    private function encargados(): array
    {
        return array_values(array_unique([...Mails::CARNETS->recipients(), ...$this->correosCon(Permiso::CARNETS)]));
    }

    /** Correos de los usuarios activos de los perfiles con esa opción otorgada (sin el Super Admin, ver perfilesCon). */
    private function correosCon(int $opcion): array
    {
        return array_values(array_unique(Usuario::whereIn('perfil', PermisosPerfil::perfilesCon($opcion))
            ->where('estado', 'activo')->whereNotNull('correo')->pluck('correo')->filter()->all()));
    }

    /** 15000 → "$15.000". */
    private function pesos(int $valor): string
    {
        return '$' . number_format($valor, 0, ',', '.');
    }

    /** Solo si el carnet es de un estudiante; copia al gestor, como toda notificación a las familias. */
    private function acudientes(object $s, string $titulo, string $contenido): void
    {
        if (! in_array((int) $s->perfil, Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE), true)) {
            return;
        }

        $correos = Usuario::whereIn('id_user', EstudiantesPadre::where('id_estudiante', $s->id_user)->where('activo', 1)->pluck('id_acudiente'))
            ->where('estado', 'activo')->whereNotNull('correo')->pluck('correo')->filter()->all();
        if ($correos) {
            $this->mail->send(array_values(array_unique($correos)), new GenericMail($titulo, $contenido), copiaGestor: true);
        }
    }

    private function solicitud(int $id): ?object
    {
        $nombre = fn (string $t, string $como) => DB::raw("TRIM(CONCAT(COALESCE({$t}.nombre, ''), ' ', COALESCE({$t}.apellido, ''))) as {$como}");

        return DB::table('carnet_solicitudes as s')
            ->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')
            ->leftJoin('usuarios as q', 'q.id_user', '=', 's.id_solicita')
            ->where('s.id', $id)
            ->first(['s.id', 's.id_user', 's.id_solicita', 's.tipo', 's.observacion', 's.estado', 's.respuesta', 'u.documento', 'u.perfil',
                's.valor', 's.pago', 's.pago_recibo', 's.pago_motivo', 'c.id_nivel',
                'c.nombre as curso', 'q.correo as correo_solicita', 'q.estado as estado_solicita', $nombre('u', 'nombre'), $nombre('q', 'solicita')]);
    }

    private function url(string $ruta): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . $ruta;
    }
}
