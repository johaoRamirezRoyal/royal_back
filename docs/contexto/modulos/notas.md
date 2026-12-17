# Notas (`/gestion-academica/notas` — `NotasController`, `NotasService`)

Sistema de notas. Se está construyendo la **parte cualitativa**: desempeños (escala) por
**referentes** de cada **grado**, agrupados en **propósitos** y definidos por **asignatura**, con un
flujo de aprobación antes de calificar y un **boletín trimestral** con historial. La parte
cuantitativa (nota numérica) está en construcción: ver "Notas cuantitativas". Frontend: `frontend/docs/contexto/modulos/notas.md`.

> **Estado (2026-11-13, rama `feat/notas-cualitativas`).** Las 4 fases hechas (backend y
> frontend): modelo, propósitos y referentes con su plan; planilla del docente, ajuste del
> coordinador, vista del curso, observaciones del director y cierre del trimestre con la foto del
> boletín; el PDF del boletín (documento `boletin` de `src/documentos`, lo arma el navegador) y su
> historial. La rama tiene fusionado `main` (permisos por tipo de perfil: `[TipoPerfil::DOCENTE]`).
> Qué se cambió, por qué, el deploy y lo pendiente: [`NOTAS_CUALITATIVAS_2026_11_13.md`](../../NOTAS_CUALITATIVAS_2026_11_13.md).

## Diseño acordado (2026-11-13)

- **Propósito** (antes "dimensión"): catálogo único del colegio, el mismo para todos los grados y
  docentes.
- **Referente** (antes "indicador" o "logro"): de un grado, un periodo, un propósito y una
  asignatura. Cambian por periodo y por asignatura.
- **Subreferente**: hijo de un referente (un nivel). Se califica igual que un referente pero **no
  sale en el boletín**.
- **Calificación**: el docente de la asignatura pone a cada estudiante un desempeño por
  subreferente y un **desempeño final por referente** (lo elige él, no se calcula). El
  **coordinador** (154 de su nivel) puede cambiar ese final; queda quién, cuándo y el valor del
  docente. No hay desempeño final por propósito.
- **Director de grupo**: ve en solo lectura todo lo calificado en su curso y escribe las
  **"Observaciones Generales del Director de Grupo"** (una por estudiante y trimestre).
- **Boletín trimestral**: lo **cierra el coordinador** por curso y periodo. El cierre guarda una
  foto de los datos por estudiante (no cambia aunque luego se corrija una nota) y el PDF se genera
  desde esa foto (`src/documentos` del frontend, pdfmake). El ajuste del coordinador vale hasta el
  cierre. Los trimestres son los periodos académicos (`periodo_academico`).
- Aplica a **todos los niveles cualitativos** (también preescolar). Ya no hay modos por nivel
  (`tipo_unidad`, `calificador`), unidades de tipo asignatura ni sincronización.

## Conceptos y cómo se relacionan

```
nivel_academico.metodo_calificacion ─ CUALITATIVA | CUANTITATIVA | AMBAS
academico_proposito (catálogo único)
grado + periodo
  └─ academico_referente_plan (estado) + _historial
  └─ academico_referente (propósito + asignatura; id_padre → subreferente)
       └─ academico_valoracion_referente (estudiante: desempeño del docente + ajuste del coordinador)
desempeños: academico_escala_valoracion ──< academico_escala_valoracion_nivel
```

- **Método por nivel académico** (`nivel_academico.metodo_calificacion`): `CUALITATIVA`,
  `CUANTITATIVA` (aún no construida) o `AMBAS`. Lo cualitativo aplica solo a cursos **con grado** de
  niveles `CUALITATIVA`/`AMBAS` (`NivelAcademico::califCualitativa`): `sinCualitativa` rechaza los
  endpoints de un curso sin grado ("Asígnaselo en Cursos"). Excepción: `PUT /observaciones` y
  `PUT /asistencia-manual` usan `sinNotas` (cualquier método, con grado), porque el boletín solo
  numérico también las lleva; `vistaCurso` de `NotasCuantitativasService` manda `observacion`,
  `asistencia` (`asistenciaDe`, ahora pública) y `puede.observar` / `puede.asistencia` (solo en
  un nivel CUANTITATIVA; en AMBAS se escriben en la vista de referentes y aquí llegan null, sin consultarlas).
- **Propósitos** (`academico_proposito`): nombre (120), descripción, orden (arrastrable), activo.
  No se borran: se desactivan. Uno desactivado sigue mostrándose en el plan si ya tiene referentes,
  pero no deja enviar ni aprobar.
- **Referentes** (`academico_referente`): por **grado + periodo** (Primero A y B comparten los de
  Primero), con `id_proposito` y `id_asignatura` obligatorios (`id_asignatura` sin FK:
  `academico_asignatura` es MyISAM). Un **subreferente** (`id_padre`) hereda grado, periodo,
  propósito y asignatura del padre (el service los copia); borrar el padre borra los suyos (FK en
  cascada). Los endpoints reciben un `id_curso` (cualquiera del grado) y el backend resuelve su grado.
- **Asignaturas del grado** (`asignaturasDelGrado`): las que tienen carga activa
  (`academico_carga_academica` + `academico_docente_asignatura`, ambas activas) en algún curso activo
  del grado. Un referente de una asignatura que perdió su carga queda **por reubicar**: se lista, lo
  puede mover quien gestiona, y no deja enviar ni aprobar.
- **Escala de desempeños** (`academico_escala_valoracion`): nombre, abreviatura, descripción, color,
  orden, activo. Con niveles en `academico_escala_valoracion_nivel` aplica a esos niveles; sin
  niveles es la escala general. No se borran: se desactivan. `PUT /notas/escalas/orden` renumera.
- **Valoración** (`academico_valoracion_referente`, unique estudiante + referente): `id_escala_docente`
  y `id_docente`; en un referente (no subreferente), `id_escala_ajuste`, `id_ajustado_por` y
  `ajustado_at`. Final = ajuste ?? docente. `id_periodo_academico` repite el del referente;
  `id_curso` es la foto del curso al calificar (la promoción cambia `usuarios.id_curso`). Sin cascada
  desde el referente: **no se quita un referente con notas** (`guardarReferentes` rechaza todo el
  guardado diciendo cuántas tiene).
- Sin FK a `periodo_academico` ni `curso` (MyISAM): valida el service. Un periodo con referentes no
  se puede eliminar (`PeriodoAcademicoServices::eliminarPeriodoAcademico`).

## Plan de referentes (estado y seguimiento)

- `academico_referente_plan` (unique grado + periodo): `BORRADOR` → `EN_REVISION` → `APROBADO`, o
  `DEVUELTO` (con comentario; vuelve a editarse). Se crea al primer cambio; sin fila = `BORRADOR`.
  `academico_referente_plan_historial`: cada referente creado / editado / quitado (`↳` marca un
  subreferente) y cada cambio de estado, con quién, cuándo y el detalle.
