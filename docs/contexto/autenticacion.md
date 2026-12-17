# Autenticación

## JWT en cookie

1. El login genera un JWT con los claims `system`, `user_id`, `nombre`, `apellido`,
   `correo` y `perfil`.
2. El JWT se guarda en una cookie httpOnly: `token` (sistema general) o
   `admissions_token` (admisiones). Estas dos cookies **no** se encriptan
   (`encryptCookies(except: [...])` en `bootstrap/app.php`).
3. `JwtFromCookie` (agregado al inicio del grupo `api`) lee la cookie y pone
   `Authorization: Bearer`.
   También fija `database.default` con el claim `db_connection` del token que queda en ese header,
   venga de la cookie o del cliente (desde 2026-12-16; antes solo de la cookie, y un token de otro
   colegio mandado por header se resolvía en la base de Royal, con el usuario de su mismo id).
4. `auth` (`Authenticate`) responde 401 en JSON; `system` (`ValidateSystem`) responde 403
   si el claim `system` no coincide.

- `JwtService` es un singleton (`generateToken($user, $system, $extraClaims)`,
  `generateAdmissionsToken`, `refreshToken`, `invalidateToken`, `getPayload`,
  `authenticate`).
- `generateToken` guarda `usuarios.ultima_conexion` y `ultima_ip` en todo login del sistema
  general (contraseña, código de equipo nuevo, Google), salvo con llave maestra (es soporte, no el
  usuario). Antes del 2026-11-23 solo lo hacía Admisiones y el módulo Acudientes mostraba «Nunca».
- Las cookies se crean con el trait `HasAuthCookie`:
  `makeCookie($token, $nombre, $minutes = 1 día)`.
- `config/jwt.php`: `ttl` 60 min, `refresh_ttl` 14 días.
- `UsuarioResource` (respuesta de `/auth/check` y del login) incluye `foto_perfil`, para
  que el frontend no tenga que pedir `/info-perfil` solo por el avatar, y `carpeta_archivos`:
  la carpeta raíz del colegio de la sesión en Cloudinary, con la que el frontend arma las URLs
  de los archivos (ver `infraestructura.md`, "Carpeta raíz por colegio").
- `AuthServices` es delgado: solo cubre el registro y los dispositivos confiables. El
  resto (login, check, tokens) sigue en `AuthController`/`JwtService`.

## Login multi-colegio y portal para padres

- `AuthServices::resolverUsuarioMultiTenant` busca el correo base por base
  (`connectionsConUsuarios`). El correo **no es único** entre bases (los acudientes usan
  gmail, hotmail...): si la contraseña o el estado no coinciden en una, sigue con la siguiente.
- `POST /auth/login` acepta `colegio` (slug de `colegios_admision`, el portal para padres
  `/:colegio/padres` del frontend): busca solo en la base de ese colegio (404 si el slug no
  existe) y responde 403 si el usuario no es de tipo ACUDIENTE.
- `usuarios.correo` tiene índice (`2026_11_13_100000_add_index_correo_to_usuarios_table`, en
  todas las bases con usuarios).
- Marcas: la identidad vive en `marcas` (`2026_11_13_110000_create_marcas_table`).
  `marcas_dominio` = dominio → marca y `colegios_admision` = slug → marca (`id_marca`).
  CRUD en `MarcaService`/`MarcaController` (`/branding/marcas`, con sus `dominios[]`);
  `MarcaDominioService` solo resuelve. El branding por slug sale de `colegio->marca`. Las
  columnas de identidad viejas de las dos tablas siguen ahí sin usarse; se borran aparte.
- Marca: si el dominio del correo no tiene marca, `MarcaDominioService::resolverPorCorreo`
  usa la del colegio de la base de la sesión (`colegios_admision.connection`). Sin sesión
  (vista previa del login, comandos) no hay respaldo.
