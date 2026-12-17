# Archivos privados en Cloudinary (2026-11-03)

Cambio en `royal_back` y en el frontend (`S.A.M.I_frontend`). Las reglas vigentes están en
[`contexto/infraestructura.md`](contexto/infraestructura.md) («Archivos privados en
Cloudinary») y, del lado del frontend, en `docs/contexto/componentes.md` (`fileUrl.ts`). Este
documento explica qué se cambió, por qué y qué falta hacer en el deploy.

Rondas (cada una tiene su sección, en orden):

| Fecha | Qué | Sección |
|---|---|---|
| 2026-11-03 | Carpetas privadas en Cloudinary (`authenticated`), firma solo en el backend | desde «Por qué» |
| 2026-11-12 | Cartas de recomendación privadas | «Cartas de recomendación privadas» |
| 2026-12-01 | Auditoría: rutas adivinables, URLs firmadas en la BD y el log, token de `/api/privado` | «Auditoría de acceso» |
| 2026-12-01 | Autorización por registro (`AutorizacionDocumentos`), enlaces atados a la sesión, historia clínica, documentos varios | «Autorización por registro» |
| 2026-12-02 | Fotos del curso por Laravel, formato WebP/AVIF, caché del servidor, ETag; despliegue | «Fotos del curso por Laravel, caché y ETag» |

## Por qué

Todo se subía a Cloudinary como `type: upload`, es decir, público. Las URLs se podían armar
sin preguntarle al backend: `src/utils/fileUrl.ts` las construía con el `cloud_name` (que está
en el bundle), la carpeta del colegio y el nombre del archivo, que en varios módulos era el
nombre original. Así, cualquiera que supiera o adivinara una URL podía descargar, sin sesión,
cédulas y documentos de admisiones, citas de psicología, firmas, fotos de carnet de menores
y certificados del personal. Y una URL filtrada (un correo reenviado, el historial de otro
equipo) daba acceso para siempre.

## La solución

Los archivos sensibles se suben como `type: authenticated`. Sin la firma `s--XXXXXXXX--` en la
URL, Cloudinary responde 401. **La firma solo la pone el backend**, y solo la entrega a quien
tiene sesión.

### Qué es privado

Regla única: `App\Services\Cloudinary\ArchivosPrivados::PATRON`, evaluada sobre el `public_id`
completo. Las carpetas cuentan en cualquier nivel, con o sin la carpeta del colegio delante.

| Carpeta | Contenido |
|---|---|
| `Admisiones/` | documentos de inscripción, citas de psicología (observaciones y firmas manuales) |
| `historia-clinica/` | firmas de padre y madre |
| `usuarios/firmas/` | firma de cada usuario («Mi firma») |
| `carnets/<archivo>` | fotos de carnet (`carnets/plantillas/` sigue pública) |
| `fotos-curso/<archivo>` | fotos de clases y actividades que publican los docentes para el portal para padres (desde el 2026-11-14). Como las de carnet, son **fotos**: van firmadas al CDN |
| `certificados/` | certificados; también `formacion/certificados` y `experiencia-laboral/certificados` (Perfil) |
| `gestion-humana/` | certificados de cursos de altura |
| `produccion-intelectual/` | producción intelectual (Perfil) |
| `permisos-licencias/` | evidencias de permisos y licencias |
| `tramites/documentos/` | trámites |
| `recursos/documentos/` | documentos de recursos |
| `documentos-varios/` | documentos varios |
| `proveedores/documentos/` | documentos de proveedores |
| `royal-school/firma*`, `royal-school/paz-salvo/sello*` | firma de la directora (V°B° de inventario) y sello del paz y salvo de biblioteca |
| `Instituciones/CartasRecomendacion/` | cartas de recomendación de los jardines (salud, terapias y disciplina de menores). Privadas desde el 2026-11-12, ver abajo |
| **raíz del colegio** (solo el disco `cloudinary`) | fotos de perfil, cotizaciones y facturas de compras (`SolicitudesServices::CARPETA_*` están vacías) y lo que se migró de SAMI |

Sigue público lo que no tiene datos personales: logos y branding, banners, noticias, revistas,
cumpleaños, capacitaciones, biblioteca, plantillas de carnet y evidencias de `inventario/programacion-mant`. Enfermería no sube archivos.

### Cómo funciona

Lo vigente (quién firma, `/api/public`, el middleware, varios colegios, la migración) está en
[`contexto/infraestructura.md`](contexto/infraestructura.md), «Archivos privados en Cloudinary»,
y en `docs/contexto/componentes.md` del frontend (`fileUrl.ts`). En corto: el backend sube con
`type: authenticated`, firma las URLs al responder JSON con sesión y en `/api/public`, y el
frontend pide ahí los privados del disco en vez de armar la URL de Cloudinary.

