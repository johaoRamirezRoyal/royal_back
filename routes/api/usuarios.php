<?php

use App\Http\Controllers\Usuarios\UsuariosController;
use App\Support\Permiso;
use Illuminate\Support\Facades\Route;

Route::get('/firma', [UsuariosController::class, 'verFirma']);
Route::post('/firma', [UsuariosController::class, 'subirFirma']);

// `personal` (SoloPersonal): lo que entrega datos de otros usuarios no es para acudientes ni estudiantes.
Route::get('/mis-permisos', [UsuariosController::class, 'misPermisos']);
Route::get('/filtro', [UsuariosController::class, 'filtrarUsuarios'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
Route::get('/perfiles', [UsuariosController::class, 'mostrarTodosPerfiles']);
// ?solo_academicos=1 filtra a los niveles con id_nivel_academico asignado (clasificación
// general de usuario: Preescolar/Primaria/Bachillerato) — excluye Administrativo/Acudiente/
// Operativo/Egresado. `nivel` no tiene fila para Secundaria — para elegir entre los 4
// niveles académicos reales (curso/esquema de horario) usar /niveles-academicos.
Route::get('/niveles', [UsuariosController::class, 'mostrarTodosNiveles']);
Route::get('/niveles-academicos', [UsuariosController::class, 'mostrarTodosNivelesAcademicos']);

Route::get('/select', [UsuariosController::class, 'usuariosSelectInventario'])->middleware(Permiso::ruta(Permiso::ELEGIR_RESPONSABLE));

Route::get('/all/activos', [UsuariosController::class, 'mostrarTodosUsuariosActivos'])->middleware(Permiso::ruta([Permiso::COMPRAS_GESTION, Permiso::COMPRAS_VENTAS]));
Route::get('/all/general', [UsuariosController::class, 'mostrarTodosUsuariosPaginado'])->middleware(Permiso::ruta([Permiso::USUARIOS, Permiso::BIBLIOTECA]));
Route::get('/', [UsuariosController::class, 'mostrarTodosUsuariosActivoPaginado'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
Route::get('/all', [UsuariosController::class, 'mostrarTodosUsuarios'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
Route::get('/paginados', [UsuariosController::class, 'mostrarUsuariosPaginados'])->middleware(Permiso::ruta(Permiso::LISTAR_USUARIOS));

Route::get('/{id}', [UsuariosController::class, 'mostrarInfoUsuarioId'])->where('id', '[0-9]+')->middleware('personal');

Route::put('/estado', [UsuariosController::class, 'actualizarEstadoUsuarios'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
/**
 * Ejemplo de JSON para actualizar estado de varios usuarios:
        {
        "ids": [
                11,
                12,
                13
            ],
        "estado": "activo"
        }
 */
Route::put('/{id}', [UsuariosController::class, 'actualizarUsuarios'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
Route::post('/', [UsuariosController::class, 'agregarUsuario'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
/**
 * Ejemplo de JSON para agregar usuario:
 *
 *
{
    "documento": 10203040,
    "nombre": "Pepito",
    "apellido": "Pérez",
    "correo": "pepito_perez@royalschool.edu.co",
    "perfil": 2,
    "id_nivel": 1,
    "user": "aperez2026",
    "pass": "secret123",
    "grupo": 1,
    "curso": 5
}
 */
Route::get('inscripcionesUsuarios', [UsuariosController::class, 'mostrarUsuariosConInscripciones'])->middleware(Permiso::ruta(Permiso::ADMISIONES_PERSONAL));

// Creación masiva: multipart `archivo` (.xlsx/.xls/.csv) + `perfil` — ver UsuariosServices::importarExcel.
Route::post('/importar', [UsuariosController::class, 'importarUsuarios'])->middleware(Permiso::ruta([Permiso::USUARIOS]));
