# Fotos del curso

Los docentes publican fotos de una clase o actividad y los acudientes las ven en la semana de
su hijo del portal para padres (`PortalPadresController::semana`). Frontend: página
`/gestion-academica/fotos-curso` y `docs/contexto/modulos/portal-padres.md`.

## Reglas (decisión del 2026-11-14)

- **Por asignatura y para varios cursos** (decisión del 2026-11-14): cada publicación es de una
  asignatura que el docente dicta (`id_asignatura`; null = «Actividad del curso», para salidas,
  actos o dirección de grupo) y va a uno o varios cursos (`fotos_curso_publicacion_curso`). Las
  fotos se suben una sola vez y se ven en todos esos cursos; borrarla la quita de todos.
- **Publica el docente** (tipo DOCENTE) solo donde corresponde (`opciones` / `puedePublicarEn`):
  con asignatura, en los cursos donde la dicta según su carga académica activa; sin asignatura, en
  cualquiera de sus cursos (carga o el que dirige, `CargaAcademicaService::obtenerCursosDocente`).
  El backend lo valida en cada publicación, sin importar lo que mande el cliente.
- **Sin aprobación**: las familias las ven al publicar. Borra el autor o quien tenga la
  **opción 174** («Fotos del curso — Ver y borrar las de todos los cursos», otorgada por nombre
  a Coordinador, Vicerrector y Directivo Docente). La 174 ve y borra en todos los cursos, pero
  **no publica** en uno donde no es docente (`puede_publicar` en `/cursos`).
- **Autorización de imagen**: no existe un campo por estudiante. Al publicar, el docente
  confirma que no aparece ningún estudiante sin autorización (`confirma_autorizacion`,
  obligatorio con `accepted`; queda guardado como registro).
- **Visibles durante el año escolar**: cada publicación guarda el `id_anio_escolar` activo
  (`AnioEscolarServices::obtenerUltimoAnioEscolar`) y el portal muestra solo las del año
  activo y del curso **actual** del hijo (`usuarios.id_curso`). Al cambiar de año dejan de
  verse, pero no se borran.
- La fecha es la de la actividad: no puede ser futura ni anterior al inicio del año activo.

## Datos y archivos

- `fotos_curso_publicaciones` (año, docente, asignatura o null, fecha, descripción hasta 500,
  `confirma_autorizacion`), `fotos_curso_publicacion_curso` (publicación ↔ curso) y
  `fotos_curso_fotos` (ruta, orden); las dos últimas con FK en cascada a la publicación. Sin FK a
  `curso` ni a `academico_asignatura` (MyISAM en algunas bases) ni a `usuarios`.
- Las fotos van con `FileStorageService::uploadFile` a `fotos-curso/<uuid>.<ext>`: **privadas**
  (`ArchivosPrivados::PATRON`). Al cliente llega solo la `ruta` y el frontend la abre por
  `/api/public/{ruta}?w=`, que la autoriza en cada petición (`AutorizacionDocumentos::fotoCurso`:
  autor, moderador 174, docente del curso o acudiente con un hijo en el curso) y la entrega por
  Laravel. No van firmadas al navegador (`esFoto` ya no las incluye): son de menores.
- **Hasta 10 fotos al publicar y hasta 20 en total** (2026-11-30): `store` acepta hasta
  `MAX_AL_PUBLICAR` (10) fotos; después el autor le agrega más **de a una** con
  `POST /fotos-curso/{id}/fotos` (`agregarFoto`, campo `foto`) hasta `MAX_FOTOS` (20), sin
  importar con cuántas la publicó. Solo el autor (el moderador borra, no publica). El tope se
  revisa antes de subir el archivo y otra vez con la publicación bloqueada (`lockForUpdate`), así
  que dos subidas a la vez no pasan de 20; si sobra, el archivo subido se borra. La foto nueva va
  al final (`orden` máximo + 1). La lista trae `puede_agregar` (autor).
