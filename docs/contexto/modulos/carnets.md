# Carnets institucionales (`/carnets`)

Carnets de estudiantes (perfil 16) y trabajadores (todo perfil activo salvo acudiente 6,
proveedor 17 y egresado 28: `CarnetService::PERFILES_SIN_CARNET`). Controller
`Carnets\CarnetController`, service `Carnets\CarnetService`, rutas `routes/api/carnets.php`.

- **`detalle`** (la línea bajo el nombre): el **nivel** del usuario, estudiante o trabajador
  (`usuarios.id_nivel` → `nivel.nombre`: Preescolar, Primaria, Secundaria, Administrativo…).
  No es el curso ni el perfil. El filtro por curso sigue usando `usuarios.id_curso`.

- **Permiso**: opción 144 "Carnets institucionales" (módulo 10, Carnet), en la ruta y en el
  controller (`HasMiddleware`, `except: mio`). La migración `seed_opcion_carnets` no la otorga
  a nadie: se asigna desde `/permisos`. Usa id explícito y falla si el 144 está ocupado.
- **Tabla `carnets`**: una fila por carnet impreso (`version` 1, 2, ...), con `estado`
  `IMPRESO` (o `REIMPRESO`) → `ENTREGADO` → `PERDIDO`/`ANULADO` (los dos últimos son finales; reglas en
  `CarnetService::TRANSICIONES`, test en `tests/Unit/Carnets`). Sin FK a `usuarios`.
  - `REIMPRESO`: la versión 2 en adelante (quien ya tenía carnet). Se comporta igual que
    `IMPRESO`; `CarnetService::POR_ENTREGAR` agrupa los dos. Migración
    `add_reimpreso_to_carnets_estado` (amplía el enum).
  - `POST /emitir {ids}`: crea la versión siguiente de cada uno (IMPRESO si es la primera,
    REIMPRESO si no) y anula la vigente (por entregar o ENTREGADO). Todos deben tener foto (si no, 422 con los nombres). Devuelve lo
    que se dibuja en cada carnet; el frontend imprime con eso.
  - `PUT /{id}/estado` solo sobre el último carnet del usuario. `PUT /entregar {ids}`
    entrega en lote el último carnet por entregar (IMPRESO o REIMPRESO) de cada `id_user` (los demás se omiten).
  - **`carnet_movimientos`**: cada estado por el que pasa un carnet (impresión, anulación
    automática al reimprimir, entrega, pérdida, anulación) con fecha, quién y observación.
    `carnets` solo guarda el último cambio (`fecha_estado`, `id_usuario_estado`): al entregar
    y luego anular se perdía quién entregó. Lo escribe `registrarMovimiento` en `emitir`,
    `cambiarEstado` y `entregar`, dentro de la misma transacción; **un cambio de estado nuevo
    tiene que pasar por ahí**. `GET /usuario/{id}/historial` trae `movimientos` por versión.
    La migración llenó los carnets que ya existían con lo que se sabía: de los entregados y
    luego anulados o perdidos no hay quién entregó (`id_usuario` null). Test en
    `tests/Unit/Carnets/CarnetMovimientosTest.php`.
- **Foto**: es `usuarios.foto_carnet` (la legada). `POST /usuario/{id}/foto` y
  `POST /fotos` (lote, `fotos[]`, máx. 20 por petición por `max_file_uploads`) suben a
  `carnets/` en el disco de uploads (en Cloudinary, `<carpeta del colegio>/carnets/`; ver
  `infraestructura.md`, "Carpeta raíz por colegio"). `foto_carnet` guarda la ruta relativa a esa
  carpeta. El lote asigna por nombre de archivo = documento
  (`documentoDeArchivo` quita extensión y separadores); si el documento no existe o lo
  tienen varios usuarios activos, lo reporta en `sin_asignar`. Al reemplazar, solo se borra
  la foto anterior si estaba en `carnets/`: las legadas pueden usarse en otra parte.
  `DELETE /usuario/{id}/foto` deja `foto_carnet` en NULL con la misma regla para el archivo
  (422 si no tiene foto).
  - Las fotos de `carnets/` y las legadas (en la raíz del colegio) son **privadas** en Cloudinary
    (`authenticated`). El frontend las pide a `GET /api/public/{foto_carnet}?w=`, que redirige a
    la URL firmada. Ver `infraestructura.md`, «Archivos privados en Cloudinary».
