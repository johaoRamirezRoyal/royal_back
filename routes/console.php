<?php

use App\Models\Usuarios\Usuario;
use App\Services\Hikvisionattendance\hikvisionattendanceService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Cierra automáticamente las asistencias del día con entrada pero sin salida cuya
// hora_salida_esperada ya pasó (ver AsistenciaGestionService::cerrarAsistenciasVencidas).
// Cada 15 min: distintos horarios pueden tener distinta hora_salida_esperada, así que no
// alcanza con correrlo una sola vez al día.
// NOTA OPERATIVA: esto por sí solo no hace nada en producción — Laravel solo dispara tareas
// programadas cuando algo invoca `php artisan schedule:run` cada minuto. Ese disparo lo da
// deploy/royal-back-scheduler.timer + deploy/royal-back-scheduler.service (instalar y
// habilitar en el servidor), igual que ya existe deploy/royal-back-queue.service para el
// queue worker. Sin dos corridas a la vez (con el correo lento una puede durar más de 15 min);
// el bloqueo vence a los 30 min por si el proceso muere.
Schedule::command('asistencia:cerrar-vencidas')->everyFifteenMinutes()->withoutOverlapping(30);

// Avisos de llegada tarde de trabajadores: se envían pasados unos minutos de la entrada
// (AsistenciaGestionService::MINUTOS_ESPERA_AVISO_LLEGADA_TARDE), por si una terminal sin
// red manda después una marcación anterior que deja la entrada a tiempo. Sin el scheduler
// corriendo, los avisos se quedan en 'pendiente' y no sale ninguno; pasadas 2 h se marcan
// 'atrasado' sin enviarse. El bloqueo vence a los 10 min (por defecto son 24 h): si el
// proceso muere a mitad de una corrida, los avisos no quedan detenidos un día.
Schedule::command('asistencia:avisar-llegadas-tarde')->everyMinute()->withoutOverlapping(10);

// Desactiva los periodos académicos cuya fecha_fin ya pasó (ver
// PeriodoAcademicoServices::desactivarPeriodosVencidos). A diferencia del cierre de
// asistencias, fecha_fin es una fecha (no una hora), así que basta con correrlo una
// vez al día. Misma nota operativa: requiere `php artisan schedule:run` corriendo
// cada minuto en el servidor (deploy/royal-back-scheduler.timer/.service).
Schedule::command('periodos:desactivar-vencidos')->daily();

// Cierra el año escolar vigente si ya terminó y abre/activa el que corresponde según el
// calendario (A o B) configurado en Configuración académica (ver
// AnioEscolarServices::cerrarYAbrirAnioEscolar). Igual que arriba, basta una vez al día
// porque el corte es por fecha, no por hora. Misma nota operativa: requiere
// `php artisan schedule:run` corriendo cada minuto en el servidor
// (deploy/royal-back-scheduler.timer/.service).
Schedule::command('anio-escolar:cerrar-abrir')->daily();

// Marca en curso el periodo administrativo (tabla `periodos`) cuyas fechas cubren hoy (ver
// PeriodoServices::sincronizarEnCurso). Después del cierre/apertura de año. Misma nota
// operativa: requiere `php artisan schedule:run` cada minuto en el servidor.
Schedule::command('periodos-administrativos:sincronizar-en-curso')->dailyAt('00:05');

// Purga logs_actividad con más de 90 días (ver LogsActividadService::purgarLogsAntiguos).
// Laravel no tiene un ->everyThreeDays() nativo, así que se usa cron directo: corre a
// las 2am en los días del mes múltiplos de 3 (aproximación estándar de "cada 3 días" con
// cron; no es un contador desde el último run, así que el intervalo real varía un poco
// entre fin/inicio de mes). Misma nota operativa que los jobs de arriba.
Schedule::command('logs-actividad:purgar-antiguos')->cron('0 2 */3 * *');

// Purga logs_dominio (base admin_management) con más de 90 días (ver
// LogDominioService::purgarLogsAntiguos) — mismo criterio y misma cadencia que
// logs-actividad:purgar-antiguos arriba, corrido 15 min después para no competir por
// conexión con la otra purga. Misma nota operativa que los jobs de arriba.
Schedule::command('logs-dominio:purgar-antiguos')->cron('15 2 */3 * *');

// Envía por correo el mensaje general (si está activo, una vez al día) y las noticias
// programadas cuya `fecha` es hoy (ver NoticiasService::enviarPendientesDelDia) — el
// módulo de Noticias (Gestión Humana) existía como CRUD de contenido sin ningún envío
// real hasta este comando. Corre cada hora, no una vez al día: con `daily()` (00:00) una
// noticia programada para hoy pero creada después de medianoche, o un día en que el
// servidor estuvo apagado a esa hora, nunca se enviaba. Repetirlo es seguro: cada fila
// se marca como enviada (enviado_at/ultimo_envio_fecha) y no se reenvía el mismo día.
// `withoutOverlapping()`: el envío es síncrono, uno por destinatario (ver el comentario en NoticiaMail sobre por qué no
// está encolado) — probado con ~2500 usuarios activos y tardó ~3 minutos solo con el
// driver `log`; con SMTP real puede tardar bastante más, así que si el comando de una
// hora todavía sigue corriendo a la hora del siguiente disparo, no debe arrancar un
// segundo en paralelo. Misma nota operativa que los jobs de arriba.
Schedule::command('noticias:enviar-diarias')->hourly()->withoutOverlapping();