- **Borrar una foto** (2026-11-30): `DELETE /fotos-curso/{id}/fotos/{idFoto}` (`eliminarFoto`), el
  autor o la 174, como borrar la publicación. La última no (422: se borra la publicación); se
  cuenta con la publicación bloqueada. El archivo se borra después de la fila. Devuelve la
  publicación actualizada. Test de agregar y borrar: `FotosDePublicacionTest`.
- Imágenes jpg/png/webp de hasta 10 MB cada una. El frontend
  las reduce a 2048 px en el navegador antes de subirlas (`src/utils/comprimirFoto.ts`), así que
  normalmente llegan de ~0,5 MB. Aun así, el `post_max_size` del servidor debe aguantar las 10
  fotos de una publicación en una sola petición.
- Los archivos se suben antes de escribir en la BD; si la BD falla, se borran. Al borrar una
  publicación se borran primero las filas y después los archivos (un fallo del disco solo queda
  en el log).

## Endpoints (`routes/api/fotosCurso.php`)

Todos con `Permiso::ruta([174], [TipoPerfil::DOCENTE])`; el controller repite la regla y limita
al docente sin la 174 a sus cursos.

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `/api/fotos-curso/cursos` | cursos del docente (con la 174, todos los activos), cada uno con `puede_publicar` |
| GET | `/api/fotos-curso/opciones` | para publicar: cada asignatura que dicta con sus cursos, y la de `id_asignatura` null con todos sus cursos |
| GET | `/api/fotos-curso?id_curso=&pagina=&q=` | publicaciones del año activo del curso, de a 10 (`POR_PAGINA`); `q` busca en el servidor igual que el portal (`coincide`) y los totales cuentan solo lo que coincide; con `puede_borrar`; `{ publicaciones, hay_mas, total_publicaciones, total_fotos }` |
| POST | `/api/fotos-curso` | multipart: `id_asignatura?`, `id_cursos[]`, `fecha`, `descripcion?`, `fotos[]`, `confirma_autorizacion` |
| DELETE | `/api/fotos-curso/{id}` | el autor o la 174 |

El portal (PortalPadresController, después de validar el vínculo) **nunca pide el año entero**:

| Ruta | Qué devuelve |
|---|---|
| `GET /api/portal-padres/hijos/{id}/fotos?mes=YYYY-MM` | publicaciones de ese mes (semana y carrusel) |
| `GET /api/portal-padres/hijos/{id}/fotos?q=texto` | búsqueda por descripción, docente o nombre del mes (máximo 30 publicaciones) |
| `GET /api/portal-padres/hijos/{id}/fotos/calendario` | resumen del año: por día, `total` y `portada`; y el `total` del año |

## Rendimiento (muchas fotos al año)

- **Por Laravel, con caché corta** (2026-12-01; antes el JSON traía `urls` firmadas del CDN, que
  no vencen): `/api/public/{ruta}?w=256|512|1600` autoriza, pide a Cloudinary la miniatura
  (`w_{ancho},c_limit,f_auto,q_auto`) y la transmite con `Cache-Control: private, max-age=300` y
  `Vary: Cookie` (sin `Vary`, otro usuario en el mismo navegador recibía de la caché las fotos del
  anterior; verificado en Edge). `w` tiene que ser exactamente `256`, `512` o `1600`: sin él, o con
  otro valor, 404 antes de consultar la BD o Cloudinary (antes salía el original completo por PHP).
  Cada foto visible es una petición a PHP (la primera vez; después, 5 minutos de caché del
  navegador). La autorización busca la foto por `ruta`, con índice
  (`2026_12_01_130000_add_indice_ruta_fotos_curso_fotos`).