- **Código de barras**: CODE 128 del documento, el mismo que lee "Escanear carnets" de
  Llegadas tarde.
- `POST /vista-previa {ids}`: lo que saldría impreso, **sin emitir**. Mismas validaciones que
  `emitir` (`usuariosParaImprimir`: activos, que lleven carnet y con foto; si no, 422) y mismos
  datos, con `carnet` en null (el dibujo no lo usa).
- `GET /mio` (sin opción): carnet digital del usuario en sesión, `data: null` si su perfil
  no lleva carnet. La vigencia sale de `AnioEscolarServices::obtenerUltimoAnioEscolar`. Trae
  además `foto_url`: la URL directa de la foto (en Cloudinary, firmada), con la que el frontend
  arma el PNG del carnet; por `/api/public` no puede (la redirección con cookie choca con CORS).

## Plantillas (`/carnets/plantillas`, `CarnetPlantillaController`)

Mismo modelo que las plantillas de cumpleaños (`docs/contexto/modulos/noticias.md`): imagen de
fondo + `elementos` en fracciones de la imagen. Tabla `carnet_plantillas`, service
`CarnetPlantillaService`.

- **Una en uso por tipo** (`estudiante` | `trabajador`): activar una desactiva las demás de su
  tipo (`activo` = en uso). Sin plantilla en uso, el frontend imprime el diseño por defecto.
- **El servidor no compone imágenes** (a diferencia de cumpleaños): el frontend dibuja el
  carnet en SVG con estas medidas. `CarnetService` manda en cada carnet (`emitir`, `mio`) la
  plantilla en uso de su tipo (`enUso()`) y `nombres` (el nombre en cada formato, con
  `CumpleanosImagen::formatearNombre`, que limpia los apellidos "." legados).
- `elementos`: `nombre`, `detalle`, `documento`, `vigencia` (textos con las reglas del nombre
  de cumpleaños + `visible`, `prefijo` de hasta 30 caracteres y `ajustar`, que lo parte en
  líneas en el frontend), `foto` (la de cumpleaños) y
  `barras` (centro, ancho/alto en fracción del ancho, color, `fondo` blanco, `visible`).
  `normalizar` reutiliza `CumpleanosImagen::normalizar` para textos y foto (test en
  `tests/Unit/Carnets`).
- Valores por defecto (`ELEMENTOS_DEFECTO`, iguales en el frontend): textos en `#0f172a` y el
  detalle en `#55627a`, neutros, no los de una institución.
- Imagen: vertical con la proporción del carnet (54 × 85,6 mm, ±3 %), 400–3000 px, hasta 5 MB,
  en `carnets/plantillas/`.
- `GET /carnets/fuentes` y `/fuentes/{archivo}`: las tipografías de cumpleaños **sin opción**
  (el carnet digital de cualquiera las necesita); las de `/noticias/cumpleanos` piden la 69.

## Entrega por el director de grupo (opción 146)

- `PUT /api/cursos/mi-curso/carnets/entregar {ids}` (CursosController, ruta y controller con la
  146): el director marca entregados los carnets por entregar de los estudiantes de su curso;
  los demás ids se ignoran. Usa `CarnetService::entregar`, así que el movimiento queda igual
  que al entregar desde Carnets.

## Solicitudes de carnet (opción 147)

- Tabla `carnet_solicitudes`: `tipo` `PERDIDA` | `DANO` | `CAMBIO_DATOS` | `OTRO` (`CarnetService::TIPOS_SOLICITUD`;
  con `OTRO` la `observacion` es obligatoria, `required_if` en `store`; el enum se amplió con
  `2026_12_10_120000_add_otro_tipo_carnet_solicitudes`, solo MySQL;
  `PRIMERA_VEZ` sigue en el enum solo por historial), `estado` `PENDIENTE` → `ATENDIDA` | `RECHAZADA`,
  quién la pidió (`id_solicita`) y quién respondió. `CarnetService::solicitar` exige: que lleve
  carnet (`poblacion`), que **ya tenga impreso el primero** (una fila en `carnets`: el primero lo
  imprime la 144 sin solicitud) y **una sola PENDIENTE por persona**.