## Cambios relacionados

- **Documentos por Laravel (después del deploy).** Al cerrar sesión, los archivos se seguían
  viendo: la URL firmada no vence y el navegador guardaba el 302 de `/api/public` por 7 días.
  Ahora el 302 de las fotos va sin caché y los documentos (todo lo privado salvo las fotos) los
  transmite Laravel con sesión: los del JSON por `GET /api/privado/{token}/{nombre}` y los del
  disco por `/api/public`. Sigue abierto: una foto firmada que alguien copió sigue abriendo.
- **`GET /api/biblioteca/imagen/...` ahora exige sesión.** Servía por nombre, sin token,
  cualquier archivo del disco de uploads, privados incluidos. El frontend no lo usaba.
- **Firmas de usuario que se pisaban** (`UsuariosServices::subirFirmaUsuario`). Se subían con el
  nombre original y `overwrite`: si dos personas subían `firma.png`, una quedaba firmando con la
  imagen de la otra. Ahora el `public_id` es `firma_<id_user>_<8 al azar>`.
- **Firmas de historia clínica que no se borraban** (`HistoriaClinicaService`). Se borraban como
  `raw` y se habían subido como `image`; Cloudinary respondía «not found», se tomaba como éxito
  y el archivo quedaba. Ahora se borran como `image`.
- **Firmas de historia clínica por colegio.** Se suben a
  `<carpeta del colegio>/historia-clinica/firmas` (antes, todas a `historia-clinica/firmas`).
- **Sin soporte de archivos legacy de SAMI.**
  - Se quitó el disco `sami` (`config/filesystems.php`) y sus variables de `.env.example`
    (`SAMI_UPLOAD_ROOT`, `SAMI_UPLOAD_URL`). Con `UPLOADS_DISK=sami` las subidas fallan.
  - `descargarFirma` ya no lee firmas legacy (fila de `firmas` con `nombre` y sin `url`). Sin
    `url`, el PDF sale con la línea de firma en blanco.
  - El inicio de sesión silencioso en SAMI (`SamiSsoService`) no cambió: no es de archivos.
- **Validación de la carpeta en «Bases de datos».** `PUT /admin-management/bases-datos/carpeta`
  rechaza una carpeta que contenga el nombre de una carpeta privada
  (`ArchivosPrivados::chocaConCarpetaPrivada`, p. ej. `certificados`): volvería privado todo
  ese colegio. `carnets` y `royal-school` se permiten (no cambian nada).
- **Vite fuera del backend.** Era el esqueleto de Laravel sin uso (apuntaba a
  `resources/css/app.css` y `resources/js/app.js`, que no existen; ninguna vista usa `@vite`).
  Se borraron `package.json` y `vite.config.js`. `composer run setup` ya no corre npm, y
  `composer run dev` levanta solo `serve` y la cola con `npx --yes concurrently` (en local sigue
  haciendo falta Node). El frontend tampoco necesita Vite en un servidor: Vercel lo usa solo
  para compilar.

## Deploy

1. Subir backend y frontend juntos. Si se sube solo el backend, las fotos de carnet y de perfil
   del frontend viejo (que arma la URL de Cloudinary) dan 401 apenas se corra el paso 2.
2. `php artisan cloudinary:privatizar --dry-run` para ver la lista; luego sin `--dry-run`. Hace
   `rename` con `to_type: authenticated` e `invalidate`, no vuelve a subir nada. Usa Admin API
   para listar (1 llamada por cada 500 archivos, cuota por hora). Se puede repetir. Correrlo
   apenas termine el deploy: hasta entonces `deleteFile` busca como `authenticated` lo que sigue
   en `upload` y no lo borra.
3. Revisar que el `.env` de producción no tenga `UPLOADS_DISK=sami` (debe quedar sin definir o
   en `cloudinary`).
4. En la consola de Cloudinary: activar *Security → Strict transformations* y confirmar que
   *Resource list* esté restringido.
5. Con sesión, abrir una foto de carnet, un documento de admisión, una firma y un certificado de
   Perfil, y generar un reporte operativo de inventario con V°B° y un paz y salvo.
6. Contar las firmas legacy que dejan de verse en los PDFs:
   `SELECT COUNT(*) FROM firmas WHERE activo = 1 AND (url IS NULL OR url = '')`.

### Cómo fue el deploy (2026-11-03)

- Se desplegó el código antes de migrar. Durante ~2 horas las imágenes privadas dieron **404**:
  el backend ya las pedía como `authenticated` y en Cloudinary seguían como `upload`. **La
  migración tiene que correr en el mismo momento que el deploy**, no después.
- Peor: cada URL firmada pedida antes de migrar su archivo quedó con el 404 guardado en el CDN,
  y seguía rota ya migrada. Arreglo permanente: las URLs firmadas no llevan `v1/` (la versión
  no entra en la firma, así que cambia la URL sin cambiar la firma).
