# Asistencia y Hikvision

## Servicio Hikvision (`app/Services/Hikvisionattendance/hikvisionattendanceService.php`)

- Usa ISAPI con digest auth y trabaja con varias terminales: `fanOut()` opera en todas y
  `client($deviceId)` memoiza el cliente de cada una. Las capturas biométricas van a una
  terminal puntual.
- **Las terminales están en la BD, no en el `.env`** (desde 2026-10-26). Ver "Terminales"
  abajo.
- **`GET /hikvision/getList`**: cada terminal devuelve máximo 30 usuarios por página.
  - `buscarEmpleadosEnTerminales()` pide la página 0 y después el resto en paralelo
    (`Utils::settle`): bajó de ~16 s a ~4,5 s.
  - El resultado se cachea 300 s por colegio y lista de terminales, y no se guarda si
    alguna terminal falló.
  - La caché se invalida con el middleware `OlvidarEmpleadosHikvision` (toda escritura en
    `/hikvision`) y con `hikvision:wipe-all`; `?fresco=1` la salta. Una escritura que no
    pase por esas rutas debe llamar a `olvidarEmpleadosRegistrados()`.
- Enrolar tarjeta: `CaptureCardInfo` lee del lector físico y bloquea ~10–25 s. Ese
  endpoint no aparece en la lista de capacidades ISAPI del equipo.

## Terminales (`hikvision_dispositivos`, tabla de cada colegio)

Historial completo (por qué, verificación, despliegue y problemas frecuentes):
`docs/HIKVISION_TERMINALES_2026_10_26.md`.

**Cada institución tiene sus propias terminales**: la tabla vive en la base de cada colegio
(`mysql` = Royal, `sami_hebreo` = Hebreo), no en una compartida. El listado, el alta y la
edición trabajan sobre `database.default`: la base del usuario (claim `db_connection` del JWT)
o la que el Super Admin eligió en "Bases de datos". `GET /hikvision/devices` devuelve
`institucion` (`connection` y nombre de `BasesDatosService::nombre()`) para que la pantalla
diga de quién son.

- **Una terminal (host:puerto) pertenece a una sola institución**:
  `DispositivosService` rechaza con 422 registrarla si otra ya la tiene (las instituciones
  sin la tabla migrada se saltan).
- **El webhook no adivina**: si la IP de origen es de terminales de **varias**
  instituciones (detrás de una misma IP pública, con puertos distintos),
  `resolverTenantPorIp` devuelve null y la marcación se rechaza con un warning. Esas
  terminales deben avisar a `/pushNotification/{colegio}`, que es lo recomendado para
  cualquier terminal nueva.

Cada fila es una conexión completa: `nombre`, `protocolo`, `host`, `puerto`, `usuario`,
`password` (cast `encrypted` con APP_KEY, nunca se serializa: el frontend solo recibe
`tiene_password`), `principal` y `activo`. `device_id` ("host:puerto") se recalcula al
guardar y es el id que usan el frontend, el caché de empleados y los logs.

- **El servicio carga las terminales al primer uso** (`devices()`), no en el constructor:
  el controller se crea antes de que `RestrictToHikvisionDevices` elija el colegio del
  webhook. Usa solo las activas, la principal primero. La principal es la de las capturas
  sin terminal elegida (`primaryDeviceId()`).
- **El webhook acepta las IPs de todas las terminales registradas, también las inactivas**
  (`hostsDeTenant`): una terminal desactivada (en reparación) sigue reportando marcaciones
  válidas. Eliminarla sí deja de aceptarlas.
- **APP_KEY**: una contraseña cifrada en otro entorno (un dump de producción en local) no
  se puede descifrar. El servicio la trata como vacía (la terminal sale "Sin respuesta" y
  se registra un warning) en vez de fallar; hay que volver a escribirla.
- Endpoints:
  - `GET /hikvision/devices` (gate del grupo `/hikvision`): solo las activas; con
    `?todas=1`, todas.
  - `POST /hikvision/devices`, `PUT /hikvision/devices/{id}` (contraseña vacía = conservar
    la guardada) y `DELETE /hikvision/devices/{id}` (`HikvisionDispositivosController` +
    `DispositivosService`): **solo Super Admin**, en la ruta y en el controller. Hay una
    sola principal.
