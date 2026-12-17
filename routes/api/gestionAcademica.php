<?php

use App\Enums\TipoPerfil;
use App\Http\Controllers\GestionAcademica\GestionAcademicaController;
use App\Http\Controllers\GestionAcademica\ConsultaAsistenciaClaseController;
use App\Http\Controllers\GestionAcademica\AsistenciaDiariaController;
use App\Http\Controllers\GestionAcademica\ActasEstudianteController;
use App\Http\Controllers\GestionAcademica\NotasController;
use Illuminate\Support\Facades\Route;
use App\Support\Permiso;


/**
 * JSON PARA FILTRAR (Son opcionales todos.)
{
    "nombre": "Matemáticas",
    "codigo": "MAT001",
    "abreviatura": "MAT",
    "estado": 1, //Por defecto trae todos
    "id_area": 1 //Filtra las asignaturas de esa área académica
}
 */
Route::get('/asignaturas', [GestionAcademicaController::class, 'listarAsignaturas'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

Route::get('/asignaturas/{id}', [GestionAcademicaController::class, 'obtenerAsignatura'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para crear asignaturas
{
    "nombre": "Educación Física",
    "codigo": "EDF001",
    "abreviatura": "EDF",
    "color": "#8B5CF6",
    "id_area": 1, //Opcional — ver /areas-academicas
    "activo": true
}
 */
Route::post('/asignaturas', [GestionAcademicaController::class, 'crearAsignatura'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::put('/asignaturas', [GestionAcademicaController::class, 'actualizarAsignatura'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::delete('/asignaturas', [GestionAcademicaController::class, 'eliminarAsignatura'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * Áreas académicas (agrupan asignaturas — ver id_area arriba).
 * JSON para filtrar (opcionales): { "nombre": "Ciencias", "estado": 1 }
 */
Route::get('/areas-academicas', [GestionAcademicaController::class, 'listarAreasAcademicas'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

Route::get('/areas-academicas/{id}', [GestionAcademicaController::class, 'obtenerAreaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para crear/actualizar área académica: { "nombre": "Ciencias Naturales", "activo": true }
 * (actualizar además requiere "id" en el body, igual que /asignaturas)
 */
Route::post('/areas-academicas', [GestionAcademicaController::class, 'crearAreaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::put('/areas-academicas', [GestionAcademicaController::class, 'actualizarAreaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::delete('/areas-academicas', [GestionAcademicaController::class, 'eliminarAreaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para listar las asignaturas de un docente o de todos los docentes, se puede filtrar
{
    "usuario": 24,
    "asignatura": [1,2,3],
    "s": "nombre docente",
    "per-page": 10
}
 */
Route::get('/docentes-asignaturas', [GestionAcademicaController::class, 'listarDocentesAsignaturas'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para asignar asignaturas a un docente
{
    "id_user": 24,
    "asignaturas": [2,3,4]
}
 */
Route::post('/docentes-asignaturas', [GestionAcademicaController::class, 'asignarAsignaturasDocente'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
/** 
 * JSON para eliminar asignaturas de docente
{
    "ids": [1,2,3]
}
*/
Route::delete('/docentes-asignaturas', [GestionAcademicaController::class, 'eliminarAsignaturasDocente'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para listar carga académica
 */
Route::get('/carga-academica', [GestionAcademicaController::class, 'listarCargaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para crear carga académica
{
    "id_curso": 1,
    "id_docente_asignatura": 2
}
 */
Route::post('/carga-academica', [GestionAcademicaController::class, 'crearCargaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * JSON para cambiar estado de carga académica
{
    "ids": [1,2,3],
    "estado": 0
}
 */
Route::put('/carga-academica/estado', [GestionAcademicaController::class, 'cambiarEstadoCargaAcademica'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));


/**
http://localhost:8000/api/gestion-academica/franjas-horarias?id_esquema=3&id_dia_semana=2&disponible=1&id_carga_academica=5
'disponible=1' filtra solo las franjas que aún no tienen un horario de clase asignado.
Si además se envía 'id_carga_academica', solo se excluyen las franjas donde YA hay clase
para el CURSO o el DOCENTE de esa carga (las ocupadas por un curso/docente distinto se
siguen mostrando como disponibles).

Cuando la carga académica todavía no existe (docente reservando una combinación
curso+asignatura por primera vez — ver DocenteHorarioService::reservar, que la crea recién
al confirmar), se puede enviar 'id_curso' y/o 'id_docente' sueltos en su lugar, con el mismo
efecto de exclusión por curso/docente. Sin ninguno de los tres ('id_carga_academica',
'id_curso', 'id_docente'), el filtro cae al modo más restrictivo: excluye cualquier franja
ocupada por cualquier curso/docente (franjas compartidas por todo el colegio, ej. recesos).

En vez de 'id_esquema' también se puede enviar 'id_curso' + 'id_anio_escolar' — el backend
resuelve el esquema a partir del nivel de ese curso (usado por la pestaña "Horario" y por
el autoservicio de horario del docente, que solo conocen el curso, no el esquema):
http://localhost:8000/api/gestion-academica/franjas-horarias?id_curso=1&id_anio_escolar=2&disponible=1&id_docente=7
 */
Route::get('/franjas-horarias', [GestionAcademicaController::class, 'verFranjasHorarias'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias
{
  "id_esquema": 3,
  "id_dia_semana": 2,
  "hora_inicio": "07:55:00",
  "hora_fin": "08:50:00",
  "orden": 3
}
 */
Route::post('/franjas-horarias', [GestionAcademicaController::class, 'crearFranjaHoraria'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/lote

Crea varias franjas de una sola vez, partiendo [hora_inicio, hora_fin) en bloques
consecutivos de duracion_min minutos (descarta el sobrante final si no completa un bloque).
{
  "id_esquema": 3,
  "id_dia_semana": 2,
  "hora_inicio": "07:00:00",
  "hora_fin": "12:00:00",
  "duracion_min": 60,
  "asignable": true
}
 */
Route::post('/franjas-horarias/lote', [GestionAcademicaController::class, 'crearFranjasHorariasEnLote'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/copiar-dia

Copia todas las franjas de un día a otro(s) día(s) del mismo esquema. Nunca reemplaza: un
día destino que ya tenga franjas se omite (no se borra nada) — hay que eliminarlas primero.
{
  "id_esquema": 3,
  "id_dia_origen": 1,
  "ids_dias_destino": [2, 3]
}
 */
Route::post('/franjas-horarias/copiar-dia', [GestionAcademicaController::class, 'copiarFranjasDia'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/tipo
{
    "ids": [3, 4],
    "id_esquema": 2
}
 */
Route::put('/franjas-horarias/tipo', [GestionAcademicaController::class, 'actualizarTipoFranjaHoraria'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/orden

{
  "franjas": [
    {
      "id": 3,
      "orden": 3
    },
    {
      "id": 4,
      "orden": 4
    }
  ]
}
 */
Route::put('/franjas-horarias/orden', [GestionAcademicaController::class, 'actualizarOrdenFranjasHorarias'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/horario

{
  "id": 4,
  "hora_inicio": "09:55:00",
  "hora_fin": "11:00:00"
}
*/
Route::put('/franjas-horarias/horario', [GestionAcademicaController::class, 'actualizarHorarioFranja'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/quitar-otros-dias

Inverso de "aplicar a todos los días": vuelve a asignable=true las franjas de OTROS días
del mismo esquema con esa misma hora, dejando la franja $id (la principal) tal como está.
{
  "id": 4
}
*/
Route::put('/franjas-horarias/quitar-otros-dias', [GestionAcademicaController::class, 'quitarNoAsignableDeOtrosDias'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * DELETE /gestion-academica/franjas-horarias

{
    "ids": [1, 2, 3]
}
*/
Route::delete('/franjas-horarias', [GestionAcademicaController::class, 'eliminarFranjaHoraria'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/franjas-horarias/dia

Mueve una franja a otro día del mismo esquema (drag & drop entre columnas de día en el
frontend), conservando su hora_inicio/hora_fin. Se agrega al final del día destino.
{
  "id": 4,
  "id_dia_semana": 3
}
 */
Route::put('/franjas-horarias/dia', [GestionAcademicaController::class, 'moverFranjaADia'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * http://localhost:8000/api/gestion-academica/horario?id_docente=24&id_curso=1&id_asignatura=5&id_dia_semana=2
 *
 * incluir_no_asignables=1 agrega al resultado, como bloques de solo lectura (id negativo,
 * es_no_asignable=true), las franjas asignable=false del mismo esquema — receso/almuerzo
 * globales del esquema. Por defecto false: Attendances consume este mismo endpoint y usa
 * `tipo` para filtrar clases reales, así que no lo pide.
 */
Route::get('/horario', [GestionAcademicaController::class, 'verHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * http://localhost:8000/api/gestion-academica/horario
{
    "id_franja_horaria": 1,
    "id_carga_academica": 2,
    "tipo": "CLASE"
}
 */
Route::post('/horario', [GestionAcademicaController::class, 'crearHorarioClase'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * http://localhost:8000/api/gestion-academica/horario
{
    "ids": [1, 2, 3]
}
 */
Route::delete('/horario', [GestionAcademicaController::class, 'eliminarHorarios'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * http://localhost:8000/api/gestion-academica/horario/exportar?id_docente=24
 *
 * Descarga el .xlsx del horario de ese docente (misma grilla día×hora que la pantalla
 * "Horario" del admin) — arma el archivo en el servidor, el frontend solo dispara el
 * download del binario devuelto (Content-Disposition: attachment).
 */
Route::get('/horario/exportar', [GestionAcademicaController::class, 'exportarHorarioDocente'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * http://localhost:8000/api/gestion-academica/horario/exportar-todos
 *
 * Descarga un único .xlsx con una hoja por docente (solo los que tengan al menos un
 * bloque de horario real) — evita exportar docente por docente desde el frontend.
 */
Route::get('/horario/exportar-todos', [GestionAcademicaController::class, 'exportarHorariosTodosLosDocentes'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-clase?id_horario_clase=1&fecha=2026-07-02
 *
 * id_horario_clase también acepta un array: ?id_horario_clase[]=1&id_horario_clase[]=2
 * fecha_inicio/fecha_fin (Y-m-d) filtran por rango en vez de un día exacto;
 * fecha_fin requiere fecha_inicio. Ejemplo:
 * ?id_horario_clase[]=1&id_horario_clase[]=2&fecha_inicio=2026-07-01&fecha_fin=2026-07-31
 */
// Estudiantes del curso de una clase, para tomar su asistencia: ?id_horario_clase= (un docente, solo las suyas)
Route::get('/asistencias-clase/estudiantes', [GestionAcademicaController::class, 'verEstudiantesClase'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));
Route::get('/asistencias-clase', [GestionAcademicaController::class, 'verAsistenciasClase'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-clase
{
    "id_horario_clase": 1,
    "fecha": "2026-07-02",
    "estado": "DICTADA",
    "observacion": "Clase normal"
}
 */
Route::post('/asistencias-clase', [GestionAcademicaController::class, 'crearAsistenciaClase'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-clase
{
    "id": 1,
    "estado": "CANCELADA",
    "observacion": "Feriado"
}
 */
Route::put('/asistencias-clase', [GestionAcademicaController::class, 'actualizarAsistenciaClase'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-clase/lote
 *
 * Registra en una sola petición transaccional la sesión de un bloque fusionado (dos o más
 * franjas seguidas de la misma clase, ver agruparRunsPorDia en el frontend) — crea/actualiza
 * la asistencia de cada id_horario_clase con el mismo estado/observación, y reemplaza las
 * excepciones de alumnos de todas ellas por las mismas `estudiantes` (opcional).
{
    "ids_horario_clase": [1, 2],
    "fecha": "2026-07-02",
    "estado": "DICTADA",
    "observacion": "Clase normal",
    "estudiantes": [
        { "id_alumno": 1, "estado": "AUSENTE" },
        { "id_alumno": 2, "estado": "TARDE" }
    ]
}
 */
Route::post('/asistencias-clase/lote', [GestionAcademicaController::class, 'guardarAsistenciaClaseLote'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-estudiante
 * Todos los parámetros son opcionales, pero si ninguno se envía se exige id_horario_clase.
 * ?id_estudiante=1&id_curso=1&fecha=2026-07-02&id_clase=1&id_horario_clase=1
 */
Route::get('/asistencias-estudiante', [GestionAcademicaController::class, 'verAsistenciasEstudiantes'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-estudiante
{
    "id_asistencia_clase": 1,
    "estudiantes": [
        { "id_alumno": 1, "estado": "AUSENTE" },
        { "id_alumno": 2, "estado": "TARDE" }
    ]
}
 */
Route::post('/asistencias-estudiante', [GestionAcademicaController::class, 'crearAsistenciaEstudiantes'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-estudiante
{
    "ids": [1, 2, 3]
}
 */
Route::delete('/asistencias-estudiante', [GestionAcademicaController::class, 'eliminarAsistenciaEstudiante'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/asistencias-metricas?fecha_inicio=2026-08-01&fecha_fin=2026-08-31&id_curso=1
 * Dashboard de solo lectura (opción 102, además de la 99): asistencia agregada por
 * curso (clases dictadas, ausencias/tardanzas/permisos, % de asistencia) y el top 10
 * de estudiantes con más ausencias en el rango. Todos los parámetros son opcionales.
 */
Route::get('/asistencias-metricas', [GestionAcademicaController::class, 'verMetricasAsistencia'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::METRICAS_ASISTENCIA_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * http://localhost:8000/api/gestion-academica/mis-cursos
 * Autoservicio del docente: cursos donde tiene carga académica activa (self-scoped por
 * $request->user()->id_user) — usado para poblar el filtro de curso del dashboard de
 * métricas en vez de listar todos los cursos del colegio.
 */
Route::get('/mis-cursos', [GestionAcademicaController::class, 'obtenerMisCursos'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Esquemas de horario: plantilla de franjas horarias por (nivel × año escolar) —
 * ej. "Primaria 2026", "Bachillerato 2026". Las franjas horarias (arriba) ahora
 * pertenecen a un esquema en vez de directamente a un año escolar.
 *
 * http://localhost:8000/api/gestion-academica/esquemas-horario?id_anio_escolar=2&id_nivel=3
 */
Route::get('/esquemas-horario', [GestionAcademicaController::class, 'listarEsquemasHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/esquemas-horario
{
    "nombre": "Primaria 2026",
    "id_nivel": 3,
    "id_anio_escolar": 2
}
 */
Route::post('/esquemas-horario', [GestionAcademicaController::class, 'crearEsquemaHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/esquemas-horario
{
    "id": 1,
    "nombre": "Primaria 2026 (jornada única)",
    "activo": true
}
 */
Route::put('/esquemas-horario', [GestionAcademicaController::class, 'actualizarEsquemaHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
http://localhost:8000/api/gestion-academica/esquemas-horario
{
    "ids": [1, 2]
}
 */
Route::delete('/esquemas-horario', [GestionAcademicaController::class, 'eliminarEsquemaHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * Autoservicio de horario del docente: el docente autenticado arma su propio horario.
 * id_docente siempre se toma del usuario autenticado (request->user()), nunca de un
 * parámetro — no hay selector de "otro docente" en estos endpoints.
 *
 * Menú lateral: todos los cursos, y dentro de cada uno las asignaturas que el docente
 * autenticado ya tiene asignadas (academico_docente_asignatura), marcando cuáles ya
 * tienen horario reservado en el año escolar dado.
 * http://localhost:8000/api/gestion-academica/mi-horario/menu?id_anio_escolar=2
 */
Route::get('/mi-horario/menu', [GestionAcademicaController::class, 'verMiMenuHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Horario propio ya reservado (mismo formato que GET /horario filtrado por el docente
 * autenticado).
 * http://localhost:8000/api/gestion-academica/mi-horario
 */
Route::get('/mi-horario', [GestionAcademicaController::class, 'verMiHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Descarga el .xlsx del horario propio (mismo docente autenticado que GET /mi-horario).
 * http://localhost:8000/api/gestion-academica/mi-horario/exportar
 */
Route::get('/mi-horario/exportar', [GestionAcademicaController::class, 'exportarMiHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Aparta una franja para una asignatura propia en un curso. Solo se pueden elegir
 * franjas del esquema del nivel de ese curso en el año escolar indicado, y que estén
 * disponibles (ver GET /franjas-horarias?id_curso=&disponible=1 arriba).
http://localhost:8000/api/gestion-academica/mi-horario
{
    "id_curso": 1,
    "id_asignatura": 5,
    "id_franja_horaria": 12,
    "id_anio_escolar": 2
}
 */
Route::post('/mi-horario', [GestionAcademicaController::class, 'reservarMiHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Actualiza la descripción de un bloque propio ya reservado (falla si el id no
 * pertenece al docente autenticado).
http://localhost:8000/api/gestion-academica/mi-horario
{
    "id": 10,
    "descripcion": "Clase de refuerzo"
}
 */
Route::put('/mi-horario', [GestionAcademicaController::class, 'actualizarDescripcionMiHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Elimina bloques del horario propio (falla si alguno de los ids no pertenece al
 * docente autenticado).
http://localhost:8000/api/gestion-academica/mi-horario
{
    "ids": [10, 11]
}
 */
Route::delete('/mi-horario', [GestionAcademicaController::class, 'eliminarMiHorario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));

/**
 * Configuración del calendario académico (A o B — ver AnioEscolarServices) y gestión de
 * años escolares (creación manual + habilitar/deshabilitar). El listado en sí sigue
 * viviendo en GET /compartido/anio-academico/todos (compartido con Admisiones, sin gate).
 */
Route::get('/configuracion-calendario', [GestionAcademicaController::class, 'obtenerConfiguracionCalendario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::put('/configuracion-calendario', [GestionAcademicaController::class, 'actualizarConfiguracionCalendario'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * POST /gestion-academica/anios-escolares
 * Body: { "anio_inicio": 2026 }
 */
Route::post('/anios-escolares', [GestionAcademicaController::class, 'crearAnioEscolarManual'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * PUT /gestion-academica/anios-escolares/estado
 * Body: { "id": 8, "activo": false }
 */
Route::put('/anios-escolares/estado', [GestionAcademicaController::class, 'actualizarEstadoAnioEscolar'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * Consulta de asistencias de clases (solo lectura, opción 132 o 99) — ver
 * ConsultaAsistenciaClaseController. Controller aparte para no abrir el resto del módulo.
 * http://localhost:8000/api/gestion-academica/consulta-asistencias?fecha_inicio=2026-10-01&fecha_fin=2026-10-13&id_curso=1&page=1&per-page=20
 */
Route::get('/consulta-asistencias/filtros', [ConsultaAsistenciaClaseController::class, 'filtros'])->middleware(Permiso::ruta([Permiso::CONSULTA_ASISTENCIAS_CLASES, Permiso::GESTION_ACADEMICA]));
Route::get('/consulta-asistencias', [ConsultaAsistenciaClaseController::class, 'index'])->middleware(Permiso::ruta([Permiso::CONSULTA_ASISTENCIAS_CLASES, Permiso::GESTION_ACADEMICA]));
Route::get('/consulta-asistencias/{id}', [ConsultaAsistenciaClaseController::class, 'show'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::CONSULTA_ASISTENCIAS_CLASES, Permiso::GESTION_ACADEMICA]));

/**
 * Asistencia diaria por director de grupo (cursos con modalidad_asistencia = DIARIA) y consulta.
 * Toma: el director del curso (docente) o la 99; el service lo valida. Consulta: 132 o 99.
 * ?id_curso=1&fecha=2026-12-08 · POST { id_curso, fecha, observacion?, estudiantes: [{ id_alumno, estado }] }
 */
Route::get('/asistencia-diaria/mis-cursos', [AsistenciaDiariaController::class, 'misCursos'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));
Route::get('/asistencia-diaria/historial', [AsistenciaDiariaController::class, 'historial'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));
Route::get('/asistencia-diaria/roster', [AsistenciaDiariaController::class, 'roster'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));
Route::post('/asistencia-diaria', [AsistenciaDiariaController::class, 'guardar'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]));
Route::get('/consulta-asistencias-diaria', [AsistenciaDiariaController::class, 'index'])->middleware(Permiso::ruta([Permiso::CONSULTA_ASISTENCIAS_CLASES, Permiso::GESTION_ACADEMICA]));
Route::get('/consulta-asistencias-diaria/{id}', [AsistenciaDiariaController::class, 'show'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::CONSULTA_ASISTENCIAS_CLASES, Permiso::GESTION_ACADEMICA]));

// Modalidad de asistencia por curso y en bloque por nivel académico (Configuración académica, 99).
Route::put('/modalidad-asistencia/curso/{id}', [AsistenciaDiariaController::class, 'cambiarCurso'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::get('/modalidad-asistencia/nivel/{id}/previa', [AsistenciaDiariaController::class, 'previaNivel'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));
Route::put('/modalidad-asistencia/nivel/{id}', [AsistenciaDiariaController::class, 'aplicarNivel'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]));

/**
 * Registro de actas de estudiantes (diálogo formativo / convivencial) — ver
 * ActasEstudianteController. Lectura: opción 136 o 137; escritura: 137.
 * Filtros (listado y estadísticas): id_anio_escolar (por defecto el habilitado),
 * id_periodo_academico, id_nivel, id_curso, id_estudiante, tipo.
 * POST body (varias a la vez, todo o nada, máx. 50):
 *   { "actas": [ { "id_estudiante": 120, "fecha": "2026-10-15", "tipo": "dialogo_formativo", "observacion": null } ] }
 * PUT body (una): { "id_estudiante": 120, "fecha": "2026-10-15", "tipo": "convivencial", "observacion": null }
 * El periodo y el año salen de la fecha; el curso, del estudiante.
 */
Route::prefix('actas')->group(function () {
    Route::get('/filtros', [ActasEstudianteController::class, 'filtros']);
    Route::get('/estadisticas', [ActasEstudianteController::class, 'estadisticas']);
    Route::get('/conteo', [ActasEstudianteController::class, 'conteo']);
    Route::get('/', [ActasEstudianteController::class, 'index']);
    Route::post('/', [ActasEstudianteController::class, 'store'])->middleware(Permiso::ruta([Permiso::ACTAS_GESTIONAR]));
    Route::put('/{id}', [ActasEstudianteController::class, 'update'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::ACTAS_GESTIONAR]));
    Route::delete('/{id}', [ActasEstudianteController::class, 'destroy'])->whereNumber('id')->middleware(Permiso::ruta([Permiso::ACTAS_GESTIONAR]));
});

/**
 * Notas cualitativas (NotasController; permisos en el controller y aquí). Ver
 * docs/contexto/modulos/notas.md. Plan: ?id_curso=&id_periodo=  (id_periodo = periodo_academico.id)
 * PUT  /notas/referentes   { id_curso, id_periodo, referentes: [{ id?, id_proposito, id_asignatura, descripcion, subreferentes?: [{ id?, descripcion }] }] }
 * POST /notas/plan/estado  { id_curso, id_periodo, accion: enviar|aprobar|devolver|reabrir, comentario? }
 */
Route::prefix('/notas')->group(function () {
    $escala = Permiso::ruta([Permiso::GESTION_ACADEMICA]);
    $referentes = [Permiso::NOTAS_GESTIONAR, Permiso::NOTAS_COORDINAR];

    Route::get('/escalas', [NotasController::class, 'listarEscalas'])->middleware($escala);
    Route::post('/escalas', [NotasController::class, 'crearEscala'])->middleware($escala);
    // Antes de /escalas/{id}: reordena la escala (ids en el orden nuevo).
    Route::put('/escalas/orden', [NotasController::class, 'ordenarEscalas'])->middleware($escala);
    Route::put('/escalas/{id}', [NotasController::class, 'actualizarEscala'])->whereNumber('id')->middleware($escala);

    // Propósitos (catálogo único) y método de calificación por nivel: 99.
    Route::get('/propositos', [NotasController::class, 'listarPropositos'])->middleware($escala);
    Route::post('/propositos', [NotasController::class, 'crearProposito'])->middleware($escala);
    // Antes de /propositos/{id}: reordena (ids en el orden nuevo).
    Route::put('/propositos/orden', [NotasController::class, 'ordenarPropositos'])->middleware($escala);
    // Título de cada propósito en el boletín: NOMBRE o DESCRIPCION (una opción para toda la institución).
    Route::get('/propositos/titulo-boletin', [NotasController::class, 'tituloPropositoBoletin'])->middleware($escala);
    Route::put('/propositos/titulo-boletin', [NotasController::class, 'cambiarTituloPropositoBoletin'])->middleware($escala);
    Route::put('/propositos/{id}', [NotasController::class, 'actualizarProposito'])->whereNumber('id')->middleware($escala);
    Route::get('/metodos-nivel', [NotasController::class, 'listarMetodosNivel'])->middleware($escala);
    Route::put('/metodos-nivel/{id}', [NotasController::class, 'cambiarMetodoNivel'])->whereNumber('id')->middleware($escala);
    // Notas cuantitativas: sistemas de evaluación (escala numérica, componentes, rangos) y cuál usa cada nivel. 99.
    Route::put('/metodos-nivel/{id}/sistema', [NotasController::class, 'asignarSistemaNivel'])->whereNumber('id')->middleware($escala);
    Route::get('/sistemas-evaluacion', [NotasController::class, 'listarSistemas'])->middleware($escala);
    Route::post('/sistemas-evaluacion', [NotasController::class, 'crearSistema'])->middleware($escala);
    Route::put('/sistemas-evaluacion/{id}', [NotasController::class, 'actualizarSistema'])->whereNumber('id')->middleware($escala);

    Route::put('/referentes', [NotasController::class, 'guardarReferentes'])->middleware(Permiso::ruta($referentes, [TipoPerfil::DOCENTE]));
    Route::get('/referentes/grados', [NotasController::class, 'gradosReferentes'])->middleware(Permiso::ruta($referentes));
    Route::get('/plan', [NotasController::class, 'verPlan'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes], [TipoPerfil::DOCENTE]));
    Route::post('/plan/estado', [NotasController::class, 'cambiarEstadoPlan'])->middleware(Permiso::ruta($referentes, [TipoPerfil::DOCENTE]));

    // Calificación: el docente en sus asignaturas; el director de grupo y el coordinador ven el curso.
    $docente = Permiso::ruta([], [TipoPerfil::DOCENTE]);
    $aprueba = Permiso::ruta([Permiso::NOTAS_COORDINAR]);
    Route::get('/mis-cursos', [NotasController::class, 'misCursos'])->middleware($docente);
    Route::get('/planilla', [NotasController::class, 'planilla'])->middleware($docente);
    Route::put('/planilla', [NotasController::class, 'guardarPlanilla'])->middleware($docente);
    // Evaluación descriptiva (grados DESCRIPTIVA): textos por campo de cada propósito.
    Route::get('/planilla-descriptiva', [NotasController::class, 'planillaDescriptiva'])->middleware($docente);
    Route::put('/planilla-descriptiva', [NotasController::class, 'guardarPlanillaDescriptiva'])->middleware($docente);
    // Notas cuantitativas: planilla numérica del docente con carga en la asignatura (curso + asignatura + periodo).
    Route::get('/planilla-cuantitativa', [NotasController::class, 'planillaCuantitativa'])->middleware($docente);
    Route::put('/planilla-cuantitativa', [NotasController::class, 'guardarPlanillaCuantitativa'])->middleware($docente);
    // Notas (columnas) que crea el docente en su planilla: descripción obligatoria y fecha opcional.
    Route::post('/planilla-cuantitativa/actividades', [NotasController::class, 'crearActividad'])->middleware($docente);
    Route::put('/planilla-cuantitativa/actividades/{id}', [NotasController::class, 'editarActividad'])->whereNumber('id')->middleware($docente);
    Route::post('/planilla-cuantitativa/actividades/quitar', [NotasController::class, 'quitarActividades'])->middleware($docente);
    // Notas del curso, parte numérica (como /curso) y ajuste de la definitiva (154 del nivel, con motivo).
    Route::get('/curso-cuantitativo', [NotasController::class, 'vistaCursoCuantitativa'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes], [TipoPerfil::DOCENTE]));
    Route::get('/historial-cuantitativo', [NotasController::class, 'historialCuantitativo'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes], [TipoPerfil::DOCENTE]));
    Route::put('/ajuste-cuantitativo', [NotasController::class, 'ajustarCuantitativa'])->middleware(Permiso::ruta([Permiso::NOTAS_COORDINAR]));
    Route::get('/cursos', [NotasController::class, 'filtrosCursos'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes]));
    Route::get('/curso', [NotasController::class, 'vistaCurso'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes], [TipoPerfil::DOCENTE]));
    Route::put('/observaciones', [NotasController::class, 'guardarObservaciones'])->middleware($docente);
    // Inasistencias y llegadas tarde del boletín a mano (solo donde no hay registros): director o 154.
    Route::put('/asistencia-manual', [NotasController::class, 'guardarAsistenciaManual'])->middleware(Permiso::ruta([Permiso::NOTAS_COORDINAR], [TipoPerfil::DOCENTE]));
    Route::put('/ajuste', [NotasController::class, 'ajustar'])->middleware($aprueba);
    Route::post('/cierre', [NotasController::class, 'cerrar'])->middleware($aprueba);
    // Cierre general: todos los cursos cualitativos del nivel en el periodo.
    Route::post('/cierre/nivel', [NotasController::class, 'cerrarNivel'])->middleware($aprueba);
    Route::delete('/cierre', [NotasController::class, 'reabrirCierre'])->middleware($aprueba);

    // Boletines (fotos guardadas al cerrar; el PDF lo arma el frontend): mismo acceso que /curso.
    $veCurso = Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes], [TipoPerfil::DOCENTE]);
    // Registro de boletines: 172 (su nivel) y 173 (todos los niveles), además de los de arriba.
    $registro = [Permiso::BOLETINES_NIVEL, Permiso::BOLETINES_TODOS];
    Route::get('/boletines', [NotasController::class, 'boletinesCurso'])
        ->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes, ...$registro], [TipoPerfil::DOCENTE]));
    Route::get('/boletines/estudiante', [NotasController::class, 'boletinesEstudiante'])->middleware($veCurso);
    // Registro de boletines (?id_periodo): cada curso del periodo con su cierre. 99/152/173 todos; 153/154/172 su nivel.
    Route::get('/boletines/registro', [NotasController::class, 'registroBoletines'])->middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...$referentes, ...$registro]));
});