// Revisa el reloj de las terminales Hikvision de todos los colegios y les pone la hora del
// servidor si se desfasan más de 10 s (ver hikvisionattendanceService::sincronizarRelojes):
// la hora de cada marcación es la que manda la terminal. Misma nota operativa que arriba.
Schedule::command('hikvision:sincronizar-reloj')->hourly()->withoutOverlapping();

// Borra de storage/app/cache-fotos-curso las miniaturas de fotos del curso guardadas hace más de
// 30 días (cloudinary.cache_fotos_curso.dias; ver CacheFotosCurso): así una foto borrada directo
// en Cloudinary no queda para siempre. Solo archivos de esa caché; no frena las peticiones.
Schedule::command('fotos-curso:limpiar-cache')->dailyAt('03:30')->withoutOverlapping();

// Rota laravel.log (canal single: sin esto crece para siempre) a laravel-AAAA-MM-DD.log y borra los
// logs rotados más viejos que su retención: LOG_DAILY_DAYS (14) en general, la `days` de su canal
// para los diarios (cron: 30). A las 23:55, así cada archivo rotado tiene el día de su fecha.
// Solo storage/logs y solo archivos con fecha en el nombre (ver LogsLaravelLimpiarCommand).
Schedule::command('logs-laravel:limpiar')->dailyAt('23:55')->withoutOverlapping();

// A las 5 pm envía a cada responsable de una reserva de hoy el PDF consolidado de las
// encuestas respondidas en ella (ver EncuestasServices::enviarConsolidadosDelDia). Las
// reservas sin respuestas no reciben correo, y lo respondido después solo aparece en la
// descarga del módulo. Si el servidor está apagado a esa hora, ese día no se envía.
// Misma nota operativa que arriba.
Schedule::command('encuestas:enviar-consolidado')->dailyAt('17:00')->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('hikvision:wipe-all {--force} {--device=} {--all}', function () {
    $hikvisionService = app(hikvisionattendanceService::class);
    $idsConfigurados = $hikvisionService->deviceIds();

    if (! $this->option('device') && ! $this->option('all')) {
        $this->error('Debes indicar --device=<id> o --all. Dispositivos configurados: '.implode(', ', $idsConfigurados));

        return 1;
    }

    $objetivo = $this->option('all') ? $idsConfigurados : [$this->option('device')];
    $dispositivosVaciados = 0;

    foreach ($objetivo as $deviceId) {
        if (! in_array($deviceId, $idsConfigurados, true)) {
            $this->error("Dispositivo desconocido: {$deviceId}");

            continue;
        }

        $this->info("--- Dispositivo: {$deviceId} ---");

        $listado = $hikvisionService->listarEmpleadosDeDispositivo($deviceId);

        if ($listado['error']) {
            $this->error('No se pudo obtener el listado del dispositivo: '.$listado['message']);

            continue;
        }

        $empleados = $listado['data'];
        $total = count($empleados);

        if ($total === 0) {
            $this->info('El dispositivo no tiene usuarios registrados.');
            $dispositivosVaciados++;

            continue;
        }

        $this->warn("Se encontraron {$total} usuarios en el dispositivo (incluye cuentas manuales/admin si las hay):");
        foreach ($empleados as $empleado) {
            $this->line(" - {$empleado['employeeNo']}: ".($empleado['name'] ?: '(sin nombre)'));
        }

        if (! $this->option('force') && ! $this->confirm("¿Confirmas ELIMINAR estos {$total} usuarios del dispositivo {$deviceId}? Esta acción es irreversible.")) {
            $this->info('Operación cancelada para este dispositivo.');

            continue;
        }

        $resultado = $hikvisionService->eliminarTodosLosUsuariosDelDispositivo($deviceId);

        if ($resultado['error']) {
            $this->error('Error al eliminar: '.$resultado['message']);

            continue;
        }

        $this->info($resultado['message']);
        $dispositivosVaciados++;
    }

    // El flag asistenciaRegistrada solo se resetea si TODOS los dispositivos
    // configurados quedaron vacíos: si solo se vació uno de varios, el usuario
    // aún puede marcar en los demás terminales.
    if ($dispositivosVaciados === count($idsConfigurados)) {
        Usuario::where('asistenciaRegistrada', true)
            ->update(['asistenciaRegistrada' => false]);
    } elseif ($dispositivosVaciados > 0) {
        $this->warn('Solo se vaciaron '.$dispositivosVaciados.'/'.count($idsConfigurados).' dispositivos configurados: no se reseteó el flag asistenciaRegistrada (los usuarios aún pueden marcar en los demás terminales).');
    }

    return 0;
})->purpose('Elimina TODOS los usuarios registrados en uno (--device=<id>) o todos (--all) los terminales Hikvision configurados (incluye cuentas manuales/admin). Acción destructiva e irreversible — solo para limpiar registros erróneos.');

Artisan::command('clear', function () {

    $this->info('Limpiando rutas...');
    Artisan::call('route:clear');

    $this->info('Limpiando configuración...');
    Artisan::call('config:clear');

    $this->info('Limpiando cache...');
    Artisan::call('cache:clear');

    $this->info('Limpiando vistas...');
    Artisan::call('view:clear');

    $this->info('Limpiando eventos...');
    Artisan::call('event:clear');

    $this->info('Optimize Clear... ');
    Artisan::call('optimize:clear');

    $this->info('Limpiando el cache de config... ');
    Artisan::call('config:cache');

    $this->info('✅ Todo limpio correctamente');
})->purpose('Limpia cache, rutas y configuración');