- Hubo un parche temporal en `/api/public` (si la URL pública aún respondía, redirigía ahí). Se
  quitó al terminar la migración.
- El frontend pide `/api/public/...?c=2` para no usar los 302 que los navegadores guardaron
  (7 días) hacia URLs rotas. **Se puede quitar desde el 2026-11-11** (`localUrl` en
  `src/utils/fileUrl.ts`).
- `cloudinary:privatizar`: 5265 archivos en dos corridas, 0 fallos, y el `--dry-run` posterior
  dio 0 pendientes. Va a ~0,7 archivos por segundo (Cloudinary procesa los `rename` en fila;
  lanzarlos en paralelo no lo acelera): unas 2 horas para 5000 archivos.

## Limitaciones y pendientes

- La firma no vence: quien tenga una URL firmada de una foto la abre (los documentos ya no
  salen firmados al navegador). Para que venza haría falta
  `type: private` + `private_download_url` (sin miniaturas) o token auth (plan pago).
- La firma de la directora y el sello del paz y salvo fueron públicos con una URL fija: puede
  haber copias fuera. Si preocupa, cambiar las imágenes.
- Las firmas que ya se pisaron no se recuperan: hay que pedirles a esos usuarios que vuelvan a
  subir su firma. Se detectan con filas activas de `firmas` que compartan `url`.
- Al cambiar la firma de un usuario, la imagen anterior queda en Cloudinary (privada): la tabla
  `firmas` solo guarda la URL, no el `public_id`.
- Las historias clínicas firmadas sin firma manual apuntan a la fila activa de `firmas`: si la
  psicóloga cambia su firma, esas historias muestran la nueva.
- Las firmas de historia clínica anteriores siguen en `historia-clinica/firmas`, sin separar por
  colegio.
- Contra el Cloudinary real: `tests/Feature/Documentos/CloudinaryRealTest.php`, que solo corre con
  `CLOUDINARY_PRUEBAS_REALES=1` (2026-12-02: pasa). Sube una imagen y dos PDF generados a
  `omnia-pruebas-claude/<fecha>-<azar>` y los borra al final (lo confirma con la Admin API). Comprueba
  que sin firma Cloudinary no los entrega, que la foto del curso sale por Laravel en 256/512/1600
  con sus cabeceras, que los documentos salen por `/api/public` y `/api/privado`, y que un rechazo
  no consulta Cloudinary.
- Ya estaba mal antes de este cambio: `composer.lock` no tiene `laravel/boost`, que sí está en
  `require-dev` (`composer validate` lo avisa). Se arregla con `composer update laravel/boost`.

## Archivos

Backend (`royal_back`):

| Archivo | Cambio |
|---|---|
| `app/Services/Cloudinary/ArchivosPrivados.php` | nuevo: regla, `tipoEntrega`, `url` (firma), `firmar`, `chocaConCarpetaPrivada` |
| `app/Http/Middleware/FirmarArchivosPrivados.php` | nuevo: firma las URLs del JSON con sesión |
| `app/Console/Commands/CloudinaryPrivatizarCommand.php` | nuevo: `cloudinary:privatizar {--dry-run} {--carpeta=*}` |
| `bootstrap/app.php` | registra el middleware en el grupo `api` |
| `app/Services/Cloudinary/CloudinaryService.php` | `type` según la regla al subir y borrar; `rutaLocalRoyalSchool` firma |
| `app/Services/Cloudinary/CloudinaryUploadsAdapter.php` | URLs firmadas, `type` al subir/borrar, transformación opcional en `recurso()` |
| `app/Http/Controllers/Documentos/DocumentoController.php` | `verPublico` redirige a Cloudinary firmado; `?descargar=1` |
| `routes/api.php` | `auth:api` en `GET /biblioteca/imagen/...` |
| `app/Services/inventario/InventarioServices.php` | `descargarFirma` firma la URL; sin firmas legacy ni disco `sami` |
| `app/Services/Usuarios/UsuariosServices.php` | `public_id` único para la firma |
| `app/Services/HistoriaClinica/HistoriaClinicaService.php` | borra firmas como `image`; sube bajo la carpeta del colegio |
| `app/Http/Controllers/AdminManagement/BasesDatosController.php` | valida que la carpeta no choque con una privada |
| `app/Services/FileStorageService.php` | comentario (ya no hay disco `sami`) |
| `config/filesystems.php`, `.env.example` | sin disco `sami` |
| `composer.json`, `AGENTS.md` | sin npm/Vite en `setup` y `dev` |
| `package.json`, `vite.config.js` | borrados |
| `tests/Unit/Cloudinary/ArchivosPrivadosTest.php` | nuevo: regla, firma contra el SDK, `firmar`, carpetas que chocan |
| `tests/Unit/Cloudinary/FirmarArchivosPrivadosTest.php` | nuevo: firma con sesión, conserva `{}`, no firma sin sesión |
| `tests/Unit/Cloudinary/CloudinaryUploadsAdapterTest.php` | raíz y fotos de carnet privadas, plantillas públicas |
| `tests/Unit/Cloudinary/RutaLocalRoyalSchoolTest.php` | firma y sello se piden firmados |
| `docs/contexto/infraestructura.md`, `docs/contexto/modulos/{carnets,compras,inventario}.md` | reglas vigentes |