- **Migración desde el `.env`** (`2026_10_26_100000_add_conexion_to_hikvision_dispositivos`):
  importa las terminales del bloque `services.hikvision.legado.{connection}` (las variables
  `HIKVISION_*` de siempre) del colegio que se migra. Las filas que solo tenían nombre y no
  están en el `.env` quedan inactivas.
  - **Con la configuración en caché, corre antes `php artisan config:cache`**, o la
    migración no ve el bloque `legado` y no importa nada (pasó en local).
  - En producción se corre solo en Royal (`mysql`): la base de Hebreo no está en
    funcionamiento allá. En local ya se corrió también en `sami_hebreo` (sin terminales).
  - Cuando esté corrida en todos, borra el bloque `legado` y las variables
    `HIKVISION_HOST/PORT/PROTOCOL/USERNAME/PASSWORD/HOSTS`.
- Siguen en el `.env`, porque no son datos de una terminal: `HIKVISION_VERIFY_SSL`,
  `HIKVISION_PASSWORD_NUMERICA` y `HIKVISION_GROUP_IDS`. Esta última va **por grupo**, no por
  perfil (`"9:2"` manda el 2 en vez del 9; `"8:"` no manda grupo), porque es la misma para
  todos los colegios. Solo cambia lo que se le envía a la terminal, no el horario.
- Test: `tests/Feature/Hikvision/DispositivosServiceTest.php`. Córrelo con `composer run
  test`: con la configuración en caché, `php artisan test` apunta a la BD real (el test
  ahora lo detecta y falla).

## Webhook de marcaciones (`POST /pushNotification/{tenant?}`)

`HikvisionController::testNotificationHikvision`. No usa JWT: `RestrictToHikvisionDevices`
solo deja pasar las IPs de las terminales y cambia `database.default` al colegio.

- Los eventos sin `employeeNoString` se ignoran; ese número es el `id_user`.
- **Se usa la hora del evento** (`dateTime`, con zona, p. ej. `2026-11-09T06:22:49-05:00`),
  no la de llegada (desde 2026-11-09, `momentoDelEvento`). Una terminal sin red guarda los
  eventos y los manda todos juntos al reconectar: ese día las marcaciones desde las 06:17
  llegaron a las 14:04 y, con la hora del servidor, todos quedaron tarde (con correo), las
  entradas se volvieron salidas y el debounce descartó marcaciones reales.
  - Se cae a la hora del servidor (warning en el log) solo si `dateTime` falta o no se
    lee, va más de 5 min adelantada o tiene más de 365 días (`DIAS_RELOJ_REINICIADO`: reloj
    de la terminal reiniciado, el evento es en vivo).
  - **Un evento de entre 7 y 365 días se descarta** (warning "Evento descartado"): es una
    terminal que estuvo apagada o sin red. Hasta el 2026-12-09 se registraba con la hora del
    servidor, como una entrada falsa de hoy que podía disparar un aviso de tardanza.
  - `fechareg` sigue siendo la hora de llegada: la diferencia con `hora_asistencia` es el
    atraso (no se loguea aparte).
  - **Reenvíos**: un evento con el mismo `serialNo` de la misma terminal (`macAddress`)
    se procesa una vez (caché de 8 días).
- **Estudiantes** (perfil 16, `registrarLlegadaTardeSiAplica`):
  - Se registra solo si pasa `configuracion_llegadas_tarde.hora_limite` (07:15 por
    defecto); a tiempo no se guarda nada.
  - Es idempotente por alumno y día. Se asume que el estudiante marca una sola vez.
  - Corre en `app()->terminating()`, después de responder a la terminal: el correo y el
    WhatsApp al acudiente la hacían esperar, y la terminal reenviaba el evento.