- **Solo se califica con el plan `APROBADO`.** Para cambiar un plan aprobado, quien aprueba lo
  **reabre** (vuelve a `BORRADOR`; las notas se conservan, pero no se califica hasta aprobar).
- Enviar exige al menos un referente; enviar y aprobar exigen que ninguno esté por reubicar;
  devolver exige comentario.
- Quién puede qué (`NotasService::rol` / `acciones`, test `AccionesPlanReferentesTest`; el `actor`
  lo arma `NotasController::actor`):
  - **Docente** (`rol['docente']`: carga activa en algún curso del grado): edita en `BORRADOR` /
    `DEVUELTO` **solo los referentes de sus asignaturas** (`rol['asignaturas']`) y **envía a revisión
    los de cada una por separado** (`acciones()['enviar']` / `['retirar']`: ids de asignatura; tabla
    `academico_referente_envio`, una fila por plan y asignatura). Enviada una asignatura, el docente ya
    no la edita (puede retirar el envío mientras el plan siga en borrador o devuelto). Cuando todas las
    asignaturas con carga en el grado enviaron (y hay al menos un referente), el plan pasa solo a
    `EN_REVISION` (historial `ENVIADO` por asignatura y `EN_REVISION`). Devolver y reabrir borran
    todos los envíos: cada docente vuelve a enviar. Se puede enviar una asignatura sin referentes.
    `gradosDelNivel` da `asignaturas_total` / `asignaturas_enviadas`. (2026-11-17; antes enviaba
    quien gestiona el plan completo.)
  - Opción **153** "Notas: gestionar (su nivel)" (antes "Gestionar referentes"; `Permiso::NOTAS_GESTIONAR`): edita todas las asignaturas en los grados de su nivel (no
    envía, salvo que también tenga carga en el grado).
  - Opción **154** "Notas: coordinar y cerrar periodo (su nivel)" (antes "Aprobar referentes"; `Permiso::NOTAS_COORDINAR`): además aprueba (en revisión o, directamente, en borrador o
    devuelto sin esperar los envíos: el seguimiento anota "Aprobados sin pasar por revisión" y las
    asignaturas sin enviar; exige al menos un referente), devuelve (en revisión) y reabre (aprobado);
    en revisión es el único que edita.
  - 153 y 154 editan y reabren también en un **periodo pasado** (ver "Plazos"); el plazo solo
    limita a los docentes.
  - Opciones **172** / **173** "Notas: registro de boletines (su nivel / todos los niveles)" (2026-11-18): solo el Registro de
    boletines y la descarga de las fotos del curso (`GET /boletines`, también la vista previa
    `vista_previa=1` de un curso sin cerrar, desde el 2026-11-20); 172 en su nivel, 173 en
    todos. No dan acceso a Notas del curso ni a Referentes.
  - Nivel = `usuarios.id_nivel` / `id_nivel_2` → `nivel_academico` con
    `DocenteHorarioService::idsNivelAcademicoParaNivel` (tabla `nivel_nivel_academico`: un nivel de
    usuario puede abarcar varios niveles académicos, ej. Preescolar → Prejardín y Educación
    preescolar; ver gestion-academica.md). Con la **99** (y Super Admin) vale para
    todos los niveles. Usuario con 153/154 sin nivel = sin grados (fail-closed).
  - Las acciones van en `puede`; el frontend no las recalcula.
- **Varios docentes en el mismo plan** (`aplanar` + `cambiosDeReferentes`, puras, test
  `CambiosDeReferentesTest`): `PUT /referentes` recibe la lista completa. Un referente de una
  asignatura no editable que viene sin cambios (propósito, asignatura, padre y texto) se ignora; si
  viene cambiado, movido o nuevo, se rechaza todo con "No puedes editar los referentes de «…»". Se
  eliminan solo los de asignaturas editables que no vienen.

## Calificación, vista del curso y cierre

- **Planilla del docente** (`planilla` / `guardarPlanilla`): por curso **y asignatura**, solo con
  carga activa en esa asignatura en ese curso. Trae los referentes de esa asignatura con sus
  subreferentes y, por estudiante, `notas[id_referente] = { docente, ajuste, final }` (el docente ve
  si el coordinador ajustó). Se guarda en plazo, con el plan `APROBADO` y sin cierre. Cada nota es
  `{ id_referente, id_escala }`: `null` quita la del docente (si hay ajuste, la fila se conserva con
  el ajuste); lo que no viene no se toca. El final de un referente lo elige el docente: no se calcula
  de los subreferentes.
- **Observación interna por referente** (`academico_observacion_referente`, modelo
  `ObservacionReferente`, 2026-11-19): texto del docente por estudiante y referente, **no sale en el
  boletín** (`fotoBoletin` arma sus campos uno a uno y no la toma). Tabla aparte de las valoraciones:
  quitar la nota no la borra. Viaja en `PUT /planilla` (`estudiantes.*.observaciones: [{ id_referente,
  observacion }]`, opcional; vacía la borra; el referente tiene que ser de esa asignatura) y sale en
  `GET /planilla` (`estudiantes[].observaciones`) y en la vista del curso
  (`estudiantes[].observaciones_referente`, solo lectura).
- **Estudiantes** (`estudiantesDe`): activos que hoy están en el curso, más los activos que ya tienen
  nota u observación en él en ese periodo aunque se hayan movido (`en_curso: false`). Un estudiante
  inactivo nunca aparece, aunque ya tenga notas cargadas en el periodo.
- **Ajuste del coordinador** (`ajustar`, 154 del nivel del curso): cambia el final de un
  **referente** (no de un subreferente); guarda quién y cuándo, y el valor del docente queda en
  `id_escala_docente`. `id_escala: null` quita el ajuste. Con el plan aprobado y hasta el cierre, **sin
  mirar el plazo** (el coordinador corrige después de la fecha límite).
- **Vista del curso** (`vistaCurso`): para el director de grupo del curso, 153/154 de su nivel, 99 y
  152. Todos los referentes con subreferentes, `notas` con `ajustado_por` / `ajustado_at`, la
  `observacion` de cada estudiante, `cierre` (`{ fecha, usuario }` o null) y `puede`: `observar`
  (director, en plazo, sin cierre), `ajustar` y `cerrar` (154 del nivel, plan aprobado, sin cierre),
  `reabrir_cierre` (154 del nivel, cerrado). La escala va completa (también inactiva).
- **Observaciones Generales del Director de Grupo** (`academico_observacion_general`, unique
  estudiante + periodo): solo el director del curso, en plazo y sin cierre. Vacía = se borra.