Frontend (`S.A.M.I_frontend`):

| Archivo | Cambio |
|---|---|
| `src/utils/fileUrl.ts` | `esPrivado`; los privados van por `/api/public` también en producción; `?descargar=1` |
| `docs/contexto/componentes.md`, `docs/contexto/modulos/{carnets,gestion-humana,compras}.md` | reglas vigentes |

## Cartas de recomendación privadas (2026-11-12)

`Instituciones/CartasRecomendacion/` pasó a `ArchivosPrivados::PATRON` (y a `esPrivado` en
`src/utils/fileUrl.ts` del frontend). Antes eran públicas: con la URL se abría la carta sin sesión.

- Las nuevas se suben como `authenticated` (`uploadFile` usa la misma regla).
- El admin las recibe por `/api/privado/...` (middleware `FirmarArchivosPrivados`); la descarga
  del modal usa `fetchArchivo` para mandar la cookie.
- El portal del jardín las abre por `GET /api/institucion/carta-recomendacion/{id}/pdf`, que
  ahora transmite el PDF por Laravel en vez de redirigir a la URL firmada (que no vence).
- **Deploy**: subir backend y frontend juntos y, en el mismo momento, correr
  `php artisan cloudinary:privatizar --dry-run` y luego sin `--dry-run`, para pasar a privadas
  las cartas subidas antes del deploy. El 2026-11-12 el `--dry-run` daba 0 archivos (no había
  cartas en Cloudinary).

## Auditoría de acceso (2026-12-01)

Hallazgos verificados en el código y lo que se cambió:

- **Alta: por ruta se abrían documentos ajenos.** `/api/public/{ruta}`, `/api/documentos` y
  `/api/biblioteca/imagen` solo piden una sesión del personal, sin el permiso del registro, y
  algunas rutas se adivinan (`Instituciones/CartasRecomendacion/carta-recomendacion-{id}.pdf`,
  documentos de Admisiones subidos con el nombre original). Ahora las carpetas que sube
  `CloudinaryService` (`ArchivosPrivados::soloConToken`) dan 404 por ruta: solo se abren con el
  token de `/api/privado`, que entrega el endpoint que tiene el permiso.
- **Media: la BD y el log guardaban URLs firmadas.** Cloudinary devuelve `secure_url` firmado al
  subir un `authenticated` (visto en `firmas.url`) y `uploadFile` lo guardaba y lo escribía
  entero en `laravel.log`. Ahora se guarda sin firma (`ArchivosPrivados::sinFirma`) y el log
  solo lleva el `public_id`. `listarMisCartas` (sesión de institución, que el middleware no
  toca) devuelve `documento_url` sin firma.
- **Media: el token de `/api/privado` no vencía** y abría con cualquier sesión de cualquier
  colegio. Ahora vence con el TTL del JWT y lleva el colegio. No va atado al usuario: sin
  `X-Sistema` (un `<a href>`) el backend prefiere la cookie de admisiones, y alguien con las dos
  sesiones no abriría sus documentos.
- **Media (integridad): firmas de historia clínica** con el nombre original y `overwrite`: dos
  psicólogas con `firma.png` se pisaban. Ahora `public_id` único.

Tests: `tests/Unit/Cloudinary/DocumentosPrivadosTest.php` (sin sesión 401, token vencido o de
otro colegio, carpetas vetadas por ruta sin consultar a Cloudinary, URL sin firma).

Pendiente: ver la sección siguiente (la autorización por registro cerró el primer punto que
estaba aquí).

## Autorización por registro (2026-12-01, segunda ronda)

### Lo que se corrigió

