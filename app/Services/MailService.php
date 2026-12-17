<?php

namespace App\Services;

use App\Enums\Mails;
use App\Exceptions\MailRateLimitException;
use App\Mail\GenericMail;
use App\Support\LogCorreos;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

class MailService
{
    /**
     * Gestión administrativa recibe copia oculta de toda notificación institucional
     * (sendGeneric siempre; send() solo con $copiaGestor). Nunca en sendView: son OTP
     * y verificaciones de correo, que no deben salir del buzón del titular. Destinatarios
     * en `correos_institucionales`, grupo COPIA_GESTOR.
     */
    private function bccGestor(array $recipients): array
    {
        return array_values(array_diff(Mails::COPIA_GESTOR->recipients(), $recipients));
    }

    /**
     * Firma del throttle de cuenta de cPanel/Exim ("Max Emails Per Hour"), confirmada
     * en producción (ver log del 2026-09-16: 1967/2149 correos de una noticia fallaron
     * con este mismo mensaje durante 1h18m seguidas). Deliberadamente específica -
     * un 452 por buzón lleno de UN destinatario trae otro texto y no debe cortar el lote.
     */
    private function esLimiteDeEnvioDelProveedor(\Throwable $e): bool
    {
        $mensaje = $e->getMessage();

        return str_contains($mensaje, '452') && stripos($mensaje, 'too many recipients') !== false;
    }

    /**
     * Descarta direcciones que no cumplen RFC 2822 antes de enviar.
     * Un solo correo inválido en el lote hace que Mail::to()->send() lance
     * excepción para TODO el envío, bloqueando también a los destinatarios válidos.
     * FILTER_FLAG_EMAIL_UNICODE (RFC 6531/SMTPUTF8) permite tildes/ñ en la parte local
     * (ej. "alfredo.cañas@..."), que el validador ASCII-only por defecto rechaza.
     */
    private function filtrarCorreosValidos(array $recipients): array
    {
        $validos = array_values(array_filter(
            $recipients,
            fn ($email) => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false
        ));

        $invalidos = array_diff($recipients, $validos);

        if (! empty($invalidos)) {
            LogCorreos::escribir('warning', 'Se omitieron destinatarios con correo inválido', ['invalidos' => array_values($invalidos)]);
        }

        return $validos;
    }

    public function sendView(array|string $to, string $subject, string $view, array $data = []): array
    {
        try {
            $recipients = $this->filtrarCorreosValidos(is_string($to) ? [$to] : $to);

            if (empty($recipients)) {
                LogCorreos::escribir('warning', 'Intento de envío de correo sin destinatarios.', ['to' => $to]);

                return [
                    'error' => true,
                    'message' => 'Intento de envío de correo sin destinatarios.',
                    'data' => [],
                ];
            }

            Mail::send($view, $data, function ($message) use ($recipients, $subject) {
                $message->to($recipients)->subject($subject);
            });

            LogCorreos::escribir('info', 'Correo con plantilla enviado', [
                'to' => $recipients,
                'subject' => $subject,
                'view' => $view,
            ]);

            return [
                'error' => false,
                'message' => 'Correo enviado correctamente',
                'data' => [],
            ];
        } catch (\Throwable $e) {
            LogCorreos::escribir('error', 'Error al enviar correo con plantilla', [
                'to' => $to,
                'subject' => $subject,
                'view' => $view,
                'error' => $e->getMessage(),
            ]);

            return [
                'error' => true,
                'message' => 'Correo NO enviado: '.$e->getMessage(),
                'data' => [],
            ];
        }
    }

    public function sendGeneric(array|string $to, string $titulo, string $contenido, ?string $urlBoton = null, string $textoBoton = 'Ver en OMNIA', array $adjuntos = []): array
    {
        try {
            $recipients = $this->filtrarCorreosValidos(is_string($to) ? [$to] : $to);

            if (empty($recipients)) {
                LogCorreos::escribir('warning', 'Intento de envío de correo sin destinatarios.', ['to' => $to]);

                return [
                    'error' => true,
                    'message' => 'Intento de envío de correo sin destinatarios.',
                    'data' => [],
                ];
            }

            Mail::to($recipients)->bcc($this->bccGestor($recipients))->send(new GenericMail($titulo, $contenido, $urlBoton, $textoBoton, $adjuntos));

            LogCorreos::escribir('info', 'Correo genérico enviado', [
                'to' => $recipients,
                'subject' => $titulo,
            ]);

            return [
                'error' => false,
                'message' => 'Correo genérico enviado correctamente',
                'data' => [],
            ];
        } catch (\Throwable $e) {
            LogCorreos::escribir('error', 'Error al enviar correo genérico', [
                'to' => $to,
                'subject' => $titulo,
                'error' => $e->getMessage(),
            ]);

            return [
                'error' => true,
                'message' => 'Correo genérico NO enviado',
                'data' => ['causa' => $e->getMessage()],
            ];
        }
    }

    public function send(array|string $to, Mailable $mailable, bool $copiaGestor = false): bool
    {
        try {
            $recipients = $this->filtrarCorreosValidos(is_string($to) ? [$to] : $to);

            if (empty($recipients)) {
                LogCorreos::escribir('warning', 'Intento de envío de correo sin destinatarios.', ['to' => $to]);

                return false;
            }

            Mail::to($recipients)->bcc($copiaGestor ? $this->bccGestor($recipients) : [])->send($mailable);

            LogCorreos::escribir('info', 'Correo enviado', [
                'to' => $recipients,
                'subject' => $mailable->subject,
                'mailable' => get_class($mailable),
            ]);

            return true;
        } catch (\Throwable $e) {
            LogCorreos::escribir('error', 'Error al enviar correo', [
                'to' => $to,
                'subject' => $mailable->subject,
                'mailable' => get_class($mailable),
                'error' => $e->getMessage(),
            ]);

            if ($this->esLimiteDeEnvioDelProveedor($e)) {
                throw new MailRateLimitException($e->getMessage(), previous: $e);
            }

            return false;
        }
    }
}