- **Cierre** (`cerrar`, 154 del nivel, plan aprobado): crea `academico_cierre_periodo` (curso +
  periodo) y un `academico_boletin` por estudiante con la foto (`fotoBoletin`, pura, test
  `FotoBoletinTest`): curso, grado, periodo, director, fecha del cierre, estudiante, propósitos con
  sus referentes (**sin subreferentes**; propósitos sin referentes no salen) con asignatura y
  desempeño final `{ nombre, abreviatura, color }` (o null), y la observación general. Avisa cuántos
  referentes quedaron sin desempeño pero no lo impide. Cerrado, no se califica, ajusta ni observa.
  Un estudiante que ya tiene boletín en ese periodo (de otro curso) se salta.
  Desde el 2026-11-17 la foto trae además (para el "INFORME EVALUATIVO" de Royal School):
  `id_director`, `anio` ("2026 - 2027", de `anio_escolar`), `escala` (la del nivel, en orden:
  `{ nombre, abreviatura }`), `estudiante.usuario` (`usuarios.user`), `numero_lista` (posición en
  la lista del curso por apellido), `inasistencias` (días distintos con alguna clase marcada
  `AUSENTE` en `academico_asistencia_estudiante` dentro de las fechas del periodo) y
  `llegadas_tarde` (desde el 2026-12-16, días distintos con alguna marca `TARDE` en la asistencia por
  clase o diaria; las de portería, `llegadas_tardes`, van aparte y no se suman). De las
  clases solo cuentan las `DICTADA`, igual que en las métricas de asistencia. Las fotos
  anteriores no los traen.
- **Asistencia a mano** (2026-11-18, `asistenciaDe`, tabla `academico_asistencia_manual`): cada dato
  del boletín es el escrito a mano si lo hay, **aunque haya registros**, y si no, el conteo de los
  registros (o 0 en la foto). `PUT /notas/asistencia-manual { id_curso, id_periodo, estudiantes:
  [{ id_estudiante, inasistencias|null, llegadas_tarde|null }] }` (null = usar el conteo): el
  director del curso en plazo o 154 del nivel, sin cierre. La vista del curso trae por estudiante
  `asistencia { inasistencias, inasistencias_registradas, inasistencias_manual, llegadas_tarde,
  llegadas_registradas, llegadas_manual }` (`*_registradas` null = sin ningún registro) y
  `puede.asistencia`. Migración `2026_11_18_100000_create_academico_asistencia_manual_table`.
- **Cierre general por nivel** (`cerrarNivel`, `POST /cierre/nivel { id_nivel, id_periodo }`, 154
  de ese nivel o 99): cierra el periodo en todos los cursos cualitativos activos del nivel con la
  misma lógica del cierre por curso (`guardarCierre`). Salta los ya cerrados y los de grados con
  los referentes sin aprobar; cada curso va en su transacción, así que un error en uno no deshace
  los demás. Responde `{ cerrados: [{ curso, boletines, sin_nota }], saltados: [{ curso, motivo }] }`.
  El botón "Cerrar periodo del nivel" está en el Registro de boletines (2026-12-10; antes en
  Referentes, que ahora solo enlaza allí cuando `puede_cerrar`).
  `GET /referentes/grados` trae además `id_nivel` y `cursos_cerrados` por grado.
- **Reabrir el cierre** (`reabrirCierre`, 154 del nivel): borra el cierre y sus boletines (en
  cascada); al cerrar de nuevo se generan otra vez.
- **Fotos del boletín** (`fotosDelCurso($curso, $periodo, $fecha)`, 2026-11-20): arma la foto de cada
  estudiante (por id_user, en orden de lista) y cuánto le falta (`sin_nota`), sin guardar nada.
  `guardarCierre` la usa y guarda las fotos (salvo las de quien ya tiene boletín en el periodo).
- **Vista previa** (`GET /boletines?vista_previa=1`, mismo acceso que `GET /boletines`): con el
  periodo abierto, las fotos tal como quedarían si se cerrara ahora (`fotosDelCurso` con `now()`).
  No guarda nada; el frontend la pinta con la marca de agua "VISTA PREVIA".
- **Cierre con nota numérica** (fases 5 y 6, 2026-12-10). `cerrar` y la vista previa aceptan cualquier
  curso con grado y método (`sinNotas`); el plan aprobado solo se exige si hay referentes
  (`conReferentes`: nivel cualitativo o Ambas y grado no descriptivo). `fotosDelCurso` agrega a cada
  foto el bloque `cuantitativa` (`NotasCuantitativasService::paraBoletin`: leyenda de la primera
  planilla y, por asignatura con carga o planilla, componentes con promedio, definitiva que vale,
  calculada, `ajustada`, estado y desempeño) y cuenta `sin_definitiva`. Nivel **Cuantitativa**: foto
  `tipo: "CUANTITATIVA"` (`fotoCuantitativa`: ficha, asistencia y observación general, sin
  propósitos). Nivel **Ambas**: la foto de referentes (o descriptiva) más el bloque. **Decisión 5:** una
  asignatura sin definitiva no impide cerrar (el boletín pone "—"); el mensaje dice cuántas quedaron.
  `cerrarNivel` incluye los cursos numéricos (`esCursoConNotas`) y salta los solo numéricos sin ninguna nota: la
  planilla se crea al abrirla y no cuenta ("Sin notas numéricas en el periodo"); `registroBoletines` también los lista. La vista
  numérica del curso (`GET /curso-cuantitativo`) trae `cierre` y `puede.cerrar` / `reabrir_cierre`
  (solo nivel Cuantitativa: en Ambas se cierra desde la vista de referentes). Prueba:
  `test_bloque_del_boletin` en `tests/Feature/GestionAcademica/PlanillaCuantitativaTest.php`.

## Evaluación descriptiva (2026-11-17)

Para grados que no califican por referentes ni escala (los más pequeños: Pre-jardín, Stem...).
Modelo del colegio: el "Boletín Descriptivo" (Word de ejemplo de Pre-Jardín, primer período).

- **Por grado**: `academico_grado.tipo_evaluacion` = `REFERENTES` (por defecto) | `DESCRIPTIVA`, en
  Configuración académica → Grados (`CursosController::guardarGrado`). Todos los cursos del grado
  lo comparten. Un curso sin grado (Stem A hoy) queda fuera de notas: hay que crearle un grado.
- **Campos por propósito** (`academico_proposito_campo`: nombre, orden, activo): se editan con el
  propósito (`PUT /propositos/{id}` con `campos: [{ id?, nombre, activo? }]`, la lista completa en
  orden). Un campo que no viene se borra, o se **desactiva** si ya tiene textos. `GET /propositos`
  trae `campos[]`.
- **Textos** (`academico_valoracion_descriptiva`, unique estudiante + campo + periodo): los escribe
  **solo el director de grupo del curso** (desde 2026-11-19; antes, cualquier docente con carga; un
  curso descriptivo ya no sale en `mis-cursos` a quien no lo dirige), en plazo y sin cierre
  (`planillaDescriptiva` / `guardarPlanillaDescriptiva`, `GET|PUT /planilla-descriptiva`). Texto
  vacío = se borra. El director escribe las observaciones generales como siempre.
- `GET /mis-cursos` trae `tipo_evaluacion` por curso; `GET /planilla` (por asignatura) rechaza un
  curso descriptivo y `GET /planilla-descriptiva` uno por referentes.