| Hallazgo | Antes | Ahora |
|---|---|---|
| C1 `GET /admisiones/visualizarDocumento` | armaba la URL con cualquier `public_id` del cliente y el middleware la volvía enlace, también para un acudiente y de otro colegio | busca el `Documento` por `public_id` en la base del colegio y aplica la regla de Admisiones; 404 si no |
| C2 historia clínica (`/compartido/historia-clinica/*`, 37 rutas) | cualquier sesión del personal leía y editaba cualquier historia cambiando `id_inscripcion` | el personal necesita una opción de `Permiso::ADMISIONES_PERSONAL` (22, 167, 168, 169, 170); el acudiente sigue limitado a sus inscripciones (`InscripcionDelAcudiente`) |
| A1 documentos varios | `id_usuario`/`id_user` del cliente: listar, cambiar y borrar los de otro | siempre el usuario de la sesión; un `id` ajeno da 404 |
| A2 rutas por ruta | `/api/noticias/imagen` sin el veto; las demás sin regla del registro | las cuatro llaman a `AutorizacionDocumentos::rutaPermitida` antes de leer |
| A3 URLs arbitrarias en el JSON | cualquier URL privada en un JSON (aun de un campo libre) se volvía enlace válido | el enlace se reautoriza al canjearlo (sin registro del colegio, no abre); una foto se firma solo si es del colegio de la sesión |
| Raíz del colegio | `FileStorageService::url()` entregaba firmadas (sin vencer) cotizaciones, facturas y fotos de perfil | `authenticated` cuenta como privado: el documento va por `/api/privado` |
| Enlaces de `/api/privado` | vencían a las 8 h y abrían en cualquier sesión del colegio, también de un acudiente | atados a usuario, sistema, sesión y colegio; se canjean solo en esa sesión y se reautorizan cada vez |

### Reglas por carpeta (`AutorizacionDocumentos::REGLAS`)

«Personal» = sistema general y perfil ADMINISTRATIVO, DOCENTE u OPERATIVO, o Super Admin (no
acudientes de admisiones ni del portal, estudiantes, proveedores ni egresados).

| Carpeta | Registro | Quién |
|---|---|---|
| `Admisiones/` | `admisiones_documentos.url_archivo`, `admisiones_citas_psicologia.doc_observacion` (o la firma manual de la cita) | acudiente dueño de la inscripción; personal con 22/167–170 |
| `historia-clinica/` | `hce_observaciones_firmas.firma_padre_url`/`firma_madre_url` | igual que Admisiones |
| `usuarios/firmas/` | `firmas.url` | el dueño; el personal (institucional: van en boletines, V°B°, historia clínica); el acudiente, la de la psicóloga de su inscripción |
| `Instituciones/CartasRecomendacion/` | `cartas_recomendacion.documento_url` | personal con 106 o 111 |
| `gestion-humana/cursos-altura/` | `cursos_altura.ruta_certificado` | el trabajador; personal con 143 |
| `gestion-humana/seguridad-social/` | `seguridad_social_trabajador.ruta_eps/afp/arl` | el trabajador; personal con 150 |
| `formacion/certificados/`, `experiencia-laboral/certificados/`, `produccion-intelectual/`, `documentos-varios/` | sus tablas del Perfil | solo el dueño (el Perfil es autoservicio) |
| `certificados/` | `documentos` → `sol_certificados.id_user` | quien lo pidió; personal con 25 |
| `permisos-licencias/` | `permiso.evidencia_permiso` | el solicitante; personal con 81, 90 u 83 |
| `tramites/documentos/` | `tramite_documentos` → `tramite.id_user` | el solicitante; personal con 77 |
| `recursos/documentos/` | `renovacion_documentos.evidencia` | personal (institucional: `GET /recursos/documentos` no pide opción) |
| `proveedores/documentos/` | `proveedor_documento.nombre` | personal con 61 o 60 |
| `carnets/` | `usuarios.foto_carnet`, `foto_perfil.nombre_foto` | personal (institucional: listas de casi todos los módulos); la persona; el acudiente del portal, la de sus hijos |
| `fotos-curso/` | `fotos_curso_fotos.ruta` → publicación y cursos | autor, moderador (174), docente del curso; acudiente del portal con un hijo en el curso |
| raíz del colegio (sin carpeta) | cualquiera de las tablas de arriba que guardan ruta, más `solicitudes.cotizacion_doc` y `solicitud_verificacion.factura_doc` | la regla del módulo dueño del registro (`REGLAS_RAIZ`: fotos primero); basta que una lo permita. Compras: personal con alguna opción de Compras o Proveedores |

**La raíz del colegio (corregido 2026-12-02):** casi todos los archivos de antes de las carpetas
(los de SAMI) están en la raíz y la BD los guarda sin carpeta: en una copia local, 524 de 524
certificados de formación, 169 de 169 de experiencia, 314 de 316 evidencias de permisos, todos los
de trámites, proveedores, listado maestro, documentos varios, cotizaciones y facturas (estas
también en `.png`). La primera versión solo reconocía en la raíz fotos de personas y compras: en
modo `bloquear`, el resto daba 404 (p. ej. `/api/public/<hash>_experiencia.pdf` a su dueño).
Ahora la raíz prueba cada regla con el nombre tal cual (`AutorizacionDocumentos::raiz`).
| cualquier otra privada (p. ej. `royal-school/firma*`) | — | nadie desde el navegador (solo el backend) |

