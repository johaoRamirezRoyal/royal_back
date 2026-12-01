<?php

namespace App\Http\Controllers\Documentos;

use App\Http\Controllers\Controller;
use App\Services\Cloudinary\ArchivosPrivados;
use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use App\Services\Documentos\AutorizacionDocumentos;
use Illuminate\Http\Request;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Symfony\Component\HttpFoundation\HeaderUtils;

class DocumentoController extends Controller
{
    /** Anchos permitidos en `?w=` (cada uno es una carpeta de caché; no se acepta cualquiera). */
    private const ANCHOS_MINIATURA = [64, 128, 256, 512, 1600]; // 1600: foto del curso en grande

    /**
     * La foto del curso solo en los tamaños de urlFoto (frontend): sin `w`, o con otro, salía el
     * original completo (varios MB de celular) a través de PHP.
     */
    private const ANCHOS_FOTO_CURSO = [256, 512, 1600];

    /**
     * Foto del curso: el navegador la guarda 5 minutos (la grilla y el visor la piden varias
     * veces); si se pierde el permiso, deja de verse a lo sumo en ese tiempo.
     */
    private const CACHE_FOTO_CURSO = ['Cache-Control' => 'private, max-age=300', 'Vary' => 'Cookie'];

    private const EXTENSIONES_IMAGEN = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** Documento privado: ni el navegador lo guarda; si se pierde el permiso, deja de verse. */
    private const SIN_CACHE = ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache'];

    /**
     * Descarga o visualiza un documento del storage público.
     * Query params: directorio, nombre_documento, download (opcional).
     */
    public function descargar(Request $request)
    {
        $request->validate([
            'directorio' => 'required|string|max:500',
            'nombre_documento' => 'required|string|max:500',
            'download' => 'nullable|boolean',
        ]);

        $directorio = trim($request->input('directorio'), '/');
        $nombreDocumento = $request->input('nombre_documento');

        if (str_contains($directorio, '..') || str_contains($nombreDocumento, '..')) {
            return $this->error('Ruta no válida.', 400);
        }

        $ruta = $directorio . '/' . $nombreDocumento;
        $disk = Storage::disk(config('filesystems.uploads_disk', 'public'));

        if (!AutorizacionDocumentos::rutaPermitida($request, $disk, $ruta) || !$disk->exists($ruta)) {
            return $this->error('Documento no encontrado.', 404);
        }

        if ($request->boolean('download')) {
            return $disk->download($ruta, null, self::SIN_CACHE);
        }

        return $disk->response($ruta, null, self::SIN_CACHE);
    }

    /**
     * Documento privado que llegó en un JSON (ArchivosPrivados::paraCliente): url_archivo de
     * Admisiones, firmas... Requiere auth:api. `{nombre}` solo da la extensión al frontend.
     * El token solo dice qué archivo es y para qué sesión: se canjea en esa misma sesión y se
     * vuelve a autorizar cada vez, así perder el permiso o cerrar sesión lo corta. Todo rechazo
     * es el mismo 404, sin consultar a Cloudinary.
     */
    public function privado(Request $request, string $token)
    {
        $recurso = ArchivosPrivados::canjear($token);
        if (!$recurso || !AutorizacionDocumentos::puedeVer($request, $recurso[1])) {
            abort(404);
        }

        [$tipo, $archivo] = $recurso;

        return $this->transmitir(ArchivosPrivados::firmada($tipo, $archivo), basename($archivo), $request->boolean('descargar'));
    }