- **Vista del curso**: `tipo_evaluacion`; en un curso descriptivo los estudiantes traen `textos`
  (id_campo → texto) y `propositos[]` trae `campos[]` (`datosDescriptivos`); `referentes` y
  `asignaturas` vienen vacíos. `puede.ajustar` siempre false.
- **Cierre**: igual, pero **sin plan que aprobar** (`cerrar` y `cerrarNivel` no lo exigen en un
  grado descriptivo). La foto (`fotoDescriptiva`, pura, test `FotoDescriptivaTest`) lleva
  `tipo: "DESCRIPTIVA"` y, por propósito, `campos: [{ nombre, texto|null }]`, con la misma cabecera
  de la foto por referentes. Todas las fotos llevan ahora `tipo` (`REFERENTES` en las de
  referentes). El aviso del cierre cuenta los campos sin texto. La foto guarda todos los campos
  (también los vacíos); el PDF del frontend omite los campos sin texto y los propósitos sin ninguno
  lleno (2026-11-20), así que no hace falta volver a cerrar para que un boletín viejo salga así.
- **Referentes**: `GET /referentes/grados` trae `tipo_evaluacion` por grado (la página no muestra
  plan para los descriptivos).
- ponytail: cambiar el tipo de un grado que ya tiene referentes o textos no está bloqueado; lo que
  no aplica al tipo nuevo simplemente no se muestra.

## Plazos

Años escolares y periodos académicos (validación de fechas, cruces): ver `gestion-academica.md`.

- `periodo_academico.fecha_limite_notas` (nullable, ≥ `fecha_fin`). Se califica desde `fecha_inicio`
  hasta `fecha_limite_notas ?? fecha_fin` (`NotasService::periodoEditable`, test
  `PeriodoEditableNotasTest`).
- Los referentes se trabajan hasta esa misma fecha límite, también antes de que empiece el periodo.
  Ese plazo solo limita a los **docentes** (editar, enviar, retirar): coordinación (153/154) edita y
  reabre los referentes de un **periodo pasado** (2026-11-18). El plan trae `periodo_pasado` y
  `fecha_cierre` para que la UI lo advierta, y cada cambio en el seguimiento lleva "periodo pasado".
  Además, cada guardado con cambios en un periodo pasado registra aparte `FUERA_DE_PLAZO` en el
  historial ("El periodo cerró el dd/mm/aaaa. Referentes y subreferentes: N creados, M editados…"),
  como constancia de que se cambiaron después del cierre.
- Los periodos se listan por año vigente **sin filtrar `activo`** (el cron
  `periodos:desactivar-vencidos` los apaga al pasar `fecha_fin`).

## Notas cuantitativas (fases 1 a 4: 2026-12-03; cierre y boletín, fases 5 y 6: 2026-12-10)

Plan completo, decisiones pendientes y fases: `frontend/docs/plan-notas-cuantitativas.md`. Hecho:
la configuración, el motor de cálculo, la planilla del docente y Notas del curso con el ajuste de
coordinación. **Aún no hay cierre ni boletín numéricos** (un curso solo cuantitativo no se cierra).

- **Notas del curso, parte numérica** (fase 4, `vistaCurso`, `GET /curso-cuantitativo`, mismo acceso
  que `/curso`: `veCursoCompleto`): por asignatura (las de carga activa en el curso y las que ya
  tienen planilla; `escala` null = sin planilla), el resultado de cada estudiante con el mismo
  cálculo de la planilla del docente (`calcular` + `formatoResultado`, compartidos). `filtrosCursos`
  (`GET /cursos`) ya trae los cursos de cualquier método con su `metodo`.
- **Ajuste** (`academico_definitiva_ajuste`, unique planilla + estudiante; `ajustar`,
  `PUT /ajuste-cuantitativo`): sobre **la definitiva** de la asignatura, solo **154 del nivel**
  (`NotasService::apruebaEnNivel`, ahora `public static`), sin cierre y **sin mirar el plazo**, con
  **motivo obligatorio** (también para quitarlo). Se puede ajustar una planilla incompleta (p. ej. un
  estudiante que llegó tarde), pero la asignatura tiene que tener planilla. `final` = ajuste ??
  definitiva (que solo existe completa) y `desempeno_final` sale del motor con el valor final. Cada
  cambio deja una fila `AJUSTE` en el historial (motivo, quién, `fuera_de_plazo`). El docente ve el
  ajuste en su planilla. Decisión 9 del plan tomada con la opción mínima (falta confirmarla).
- **Historial** (`historial`, `GET /historial-cuantitativo`, mismo acceso que `/curso`): notas y
  ajustes de un estudiante en una planilla, lo más reciente primero (hasta 200). Cada nota se nombra por su componente y su descripción ("PCP · Taller 3"), no por "Nota N": la tabla numera N1, N2… por posición y tras quitar una no coincidirían; las quitadas llevan "(quitada)" (auditoría 2026-12-04).
- Probado en una transacción deshecha: E1 completo 79,8; E2 parcial 39 → ajuste a 75 (final 75, sigue
  PARCIAL); rechaza 101, 75,55, sin motivo, coordinador de otro nivel, asignatura sin planilla,
  estudiante ajeno y quitar un ajuste inexistente; un curso cualitativo no entra.
- **Auditoría de las fases 1–4 (2026-12-04)**, ajustes:
  - Guardar en una columna que ya no está activa (otro docente de la asignatura la quitó) responde
    **409**; la planilla del docente se recarga sola conservando lo demás escrito sin guardar.
  - `crearActividad` bloquea la fila de la planilla (`lockForUpdate`) antes de numerar: dos creaciones a
    la vez se hacen una tras otra (el bloqueo de las filas del componente no cubría un componente sin
    notas). Comprobado con dos procesos: el segundo esperó a que el primero soltara.
  - Ajustar en un curso que no califica con nota dice eso (antes, "Curso o periodo no encontrado").
  - `NotasCuantitativasService::fallo`: un error de base de datos (`QueryException`) se registra en el
    log y responde un texto genérico, sin el SQL, la base ni el host. Solo en este servicio: el resto del
    backend sigue devolviendo `getMessage()` (patrón general, fuera de este alcance).

- **Sistema de evaluación** (`academico_sistema_evaluacion`, modelo `SistemaEvaluacion`): nombre,
  `nota_minima`, `nota_maxima`, `decimales` (0–2), `redondeo` (`MITAD_ARRIBA` | `TRUNCAR`), activo.
  Varios niveles pueden usar el mismo. No se borra; uno que usa algún nivel no se desactiva.
- **Componentes** (`academico_sistema_evaluacion_componente`): nombre, abreviatura, descripción,
  `porcentaje`, `minimo_notas` (opcional, 1–30: la planilla avisa si el docente creó menos; no impide
  guardar ni cambia el cálculo; hasta el 2026-12-03 era `cantidad_notas`, las columnas con que arrancaba
  la planilla), `calculo` (`PROMEDIO`), orden, activo. Se guardan con el sistema (lista completa, en orden); **los que no vienen se
  desactivan, nunca se borran** (las planillas los usarán). Los activos suman exactamente 100 %.