Las carpetas que guardan URL completa se comparan con el archivo completo (con la carpeta del
colegio); las de ruta relativa exigen que la carpeta del colegio sea la de la sesión. Así un
`cedula.pdf` de la inscripción 7 de otro colegio no coincide con el de este.

### Fotos

**Fotos del curso: migradas a la opción 1 (2026-12-01).** Ya no llegan firmadas: el JSON trae solo
la `ruta`, y `/api/public/{ruta}?w=` las autoriza en cada petición y las entrega por Laravel con
`private, max-age=300` (ver `docs/contexto/modulos/fotos-curso.md`). Las URLs firmadas que se
entregaron antes de este cambio siguen abriendo (la firma no vence); para cortarlas hay que
renombrar esos archivos (punto 3).

Carnets y perfil siguen como estaban por rendimiento: firmadas al CDN (el 302 de `/api/public`),
y esa firma no vence. `/api/public` autoriza antes de redirigir y el middleware no firma fotos de
otro colegio. Lo que queda: quien vio una foto puede guardar su URL y seguirá abriendo. Opciones
para migrarlas (decidir antes de hacerlo):

1. Proxy por Laravel con `Cache-Control: private, max-age=300` (el frontend no cambia: ya pide
   `/api/public`, salvo `urls` de fotos del curso, que pasaría a `null`). Costo: cada miniatura
   pasa por PHP; medir en el portal de padres y en las listas de carnets.
2. ~~Token auth de Cloudinary~~: es un complemento de pago y la entidad no lo tiene
   (2026-12-01). Descartado mientras no cambie el plan.
3. Para cortar las URLs ya emitidas, en cualquiera de las dos: renombrar los recursos con un
   sufijo nuevo (comando tipo `cloudinary:privatizar`) y actualizar las rutas en la BD.

### Despliegue

1. Backend y frontend sin cambios de contrato (el frontend no cambia en esta ronda; en la
   tercera sí, por las fotos del curso: ver esa sección).
2. Primer despliegue con `DOCUMENTOS_AUTORIZACION=registrar` unos días: revisar en el log
   «Documento privado denegado» qué pantalla real choca con una regla; ajustar; pasar a
   `bloquear` (el valor por defecto).
3. Los enlaces de `/api/privado` ya emitidos dejan de abrir (formato nuevo): basta recargar.

### Pendiente

- Fotos: ver arriba.
- Psicólogas por nivel (167–169) ven todas las historias, no solo las de su nivel: es la regla
  de la página Reportes (opción 22); restringirlo es una decisión de negocio.
- El resto de `/compartido/*` (inscripciones, estados) no pide opción al personal: fuera de esta
  ronda; sus documentos ya se reautorizan al abrirlos.
- Filas que ya guardan la URL firmada (`firmas.url` y otras de `CloudinaryService`): funcionan
  igual, pero conviene limpiarlas con `sinFirma`.
- Las firmas viejas de historia clínica que ya se pisaron no se recuperan.
- Los tests con base de datos del repo corren contra el MySQL y la caché de archivos locales
  (`.env` gana a `phpunit.xml`); `tests/Feature/Documentos` fuerza SQLite en memoria y caché
  `array`. Arreglarlo para toda la suite es aparte.

## Fotos del curso por Laravel, caché y ETag (2026-12-02, tercera ronda)

Las fotos del curso son de menores y llegaban al navegador como URLs firmadas del CDN, que no
vencen. Desde esta ronda pasan siempre por Laravel, con la regla de `AutorizacionDocumentos` en
cada petición. El detalle de funcionamiento está en `docs/contexto/modulos/fotos-curso.md`
(«Rendimiento»); aquí, qué se cambió y cómo quedó el despliegue.

### Qué cambió

| Tema | Antes | Ahora |
|---|---|---|
| Entrega | `FotosCursoService::urls()` mandaba en el JSON URLs firmadas por tamaño | El JSON trae solo la `ruta`; el frontend (`urlFoto`) pide `/api/public/{ruta}?w=`, que autoriza y entrega por Laravel |
| Tamaños | Sin `w` (o con otro) salía el original por PHP | `w` exactamente `256`, `512` o `1600`; si no, 404 antes de consultar la BD o Cloudinary |
| Caché del navegador | — | `private, max-age=300` y `Vary: Cookie, Accept` (sin `Vary: Cookie`, otro usuario del mismo navegador recibía las fotos del anterior) |
| Formato | Cloudinary respondía JPEG/PNG (Laravel no le pasaba el `Accept`) | `acceptImagen` arma el `Accept` (AVIF y WebP con su q, respaldo `image/*`; forma canónica: Chrome, Firefox y Safari comparten variante). Los PDF no cambian |
| Caché del servidor | Cada miniatura, de Cloudinary en cada petición de cada usuario | 256 y 512 en `storage/app/cache-fotos-curso` (`CacheFotosCurso`), siempre después de autorizar; 1600 siempre de Cloudinary |
| Revalidación | Descarga completa cada 5 minutos | `ETag` débil (colegio, recurso, ancho, formato real, versión) y 304 después de autorizar |
| Búsqueda por ruta | Sin índice: cada miniatura recorría `fotos_curso_fotos` | Índice en `ruta` (migración `2026_12_01_130000`) |
| Invalidación | — | Al borrar la foto (`borrarArchivos`) y `fotos-curso:limpiar-cache` diario a las 03:30 (30 días, `CACHE_FOTOS_CURSO_DIAS`) |