- Recuperar contraseña (`/auth/password/restore`, `validate-token`, `update-password`) acepta
  el mismo `colegio`: cambia a la base de ese colegio, no exige `@royalschool.edu.co` y el
  enlace del correo lleva `colegio` (`PasswordRestore` → `PasswordRestoreEmail`). Sin slug
  (personal), la base sale del dominio institucional del correo y solo acepta esos dominios.
- **Dominios institucionales** (Google Workspace): un solo mapa dominio → base,
  `BasesDatosService::BASE_POR_DOMINIO` (`royalschool.edu.co` → `mysql`,
  `playandlearn.edu.co` → `sami_play`, `colegiohebreounion.edu.co` → `sami_hebreo`). Lo usan:
  - Entrar con Google (`callbackGoogle`): el dominio decide la base donde se busca el usuario, y
    el token lleva esa base. Un dominio fuera del mapa → `?error=dominio_invalido`. **Solo entra
    quien ya existe** → si no, `?error=usuario_no_registrado` (desde 2026-11-20; antes se creaba
    solo con perfil Operativo y un estudiante con correo del colegio entraba como personal).
    Socialite va `stateless()`, así que el `state` anti-CSRF lo pone `redirectToGoogle` en la
    cookie cifrada `google_oauth_state` (10 min, `SameSite=Lax`) y `callbackGoogle` lo compara
    con `hash_equals`; si no coincide → `?error=google_auth_failed` (desde 2026-12-02). Prueba:
    `tests/Feature/Auth/GoogleStateTest.php`. El frontend abre todo esto en una ventana emergente.
  - Crear/editar usuarios (`RegistrarUsuarioRequest`, `ActualizarUsuarioRequest`) y recuperar
    contraseña sin slug: `ends_with` con los dominios del colegio de la sesión
    (`arrobasDeLaSesion`).
  - **No hay registro público.** `POST /api/auth/register` se quitó el 2026-12-15: creaba sin
    sesión un usuario activo con cualquier `perfil`. Los usuarios se crean con
    `POST /api/usuarios` (opción Usuarios). Prueba: `tests/Feature/Auth/SinRegistroPublicoTest.php`.
  - Colegio o dominio nuevo = su línea en el mapa (y su connection en `CONNECTIONS`).
- Portal para padres (`PortalPadresController`, solo tipo ACUDIENTE; un id de estudiante se
  valida contra `estudiantes_padres` activo y responde 404 si no es su hijo):
  - `GET /portal-padres/hijos`: hijos activos (id, nombre, apellido, curso; sin documento).
  - `GET /portal-padres/hijos/{id}/semana`: `llegadas` (historial completo; el listado del
    acudiente en `/llegadas-tarde` deja solo la última por hijo) y `asistencias` (excepciones en
    clases dictadas).
  - No devuelven documento, observaciones, la nota libre del personal (`observacion`), soportes
    ni correos.
- El slug del portal se valida en un solo lugar: `ColegioAdmisionService::colegioConUsuarios`
  (colegio activo cuya base tiene usuarios), que usan el login y recuperar contraseña.
- `UsuarioResource` trae `imagen_marca` (foto de la marca para el friso del portal).
- Cambio completo y despliegue: [`../PORTAL_PADRES_Y_MARCAS_2026_11_13.md`](../PORTAL_PADRES_Y_MARCAS_2026_11_13.md).

## Intentos fallidos (`LimitarIntentosFallidos`, alias `intentos`)

Middleware para rutas que piden contraseña: `->middleware('intentos:5,15')` = 5 fallos
(respuestas 401 o 422) y 15 min de bloqueo (429 con mensaje en español y `Retry-After`). Un
acierto reinicia la cuenta. La clave es ruta + IP + cuenta (el `user` del body o el usuario de
la sesión): nadie bloquea la cuenta de otro desde su equipo. No tiene tope global por IP.
Lo usan `POST /auth/login` y `POST /asistencia-gestion/qr/salir-pantalla`. Test:
`tests/Feature/LimitarIntentosFallidosTest.php`. Para una ruta nueva de contraseña, úsalo en
vez de `throttle` (que cuenta todas las peticiones, también las buenas).