- **Rangos** (`academico_sistema_evaluacion_rango`, unique sistema + desempeño y sistema + desde):
  solo el **límite inferior** de cada desempeño de `academico_escala_valoracion`; el superior es el
  inicio del siguiente y el más alto llega a la máxima. El más bajo empieza en la mínima. Así no
  puede haber vacíos ni solapes. Se reemplazan todos al guardar.
- **Nivel → sistema**: `nivel_academico.id_sistema_evaluacion` (sin FK: `nivel_academico` es MyISAM
  en producción). Al asignar (y al guardar un sistema que ya usan niveles) los rangos deben cubrir
  **exactamente** la escala activa del nivel (`NotasService::escalaDelNivel`, ahora `public static`):
  ni faltar ni sobrar desempeños. **Cambiar la escala también lo valida** (2026-12-03):
  `guardarEscala`, dentro de su transacción y ya con el cambio hecho, llama a
  `NotasCuantitativasService::errorDeCoberturaDeNiveles` con los niveles del desempeño antes y
  después (todos si alguno de los dos lados es la escala general) y, si un nivel con sistema queda
  con un desempeño sin rango o con un rango de un desempeño que ya no es suyo (nuevo, desactivado o
  movido de nivel), deshace y responde "No se guardó el desempeño. …". Se probó en una transacción
  deshecha: rechaza crear uno para el nivel, desactivarlo y quitarle el nivel; deja editar la
  descripción, crear uno general cuando el nivel tiene escala propia y cambiar niveles sin sistema.
  Como escala y rangos se validan uno contra el otro, para cambiar la escala de un nivel con sistema
  hay que dejar «Sin sistema» los niveles que lo usan, cambiar escala y rangos, y reasignarlo: lo dice
  el mensaje.
- **Equivalencia nacional** (`academico_escala_valoracion.equivalencia_nacional`: `SUPERIOR` | `ALTO` |
  `BASICO` | `BAJO`, nullable; Decreto 1290): del desempeño, no de una nota. Se edita en la escala.
- **Motor** (`CalculoCuantitativo`, puro, test `CalculoCuantitativoTest`): todo en enteros (notas en
  centésimas, porcentajes en centésimas de punto); con float, 88,95 podía redondear al desempeño de
  abajo. Promedio por componente = media de las notas registradas (null sin notas, nunca 0);
  acumulado = Σ promedio × porcentaje de los componentes con notas, sumado como fracciones exactas y
  redondeado una sola vez; estado `COMPLETA` (cada componente tiene actividades y todas con nota) /
  `PARCIAL` / `SIN_NOTAS`; definitiva y desempeño solo en `COMPLETA`. También `errorDeNota`
  (rango y decimales) y `errorDeConfiguracion` (las reglas del sistema). `NotasCuantitativasService::configDe`
  pasa un sistema a la forma que recibe el motor.
- `NotasCuantitativasService` no inyecta `NotasService` (lo hará al revés `NotasService`, para la foto
  del boletín): lo compartido se llama estático (`periodoEditable`, `asignaturasConCarga`,
  `estudiantesDe`, `errorSiCerrado`, `escalaDelNivel`, ahora `public static`). Inyectarlos uno en
  el otro sería circular.
- **Planilla** (fase 3; `academico_planilla_cuantitativa`, unique curso + asignatura + periodo): la
  crea `planilla()` la primera vez que la abre **el docente con carga** en esa asignatura del curso,
  **solo con el periodo en plazo** (`periodoEditable`; fuera de plazo y sin planilla responde que el
  periodo aún no empieza o ya venció, sin crear nada: si no, se congelaría antes de tiempo la
  configuración de un periodo futuro; una planilla ya creada se sigue viendo en solo lectura),
  con la **foto de la configuración** del sistema del nivel en `configuracion` (enteros de `configDe`
  más nombres, siglas, colores y el mínimo de notas; `fotoConfiguracion`) y **sin columnas**. Cambiar
  después el sistema no la toca (salvo el **mínimo de notas**, que solo avisa y se lee del sistema vigente: fijarlo a mitad de periodo llega también a las planillas abiertas; auditoría 2026-12-04),
  **mientras tenga alguna calificación**: una que nunca se ha calificado (sin historial) toma la
  configuración vigente al abrirla o al guardar su primera nota o ajuste, en plazo y sin cierre (`actualizarSinCalificar`, 2026-12-17). Si eso oculta
  columnas que el docente creó, `notas_ocultas` las lista (desactivadas sin ninguna nota) hasta que califique. Sin
  sistema, o con uno que ya no cubre la escala del nivel, no se crea (fail-closed). Curso sin grado: no
  entra, como en lo cualitativo.
- **Cierre y guardado a la vez** (2026-12-17): `guardarCierre` bloquea las planillas del curso antes de
  la foto (`bloquearPlanillas`), y guardar notas, crear o quitar columnas y ajustar bloquean la suya y
  vuelven a mirar el cierre (`bloquearYErrorSiCerrado`). El bloqueo va primero en la transacción: si se
  lee antes, MySQL puede responder con datos viejos. Solo cubre la parte numérica.
- **Notas (columnas) del docente** (decisión 4 del colegio, 2026-12-03; `academico_actividad`):
  `crearActividades` / `editarActividad` / `quitarActividades` (`POST /planilla-cuantitativa/actividades`,
  `PUT …/actividades/{id}`, `POST …/actividades/quitar`; quitar una sola es un lote de una). Cada una es "Nota N" de un componente (N cuenta también
  las quitadas, para no repetirse) con **descripción obligatoria** (120) y **fecha opcional**; hasta 30
  activas por componente. Solo el docente con carga, en plazo, sin cierre y con la planilla ya creada
  (`planillaEditable`). Quitar una **sin calificaciones la borra**; **con calificaciones la desactiva**:
  sale de la planilla y del promedio, sus notas y su historial se conservan (y ya no se puede calificar
  en ella). Un componente sin notas no deja completar la planilla (regla del motor). Las columnas que
  existían antes (las planillas de Undécimo A y B en `sami_royal`) quedaron sin descripción: salen como
  "Nota 1"… hasta que el docente la escriba. Probado en una transacción deshecha con Décimo B.
- **Varias notas a la vez y desempeño por componente** (2026-12-04): `crearActividades` recibe `notas: [{ descripcion,
  fecha? }]` (1–30, todas o ninguna; cada una "Nota N" siguiendo el mayor número usado; rechaza el lote si
  pasaría de 30 activas o si alguna no tiene descripción). `formatoResultado` trae en cada componente el
  `desempeno` de su promedio (`CalculoCuantitativo::desempeno`, informativo). `vistaCurso` trae
  `asignaturas[].notas` (notas activas de su planilla) para avisar cuáles no tienen notas.