### Seguridad que se mantiene

- Orden en `DocumentoController::verPublico`: `..` y tamaño → `AutorizacionDocumentos` → recién
  entonces caché o 304. Sin permiso: 404, nunca 304 ni la miniatura guardada.
- La caché no se sirve por la web (fuera de `storage/app/public`), los nombres son hashes y no
  entra nada que no se haya validado (200, formato esperado, bytes que coinciden con el
  Content-Type, hasta 5 MB). Escritura atómica (temporal + renombrado) y bloqueo por variante.
- El `Accept` del cliente nunca se reenvía tal cual a Cloudinary.

### Medido

- Contra Cloudinary real (`CloudinaryRealTest`, archivos generados en
  `omnia-pruebas-claude/`, borrados y confirmados con la Admin API):
  - Sin caché del servidor: ~1,2 s la primera vez de cada tamaño, ~280–300 ms después.
  - Con caché del servidor: 256 en ~4 ms y 512 en ~13 ms; 14 pedidos de la misma miniatura = 1
    descarga; 304 en ~3 ms.
  - Formato: en 256 y 512 `f_auto` entrega JPEG aunque se acepte WebP; en 1600, WebP
    (~16–20 % menos). AVIF no lo entrega esta cuenta.
- Navegador (local, disco local): 14 fotos, primera carga 14 peticiones; al navegar o recargar
  dentro de los 5 minutos, 14 desde la caché del navegador y 0 bytes.

### Pruebas

`tests/Feature/Documentos/` (SQLite en memoria, caché `array`, carpeta temporal; nunca la BD,
la caché ni `storage/app` reales):

- `AutorizacionDocumentosTest`: autorización por registro, enlaces, historia clínica,
  documentos varios, rutas alternativas, tamaños y rutas manipuladas, negociación de formato.
- `CacheFotosCursoTest`: caché (primera y siguientes, colegios, tamaños y formatos, variantes de
  `Accept`, concurrencia, errores de Cloudinary, archivos dañados, invalidación, limpieza, que
  no sea pública) y ETag/304 (identidad, débil, revocación antes del 304, 1600 que sigue al
  formato real).
- `CloudinaryRealTest`: contra Cloudinary real; solo con `CLOUDINARY_PRUEBAS_REALES=1`.
- `ColegioDePrueba`: el colegio de prueba compartido (usuarios, permisos, registros, JWT en
  cookie).

Al cierre: 68 pruebas pasan; la suite completa sin fallas nuevas frente a la base (las que
fallan son de otros módulos y ya fallaban). Pruebas de mutación: sin autorización, sin caché,
`ETag` sin formato o `Accept` sin normalizar, fallan las pruebas que corresponden.

### Despliegue (2026-12-02)

| Repo | Commits | Rama |
|---|---|---|
| `royal_back` | `a948c2c` (autorización por registro, fotos por Laravel, índice) y `f9c9ecb` (formato, caché, ETag) | `main` → `produccion` (`b918b00`): `deploy.yml` sube por FTP y corre `migrate:colegios` |
| frontend | `e8040479` (`urlFoto` por `/api/public`, ancho 1600, sin `urls`) | `main` (se despliega al hacer push) |

Verificaciones después del despliegue (al momento de unir, sin confirmar):

1. El workflow «Deploy producción» en verde, con «Migrar todas las bases».
2. `DOCUMENTOS_AUTORIZACION` en el `.env` de producción: sin definir es `bloquear`. Para empezar
   en `registrar`, cambiarlo y regenerar la caché de configuración si se usa.
3. Que algo llame a `php artisan schedule:run` cada minuto (timer de systemd de
   `deploy/SCHEDULER.md`, o el cron del hosting) para la limpieza de la caché. Se comprueba
   en `storage/logs/cron-AAAA-MM-DD.log` (agregado el mismo día): «Empieza/Termina
   fotos-curso:limpiar-cache» a las 03:30.
