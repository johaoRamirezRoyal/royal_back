<?php

namespace App\Services\Carnets;

use App\Enums\Mails;
use App\Mail\GenericMail;
use App\Models\Usuarios\Usuario;
use App\Services\GestionAcademica\NotasService;
use App\Services\MailService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Correos de las solicitudes de carnet. Todo es interno: a los acudientes no se les escribe (la
 * institución lo maneja con la familia por sus medios).
 * - al crearla: al encargado de Carnets (grupo «Carnets institucionales» + 144) y a quienes cobran la
 *   reposición (232, o 231 del nivel del estudiante);
 * - al responderla (atender, rechazar o emitir el carnet): a quien la pidió, con la respuesta o la razón;
 * - al confirmar el pago de la reposición o exentarla: a quien la pidió y al encargado, que ya puede
 *   imprimirla.
 *
 * Nunca lanzan: la solicitud ya quedó guardada y un aviso que falla (consulta o correo) solo se
 * registra en el log.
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

    private function solicitud(int $id): ?object
    {
        return DB::table('carnet_solicitudes as s')
            ->join('usuarios as u', 'u.id_user', '=', 's.id_user')
            ->leftJoin('curso as c', 'c.id', '=', 'u.id_curso')
            ->leftJoin('usuarios as q', 'q.id_user', '=', 's.id_solicita')
            ->where('s.id', $id)
            ->first(['s.id', 's.id_user', 's.id_solicita', 's.tipo', 's.observacion', 's.estado', 's.respuesta', 'u.documento',
                's.valor', 's.pago', 's.pago_recibo', 's.pago_motivo', 'c.id_nivel',
                'c.nombre as curso', 'q.correo as correo_solicita', 'q.estado as estado_solicita', CarnetService::nombreSql('u', 'nombre'), CarnetService::nombreSql('q', 'solicita')]);
    }

    private function url(string $ruta): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . $ruta;
    }
}