## Verificación de equipo nuevo (`dispositivos_confiables`)

Solo aplica al login del sistema general; admisiones e instituciones tienen su propio OTP.

- `login()` compara la cookie `device_token` (sha256 contra `dispositivos_confiables`).
  - Si coincide, otorga la sesión como siempre, incluido el SSO silencioso a SAMI. Ese SSO es
    solo para la base `mysql` (SAMI es de Royal School) y nunca para acudientes: al personal de
    los otros colegios no se le manda su contraseña a SAMI.
  - Si no, responde **200** con `data.requires_otp: true`, un token de pausa
    (`auth_login_pending_{token}`, 15 min) y un código de 5 dígitos
    (`auth_login_otp_{token}`, 5 min) enviado por correo.
- `POST /api/auth/login/verify-otp` (`token`, `code`): máximo 5 intentos. Si el código es
  válido, registra el dispositivo y pone la cookie `device_token` por **90 días**. No
  repite el SSO de SAMI, porque la contraseña solo viaja en el `login()` original.
- `POST /api/auth/login/resend-otp`: máximo 3 envíos en 5 minutos por usuario.
- Ambos endpoints son públicos.
- En local se puede apagar con `APP_ENV=local` **y** `AUTH_DEVICE_OTP=false`. Con
  `MAIL_MAILER=log`, el código queda en `storage/logs/mail/`.

## Super Admin en la base de otro colegio (`SwitchActiveConnection`)

- El `id_user` de la sesión es de su base de origen. Con otra base elegida en "Bases de datos", la
  petición sigue como la cuenta de Super Admin **activa con el mismo correo** en esa base
  (`BasesDatosService::superAdminPorCorreo`): así `$request->user()->id_user` existe allí y es suyo.
  Antes fallaba la FK al guardar o, si el id era de otra persona, quedaba ella como autora.
- Sin esa cuenta solo se consulta: cualquier método que no sea de lectura responde 403.
- **Lista de administradores** (`ADMIN_MANAGEMENT_EMAILS`, `RestrictToAdminEmails::autorizado`): además del
  correo, la sesión tiene que haberse iniciado en la base del dominio de ese correo (claim
  `db_connection` del token). Sin eso, un Super Admin de otro colegio se ponía un correo de la lista y
  administraba todos. Un correo sin dominio institucional en la lista no sirve.
- `admin-management`, `branding` y `auth` (menos `auth/check`) conservan el id de origen: con él se
  guarda la base elegida, y sin eso no se podría volver a la propia.

## Llave maestra (`llaves_maestras`, connection `admin_management`)

Un Super Admin genera una llave de un solo uso para entrar como otro usuario sin su
contraseña (para soporte).

- La tabla vive en `admin_management`, transversal a los colegios, así que **no tiene FK**
  a `usuarios` y guarda `connection_objetivo`. Solo se guarda el hash.
- `LlaveMaestraController` (`/api/admin-management/llaves-maestras`) exige perfil 1 **y**
  un correo de `ADMIN_MANAGEMENT_EMAILS` (middleware `admin.access`, `RestrictToAdminEmails`),
  en la ruta (grupo `/admin-management`) y en el controller. Prueba:
  `tests/Feature/AdminManagement/LlaveMaestraAccesoTest.php`.
- `POST /api/auth/master-key/redeem` es público, con límite de 10 intentos en 10 minutos
  por IP. No lee ni escribe `device_token` y no hace SSO. El JWT resultante lleva
  `via_llave_maestra: true` y `generado_por`, que `AuthController::check()` devuelve para
  que el frontend muestre su aviso.
- `revocar()` no borra la fila: pone `expira_en = now()` para conservar la auditoría.
- **Una sola llave vigente por cuenta**: `generar()` devuelve `LLAVE_VIGENTE` (el
  controller responde 409) si la cuenta destino ya tiene una llave sin usar y sin vencer;
  hay que usarla, esperar los 10 minutos o revocarla. El chequeo y el insert van dentro de
  `Cache::lock("llave_maestra_generar:{connection}:{id_user}")` para que dos peticiones
  simultáneas no generen dos.