- `CarnetSolicitudController` (archivo aparte porque `CarnetController` exige la 144 en todo):
  - con la **147**: `POST /carnets/solicitudes {tipo, observacion?, id_user?}` (sin `id_user`, la
    propia; con él, solo si el estudiante está hoy en el curso que dirige, vía
    `CursosServices::estudiantesDeMiCurso`) y el **seguimiento**: `GET /carnets/solicitudes/mias` (las
    del carnet propio) y `GET /carnets/solicitudes/mi-curso` (las de los estudiantes del curso que
    dirige), de la más reciente a la más antigua, con quién respondió, cuándo y la respuesta;
  - con la **144**: `GET /carnets/solicitudes?estado=` (paginado) y `PUT /carnets/solicitudes/{id}
    {estado: ATENDIDA|RECHAZADA, respuesta?}` (solo sobre una PENDIENTE).
  - con la **230** ("Carnets — Reportar carnets de estudiantes", coordinación): el mismo `POST`
    con `id_user` de **cualquier estudiante activo** (`CarnetService::esEstudiante`; la 230 no
    alcanza para el carnet propio, eso pide la 147), `GET /carnets/reportar` (el `listar` de la
    144 forzado a estudiantes) y `GET /carnets/solicitudes/reportadas` (seguimiento de las que pidió
    el usuario, `seguimiento(null, 50, $idSolicita)`).
- `listar` trae `solicitud_pendiente` (tipo de la PENDIENTE de cada persona, o null) y `solicitud_pago`
  (su cobro: POR_PAGAR, PAGADO, EXENTO o null).
- `emitir` deja ATENDIDAS las pendientes que se marcaron en el modal de impresión (`atender`: ids de
  solicitud; `respuesta`, por defecto "Carnet emitido"), con `atenderAlEmitir()` (separado para su test:
  ninguno, algunos, sin el campo). Sin el campo `atender` (cliente anterior), todas, como antes. `vistaPrevia` no bloquea por pago pendiente (`usuariosParaImprimir(..., bloquearSinPagar:
  false)`) y trae `solicitud` {id, tipo, pago, valor} por carnet; `emitir` sí bloquea.
- **Correos** (`CarnetAvisos`, con `GenericMail` por `MailService::send`): al crear una solicitud,
  al **encargado de Carnets** (`encargados()`): los correos del grupo `Mails::CARNETS` («Carnets
  institucionales — Reportes y carnets listos para imprimir», en la pantalla Correos institucionales) más
  los usuarios de perfiles con la 144 otorgada (`perfilesCon`: el Super Admin no cuenta, por eso el grupo;
  sin ninguno de los dos, el aviso no le llega a nadie). Al responderla (atender, rechazar o `emitir`, que la
  deja ATENDIDA con "Carnet emitido"): a quien la pidió, con la respuesta o la razón. **Todo es interno: a
  los acudientes no se les escribe** (desde 2026-12-11; antes recibían la solicitud, la respuesta y el
  pago). Los avisos nunca lanzan: si fallan, solo queda en el log y
  la solicitud sigue guardada. Se envían **al terminar la petición** (`app()->terminating`, ya
  enviada la respuesta), así un SMTP lento no demora la solicitud ni una impresión en lote; sin
  worker de colas. En los tests se disparan con `enviarPendientes()`.
  Test: `tests/Unit/Carnets/CarnetAvisosTest.php`.
- Test: `tests/Unit/Carnets/SolicitudesCarnetTest.php`.

## Carga inicial de entregas (2026-12-10)

Migración `2026_12_10_130000_marcar_carnets_entregados_estudiantes_con_foto`: a los estudiantes
activos con `foto_carnet` les crea la versión 1 ENTREGADA si no tenían carnet, y pasa a ENTREGADO
el último si estaba IMPRESO o REIMPRESO. No toca ENTREGADOS, PERDIDOS, ANULADOS ni solicitudes.
Cada cambio lleva un movimiento con la observación de la marca (`MARCA` de la migración) y sin
usuario; `id_usuario_emite` = 0 (el sistema). `down()` revierte usando esos movimientos. Test:
`tests/Unit/Carnets/CargaInicialEntregadosTest.php`.

## Cobro de la reposición (2026-12-10)