- **Componentes con notas fijas** (2026-12-04; `academico_sistema_evaluacion_componente.notas_fijas`,
  JSON con las descripciones, null = las crea el docente; migración `2026_12_04_100000`): la institución
  define las notas del componente en Configuración académica. Van en la foto de la planilla y
  `crearPlanilla` las crea (en la misma transacción que la planilla). En ese componente el docente
  califica, pero `crearActividades` / `editarActividad` / `quitarActividades` lo rechazan (`esFijo`, según la
  foto: marcar un componente como fijo después **no** cambia las planillas ya creadas). El mínimo de
  notas no aplica a un componente fijo (se guarda null). La planilla trae `componentes[].fijas`.
  Probado en una transacción deshecha: la planilla nueva trae las notas fijas; agregar, editar o quitar
  en ese componente se rechaza; calificar en ellas y agregar en otro componente sí; una planilla vieja
  no cambia.
- **Notas** (`academico_nota_cuantitativa`, unique actividad + estudiante): celda vacía = sin fila,
  nunca 0. `guardarPlanilla()` recibe solo las celdas cambiadas (`valor` null = borrar); **todo o
  nada**: columna ajena o inactiva, estudiante fuera de `estudiantesDe`, nota fuera de la escala o
  con más decimales que el sistema → no guarda ninguna y dice cuál ("Ana Pérez, PCP · Nota 2: …").
  En plazo (`periodoEditable`) y sin cierre. Escribe **en bloque** (borrado con `whereIn`, `upsert` sobre
  `uq_nota_cuantitativa` e `insert` del historial con `created_at` explícito, de a 500): unas 30 consultas
  para toda una grilla, antes 2 por celda. Guardar, crear y quitar notas bloquean la fila de la planilla
  (`lockForUpdate`) y se hacen una tras otra: guardar vuelve a mirar las columnas ya con el bloqueo (si
  otro docente quitó una, 409) y quitar decide "¿tiene notas?" dentro de la misma transacción. Prueba:
  `tests/Feature/GestionAcademica/PlanillaCuantitativaTest.php` (SQLite en memoria). Cada cambio inserta en `academico_nota_cuantitativa_historial`
  (`NOTA`, antes → después, quién) en la misma transacción. Responde la planilla recalculada.
- `estudiantesDe` suma a quien tenga notas numéricas en el curso y periodo; `misCursos` trae los
  cursos de cualquier método (con grado) y su `metodo`; un curso descriptivo también sale al docente
  con carga si el nivel califica con nota. Se comparó con el código anterior (14 consultas
  cualitativas): mismas respuestas, salvo `metodo` en mis-cursos.
- Probado en una transacción deshecha con Undécimo A (Media): sin sistema no abre; con sistema crea
  la planilla una sola vez; 95/90/100 · 92 · 98/96 con 65/25/10 % da 94,5 (Alto); una sola nota de
  PCP da parcial 57,5 sin definitiva; borrar una nota la vuelve parcial; rechaza 19,9, 80,55, columna
  o estudiante ajenos, otra asignatura, periodo fuera de plazo y un curso cualitativo; un lote con una
  mala no guarda ninguna; cambiar el sistema no altera la planilla creada.

## Endpoints y permisos (`routes/api/gestionAcademica.php`, prefijo `/notas`)

