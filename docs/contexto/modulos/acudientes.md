# Acudientes (`/acudientes`, opción 175)

`AcudientesController` + `AcudientesService` (`routes/api/acudientes.php`). Frontend:
`/gestion-academica/acudientes`. Reemplaza `AcudientesAdminController` (`/acudientes-admin`, 112,
eliminado) y, en el menú, «Vinculación Estudiante - Padre» (131).

- `GET /` — `UsuariosServices::mostrarAcudientesPaginados` (tipo ACUDIENTE; con `conHijos`, los
  `hijos` activos —estudiante y vínculo— de cada fila; `hijos_count` se quitó el 2026-12-01).
  `solo_autoregistrados=1` filtra `origen_registro='admisiones'`;
  `acceso=enviado|sin_enviar` filtra por `usuarios.acceso_portal_enviado_at` (cuándo se le envió el
  correo de acceso; también ordenable); `conexion=conectados|nunca` filtra por `ultima_conexion`
  (si ya entró alguna vez al sistema general o a Admisiones). La búsqueda `s` también trae a los
  acudientes de un hijo (vínculo activo) cuyo nombre o documento coincide (`buscarPorHijo`, solo desde
  este módulo; Vinculación no la usa. Test: `BuscarAcudientesPorHijoTest`).
- `POST /`, `PUT /{id}` — documento, nombre, apellido, correo (únicos documento y correo en
  `usuarios`), teléfono. Perfil `Perfil::idParaCrear(TipoPerfil::ACUDIENTE)`. **Contraseña inicial = número de
  documento sin puntos ni espacios** (`AcudientesService::nuevo`, bcrypt de 10 rondas: lo que la
  protege es el código por correo de equipo nuevo y el límite de intentos, no el costo del hash).
  El colegio no la escribe. El correo se guarda en minúsculas.
- `PUT /estado` — `{ids, estado}`.
- `POST /importar` — creación masiva desde Excel (`AcudientesService::importarExcel`, máximo 500
  filas): A documento, B nombres, C apellidos, D correo, E teléfono, F documento del hijo. Crea
  (mismas reglas que el formulario: `AcudientesService::reglas()`), o actualiza solo las columnas
  llenas y distintas de lo guardado si el documento ya es de un acudiente (repetir los mismos datos
  no cuenta como actualizado), y vincula al hijo con
  `VinculacionAcudienteService::vincular` (ya vinculado no cuenta como error). La respuesta trae
  `vinculos` (fila, acudiente, estudiante, curso) para revisar cada vínculo nuevo: un documento de
  hijo mal escrito puede coincidir con otro estudiante y ese acudiente vería a un niño ajeno. Documentos
  comparados sin espacios ni puntos (una consulta por tipo para todo el archivo). Los acudientes
  nuevos quedan con su documento como contraseña: un hash de ~60 ms por fila, 500 filas ≈ 40 s
  (`set_time_limit(180)`). No envía el acceso al portal. Test:
  `ImportarAcudientesTest`. Reemplaza a `/vinculacion-acudientes/importar` (eliminado);
  `/usuarios/importar` queda sin botón en el frontend.
- `POST /{id}/acceso-portal` — token en `password_reset_tokens` (7 días, el de recuperar dura 60
  min) y `AccesoPortalPadresMail` (vista `emails.accesoPortalPadres`: logo, color, imagen y nombre de la
  marca del colegio; sin marca activa, OMNIA) con botón a `/password/restore?token&email&colegio=<slug>`. El slug sale de
  `ColegioAdmisionService::colegioDeLaSesion()` (colegio activo cuya connection es la de la
  petición); sin colegio responde error. Solo acudientes activos. El correo cambia según
  `estadoContrasena`: `documento` (sigue con la inicial: se la recuerda y le pide cambiarla),
  `sin_contrasena` (pide crearla) o `propia` (ya tiene; el botón sirve si la olvidó). Si el hosting llega a su límite
  de correos por hora (`MailRateLimitException`, ver `noticias.md`) responde **429**: el envío en
  lote del frontend se detiene ahí. Si el correo sale, guarda `acceso_portal_enviado_at = now()`
  (migración `2026_11_20_100000_add_acceso_portal_enviado_to_usuarios_table`, en cada base de
  colegio; rellena los envíos anteriores con los enlaces de 7 días de `password_reset_tokens`). Ese límite lo comparten todos los correos del sistema
  (códigos de inicio de sesión incluidos); por eso el frontend envía máximo 50 por lote y el
  backend corta en **100 accesos por hora por usuario** (`RateLimiter`, también 429, con su propio
  mensaje).
- Hijos: `/vinculacion-acudientes` (ver `gestion-academica.md`) acepta la 131 **o** la 175.
- Migración `2026_11_18_120000_seed_opcion_acudientes`: crea la 175 y la otorga a los perfiles con
  la 112 o la 131.

## Filtro por curso e hijos en la lista (2026-12-01)

- `id_curso` en `GET /api/acudientes`: acudientes con un hijo activo (estudiante y vínculo) en ese
  curso (`usuarios.id_curso` del hijo). Un retirado conserva su curso: por eso se mira su estado.
- `hijos` en cada fila (`conHijos`, solo desde `AcudientesController`): `[{id_user, nombre, curso}]`
  de los hijos con vínculo activo, en una consulta para toda la página.
- Test: `BuscarAcudientesPorHijoTest`.

## Índices (2026-12-01)

`estudiantes_padres` solo tenía la clave primaria y `usuarios` no tenía índice por perfil/estado
ni por curso: el conteo de hijos de cada acudiente, los hijos de la página, el filtro por curso,
la búsqueda por hijo y la Hoja de vida recorrían las tablas completas. Migración
`2026_12_01_120000_add_indices_vinculos_acudientes_y_usuarios`: `(id_acudiente, activo)` y
`(id_estudiante, activo)` en `estudiantes_padres`; `(perfil, estado)` e `id_curso` en `usuarios`.
Medido en local (972 estudiantes, 1904 vínculos, caché caliente): lista de 50 acudientes 69 → 10 ms,
búsqueda por hijo 50 → 17 ms, exportar la Hoja de vida de todos 145 → 80 ms. La Hoja de vida lee
estudiantes y acudientes con `toBase()` (filas planas, sin hidratar modelos).
