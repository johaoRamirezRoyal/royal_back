# Proceso de compra (`/proveedores` + `/solicitudes`)

Son dos tablas paralelas, cada una con su propio `estado` (los números se parecen pero no
significan lo mismo):
- `solicitudes_inicial` (`SolicitudInicial`): la pide el empleado y la decide su
  coordinador.
- `solicitudes` (`Solicitud`): la gestiona Compras hasta cerrarla.

**Opciones** (módulo 9):
- 59 Cotizaciones.
- 60 Listado de solicitudes (legacy: ver, verificar, aplazar, rechazar y agregar al
  inventario).
- 61 Proveedores.
- 104 Gestión de compras.
- 105 Ventas (verificar entrega).
- 114 Generar solicitudes.

La bandeja de aprobación no usa opción: la gatea el perfil
(`noPuedeGestionarAprobaciones()`). El coordinador (26) solo ve su `id_nivel`; los
perfiles 1 y 2 ven todo. No confundas estas opciones con la 109/110, que son de Áreas
Comunes.

## Proveedores

Un proveedor es un `Usuario` con `perfil=17`; `proveedor_detalle`, `proveedor_documento`,
`proveedor_contactos` y `proveedor_banco` usan `id_proveedor = id_user`.

- `GET /proveedores` (con teléfonos y correos) y `/tipos-documento` piden la 61; `/select` (id y nombre de los activos),
  61, 104 o 105. El select de responsable (`GET /usuarios/all/activos`: id y nombre), 104 o 105.
- Opción 61: el detalle, el CRUD (crea el usuario con perfil 17 más su detalle), el
  estado, los documentos (`FileStorageService`, en `proveedores/documentos`; en producción es
  el disco `cloudinary` y la carpeta es privada), los contactos y los bancos.
- `fecha_ingreso` no admite `'0000-00-00'` (MySQL en modo estricto): fuérzala a null.

## Estados

| `solicitudes_inicial.estado` | | `solicitudes.estado` | |
|---|---|---|---|
| 0 | pendiente | 0 | pendiente de gestión |
| 1 | aprobada | 1 | formalizada (con proveedor) |
| 2 | devuelta | 2 | cerrada (entrega conforme) |
| 3 | rechazada | 3 | devolución |
| 4 | convertida (ya tiene fila final) | 4 | disponible en stock |
| 5 | cancelada por el solicitante | | |

`solicitudes` tiene además:
- `activo`: 1 normal, 10 aplazada (con `fecha_aplazado`) y 0 rechazada (con `motivo`).
- `anulada`: 0 o 1. Oculta la solicitud del seguimiento sin borrarla.

```
inicial 0 ─ aprobar (coordinador/admin) → 1 + crea `solicitudes` en 0
            │   ├─ disponible-stock → 4
            │   └─ asignar-proveedor → 1 ─ aplazar (activo 10) | rechazar (activo 0) | anular
            │                             └─ verificar-entrega → 2 cerrada (→ agregar-inventario) | 3 devolución
            ├─ rechazar-inicial → 3
            └─ cancelar (dueño, solo en 0) → 5
```

`asignar-proveedor` también guarda los productos del estudio
(`SolicitudesServices::guardarProductosDelEstudio`):
- Con `id` actualiza descripción, cantidad, precio e IVA. Sin `id` crea el producto.
- Lo que no llega se conserva.
- Un producto con unidades en el inventario (`Inventario::unidadesIngresadas`, o filas legacy
  asociadas por descripción) no puede bajar de esa cantidad ni cambiar de descripción: la
  excepción revierte todo.
- `solicitud_productos_inicial` no se toca.
- Se puede mandar `id_solicitud` (la final): las del legacy no tienen solicitud inicial, y
  usar su id como el de una inicial editaba otra solicitud.
- Una solicitud cerrada, en devolución o en stock (2, 3, 4) conserva su estado al editarla.