| Endpoint | Quién |
|---|---|
| `GET/POST /escalas`, `PUT /escalas/{id}`, `PUT /escalas/orden` | 99 |
| `GET/POST /propositos`, `PUT /propositos/{id}`, `PUT /propositos/orden` (ruta antes de `{id}`) | 99 |
| `GET/PUT /propositos/titulo-boletin` `{ titulo: NOMBRE\|DESCRIPCION }` | 99. Qué sale como título de cada propósito en el boletín (`configuracion_academica.titulo_proposito_boletin`, migración `2026_11_19_100000`); `GET /boletines` y `/boletines/estudiante` lo devuelven como `titulo_proposito` y el PDF lo aplica al imprimir (también a boletines ya cerrados) |
| `GET /metodos-nivel`, `PUT /metodos-nivel/{id}` `{ metodo }` | 99. El GET trae también `id_sistema_evaluacion` |
| `PUT /metodos-nivel/{id}/sistema` `{ id_sistema_evaluacion: id\|null }` | 99. Qué sistema de evaluación numérica usa el nivel (valida que cubra su escala) |
| `GET/POST /sistemas-evaluacion`, `PUT /sistemas-evaluacion/{id}` `{ nombre, nota_minima, nota_maxima, decimales, redondeo, activo?, componentes: [{ id?, nombre, abreviatura?, descripcion?, porcentaje, cantidad_notas, activo? }], rangos: [{ id_escala, desde }] }` | 99. El GET trae cada sistema con componentes (también inactivos), rangos y `niveles` que lo usan. Números como texto o número con hasta 2 decimales |
| `GET /plan?id_curso&id_periodo` | docente con carga en el grado, 153/154 de su nivel, 99 o 152 (solo lectura) |
| `PUT /referentes`, `POST /plan/estado` `{ accion: enviar\|retirar\|aprobar\|devolver\|reabrir, id_asignatura? (enviar/retirar), comentario? }` | docente con carga en el grado o 153/154 de su nivel; el service valida estado, plazo (solo a docentes) y asignaturas |
| `GET /referentes/grados?id_anio=&id_periodo=` | 153 / 154 (grados del nivel con cursos, directores, cantidad de referentes, estado y `alcance`). Año (2026-11-23): `anios`, `id_anio`, igual que el Registro de boletines (`anioYPeriodo`); en un año que no es el vigente `puede_cerrar` es false y se suman los cursos ya inactivos que cerraron en el periodo y, por cada grado con plan o referentes sin cursos hoy, su curso más reciente (`conCursosDelPasado`) |
| `GET /mis-cursos` | tipo Docente: `cursos[] { id_curso, curso, grado, es_director, metodo, tipo_evaluacion, asignaturas[] { id, nombre } }` y `periodos` |
| `GET /planilla-cuantitativa?id_curso&id_periodo&id_asignatura`, `PUT /planilla-cuantitativa` `{ id_curso, id_periodo, id_asignatura, notas: [{ id_estudiante, id_actividad, valor\|null }] }` | perfiles docente; el service exige nivel Cuantitativa / Ambas, grado, carga en esa asignatura y curso; el PUT además plazo y sin cierre. El GET trae ficha, `sistema`, `componentes[]` con `actividades[]`, `rangos[]` (con `hasta`) y `estudiantes[]` con `notas` (id_actividad → valor) y `resultado` (promedios, acumulado, definitiva, estado, desempeño) |
| `POST /planilla-cuantitativa/actividades` `{ id_curso, id_periodo, id_asignatura, id_componente, descripcion, fecha? }`, `PUT /planilla-cuantitativa/actividades/{id}` `{ …, descripcion, fecha? }`, `POST /planilla-cuantitativa/actividades/quitar` `{ id_curso, id_periodo, id_asignatura, ids }` (una o varias, todas o ninguna) | perfiles docente; el service exige carga, plazo, sin cierre y planilla creada. Responden la planilla actualizada |
| `GET /planilla?id_curso&id_periodo&id_asignatura`, `PUT /planilla` | perfiles docente; el service exige carga en esa asignatura y curso |
| `GET /planilla-descriptiva?id_curso&id_periodo`, `PUT /planilla-descriptiva` | perfiles docente; grado DESCRIPTIVA y director de grupo del curso. El PUT acepta `estudiantes.*.observacion` (opcional): la observación general del director (`ObservacionGeneral`, la del boletín), en la misma transacción que los textos |
| `GET /cursos` | 99, 152 (todos los cursos cualitativos) o 153/154 (los de su nivel), con `periodos` |
| `GET /curso?id_curso&id_periodo` | director del curso, 153/154 de su nivel, 99 o 152 (403 si no). `puede.calificar`: ids de las asignaturas del director con carga (en plazo, plan aprobado, sin cierre), que califica desde ahí con `PUT /planilla`; `escala_nivel`: ids que valida el guardado; `asignaturas[].docente`: quién la califica en el curso (carga activa, varios separados por coma) |
| `PUT /observaciones` | perfiles docente; el service exige ser el director del curso |
| `PUT /asistencia-manual` `{ id_curso, id_periodo, estudiantes: [{ id_estudiante, inasistencias\|null, llegadas_tarde\|null }] }` | tipo Docente o 154; el service exige el director del curso en plazo o 154 de su nivel, sin cierre |
| `PUT /ajuste`, `POST /cierre`, `DELETE /cierre` | 154; el service exige el nivel del curso |
| `GET /curso-cuantitativo?id_curso&id_periodo`, `GET /historial-cuantitativo?id_curso&id_periodo&id_asignatura&id_estudiante` | como `/curso` (`veCursoCompleto`: 99/152, 153/154 de su nivel o el director del curso) |
| `PUT /ajuste-cuantitativo` `{ id_curso, id_periodo, id_asignatura, id_estudiante, valor\|null, motivo }` | 154; el service exige su nivel, sin cierre, planilla existente y motivo |
| `POST /cierre/nivel` `{ id_nivel, id_periodo }` | 154; el service exige ese nivel (con 99, cualquiera) |
| `GET /boletines?id_curso&id_periodo` | como `GET /curso`: `{ boletines: [{ id_estudiante, datos }], firmas }` (las fotos del cierre, por apellido; vacío si no está cerrado). Con `vista_previa=1`: las que quedarían si se cerrara ahora (`fotosDelCurso`, lo mismo que guarda el cierre; no guarda nada); la vista previa tiene el mismo acceso (también 172/173 desde el Registro, decisión del colegio 2026-11-20) |
| `GET /boletines/estudiante?id_estudiante` | ruta como `GET /curso`; `{ historial: [{ id_periodo, id_curso, periodo, curso, cerrado_at, datos }], firmas }` (lo más reciente primero) solo de los cursos que quien pide puede ver |
| `GET /boletines/registro?id_anio&id_periodo` | 99, 152, 153, 154, 172, 173 (99/152/173 todos los cursos; 153/154/172 los de su nivel; `GET /boletines` acepta también 172 en su nivel y 173): `{ anios: [{ id, nombre, vigente }], id_anio, periodos, id_periodo, cursos: [{ id, nombre, grado, nivel, cierre: { fecha, usuario, boletines } \| null, puede, pendientes: [{ texto, bloquea }] }] }` — `registroBoletines` (2026-12-10: `puede` = 154 del nivel del curso, para cerrar o reabrir desde el registro con las rutas de cierre de siempre; `pendientes`, solo sin cerrar, de `pendientesDeCierre` con consultas fijas: referentes sin aprobar (`bloquea`), solo numérico sin notas ("Ninguna nota numérica en el periodo: el cierre del nivel lo salta", aviso), estudiantes del curso sin observación general (aviso, cuenta los que hoy están en el curso)); incluye cursos cerrados que luego se desactivaron. Año (2026-11-23, `anioYPeriodo`, compartido con `/referentes/grados`): `id_anio`, o el del `id_periodo`, o el vigente; `anios` = los que tienen periodos; un periodo de otro año se cambia por el editable o el último del año; en un año que no es el vigente solo salen los cursos cerrados |

`firmas`: id_director → data URL PNG/JPEG de su firma activa («Mi firma», `Firma::contenidoActiva`,
la misma que usa Inventario). No se guarda en la foto: es la que tenga al imprimir. Sin firma o si
no se pudo leer, no viene. En local la firma suele no leerse (la URL es de `/api/public`, que pide
sesión): el boletín sale con el recuadro en blanco.

"Perfiles docente" en esta tabla = `[TipoPerfil::DOCENTE]` en la ruta (Docente y Docente ICT en el
Royal; cada colegio lo define en `perfiles.tipo`).

- `PUT /referentes`: `{ id_curso, id_periodo, referentes: [{ id?, id_proposito, id_asignatura,
  descripcion, subreferentes?: [{ id?, descripcion }] }] }` (hasta 100 referentes y 30
  subreferentes cada uno). Responde los referentes guardados.
- `GET /plan` → `{ curso, periodo, estado, grado, compartido, propositos[] (activos y los ya usados),
  asignaturas[] { id, nombre, con_carga, editable }, referentes[] { id, id_proposito, id_asignatura,
  descripcion, orden, subreferentes[] { id, descripcion, orden } }, historial[], puede }`.
  `asignaturas[].editable` = puede editar sus referentes (aparte del estado; ese lo dice
  `puede.editar`). `con_carga: false` = asignatura por reubicar.
- `PUT /planilla`: `{ id_curso, id_periodo, id_asignatura, estudiantes: [{ id_estudiante, notas: [{
  id_referente, id_escala|null }] }] }`.
- `PUT /observaciones`: `{ id_curso, id_periodo, observaciones: [{ id_estudiante, observacion|null }] }`
  (hasta 3000 caracteres).
- `PUT /ajuste`: `{ id_curso, id_periodo, id_estudiante, id_referente, id_escala|null }`.
- `POST /cierre` y `DELETE /cierre`: `{ id_curso, id_periodo }`.

