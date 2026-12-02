<?php

/*
 * This file is part of the Laravel Cloudinary package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Cloudinary Configuration
    |--------------------------------------------------------------------------
    |
    | An HTTP or HTTPS URL to notify your application (a webhook) when the process of uploads, deletes, and any API
    | that accepts notification_url has completed.
    |
    |
    */
    'notification_url' => env('CLOUDINARY_NOTIFICATION_URL'),

    'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),

    'api_key'    => env('CLOUDINARY_API_KEY'),
    
    'api_secret' => env('CLOUDINARY_API_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Cloudinary Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Cloudinary settings. Cloudinary is a cloud hosted
    | media management service for all file uploads, storage, delivery and transformation needs.
    |
    |
    */
    'cloud_url' => env('CLOUDINARY_URL', 'cloudinary://'.env('CLOUDINARY_API_KEY').':'.env('CLOUDINARY_API_SECRET').'@'.env('CLOUDINARY_CLOUD_NAME')),

    'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
    'api_key' => env('CLOUDINARY_API_KEY'),
    'api_secret' => env('CLOUDINARY_API_SECRET'),

    /**
     * Upload Preset From Cloudinary Dashboard
     */
    'upload_preset' => env('CLOUDINARY_UPLOAD_PRESET'),

    /**
     * Route to get cloud_image_url from Blade Upload Widget
     */
    'upload_route' => env('CLOUDINARY_UPLOAD_ROUTE'),

    /**
     * Controller action to get cloud_image_url from Blade Upload Widget
     */
    'upload_action' => env('CLOUDINARY_UPLOAD_ACTION'),

    /**
     * Token del endpoint de migración de archivos (POST /api/migracion/cloudinary).
     * Vacío = endpoint apagado (404).
     */
    'migracion_token' => env('MIGRACION_API_TOKEN'),

    /**
     * Autorización de archivos privados (AutorizacionDocumentos): `bloquear` (por defecto) niega
     * lo que no cumple la regla de su carpeta; `registrar` lo deja pasar y lo escribe en el log
     * (para el primer despliegue).
     */
    'autorizacion_documentos' => env('DOCUMENTOS_AUTORIZACION', 'bloquear'),

    /**
     * Caché en el servidor de las miniaturas (256/512) de las fotos del curso (CacheFotosCurso).
     * `ruta` fuera de storage/app/public (no se sirve por la web); `dias`: el comando
     * fotos-curso:limpiar-cache borra lo más viejo; `espera`: segundos que una petición espera a
     * otra que está bajando la misma miniatura antes de bajarla ella.
     */
    'cache_fotos_curso' => [
        'ruta' => storage_path('app/cache-fotos-curso'),
        'dias' => (int) env('CACHE_FOTOS_CURSO_DIAS', 30),
        'espera' => 10,
    ],
];
