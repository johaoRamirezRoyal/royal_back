# Scheduler de Laravel en producción (`royal-back-scheduler`)

## Problema

Las salidas automáticas de asistencia (`asistencia:cerrar-vencidas`, ver
`routes/console.php` y `AsistenciaGestionService::cerrarAsistenciasVencidas()`)
nunca se estaban marcando en el servidor, aunque el código y la declaración
`Schedule::command(...)->everyFifteenMinutes()` eran correctos.

Causa: el scheduler de Laravel (`Schedule::` en `routes/console.php`) **no hace
nada por sí solo**. Solo evalúa y dispara tareas cuando algo invoca
`php artisan schedule:run`, y eso hay que ejecutarlo cada minuto desde fuera de
la app (cron de sistema, systemd timer, etc.). En este servidor solo existía
`royal-back-queue.service` (el worker de colas de correo) — no había ningún
proceso disparando `schedule:run`, así que ninguna tarea programada corría
nunca, sin importar cuál fuera.

## Qué se implementó

Dos unidades systemd nuevas en `deploy/`, siguiendo el mismo patrón que
`royal-back-queue.service`:

- **`royal-back-scheduler.service`** — unidad `oneshot` que ejecuta
  `php artisan schedule:run` una vez.
- **`royal-back-scheduler.timer`** — dispara esa unidad cada minuto
  (`OnCalendar=*-*-* *:*:00`), reemplazando el clásico
  `* * * * * php artisan schedule:run` de crontab.

`schedule:run` en sí no ejecuta todo cada vez: revisa qué tareas declaradas en
`routes/console.php` les toca correr en ese minuto según su propia frecuencia
(`everyFifteenMinutes()`, `daily()`, etc.) y solo dispara esas.

## Instalación en el servidor

```bash
sudo cp deploy/royal-back-scheduler.service /etc/systemd/system/royal-back-scheduler.service
sudo cp deploy/royal-back-scheduler.timer /etc/systemd/system/royal-back-scheduler.timer
sudo systemctl daemon-reload
sudo systemctl enable --now royal-back-scheduler.timer
```

## Verificación

```bash
# Confirma que el timer está activo y muestra la próxima ejecución
systemctl list-timers royal-back-scheduler.timer

# Sigue los logs de cada tick (uno por minuto)
journalctl -u royal-back-scheduler -f
```

Para confirmar que `asistencia:cerrar-vencidas` específicamente corre bien,
se puede ejecutar manualmente en cualquier momento:

```bash
php artisan asistencia:cerrar-vencidas
```

### Sin acceso al servidor: el log de cron (2026-12-02)

Cada tarea que corre `schedule:run` deja líneas en `storage/logs/cron-AAAA-MM-DD.log` (el de
hoy; los de días anteriores pasan a `storage/logs/historial/` cada noche; canal
`cron`, 30 días con `LOG_CRON_DAYS`; `App\Listeners\RegistrarTareaProgramada`, que escucha los
eventos del scheduler, así que una tarea nueva queda registrada sola):

```
[2026-12-03 03:30:00] production.INFO: Empieza fotos-curso:limpiar-cache
[2026-12-03 03:30:01] production.INFO: Termina fotos-curso:limpiar-cache en 0.42 s (código 0)
[2026-12-03 04:00:00] production.WARNING: Termina CON ERROR … en 1.10 s (código 1)
[2026-12-03 04:15:00] production.ERROR: FALLA asistencia:cerrar-vencidas: QueryException: …
```

Con el scheduler andando hay líneas al menos cada 15 minutos (`asistencia:cerrar-vencidas`). Si
el archivo del día no existe o tiene un hueco mayor, nada está llamando a `php artisan
schedule:run` (este timer, o el cron del hosting si es uno compartido sin systemd). Se lee con
cualquier acceso a los archivos (FTP, administrador de archivos). Las tareas con
`withoutOverlapping()` que siguen corriendo de antes no dejan línea en ese minuto. De un fallo
solo queda la clase y el comienzo del mensaje.

### Avisos por correo (2026-12-09)

`App\Services\TareasProgramadas\AlertasTareasProgramadas` manda un correo al grupo
**SISTEMAS_TAREAS** ("Sistemas — Tareas programadas" en Administración > Correos
institucionales). Las direcciones se leen siempre de la base principal (`mysql`), porque el
scheduler es uno solo para todos los colegios. Si el grupo está vacío, no sale correo: solo
queda una advertencia en el log de cron.

- **Una tarea falla** (excepción o código distinto de 0): avisa una vez y no repite el aviso
  de esa tarea hasta que vuelva a terminar bien; en ese momento manda "Volvió a funcionar".
  Lo dispara `RegistrarTareaProgramada`.
- **El scheduler deja de correr:** cada `schedule:run` deja un latido
  (`RegistrarLatidoScheduler`, evento `CommandStarting`). El middleware
  `RevisarLatidoScheduler` (grupo `api`, solo en `terminate()`) revisa como mucho cada 5 min
  y, si el último latido tiene más de 10 min, avisa una vez; cuando vuelve el latido, avisa
  que volvió. Depende de que lleguen peticiones a la API (las terminales Hikvision mandan
  eventos todo el día). Si nunca hubo latido (desarrollo local o caché recién vaciada), no avisa.