- **Caché del servidor (256 y 512) y ETag** (2026-12-02, `App\Services\FotosCurso\CacheFotosCurso`):
  - Después de autorizar, las miniaturas de 256 y 512 salen de `storage/app/cache-fotos-curso`
    (no se sirve por la web) y solo la primera vez se bajan de Cloudinary. La de 1600 va siempre
    a Cloudinary. Estructura: `<sha1(colegio)>/<sha256(versión|public_id)>/<ancho>-<sha1(Accept)>.<formato real>`;
    todo es hash. Lo bajado se valida (200, formato esperado, bytes que coinciden con el
    Content-Type, hasta 5 MB); si no, 404/502 y no se guarda. Escritura a un temporal y renombrado.
  - Bloqueo por variante (`Cache::lock`, 30 s, espera `cloudinary.cache_fotos_curso.espera`):
    peticiones simultáneas de la misma miniatura la bajan una vez. Si el store no tiene bloqueos o
    la espera se agota, se baja igual (a lo sumo una descarga de más).
  - `ETag` **débil** (`W/"fc-<hash>"`, por colegio + public_id + ancho + **formato real** +
    versión) en los tres tamaños. Débil porque dos descargas de la misma foto, ancho y formato son
    la misma imagen pero Cloudinary no garantiza bytes idénticos. Con `If-None-Match` igual
    (comparación débil: con o sin `W/`, en lista, o `*`) responde 304, **siempre después de
    autorizar** (sin permiso, 404, nunca 304). 256/512: el formato es el del archivo guardado, así
    que el 304 no consulta Cloudinary ni lee el archivo. 1600: el formato es el que devuelve
    Cloudinary, así que el 304 le pregunta (sin mandar el cuerpo al navegador); si Cloudinary
    cambia de formato, el ETag cambia.
  - Invalidación: `FotosCursoService::borrarArchivos` borra las variantes de esa foto;
    `fotos-curso:limpiar-cache` (diario 03:30, `CACHE_FOTOS_CURSO_DIAS`, 30) borra lo guardado
    hace más días y los temporales de más de una hora; cambiar `VERSION` invalida todo.
  - Medido contra Cloudinary real: 256 de ~280 ms a ~4 ms, 512 de ~290 ms a ~13 ms desde la
    caché; 14 pedidos de la misma miniatura = 1 descarga; 304 en ~3 ms. Unos 55 KB por foto en
    disco (256 + 512, por cada formato negociado).
- Por mes y con caché en el frontend (`useFotosHijo`), resumen liviano para el calendario,
  búsqueda en el servidor y paginación en la vista del docente.

Medido contra Cloudinary real desde un equipo de desarrollo (`CloudinaryRealTest`, 2026-12-02):
la primera vez que se pide un tamaño, ~1,2 s (Cloudinary genera la miniatura); después, ~280–300 ms
por foto (autorizar + traerla de Cloudinary + transmitirla). Desde el servidor de producción puede
variar.

**Formato (2026-12-02):** `DocumentoController::acceptImagen` arma el `Accept` que va a Cloudinary
(solo `image/avif` e `image/webp` con q > 0 y el respaldo `image/*`; nunca el del cliente tal cual) y
la respuesta lleva `Vary: Cookie, Accept`. Forma canónica, que también es la clave de la caché: por
q descendente y, a igual q, AVIF antes que WebP; el q se conserva (se escribe si no es 1). Chrome,
Firefox y Safari (mismos formatos, otro orden) dan la misma variante; otras preferencias, otra. Los PDF no lo usan. Medido contra Cloudinary real con una
imagen con textura: en 256 y 512 `f_auto` entrega **JPEG** aunque se acepte WebP (decisión de
Cloudinary en tamaños chicos, no de la caché ni del User-Agent: se probó con el de Chrome); en 1600
entrega **WebP** (~104–109 KB frente a ~130 KB en JPEG, ~16–20 % menos). **AVIF no lo entrega** con
esta cuenta: depende de la configuración de la cuenta de Cloudinary, que no se cambió.

## Pruebas de carga

`tests/carga/portal-padres.js` (k6 + Grafana) carga estos endpoints y los del portal. Resultado y
hallazgos: `docs/PRUEBAS_CARGA_2026_11_16.md`. Sin carga, `fotos/calendario` tarda ~200–270 ms y
`fotos?mes=` ~120 ms; si el calendario crece, cachearlo por curso. Repite la prueba tras cambios de
rendimiento.

## Pendiente

- Campo de autorización de uso de imagen por estudiante, para avisar al docente al publicar.
- Aviso a las familias (correo o notificación) cuando hay fotos nuevas.
