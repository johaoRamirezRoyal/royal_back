# Notas cuantitativas: integración en `main`, auditoría y despliegue (2026-12-17)

Cambio en `royal_back` y en el frontend. Las reglas vigentes están en
[`contexto/modulos/notas.md`](contexto/modulos/notas.md) y, del lado del frontend, en su propio
`docs/contexto/modulos/notas.md`; el diseño y las decisiones, en `docs/plan-notas-cuantitativas.md`
del frontend. Este documento explica qué se integró, qué se corrigió y qué falta para desplegar.

**Estado:** integrado en `main` local de los dos repos, **sin push y sin desplegar**.

| Repo | Commits |
|---|---|
| Backend | `e930878` (integración de `feat/notas-cuantitativas`), `d0f6812` y `84a6c5c` (correcciones), `2704541` (Pint) |
| Frontend | `72e374a3` (integración), `7b5b7438` (Esc y ajuste) |

## Qué trae

- **Configuración académica → Evaluación cuantitativa:** sistemas con escala numérica, componentes con
  porcentaje y desde qué nota empieza cada desempeño. Cada nivel elige el suyo en Método de calificación.
- **Planilla numérica** del docente, por curso, asignatura y periodo.
- **Notas del curso:** definitivas, ajuste de coordinación con motivo e historial, y cierre.
- **Boletín numérico** en PDF, y el bloque numérico en los de referentes y descriptivos (nivel Ambas).
- **Registro de boletines:** cierre por nivel o por curso y qué le falta a cada uno.
- Las opciones 152, 153, 154, 172 y 173 cambian de nombre; los ids y lo otorgado siguen igual.

## Cómo se resolvió la integración

- **Boletín:** `main` había unificado el diseño en `informeEvaluativo.ts`. Se conservó y se le agregó el
  bloque numérico (`notasNumericasRoyal`), que así sale en todas las instituciones en el nivel Ambas.
- **Configuración académica:** quedan las dos pestañas nuevas, Evaluación cuantitativa y Modalidad de
  asistencia.
- **`PlanillaCuantitativaTest`:** se agregaron las tablas de asistencia diaria que `main` ya consulta.
- **`render.cjs`** se recompiló con `pnpm build:documentos`.
- **`migraciones_sql.sql`** ya no está en el repositorio (`45a3a2e`): es un archivo local ignorado.

## Qué se corrigió en la auditoría

| Problema | Corrección |
|---|---|
| Cerrar el nivel guardaba boletines vacíos de un curso donde el docente solo había abierto la planilla | Cuenta lo calificado (notas de columnas activas o ajustes), no que exista la planilla: `cursosConNotas`. El registro avisa igual |
| No se podía cambiar la escala de un nivel con sistema: escala y rangos se rechazaban entre sí y el mensaje pedía algo imposible | El mensaje explica los pasos: «Sin sistema», cambiar escala y rangos, reasignar. La regla no cambió |
| Una nota guardada justo durante el cierre podía no coincidir con el boletín | El cierre bloquea las planillas del curso, y cada escritura bloquea la suya y vuelve a mirar el cierre |
| Una planilla abierta sin calificar conservaba para siempre la configuración de ese día | Al abrirla, y al guardar su primera nota o ajuste, toma la vigente (`actualizarSinCalificar`); ahí queda fija |
| Esc no contraía la tabla a pantalla completa | Ya no cuenta los `Sheet` cerrados, que siguen montados |
| «Ajustar definitiva» se cerraba perdiendo lo escrito | Pide confirmar, y no se cierra mientras guarda |

## Verificación

- Pruebas de notas y boletín en SQLite en memoria o sin base: pasan, con cuatro nuevas en
  `PlanillaCuantitativaTest`.
- El frontend compila y `tsc` da los mismos 61 errores de antes.
- Se generaron 4 boletines de ejemplo con `render.cjs` (común y Royal) y se revisaron dos a la vista.
- **No se hizo:** abrir la app en el navegador, probar el cierre simultáneo con dos usuarios en MySQL, ni
  correr las pruebas que usan la base del `.env`.

## Despliegue

Sin variables de entorno nuevas. **Primero el backend**, y el frontend enseguida:

1. **Backend:** push a `main` y merge a `produccion`. El workflow corre `migrate:colegios`. Confirma que
   estas seis quedaron en la tabla `migrations` de **cada** colegio:
   - `2026_12_03_100000_create_academico_sistema_evaluacion_tables`
   - `2026_12_03_110000_create_academico_planilla_cuantitativa_tables`
   - `2026_12_03_120000_create_academico_definitiva_ajuste_table`
   - `2026_12_03_130000_columnas_del_docente_en_planilla_cuantitativa`
   - `2026_12_04_100000_add_notas_fijas_to_academico_sistema_evaluacion_componente`
   - `2026_12_10_100000_renombrar_opciones_notas`
2. **Frontend:** su push a `main` despliega solo.

Por qué en ese orden: con el frontend nuevo y el backend viejo, el Registro de boletines falla (espera
`pendientes` en cada curso). Al revés, el único riesgo es cerrar un curso de nivel Cuantitativa antes de
que salga el frontend: su boletín se descargaría vacío. **No cierres periodos entre un paso y el otro.**

En local, `sami_royal` ya tiene las seis migraciones; `sami_hebreo_nueva`, ninguna.

## Pendientes

- [ ] Desplegar, en el orden de arriba.
- [ ] Probar en el navegador, también a 360px: planilla del docente, tabla a pantalla completa (Esc),
      ajuste, cierre y boletín.
- [ ] Decidir el diseño del boletín **solo numérico** de los colegios que no son Royal: conserva el
      anterior («INFORME DE DESEMPEÑO»), distinto del de referentes.
- [ ] El cierre simultáneo solo está cubierto en la parte numérica: referentes, descriptiva,
      observaciones y asistencia a mano siguen validando el cierre antes de escribir, sin bloqueo.
- [ ] Vista del acudiente y del estudiante.
- [ ] **Después de publicar el frontend**, borrar lo que Mi curso ya no usa: `PUT /cursos/mi-curso/carnets/entregar`
      (146), `GET /carnets/solicitudes/mi-curso`, `PUT /cursos/mi-curso/repiten` y los datos de carnet de `miCurso`.
      El frontend publicado todavía los llama.