- **Una sola sesión por llave a la vez por cuenta**: `redimir()` marca en caché
  `llave_maestra_sesion:{connection}:{id_user}` (`Cache::add`, dura `jwt.ttl`). Si ya existe,
  devuelve `SESION_ABIERTA`, no consume la llave y el canje responde 409. `logout` la libera
  si el token tenía `via_llave_maestra`. Si la sesión se pierde sin logout (borrar cookies),
  la cuenta queda bloqueada para otra llave hasta que venza el TTL; para liberarla a mano,
  `Cache::forget` de esa clave o «Cerrar sesión» en la página de sesiones.
- **Sesiones en curso y cerrarlas**: `GET /llaves-maestras/sesiones` lista las llaves cuya
  marca sigue en caché; `DELETE /llaves-maestras/sesiones/{id}` la borra. La marca guarda el
  id de la llave y el token el claim `llave_maestra_id`; `JwtFromCookie::cortarSesionCerrada`
  los compara en cada petición y, si no coinciden, invalida el token y quita el header (401).
  Lee el token con el mismo parser que el guard.
- **El JWT solo se acepta en el header `Authorization`** (`AppServiceProvider` deja solo
  `AuthHeaders` en el parser de tymon; `JwtFromCookie` arma el header desde la cookie). Un
  token en `?token=` o en un campo `token` del cuerpo ya no autentica.
  Limpiar la caché cierra estas sesiones.

## Máximo de dispositivos por cuenta (`SesionesActivasService`)

- Login normal del sistema general: máximo `SesionesActivasService::MAXIMO` (4) sesiones a la
  vez por cuenta. Al entrar en una de más, se cierra la más antigua.
- `JwtService::generateToken` le pone a cada token un claim `sid` y lo registra en caché
  (`sesiones_activas:{connection}:{id_user}` = `activas` y `cerradas`, con lock). Los tokens
  de llave maestra y de admisiones no llevan `sid` ni cuentan.
- `JwtFromCookie::cortarSesionCerrada` corta un token cuyo `sid` está en `cerradas`;
  `logout` lo quita de `activas`.
- Vive en caché porque el deploy por FTP no corre migraciones. Solo se rechaza lo que está en
  `cerradas`, así que limpiar la caché no saca a nadie: solo reinicia el conteo (y una sesión
  ya cerrada vuelve a servir hasta que venza).
- Prueba: `tests/Feature/Auth/SesionesActivasTest.php`.

## Página de acceso en el navegador (`PaginaAccesoNavegador`)

Si alguien abre una ruta de la API en el navegador, un 401, 403, 404 o 503 se muestra
como una página con el diseño de OMNIA (`resources/views/errores/acceso.blade.php`). Los
textos están en `AVISOS` del middleware.

| Código | Botón |
|---|---|
| 401 | login del frontend (`FRONTEND_URL`) |
| 403 | `/home` del frontend |
| 404 | login del frontend |
| 503 (`MANTENIMIENTO`) | "Volver a intentar" (recarga la misma dirección; conserva `Retry-After`) |

- Es el middleware más externo del grupo `api`, así que cubre todas las fuentes de esos
  códigos sin tocarlas. Un middleware o controller nuevo que responda 401/403/404 queda
  cubierto solo.
- **Las rutas que no existen** no pasan por el grupo `api`: su 404 lo convierte el
  `respond()` de `bootstrap/app.php` con `PaginaAccesoNavegador::pagina()`, solo cuando no
  hubo ruta, para no convertirlo dos veces.
- **Solo actúa si `Accept` pide `text/html` de forma explícita.** `apiFetch` (con
  `application/json`), `fetch()` sin cabeceras y las imágenes (`*/*`) siguen recibiendo
  JSON. No lo cambies por `acceptsHtml()`, que también acepta `*/*`.
- Test: `tests/Feature/PaginaAccesoNavegadorTest.php`.