- **Trabajadores** (perfiles cuyo tipo no está en `TIPOS_EXCLUIDOS_ASISTENCIA`: estudiante,
  proveedor, egresado, acudiente;
  `AsistenciaGestionService::registrarMarcacion`), con un debounce de 15 s por usuario
  medido con la hora del evento (ventanas fijas), para el doble reconocimiento:
  - **La entrada es la marcación MÁS TEMPRANA del día**, no la primera en llegar: una que
    llegue después pero sea anterior la reemplaza, y la entrada vieja sigue como marcación
    (puede ser la salida). La primera en crear la fila deja el aviso de tardanza
    `pendiente`; si ya se había enviado y la nueva entrada es a tiempo, se manda la
    corrección (ver "Aviso de llegada tarde de trabajadores").
    Test: `tests/Feature/Hikvision/MarcacionAtrasadaTest.php`.
  - Toda marcación posterior se guarda en `asistencia_gestion_marcaciones` (no hay
    endpoint que la muestre, a propósito).
  - **La salida es la ÚLTIMA marcación** desde `hora_minima_salida`, la del horario del
    **día de la marcación** (no el de hoy: importa con eventos que llegan días después). El
    `UPDATE` solo reemplaza una salida anterior, así que un evento desordenado no la
    retrocede.
  - La salida automática de `asistencia:cerrar-vencidas` la reemplaza **cualquier**
    marcación real, aunque sea anterior (salió a las 15:00, el evento llegó tarde y el cierre
    ya había puesto las 16:00). En el mismo `UPDATE` se borra su observación
    (`OBSERVACION_SALIDA_AUTOMATICA`).
  - El cierre automático no toca una fila cuya entrada es a la hora de salida esperada o
    después (turno de tarde, un evento): la salida quedaría antes de la entrada. Se queda
    abierta.
- Las trazas del webhook (prefijo `[hikvision-notification]`) **no van a `laravel.log`**: van
  a `storage/logs/terminales/<colegio>/terminales-AAAA-MM-DD.log` (`App\Support\LogTerminales`).
  `<colegio>` es la carpeta de la base que eligió el middleware (`mysql` → `royal`; las
  demás, su connection). Lo de antes de saber el colegio (petición rechazada por IP, IP de
  varios colegios) va a `terminales/sin-colegio/`. Retención: canal `terminales` de
  `config/logging.php` (`LOG_TERMINALES_DAYS`, 30 días); `logs-laravel:limpiar` los archiva
  en `historial/terminales/<colegio>/` y los borra al vencer. Los errores de los services
  (p. ej. `sendError` de `registrarMarcacion`) siguen en `laravel.log`.

## `GET /asistencia-gestion`

- Filtros: `fecha`, `fecha_desde`/`fecha_hasta`, `id_nivel` (por `usuarios.id_nivel`),
  `id_usuario`, `hora_desde`/`hora_hasta` y `per_page`.
- Buscador y orden de la tabla del reporte (`filterApiBase` en el frontend): `s` busca por
  palabras, y cada una debe estar en el nombre, el apellido o el documento ("perez ana"
  encuentra a Ana Pérez; tildes y mayúsculas las resuelve la intercalación de `usuarios`,
  `latin1_swedish_ci`). `sort` acepta solo `ORDENES_LISTADO` (`id_user` = por nombre,
  `fecha_asistencia`, `puntualidad` = por hora de entrada) y `dir` asc/desc; otro valor da 422.
  Hasta el 2026-12-09 el request descartaba `s`, `sort` y `dir`: la tabla filtraba solo la
  página visible y, como el nombre viene dentro de `usuario`, buscar un nombre la vaciaba.
- **Solo con `fecha` exacta** devuelve `faltantes` (con `ultima_llegada`) y `resumen`.
- Cada fila trae `estado`, `puntualidad`, `es_tardanza` y `usuario.grupo`
  (`hikvisionattendanceService::grupoDePerfil()`: tipo de perfil y opción 171; ver
  `docs/contexto/permisos.md`).
- Otros endpoints: `POST /manual`, `DELETE /`, `GET /grafica*`, `GET /qr/token` y
  `POST /qr/marcar`. `DELETE /` y `PUT /{id}` (observación) piden la opción 63 en la ruta;
  sin ella, `GET /grafica*` solo devuelve los datos propios (como el listado).
  `GET /grafica/top-tardanzas` cuenta con `esTardanza()` (las franjas del horario), no con
  la hora límite de los estudiantes. `POST /`, `/resumen`, `/ultimos-registros` y
  `/grafica/promedio-por-usuario` se eliminaron el 2026-10-22 por no tener consumidor;
  están en git.