4. `CACHE_STORE`: el mismo de siempre (ya usa `Cache::lock` en el login); si es `database`,
   que existan las tablas `cache` y `cache_locks` (no están en las migraciones del repo).
5. `max_execution_time` de al menos 45 s (espera del bloqueo + descarga).
6. Prueba de uso: un padre ve las fotos del curso de su hijo; un docente abre un documento de
   gestión humana o trámites; revisar «Documento privado denegado» en el log.

### Después del despliegue (2026-12-02)

Problemas que aparecieron en producción y su corrección:

| Problema | Causa | Corrección | Commit |
|---|---|---|---|
| En `laravel.log`: `Error al registrar log de dominio … Data too long for column 'ruta'`, con el token de `/api/privado` entero en el mensaje | `LogDominioMiddleware` guarda la ruta completa (columna de 255) y el token atado a la sesión pasa de 390 caracteres. La petición funcionaba; se perdía el registro y el error copiaba el token | `App\Support\RutaParaLog`: guarda `api/privado/{token}/<nombre>` y recorta a 255; lo usan `LogDominioMiddleware` y `LogActividadMiddleware` | `179def4` |
| `/api/public/<hash>_experiencia.pdf?c=2&descargar=1` daba 404 a su dueño | La mayoría de los documentos de SAMI están en la raíz del colegio, sin carpeta, y la regla de la raíz solo reconocía fotos y compras. En `bloquear`, formación, experiencia, permisos, trámites, proveedores, listado maestro y documentos varios históricos daban 404. Los tests solo usaban rutas con carpeta | `AutorizacionDocumentos::raiz` prueba cada regla (`REGLAS_RAIZ`) con el nombre tal cual. Prueba con el caso real, que falla contra el código anterior | `048763f` |

Agregado en el mismo despliegue para operarlo (ver `deploy/SCHEDULER.md`):

| Qué | Para qué | Commit |
|---|---|---|
| Log de cron (`storage/logs/cron-AAAA-MM-DD.log`) | Comprobar sin acceso al servidor que el scheduler corre: una línea al empezar y al terminar cada tarea | `eab04b7` |
| `logs-laravel:limpiar` (diario 23:55) | `laravel.log` (canal `single`) crecía sin límite: se rota cada noche y se borran los vencidos (14 días; cron 30) | `5e3d113` |

Lección: probar contra los datos reales. La mayoría de los archivos privados viven en la raíz
del colegio, y todas las pruebas usaban carpetas. Si aparece otro 404 legítimo, la ruta dice el
nombre: buscarlo en las tablas de `REGLAS_RAIZ` (o en la de su carpeta) y ver qué regla falta.

### Pendiente

- Las URLs firmadas de fotos del curso entregadas antes de este cambio siguen abriendo (la firma
  no vence): cortarlas es renombrar esos recursos (migración aparte, sin aprobar).
- Carnets y fotos de perfil siguen firmadas al CDN (rendimiento; misma estrategia si se migran).
- Cada 304 de la foto de 1600 consulta a Cloudinary (para conocer el formato real), sin mandar
  el cuerpo al navegador.
- La prueba real con Cloudinary en un entorno de pruebas, el portal contra Cloudinary real,
  una prueba de carga con imágenes (`portal-padres.js` no pide imágenes) y `Vary` en Safari y
  Firefox.

### Archivos

| Archivo | Cambio |
|---|---|
| `app/Http/Controllers/Documentos/DocumentoController.php` | `fotoCurso`, `bajarImagen`, `acceptImagen`; `transmitir` con `Accept` y callback de formato; anchos permitidos y cabeceras |
| `app/Services/FotosCurso/CacheFotosCurso.php` | nuevo: caché, ETag, bloqueo, invalidación y limpieza |
| `app/Services/FotosCurso/FotosCursoService.php` | sin `urls()` firmadas; `borrarArchivos` invalida la caché |
| `app/Services/Cloudinary/ArchivosPrivados.php` | `esFotoCurso`; `esFoto` ya no incluye las fotos del curso |
| `app/Console/Commands/FotosCursoLimpiarCacheCommand.php`, `routes/console.php` | comando y programación diaria |
| `config/cloudinary.php`, `.env.example` | `cache_fotos_curso` y `CACHE_FOTOS_CURSO_DIAS` |
| `database/migrations/2026_12_01_130000_add_indice_ruta_fotos_curso_fotos.php` | índice en `fotos_curso_fotos.ruta` |
| `tests/Feature/Documentos/*` | ver «Pruebas» |
| Frontend: `src/utils/fotoUrl.ts`, `src/utils/fileUrl.ts`, `src/pages/PortalPadres/parts/{Carrusel,Semana}.parts.tsx` | fotos siempre por `/api/public`, ancho 1600, sin `urls` |
