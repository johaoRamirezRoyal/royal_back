# Horario: armar la semana del docente en la grilla (2026-12-16)

Cambio en `royal_back` y en el frontend, sobre `main`. Las reglas vigentes están en
[`contexto/modulos/gestion-academica.md`](contexto/modulos/gestion-academica.md) y, del lado del
frontend, en su propio `docs/contexto/modulos/gestion-academica.md` («Pestaña Horario»). Este
documento explica qué se hizo, por qué y qué falta para desplegar.

| Repo | Commits |
|---|---|
| Backend | `e9a4c75` (consultas y validaciones), `f63cd5c` (reserva de franja) |
| Frontend | `fdc70925` (rediseño), `bc225992` (bloques de todo un esquema) |

## Por qué

En Configuración académica → Horario había que buscar al docente en una tabla, bajar a otra tabla
paginada con sus bloques y abrir un formulario por cada uno. No se veía la semana ni por qué una
franja no estaba disponible.

Decisión (2026-12-16): un **bloque para todo un esquema** (reunión, planeación, etc.) **reserva su
franja**. Antes dependía del orden: sobre una reunión se podía ubicar una clase, pero si la clase
existía primero, la reunión se rechazaba.

## Qué cambió

### Backend

- **Reserva de franja**: con un bloque general (`academico_horario_clase` sin `id_carga_academica`)
  la franja no se lista como libre y guardar una clase responde «Esta franja está reservada para
  todo el esquema». Vale también para el autoservicio del docente. Aplica solo a ese esquema: a la
  misma hora se puede dictar en otro.
- `GET /gestion-academica/franjas-horarias` (sin `disponible`) trae `bloque_general` (`id` y `tipo`,
  o null) en cada franja.
- **Consultas por docente**: franjas libres y horario del docente resuelven antes las cargas
  (`CargaAcademica::deDocente`) y usan el índice de `id_carga_academica`. Sin migración.
- **Legibilidad**: `añadirHorarioClase` se apoya en `resolverCarga` y `motivoCargaNoUsable`;
  `verFranjasHorarias`, en `soloLibres` y `sinCruceConCargas`. Mismos mensajes.
- Pruebas: `CrearHorarioClaseTest` y `FranjasLibresYHorarioDocenteTest` (sqlite en memoria).

### Frontend

- **Pestaña Horario**: selector de docente (en la URL, `?docente=`), sus clases a un lado y la semana
  al otro. Se elige una clase y cada franja libre que se toca se guarda al instante. Los bloques se
  marcan en la semana para quitarlos, uno o varios. Desaparecen los filtros por día y tipo.
- **Otros bloques**: horario sin asignatura y bloques para todo un esquema. Al elegir el esquema se
  ven los que ya tiene y se quitan desde ahí, aunque el docente no dicte en él.
- **Errores**: si una consulta falla se dice y hay «Reintentar»; nunca «semana vacía».
- **Mi horario**: los bloques generales son de solo lectura y no suman como horas de clase. Antes el
  docente veía «Liberar» y «Guardar descripción», que el backend rechazaba.
- **Compartido**: `SelectField` une su etiqueta con el campo y acepta `aria-label`; la grilla
  `SemanaHorario` (también de Mi horario y Asistencia) formatea las horas con un solo formateador.
- **Convención nueva** en `AGENTS.md` del frontend: sin ternarios encadenados.

### Rendimiento medido

Con 2.400 bloques simulados en tablas temporales (la base local tenía unos 60):

| Consulta | Antes | Después |
|---|---|---|
| Franjas libres | 66 ms | 7 ms |
| Horario del docente | 57 ms | 6 ms |

Al optimizar se compararon 1.252 respuestas contra la base local y salieron idénticas. Fue antes de
la reserva de franja, que sí cambia a propósito qué franjas salen libres.

## Despliegue

No hay migraciones, opciones de permiso ni variables nuevas. **El orden importa:**

1. **Backend primero**: push a `main` y merge a `produccion`.
2. **Frontend después**: su push a `main` despliega solo. Con el backend viejo, la pantalla diría que
   el bloque reserva la franja sin que sea cierto.

Antes, revisar en la base de cada colegio si algún bloque general ya coincide con clases (solo
lectura). No se borra nada: los dos se ven en la pestaña Horario y hay que decidir cuál quitar.

```sql
SELECT g.id, g.tipo, f.id_esquema, f.id_dia_semana, f.hora_inicio, COUNT(c.id) AS clases
FROM academico_horario_clase g
JOIN academico_franja_horaria f ON f.id = g.id_franja_horaria
JOIN academico_horario_clase c ON c.id_franja_horaria = g.id_franja_horaria AND c.id_carga_academica IS NOT NULL
WHERE g.id_carga_academica IS NULL
GROUP BY g.id, g.tipo, f.id_esquema, f.id_dia_semana, f.hora_inicio;
```

En las bases locales no devolvió ninguna coincidencia (2026-12-16).

## Pendientes

- [ ] **Probar con el backend real.** La vista se verificó en el navegador con la API simulada: ubicar,
      quitar, exportar el horario de uno y de todos, y crear y quitar un bloque de esquema.
      Al quitar una clase se borra en cascada su asistencia: usar un bloque de prueba.
- [ ] **Revisar en pantalla** Asistencia de clases y Apartar horario, que comparten código con este
      cambio y no se abrieron.
- [ ] **Mover un bloque** de franja: no existe esa operación en el backend. Quitar y volver a crear
      pierde la asistencia.
- [ ] **Legibilidad** de Franjas horarias y Horarios ocupados: funciones de casi 500 líneas,
      `if` de hasta 4 niveles y ternarios encadenados.
- [ ] ESLint no revisa `.ts` ni `.tsx`, así que la regla de los ternarios depende de la revisión.