## Aviso de llegada tarde de trabajadores

Su configuración está en la fila única `configuracion_asistencia`:
- `notificar_llegada_tarde` es el interruptor maestro (apagado por defecto).
- `notificar_llegada_tarde_trabajador` avisa también al propio trabajador.
- `notificar_recursos_humanos` avisa a los perfiles con la opción de aviso de llegadas
  tarde (`Permiso::AVISO_LLEGADAS_TARDE_TRABAJADORES`, todo el colegio).
- `notificar_coordinador_nivel` avisa a los perfiles con `Permiso::COORDINACION_NIVEL` del
  mismo `id_nivel` y, si el trabajador es de los niveles 1 o 6, a Dirección administrativa.

Los dos últimos reemplazaron un selector libre de perfiles. Hay un tope de
`MAX_DESTINATARIOS_LLEGADA_TARDE = 30`.

- **El aviso espera unos minutos** (desde 2026-12-09): al crear una entrada tarde, la fila
  queda con `correo_llegada_tarde = 'pendiente'`. `asistencia:avisar-llegadas-tarde` (cada
  minuto, todos los colegios) envía las que llevan `MINUTOS_ESPERA_AVISO_LLEGADA_TARDE = 5`
  min (por `fechareg`), relee la entrada y, si ya no es tardanza o se apagó el aviso, deja
  el estado en `null` sin enviar nada. Motivo: con dos terminales (o terminal y QR), una sin
  red manda después una marcación anterior que deja la entrada a tiempo. **Sin el scheduler
  corriendo, ningún aviso sale**: se quedan en `pendiente`, y pasados
  `MINUTOS_MAXIMOS_ATRASO_AVISO` (2 h) se marcan `atrasado` sin enviarse. El bloqueo de
  `withoutOverlapping` vence a los 10 min (por defecto son 24 h).
- **Corrección** (desde 2026-12-09): si la marcación anterior llega después de enviado el
  aviso (`enviado`) y la entrada deja de ser tardanza, `registrarMarcacion` manda, después de
  responder, "Corrección: tu llegada no fue tarde" al trabajador y "Corrección de llegada
  tarde" a los mismos destinatarios de la configuración actual, y deja `corregido`. Si un
  correo falla, el estado vuelve a `enviado`. Una entrada que sigue siendo tarde aunque se
  adelante (07:40 → 07:30) no se corrige. Si la marcación llega justo mientras el comando
  envía el aviso, el comando mismo manda la corrección al terminar.
- **Nada sale dos veces**: el comando reclama cada aviso antes de enviarlo (pone
  `correo_llegada_tarde_at` con un `UPDATE` que solo funciona si sigue `pendiente` y sin
  fecha), porque con el correo lento una corrida puede durar más que el bloqueo de 10 min y
  arrancar otra sobre los mismos pendientes. La corrección se reclama igual (`enviado` →
  `corregido`). Un aviso reclamado cuyo proceso murió pasa a `atrasado` a las 2 h.
- `AsistenciaGestion::horarioAplicable` guarda los horarios en caché por conexión: los
  comandos con `EnCadaColegio` recorren todas las bases en un mismo proceso.

- **Marcación atrasada** (desde 2026-11-09): si una marcación de la terminal (`QR = 0`) llegó
  más de `MINUTOS_MAXIMOS_ATRASO_AVISO = 120` min después de hecha (`fechareg` frente a
  `hora_asistencia`), la tardanza se registra pero no se avisa: `correo_llegada_tarde =
  'atrasado'`. Con estudiantes, el webhook pasa `notificar: false` a
  `LlegadasTarde::agregarLlegadaTarde` (no se avisa al acudiente). Registros manuales y por
  QR no se afectan.
- **Revocar** (`POST /asistencia-gestion/{id}/revocar`): solo una tardanza real
  (`esTardanza()`, si no 422). Después de responder se le manda al trabajador un correo
  "Llegada tarde revocada" con la fecha, la hora y el motivo (la observación) si lo hay; si
  falla, solo queda en el log.