- **No cubre el servidor caído entero** (ni PHP ni la web responden): para eso hace falta un
  monitor externo.

El estado (latido y qué se avisó) vive en la caché `file` (`storage/framework/cache`), no en
la de BD. Si se vacía esa caché (`php artisan cache:clear file`, o `cache:clear` cuando
`CACHE_STORE=file`), se pierde el latido hasta el siguiente minuto y una falla ya avisada se
puede volver a avisar. Los correos salen síncronos (no pasan por la
cola), así que también llegan si el worker de colas está caído.

## Tareas programadas (2026-12-02)

| Cuándo | Comando | Qué hace |
|---|---|---|
| cada 15 min | `asistencia:cerrar-vencidas` | Cierra asistencias con entrada sin salida cuya hora de salida ya pasó |
| 00:00 | `periodos:desactivar-vencidos` | Desactiva periodos académicos vencidos |
| 00:00 | `anio-escolar:cerrar-abrir` | Cierra el año escolar terminado y abre el que corresponde |
| 00:05 | `periodos-administrativos:sincronizar-en-curso` | Marca en curso el periodo administrativo de hoy |
| 02:00 cada 3 días | `logs-actividad:purgar-antiguos` | Borra logs de actividad de más de 90 días |
| 02:15 cada 3 días | `logs-dominio:purgar-antiguos` | Ídem en `admin_management` |
| cada hora | `noticias:enviar-diarias` | Envía el mensaje general y las noticias del día |
| cada hora | `hikvision:sincronizar-reloj` | Pone en hora las terminales Hikvision |
| 03:30 | `fotos-curso:limpiar-cache` | Borra miniaturas de fotos del curso guardadas hace más de 30 días (`storage/app/cache-fotos-curso`) |
| 17:00 | `encuestas:enviar-consolidado` | Envía el consolidado de encuestas de las reservas del día |
| 23:55 | `logs-laravel:limpiar` | Rota `laravel.log` y borra los logs vencidos (ver abajo) |

La fuente es `routes/console.php`; `php artisan schedule:list` muestra la lista vigente.

### Limpieza de logs (`logs-laravel:limpiar`)

Con `LOG_STACK=single`, `laravel.log` es un único archivo que crecía para siempre. Cada noche el
comando lo **rota** (lo mueve a `historial/laravel-AAAA-MM-DD.log`; Laravel crea otro al
escribir; uno vacío no se rota), **archiva** en `storage/logs/historial/` los logs con fecha de
días anteriores (cron, mail —en `historial/mail/`— y los rotados), de modo que en
`storage/logs` solo quedan los de hoy, y **borra** los `<nombre>-AAAA-MM-DD.log` de `storage/logs` más viejos que su
retención: la `days` de su canal `daily` (cron: 30, mail: 14) o, sin canal, `LOG_DAILY_DAYS`
(14). Lo saca de `config/logging.php`. Nunca toca un log en uso (sin fecha en el nombre), otro
archivo ni nada fuera de `storage/logs`. Para correrlo a mano: `php artisan logs-laravel:limpiar`
(`--dias=N` cambia la retención por defecto).

El servicio corre como `www-data`, el mismo usuario que escribe `storage/` desde la web: puede
rotar y borrar esos archivos. En un hosting compartido, el cron de la cuenta corre con el mismo
usuario que PHP.

## Archivos relacionados

- `routes/console.php` — declaración `Schedule::command('asistencia:cerrar-vencidas')->everyFifteenMinutes()`.
- `app/Console/Commands/CerrarAsistenciasVencidasCommand.php` — comando Artisan.
- `app/Services/AsistenciaTrabajadores/AsistenciaGestionService.php` (método `cerrarAsistenciasVencidas`) — lógica de negocio: busca marcaciones del día con entrada pero sin salida, resuelve el horario aplicable al usuario (`AsistenciaGestion::horarioAplicable`), y si ya pasó `hora_salida_esperada` marca la salida automáticamente y notifica por correo al trabajador y a RH.
- `deploy/royal-back-queue.service` — unidad hermana para el queue worker de emails; el mismo patrón `enable --now` aplica.

## Un colegio por base: los comandos recorren todas

Cada colegio tiene su propia base (`BasesDatosService::connectionsConUsuarios()`: hoy `mysql`
y `sami_hebreo`) y `schedule:run` arranca con `database.default = mysql`. Un comando que no
cambie de base solo actúa sobre ese colegio: así pasó con `periodos:desactivar-vencidos`,
que nunca desactivó los periodos vencidos de los demás.

Los comandos programados que tocan datos de un colegio usan el trait
`App\Console\Commands\Concerns\EnCadaColegio` (`return $this->enCadaColegio(fn () => ...)`),
que corre el paso una vez por base e imprime `colegio: mensaje`. Un comando nuevo de ese
tipo tiene que usarlo. No lo necesitan `logs-dominio:purgar-antiguos` (`admin_management`
es transversal) ni `hikvision:sincronizar-reloj` (ya recorre los colegios por su cuenta).
`noticias:enviar-diarias` todavía corre solo en `mysql`: pasarlo a todos los colegios
empieza a mandar correos en los demás, así que se decide aparte. Tampoco lo necesitan
`fotos-curso:limpiar-cache` ni `logs-laravel:limpiar`: trabajan sobre archivos, en una sola
carpeta para todos los colegios.