Opciones (módulo 14, no otorgadas a ningún perfil; se asignan en `/permisos`):
**152** "Gestión Académica — Notas: consultar (todos los cursos)", **153** "… Notas: gestionar (su
nivel)", **154** "… Notas: coordinar y cerrar periodo (su nivel)", **172**/**173** "… Notas: registro
de boletines (su nivel / todos los niveles)". Nombres generales desde 2026-12-10
(`2026_12_10_100000_renombrar_opciones_notas`: solo cambia `cron_opciones.nombre`; antes "Consultar
notas", "Gestionar referentes", "Aprobar referentes" y "Ver registro de boletines"), porque ya no son
solo de referentes. En producción el 149 y el 150 ya son de otros módulos: por eso no se usan.

## Migraciones

1. `2026_11_05_110000_create_academico_grado_table`: catálogo de grados y `curso.id_grado` (ver
   gestion-academica.md). Corre **antes** que las tablas de notas (FK a `academico_grado`).
2. `2026_11_05_120000_create_academico_notas_cualitativas_tables`: todo el esquema (método por
   nivel, fecha límite de notas, escala y sus niveles, propósitos, referentes, plan e historial,
   valoraciones por referente).
3. `2026_11_05_120100_seed_opciones_notas`: opciones 152, 153 y 154.
4. `2026_11_05_120200_create_academico_boletin_tables`: observaciones generales del director,
   cierre del periodo por curso y boletines (foto JSON). En `sami_royal` se corrió con `migrate`.
5. `2026_11_05_120300_create_academico_evaluacion_descriptiva_tables`: `academico_grado.tipo_evaluacion`,
   campos por propósito y textos descriptivos. En `sami_royal` se corrió con `migrate` (2026-11-17).
6. `2026_11_05_120400_create_academico_referente_envio_table`: envío de referentes por asignatura.
7. `2026_11_18_100000_create_academico_asistencia_manual_table`: inasistencias y llegadas tarde del
   boletín escritas a mano.
8. `2026_11_18_110000_seed_opciones_registro_boletines`: opciones 172 y 173.
9. `2026_11_19_100000_add_titulo_proposito_boletin_to_configuracion_academica_table`: título del
   propósito en el boletín (`NOMBRE` | `DESCRIPCION`).
10. `2026_11_19_110000_create_academico_observacion_referente_table`: observación interna por
    estudiante y referente.
11. `2026_12_03_100000_create_academico_sistema_evaluacion_tables`: notas cuantitativas, fase 1
    (sistemas, componentes, rangos, `nivel_academico.id_sistema_evaluacion` y
    `academico_escala_valoracion.equivalencia_nacional`). En `sami_royal` se corrió con `migrate --path`.
12. `2026_12_03_110000_create_academico_planilla_cuantitativa_tables`: notas cuantitativas, fase 3
    (planilla, actividades, notas e historial). En `sami_royal` se corrió con `migrate --path`; su SQL
    en `migraciones_sql.sql` sale de `migrate --pretend`.
13. `2026_12_03_120000_create_academico_definitiva_ajuste_table`: notas cuantitativas, fase 4 (ajuste
    de coordinación). Igual que la 12: `migrate --path` y SQL de `--pretend`.
14. `2026_12_03_130000_columnas_del_docente_en_planilla_cuantitativa`: descripción y fecha en las notas,
    `minimo_notas` en vez de `cantidad_notas`. SQL escrito a mano (no se deshizo la migración: ya había
    planillas con notas en `sami_royal`); se comparó con el esquema resultante.
15. `2026_12_04_100000_add_notas_fijas_to_academico_sistema_evaluacion_componente`: componentes con notas
    fijas.
16. `2026_12_10_100000_renombrar_opciones_notas`: nombres más generales de las opciones 152, 153, 154, 172
    y 173 (solo el nombre).

La 11 a la 16 no están desplegadas: orden y comprobaciones en
[`NOTAS_CUANTITATIVAS_2026_12_17.md`](../../NOTAS_CUANTITATIVAS_2026_12_17.md#despliegue).

Todas las tablas de notas son `engine = InnoDB` (en producción el motor por defecto es MyISAM y
las FK fallaban con errno 150). **Desde que las 1–6 están en producción, un cambio va en una
migración nueva**; ya no se reescriben las existentes. Hasta entonces sí se reescribían:
el 2026-11-13 la 120000 pasó de dimensiones/logros a propósitos/referentes. En `sami_royal` local se
aplicó a mano (sin `migrate:rollback`, porque el `down()` del seed viejo borraba los permisos de las
opciones 149 y 150, que ya son de otros módulos): se borraron las tablas viejas y las columnas
`tipo_unidad`/`calificador`, se corrió `down()` + `up()` de la nueva y se restauraron la escala, el
método por nivel y las fechas límite; las dimensiones de tipo DIMENSION pasaron a ser los propósitos
iniciales; las opciones 153 y 154 se renombraron. Se perdieron 2 logros y 1 nota de prueba (hay
respaldo con mysqldump del 2026-11-13). **`sami_hebreo` sin correr.** Al desplegar, migrar en cada
base de colegio.

## Tests

`tests/Unit/GestionAcademica/`: `CalculoCuantitativoTest` (motor numérico: lectura exacta de notas,
redondeo, límites de desempeño, validación de la configuración, promedios, pendientes, definitiva),
`AccionesPlanReferentesTest` (acciones por estado, rol y plazo),
`CambiosDeReferentesTest` (aplanar y varios docentes en el mismo plan), `FotoDescriptivaTest` (boletín descriptivo), `FotoBoletinTest` (qué guarda
el boletín), `PeriodoEditableNotasTest` y `FechasPeriodoAcademicoTest`.
`tests/Feature/GestionAcademica/PlanillaCuantitativaTest` cubre la parte numérica con tablas mínimas en SQLite
en memoria (guardar, columnas, ajuste, cierre, registro, cierre simultáneo y configuración vigente): si una
consulta de notas usa una tabla nueva, agrégala a su `esquema()`. Lo demás que toca la base no tiene
tests automáticos: `phpunit.xml` usa SQLite en memoria y el esquema legacy es de MySQL. Se probó en
`sami_royal` dentro de transacciones deshechas (2026-11-13, Sexto A, Español y Literatura + otra
asignatura con otro docente): referentes por docente y rechazo en asignatura ajena, enviar (entonces solo
quien gestiona; desde el 2026-11-17, el docente), no quitar un referente con notas, planilla en plazo y con el plan aprobado, ajuste
(no en subreferentes, solo 154), observaciones solo del director, vista del curso con `puede`,
cierre con boletines, nada se cambia cerrado, reabrir el cierre y quitar la nota del docente
conservando el ajuste. El periodo de prueba no había empezado: se movieron `fecha_inicio` y
`fecha_limite_notas` y se restauraron a mano (MyISAM).

## Trampas

- `periodo_academico` y (en algunas BD) `curso` son MyISAM: un `rollBack()` no deshace cambios en
  ellas, ni siquiera en una prueba. Si una prueba cambia fechas de un periodo, restáuralas a mano.
- `DB_DATABASE=otra php artisan …` en Git Bash **no** cambia de base (sigue usando la del `.env`):
  para probar migraciones en una base temporal, cambia `config('database.connections.mysql.database')`
  y haz `DB::purge`/`reconnect` dentro de tinker.
- Los referentes de un plan aprobado no se tocan sin reabrir: el backend lo bloquea.

## Pendiente

- **PDF del boletín en el servidor** (para mandarlo por correo o dárselo al acudiente):
  `DocumentoPdfService::generar('boletin', ['boletines' => [$datos]], $correo)` y `pnpm
  build:documentos` para que `render.cjs` lo incluya. Hoy no hace falta: lo arma el navegador.
- Parte cuantitativa: vista del acudiente / estudiante.