    /**
     * Pasa por Laravel un archivo privado de Cloudinary (su URL firmada nunca llega al
     * navegador). Por defecto sin caché: al cerrar sesión o perder el permiso deja de abrir.
     */
    private function transmitir(string $url, string $nombre, bool $descargar, array $cache = self::SIN_CACHE)
    {
        $origen = Http::withOptions(['stream' => true])->timeout(30)->get($url);
        if (!$origen->successful()) {
            abort($origen->status() === 404 ? 404 : 502);
        }

        $tipo = $origen->header('Content-Type');
        if ($tipo === '' || str_starts_with($tipo, 'application/octet-stream')) {
            // Los `raw` (Word, Excel…) llegan como octet-stream: el tipo sale de la extensión.
            $tipo = (new ExtensionMimeTypeDetector)->detectMimeTypeFromPath($nombre) ?? 'application/octet-stream';
        }
        $cuerpo = $origen->toPsrResponse()->getBody();

        return response()->stream(function () use ($cuerpo) {
            while (!$cuerpo->eof()) {
                echo $cuerpo->read(65536);
            }
        }, 200, [
            'Content-Type' => $tipo,
            'Content-Disposition' => HeaderUtils::makeDisposition($descargar ? 'attachment' : 'inline', $nombre, str_replace('%', '', Str::ascii($nombre))),
            'X-Content-Type-Options' => 'nosniff',
        ] + $cache);
    }

    /**
     * Sirve cualquier archivo del disco de uploads (imagen, pdf, etc.).
     * Requiere auth:api. La ruta puede incluir subdirectorios: /api/public/{directorio/archivo}
     * `?descargar=1` lo entrega como descarga en vez de verlo.
     */
    public function verPublico(Request $request, string $ruta)
    {
        if (str_contains($ruta, '..')) {
            abort(404);
        }

        // Antes de consultar la BD o Cloudinary: la foto del curso, solo en sus tamaños.
        if (ArchivosPrivados::esFotoCurso(ltrim(str_replace('\\', '/', $ruta), '/'))
            && !in_array($request->query('w'), array_map('strval', self::ANCHOS_FOTO_CURSO), true)) { // texto exacto: integer() aceptaba "256x"
            abort(404);
        }

        $disk = Storage::disk(config('filesystems.uploads_disk', 'public'));

        // Antes de leer nada: lo privado, solo con la regla de su carpeta (AutorizacionDocumentos).
        if (!AutorizacionDocumentos::rutaPermitida($request, $disk, $ruta)) {
            abort(404);
        }

        // `private` (no `public`): esta ruta va detrás de auth:api, no debe cachearse en
        // proxies/CDNs compartidos, solo en el navegador del propio usuario. Fotos de
        // carnet y demás archivos acá casi nunca cambian una vez subidos — evita que se
        // vuelvan a descargar completas cada vez que se abre el mismo curso/roster.
        $ancho = $request->integer('w');
        $limpia = ltrim(str_replace('\\', '/', $ruta), '/');
        $esImagen = in_array(strtolower(pathinfo($limpia, PATHINFO_EXTENSION)), self::EXTENSIONES_IMAGEN, true);
        $enLaRaiz = !str_contains($limpia, '/');

        // Lo privado que no es foto de carnet o de perfil (documentos, aunque sean .jpg) no se
        // guarda en caché; la foto del curso, 5 minutos.
        $cache = match (true) {
            ArchivosPrivados::esFotoCurso($limpia) => self::CACHE_FOTO_CURSO,
            ($enLaRaiz || ArchivosPrivados::esPrivado($limpia)) && !ArchivosPrivados::esFoto($limpia) && !($esImagen && $enLaRaiz) => self::SIN_CACHE,
            default => ['Cache-Control' => 'private, max-age=604800'],
        };

        $adapter = $disk->getAdapter();
        if ($adapter instanceof CloudinaryUploadsAdapter) {
            $miniatura = $esImagen && in_array($ancho, self::ANCHOS_MINIATURA, true) ? "w_{$ancho},c_limit,f_auto,q_auto" : null;
            [$id, , , $entrega] = $adapter->recurso($limpia);

            // Documento privado y foto del curso: pasan por Laravel, así solo los abre quien tiene
            // sesión y permiso en ese momento (una URL firmada no vence). La foto del curso, con la
            // miniatura que hace Cloudinary y 5 minutos de caché del navegador. Las fotos de carnet
            // y las imágenes de la raíz (perfil, carnets de SAMI) van firmadas al CDN.
            // shortcut: la foto del curso se baja de Cloudinary en cada petición sin caché del
            // navegador; si el portal se pone lento, guardar las miniaturas en storage/app.
            if ($entrega === 'authenticated' && !ArchivosPrivados::esFoto($id) && !($esImagen && !str_contains($limpia, '/'))) {
                return $this->transmitir($adapter->recurso($limpia, $miniatura)[2], basename($limpia), $request->boolean('descargar'), $cache);
            }

            // Redirección a la URL firmada: Cloudinary hace la miniatura y el archivo no pasa por
            // Laravel (el 404 lo da Cloudinary). Sin caché: guardado, el 302 seguía abriendo la
            // foto después de cerrar sesión.
            $transformacion = implode('/', array_filter([$miniatura, $request->boolean('descargar') ? 'fl_attachment' : null]));

            return redirect()->away($adapter->recurso($limpia, $transformacion ?: null)[2], 302, ['Cache-Control' => 'no-store']);
        }

        if (!$disk->exists($ruta)) {
            abort(404);
        }

        if ($request->boolean('descargar')) {
            return $disk->download($ruta, null, $cache);
        }

        // `?w=128`: miniatura de ese ancho para avatares y listas, en vez del original
        // (una foto de celular pesa MB y se muestra en 36px). Si no es una imagen o no se
        // puede leer, se sirve el original.
        if (in_array($ancho, self::ANCHOS_MINIATURA, true) && ($miniatura = $this->miniatura($disk, $ruta, $ancho))) {
            // response()->file marca la respuesta como `public`: se vuelve a `private` (ver arriba).
            return response()->file($miniatura, $cache)->setPrivate();
        }

        return $disk->response($ruta, null, $cache);
    }

