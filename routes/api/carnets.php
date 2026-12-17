<?php

use App\Http\Controllers\Carnets\CarnetController;
use App\Http\Controllers\Carnets\CarnetPlantillaController;
use App\Http\Controllers\Carnets\CarnetSolicitudController;
use App\Support\Permiso;
use Illuminate\Support\Facades\Route;

// Sin opción (autoservicio): el carnet digital del usuario en sesión y las tipografías con que se dibuja.
Route::get('/mio', [CarnetController::class, 'mio']);
Route::get('/fuentes', [CarnetPlantillaController::class, 'fuentes']);
Route::get('/fuentes/{archivo}', [CarnetPlantillaController::class, 'archivoFuente']);

// Solicitudes de carnet: pedir (147, el propio o como director de su curso) y responder (144).
// Valor estándar de la reposición: lo leen quienes piden (147, 230) y quien lo administra (144).
Route::get('/valor-reposicion', [CarnetSolicitudController::class, 'valor'])
    ->middleware(Permiso::ruta([Permiso::CARNETS, Permiso::CARNETS_SOLICITAR, Permiso::CARNETS_REPORTAR]));

// POST: el controller decide para quién (147: el propio o su curso; 230: cualquier estudiante).
Route::post('/solicitudes', [CarnetSolicitudController::class, 'store'])
    ->middleware(Permiso::ruta([Permiso::CARNETS_SOLICITAR, Permiso::CARNETS_REPORTAR]));

// Pagos de las reposiciones (231 su nivel, 232 todos): quien recibe el pago, no quien imprime.
Route::middleware(Permiso::ruta([Permiso::CARNETS_PAGOS_NIVEL, Permiso::CARNETS_PAGOS_TODOS]))->group(function () {
    Route::get('/solicitudes/por-pagar', [CarnetSolicitudController::class, 'porPagar']);
    Route::put('/solicitudes/{id}/pago', [CarnetSolicitudController::class, 'pago'])->whereNumber('id');
});

// Reportar carnets (230): pedir el carnet de cualquier estudiante y seguir las que pidió.
Route::middleware(Permiso::ruta([Permiso::CARNETS_REPORTAR]))->group(function () {
    Route::get('/reportar', [CarnetSolicitudController::class, 'estudiantes']);
    Route::get('/solicitudes/reportadas', [CarnetSolicitudController::class, 'reportadas']);
});

Route::middleware(Permiso::ruta([Permiso::CARNETS_SOLICITAR]))->group(function () {
    // Seguimiento: las del carnet propio y las de los estudiantes del curso que dirige.
    Route::get('/solicitudes/mias', [CarnetSolicitudController::class, 'mias']);
    Route::get('/solicitudes/mi-curso', [CarnetSolicitudController::class, 'miCurso']);
});

Route::middleware(Permiso::ruta([Permiso::CARNETS]))->group(function () {
    Route::get('/solicitudes', [CarnetSolicitudController::class, 'index']);
    Route::put('/solicitudes/{id}', [CarnetSolicitudController::class, 'responder'])->whereNumber('id');
    Route::put('/valor-reposicion', [CarnetSolicitudController::class, 'cambiarValor']);
    Route::get('/pagos', [CarnetSolicitudController::class, 'pagos']);
    Route::get('/', [CarnetController::class, 'index']);
    Route::post('/emitir', [CarnetController::class, 'emitir']);
    Route::post('/vista-previa', [CarnetController::class, 'vistaPrevia']);
    Route::put('/entregar', [CarnetController::class, 'entregar']);
    Route::put('/{id}/estado', [CarnetController::class, 'cambiarEstado'])->where('id', '[0-9]+');
    Route::get('/usuario/{idUser}/historial', [CarnetController::class, 'historial'])->where('idUser', '[0-9]+');
    Route::post('/usuario/{idUser}/foto', [CarnetController::class, 'subirFoto'])->where('idUser', '[0-9]+');
    Route::delete('/usuario/{idUser}/foto', [CarnetController::class, 'eliminarFoto'])->where('idUser', '[0-9]+');
    Route::post('/fotos', [CarnetController::class, 'subirFotosLote']);

    // Plantillas (como las de cumpleaños): una en uso por tipo.
    Route::prefix('plantillas')->controller(CarnetPlantillaController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('/imagen', 'subirImagen');
        Route::get('/{id}', 'show')->whereNumber('id');
        Route::put('/{id}', 'update')->whereNumber('id');
        Route::put('/{id}/estado', 'cambiarEstado')->whereNumber('id');
        Route::post('/{id}/duplicar', 'duplicar')->whereNumber('id');
        Route::delete('/{id}', 'destroy')->whereNumber('id');
    });
});
