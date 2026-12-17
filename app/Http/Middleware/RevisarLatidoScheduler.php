<?php

namespace App\Http\Middleware;

use App\Services\TareasProgramadas\AlertasTareasProgramadas;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Revisa que el scheduler siga corriendo y avisa por correo si no (AlertasTareasProgramadas). Va en
 * las peticiones porque el scheduler detenido no puede avisar solo; las terminales Hikvision mandan
 * eventos todo el día, así que hay peticiones aunque nadie use OMNIA. Corre en terminate(), después
 * de entregar la respuesta, y como mucho cada 5 minutos.
 */
class RevisarLatidoScheduler
{
    public function __construct(private AlertasTareasProgramadas $alertas) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $this->alertas->revisarLatido();
        } catch (\Throwable) {
            // Una caché ilegible no debe tumbar nada: la revisión se reintenta en la siguiente petición.
        }
    }
}