Migración `2026_12_10_140000_cobro_reposicion_carnets`. Un **solo valor estándar** en pesos
(`configuracion_carnets.valor_reposicion`, singleton `ConfiguracionCarnets::actual()`): lo leen 144/147/230
(`GET /carnets/valor-reposicion`) y lo cambia la 144 (`PUT`). Sin valor (null), `solicitar` responde
422: no se aceptan solicitudes.
- Cada solicitud guarda su cobro: `valor` (el vigente al pedirla; no cambia con la tarifa) y `pago`
  `POR_PAGAR` → `PAGADO` (`pago_recibo`: el número del comprobante, que asigna el servidor) | `EXENTO` (`pago_motivo` obligatorio), con
  `pago_fecha` e `id_pago`. Lo registra **quien recibe el pago, no quien imprime**: opción 231 (su
  nivel: `NotasService::nivelesDeUsuario` contra `curso.id_nivel` del estudiante; sin curso, solo la
  232) o 232 (todos). `GET /carnets/solicitudes/por-pagar` y `PUT /carnets/solicitudes/{id}/pago
  {pago, motivo?}`, solo sobre una PENDIENTE por pagar (migración
  `2026_12_10_150000_seed_opciones_pagos_carnets`, sin grants).
- **Comprobante de pago** (desde 2026-12-16; antes se escribía a mano el recibo de tesorería): al confirmar,
  `registrarPago` pone en `pago_recibo` `CR-` + el id de la solicitud a 6 cifras (único; no es un consecutivo
  de pagos, puede saltar números) y responde la fila del pago (`consultaPagos()`, la misma de la relación),
  con la que el front arma el PDF `comprobantePagoCarnet`. `seguimiento` trae `documento` y `curso` para
  volver a abrirlo. Los pagos anteriores conservan el número que se escribió. Es interno: no es una
  factura electrónica de la DIAN. Un `recibo` en el body (front viejo) se ignora.
- Con solo la 231 y sin nivel académico (el nivel del usuario no corresponde a ninguno, p. ej.
  "Administrativo"), `por-pagar` responde 422 con el porqué en vez de una lista vacía. Revisa que las
  asistentes tengan su `id_nivel`.
- El aviso "por cobrar" recorre a los usuarios de los perfiles con la 231 y calcula los niveles de cada
  uno (2–3 consultas por usuario). Pensado para otorgarla a las asistentes; en un perfil grande (p. ej.
  Docente) serían cientos de consultas por reporte. Corre al terminar la petición, así que no demora al
  usuario; si llega a pesar, filtrar por nivel en SQL.
- `POST /carnets/solicitudes` responde `{id, valor, puede_confirmar_pago}`: true si quien la pidió también
  cobra esa reposición (`puedeConfirmarPago`: 232, o 231 con el estudiante en su nivel; la misma regla
  que valida `PUT …/pago`). El front lo usa para ofrecer confirmar el pago enseguida. Las solicitudes anteriores a esto tienen `pago` null: sin cobro.
- **Imprimir se bloquea** en `emitir` (`usuariosParaImprimir`): si la persona tiene una solicitud
  PENDIENTE por pagar, responde "Reposición sin pagar: …". La vista previa no se bloquea
  (`bloquearSinPagar: false`): trae la solicitud para que el modal diga quién debe.
- Una solicitud **PAGADA no se puede rechazar** (ya se pagó: se atiende imprimiendo), y una
  **POR_PAGAR no se puede atender** a mano (se cerraría sin cobro y dejaría imprimir).
  **Todo rechazo exige la razón** (`respuesta`), que recibe quien la pidió. La escritura de `responderSolicitud` repite el control del
  pago que leyó antes: si la asistente confirma el pago justo en medio, el rechazo no se aplica ("se acaba
  de pagar"); el test lo simula con `DB::listen`.
- El valor es **mínimo 1**: una reposición que no se cobra se exenta con motivo, no se deja en $0.
- Correos: la solicitud nueva le llega también a quien cobra (232, o 231 del nivel del estudiante) con
  el valor y el enlace a «Por pagar»; `pagoRegistrado` (con valor y comprobante, o el motivo) a quien la
  pidió y al encargado (`encargados()`: grupo «Carnets institucionales» + 144), que ya puede imprimirla.
- **Relación de pagos** (144): `GET /carnets/pagos?desde=AAAA-MM-DD&hasta=AAAA-MM-DD` (`pagosRegistrados`,
  por `pago_fecha`, ambos días incluidos, del más antiguo al más reciente): pagos y exenciones para el PDF
  `relacionPagosCarnets` que arma el front. El nombre en SQL de estas consultas es `nombreSql()` (uno solo
  para solicitudes, seguimiento, por pagar, pagos y avisos).
- Fuera de alcance: pago en línea y facturación electrónica. Una
  reimpresión que la 144 hace sin solicitud no genera cobro.
