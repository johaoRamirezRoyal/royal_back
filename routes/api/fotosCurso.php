<?php

use App\Enums\TipoPerfil;
use App\Http\Controllers\FotosCurso\FotosCursoController;
use App\Support\Permiso;
use Illuminate\Support\Facades\Route;

// Fotos del curso: el docente publica en los cursos de su carga (tipo DOCENTE, sin opción) y la
// 174 ve y borra las de todos. El controller limita al docente a sus cursos.
Route::middleware(Permiso::ruta([Permiso::FOTOS_CURSO_GESTIONAR], [TipoPerfil::DOCENTE]))->group(function () {
    Route::get('/cursos', [FotosCursoController::class, 'cursos']);
    Route::get('/opciones', [FotosCursoController::class, 'opciones']);
    Route::get('/', [FotosCursoController::class, 'index']);
    Route::post('/', [FotosCursoController::class, 'store']);
    // Una foto más a una publicación ya hecha (solo el autor), hasta FotosCursoService::MAX_FOTOS.
    Route::post('/{id}/fotos', [FotosCursoController::class, 'agregarFoto'])->whereNumber('id');
    Route::delete('/{id}', [FotosCursoController::class, 'destroy'])->whereNumber('id');
    // Una foto de la publicación (el autor o la 174); la última no, para eso se borra la publicación.
    Route::delete('/{id}/fotos/{idFoto}', [FotosCursoController::class, 'destroyFoto'])->whereNumber(['id', 'idFoto']);
});