`verificar-entrega`: la `decision` (`cerrar`/`devolucion`) la elige el usuario, no se
deduce. Se puede cerrar aunque algún rubro no cumpla (desde 2026-12-15);
`VerificarEntregaRequest::after()` rechaza `devolucion` sin ninguna observación (test en `tests/Unit/ProcesoCompra`).

Correos (fuera de la transacción, no bloqueantes): al crear → coordinadores del nivel; al
verificar la entrega → solicitante + coordinadores. Los dos llevan además el grupo
`COMPRAS_VENTAS` de `correos_institucionales`.

El `verificar` legacy (60) guarda un checklist en `solicitud_verificacion_inicial` y no
crea la fila final; `asignar-proveedor` la crea si falta
(`crearSolicitudFinalDesdeInicial`).

## Endpoints

| Gate | Endpoints |
|---|---|
| Sesión | `POST /solicitudes`, `GET /mias`, `POST /{id}/cancelar` |
| Perfil (bandeja) | `GET /solicitudes`, `POST /{id}/aprobar`, `POST /{id}/rechazar-inicial` |
| 60 | `GET /{id}`, `POST /{id}/verificar`, `PUT /{id}/aplazar`, `PUT /{id}/rechazar`, `POST /{id}/agregar-inventario` |
| 104 | `GET /seguimiento` (filtros de nivel y perfil solo para 1/2), `POST /{id}/asignar-proveedor` (multipart con `cotizacion_doc`), `POST /{id}/disponible-stock`, `POST /{id}/anular`, `POST /{id}/enviar-orden` (multipart: `asunto`, `mensaje` HTML del editor Tiptap del frontend, `destinatarios[]`, `cc[]` (máx. 5, libres), `incluir[]` (`productos`, `justificacion`, `datos_generales`), `adjuntar_pdf` y `orden_pdf` (el PDF lo genera el frontend; obligatorio si `adjuntar_pdf`). Se envía con `OrdenCompraMail` sin guardar registro. Los destinatarios tienen que ser `correo`/`correo_comercial` del proveedor en BD (si no, 422); el `mensaje` se sanea con `App\Support\HtmlCorreoSanitizer` (lista blanca de formato básico) y los bloques de datos se arman en el service desde la BD, nunca del body (el cálculo de productos replica `OrdenCompraPDF.ts`). Solo en estado 1 o 3, con todos los productos con cantidad > 0 (el precio puede ser 0); si no, 422. El grupo `COMPRAS_VENTAS` va como contacto en el cuerpo y como responder-a), `POST /{id}/vista-previa-orden` (mismo body sin PDF; devuelve `data.html`, el render del mismo `OrdenCompraMail`) |
| 105 | `POST /{id}/verificar-entrega` (multipart con `factura_doc`) |

- Las cotizaciones y facturas van a la **raíz** del disco de uploads
  (`SolicitudesServices::CARPETA_COTIZACION`/`CARPETA_FACTURA` están vacías), que en Cloudinary
  es privada. La URL de la cotización sale en la respuesta como `url_cotizacion`, ya firmada.
- Las notificaciones por correo no bloquean: un fallo nunca impide gestionar la
  solicitud.

## Agregar al inventario (`POST /solicitudes/{id}/agregar-inventario`)

El inventario cuenta **por filas**: una unidad es una fila; no hay columna `cantidad`.

- Lo ya ingresado se cuenta por `inventario.id_compra` y
  `inventario.detalles = "<id_producto>-<descripcion>-<id_compra>"`. Las filas antiguas
  tienen solo `"<id_producto>"`. **Para comparar, usa `Inventario::detalleEsDeProducto`**
  (en SQL: `detalles = id OR detalles LIKE 'id-%'`). Comparar contra el id solo deja de
  contar las filas nuevas y permite ingresar de más.
- Si lo ya ingresado más lo pedido supera lo solicitado, responde 422. Todo va en una
  transacción con `inventario_log`.
- Por cada artículo pide `id_producto`, `cantidad`, `id_area`, `id_usuario` e
  `id_categoria`, todos obligatorios.
- Responde `articulos_creados` y un `resumen` con solicitado, ingresado y restante.