    /**
     * Ruta local de la miniatura de `$ancho` px (WebP, o JPEG si GD no tiene WebP). Se genera
     * la primera vez y se reusa mientras el original no cambie. null = se sirve el original.
     */
    private function miniatura(Filesystem $disk, string $ruta, int $ancho): ?string
    {
        if (!in_array(strtolower(pathinfo($ruta, PATHINFO_EXTENSION)), self::EXTENSIONES_IMAGEN, true)) {
            return null;
        }

        $webp = function_exists('imagewebp');
        $destino = storage_path("app/miniaturas/{$ancho}/" . sha1($ruta) . ($webp ? '.webp' : '.jpg'));
        if (is_file($destino) && filemtime($destino) >= $disk->lastModified($ruta)) {
            return $destino;
        }

        $contenido = $disk->get($ruta);
        $imagen = $contenido ? @imagecreatefromstring($contenido) : false;
        if (!$imagen) {
            return null;
        }

        // GD ignora la orientación EXIF que sí respeta el navegador: sin esto, las fotos de
        // celular salen acostadas.
        $orientacion = function_exists('exif_read_data')
            ? (@exif_read_data('data://image/jpeg;base64,' . base64_encode($contenido))['Orientation'] ?? 1)
            : 1;
        $imagen = match ((int) $orientacion) {
            3 => imagerotate($imagen, 180, 0),
            6 => imagerotate($imagen, -90, 0),
            8 => imagerotate($imagen, 90, 0),
            default => $imagen,
        };

        if (imagesx($imagen) > $ancho) {
            $imagen = imagescale($imagen, $ancho);
        }
        imagesavealpha($imagen, true);

        // Se escribe aparte y se renombra: dos peticiones a la vez nunca sirven un archivo a medias.
        @mkdir(dirname($destino), 0775, true);
        $temporal = $destino . '.' . uniqid('', true);
        $ok = $webp ? imagewebp($imagen, $temporal, 80) : imagejpeg($imagen, $temporal, 82);
        imagedestroy($imagen);

        return $ok && rename($temporal, $destino) ? $destino : null;
    }
}