## Reloj de las terminales

`hikvision:sincronizar-reloj` (cada hora, todos los colegios) lee `GET /ISAPI/System/time`
de cada terminal activa y, si se desfasa más de `SEGUNDOS_TOLERANCIA_RELOJ = 10` s del
servidor, le pone la hora del servidor (`PUT`, `timeMode` manual, conserva su `timeZone`).
No usa NTP: las terminales están en la red interna y no se sabe si alcanzan un servidor NTP.
`--solo-revisar` solo mide. El resultado queda en caché 1 día y sale en
`GET /hikvision/devices` como `reloj` (`desfase_segundos`, negativo = atrasada; `corregido`;
`error`; `revisado_at`), que la pantalla de Terminales muestra.

- Medido el 2026-11-09 (desde un equipo local): las tres terminales de Royal iban 22, 33 y
  67 s atrasadas. El "atraso" de ~20 s que se veía en los eventos era el reloj, no la red.

## QR de portería

- `POST /asistencia-gestion/qr/salir-pantalla` (opción 63 o 148, `intentos:5,15`): valida
  `password` contra la contraseña de la sesión (`Hash::check` con `usuarios.pass`); 422 si no
  coincide. El frontend lo pide para salir de la pantalla completa del QR, que queda 24/7 en
  portería con la sesión de quien la abrió.
- `GET /asistencia-gestion/qr/token` (opción 63 o 148, la 148 da solo la pantalla): token `"{ventana}.{firma}"` que cambia
  cada 30 s, con HMAC sobre `app.key` y `database.default` (el QR de un colegio no sirve
  en otro). No guarda estado.
- `POST /asistencia-gestion/qr/pase` (`{token}`, **público**, `throttle:asistencia-pase`, 60/min
  por IP): quien escanea sin sesión cambia el token por un pase
  `"{unix del escaneo}.{nonce}.{firma}"` que vale 10 min (`VIGENCIA_PASE_QR`), lo que tarda el
  login con OTP. No marca nada. El pase es **de un solo uso** (`consumirPaseQr`, en caché): un
  enlace reenviado por chat no marca a nadie más (409).
- `POST /asistencia-gestion/qr/marcar` (`{token}` o `{pase}`, cualquier usuario con sesión,
  `throttle:asistencia`: 10/min **por usuario**, no por IP, porque todo el personal sale por
  la IP del colegio):
  - El token vale 3 ventanas (~90 s); el pase, 10 min y una sola vez.
  - El usuario sale de la sesión. La hora es `now()` con token y la del escaneo con pase.
  - Orden: firma/vigencia → red → perfil → gastar el pase (409 si ya se usó) → debounce de
    60 s por usuario → `registrarMarcacion` con `QR = 1`.
  - El uso único y el debounce viven en la caché (`Cache::add`): con varios servidores, la
    caché tiene que ser compartida (`database`/`redis`, no `file`).
- `ASISTENCIA_QR_REDES` (lista de CIDR) limita las redes desde donde se puede marcar. Usa
  `$request->ip()`: detrás de un proxy, configura los proxies de confianza. Sin esa
  restricción, un token se puede reenviar en vivo durante ~90 s (un pase, a una sola persona).

## Escaneo de carnets (`POST /llegadas-tarde/escanear`)

- Opción 99 o 101. El código de barras CODE 128 del carnet es el **documento** del
  estudiante.
- Aplica la misma regla que el webhook y responde `a_tiempo`, `registrada` (con el total
  del periodo y `limite_alcanzado`) o `ya_registrada`. Responde 404 si no hay estudiante
  y 422 si está inactivo.
- Los correos salen en `terminating()`, así la estación no espera entre un carnet y otro.
- El registro manual `POST /llegadas-tarde` también exige la 99 o la 101 desde el
  2026-10-22; `LlegadaTardeRequest::authorize` devuelve `true`, así que el permiso lo da
  la ruta.
- WhatsApp: `docs/whatsapp-llegadas-tarde.md`.
