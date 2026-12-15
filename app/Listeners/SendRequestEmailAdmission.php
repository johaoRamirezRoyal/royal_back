<?php

namespace App\Listeners;

use App\Events\RequestEmailAdmission;
use App\Mail\RequestEmail;
use App\Support\LogCorreos;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;

class SendRequestEmailAdmission implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'emails';
    public int $tries = 3;
    public int $backoff = 60; // segundos entre reintentos

    public function handle(RequestEmailAdmission $event): void
    {
        Mail::to($event->email)
            ->send(new RequestEmail($event->email, $event->token, $event->verificationCode));

        LogCorreos::escribir('info', 'Correo de admisión enviado', ['to' => $event->email]);
    }
    
    public function failed(RequestEmailAdmission $event, \Throwable $e): void
    {
        LogCorreos::escribir('error', 'Falló el envío de email de admisión', [
            'to'   => $event->email,
            'error'   => $e->getMessage(),
            'trace'   => $e->getTraceAsString(),
        ]);
    }
}