## Admisiones: en nombre de qué acudiente actúa una petición

- `AdmissionsController::acudienteDeLaSesion($request, $campo)`. Para un acudiente es el
  usuario de la sesión, y lo que traiga el cuerpo se ignora. Para el personal en modo
  admin (token de `TokenExchangeController`, `source=token_exchange`) es el `acudiente_id`
  firmado en el token; si no viene, se toma el del cuerpo.
- Lo usan crear inscripción (`POST /admisiones/inscripcion`) y listar las del acudiente
  (`POST /admisiones/inscripcion/usuario`). Antes tomaban el id del cuerpo: cualquiera
  podía crear o ver inscripciones de otro acudiente.
- Test: `tests/Unit/AdmisionesAcudienteSesionTest.php`.
- **Un acudiente solo toca sus propias inscripciones**: middleware
  `inscripcion.acudiente` (`App\Http\Middleware\InscripcionDelAcudiente`) sobre `/admisiones`
  y `/compartido`. El modo admin (token_exchange) pasa: su permiso lo revisó el puente.
  - **Una sesión del sistema general necesita una opción de `Permiso::ADMISIONES_PERSONAL`**
    (22, 167–170) en todo `/compartido`, menos `anio-academico/*`, que usan otros módulos.
    Hasta 2026-12-17 bastaba la sesión: un docente, un acudiente del portal o un estudiante
    leía cualquier inscripción con su historia clínica y las citas de psicología.
  - Cada ruta declara en `REGLAS` qué campos traen ids y de qué tabla (también listas como
    `familiares.*.id_inscripcion` y el `codigo`/`public_id`); todos deben llevar a
    inscripciones con `id_usuario_registro` = el acudiente. Historia clínica se resuelve por
    sección (`HISTORIA_CLINICA`).
  - Una ruta que no esté en `REGLAS` queda **prohibida** para el acudiente (citas,
    listados de psicología, correo informativo...). Una ruta nueva que use la página del
    acudiente debe agregarse ahí, o le responderá 403.
  - Historia clínica repite la regla en `HistoriaClinicaController::middleware()`, también
    para el modo admin. `PermisosPerfil::esAcudiente()` distingue al acudiente de
    admisiones del personal que entró por el puente (`source = token_exchange`).
  - El estado solo puede pasar a PENDIENTE (enviar la admisión). Quién lo cambió
    (`updated_by`) sale de la sesión, no del cuerpo.
  - Las escrituras (POST/PUT/DELETE) dependen del **estado actual** de la inscripción
    (`estadosDe`): datos generales solo en BORRADOR o PENDIENTE; historia clínica
    (`compartido/historia-clinica/*`) solo en EN REVISION (PSICOLOGIA). Si no, 409 con
    "recarga la página". Así, si el personal cambia el estado desde Reportes con la página
    del acudiente abierta, lo que este guarde después no se aplica. Las lecturas y la
    creación de inscripciones (`SIN_CONTROL_DE_ESTADO`) no se revisan. Es la misma regla
    que `isLocked`/`isPsicoLocked` en el frontend (`DetailView`): deben coincidir.
  - Los documentos que sube el colegio (`DOCUMENTOS_DEL_COLEGIO`: 24 Recomendación de
    Coordinador, 20 Recomendación Psicólogo) no los puede subir ni borrar el acudiente.
  - Test: `tests/Unit/InscripcionDelAcudienteTest.php`.
- **`/api/compartido` y las dos cookies**: `JwtFromCookie::tokenCompartido` usa la cookie del
  sistema de la página que llama (header `X-Sistema`, que pone `apiFetch` del frontend).
  Sin header, primero la de admisiones. Antes siempre prefería la de admisiones: con una
  sesión de acudiente abierta en el mismo navegador, Reportes de admisiones (personal)
  hablaba como ese acudiente y `inscripcion.acudiente` le negaba cambiar el estado. Test:
  `tests/Unit/JwtFromCookieCompartidoTest.php`.

