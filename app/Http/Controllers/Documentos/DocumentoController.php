<?php

namespace App\Http\Controllers\Documentos;

use App\Http\Controllers\Controller;
use App\Services\Cloudinary\ArchivosPrivados;
use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use App\Services\Documentos\AutorizacionDocumentos;
use App\Services\FotosCurso\CacheFotosCurso;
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
     * veces); si se pierde el permiso, deja de verse a lo sumo en ese tiempo. Varía con `Accept`:
     * el formato (AVIF, WebP, JPEG) depende de lo que acepte el navegador (acceptImagen).
     */
    private const CACHE_FOTO_CURSO = ['Cache-Control' => 'private, max-age=300', 'Vary' => 'Cookie, Accept'];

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
     * `Accept` para que `f_auto` de Cloudinary elija AVIF o WebP si el navegador los acepta: sin él,
     * Cloudinary respondía JPEG/PNG. No se reenvía el del cliente tal cual: solo image/avif e
     * image/webp que tengan q > 0, con su q, y `image/*` como respaldo (JPEG/PNG para los
     * navegadores que no aceptan ninguno de los dos). Forma canónica (también es la clave de la
     * caché del servidor): por q descendente y, a igual q, AVIF antes que WebP; el q se escribe solo
     * si no es 1. Así Chrome y Safari (mismos formatos, otro orden) dan la misma variante, y
     * preferencias distintas dan variantes distintas.
     */
    public static function acceptImagen(string $accept): string
    {
        $formatos = [];
        foreach (explode(',', $accept) as $parte) {
            $partes = explode(';', $parte);
            $tipo = strtolower(trim($partes[0]));
            $q = 1.0;
            foreach (array_slice($partes, 1) as $parametro) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/i', $parametro, $m)) {
                    $q = min(1.0, round((float) $m[1], 3)); // q tiene a lo sumo 3 decimales (RFC 9110)
                }
            }
            if (in_array($tipo, ['image/avif', 'image/webp'], true) && $q > 0 && $q > ($formatos[$tipo] ?? -1)) {
                $formatos[$tipo] = $q;
            }
        }

        $orden = ['image/avif' => 0, 'image/webp' => 1];
        uksort($formatos, fn ($a, $b) => [$formatos[$b], $orden[$a]] <=> [$formatos[$a], $orden[$b]]);
        $valores = array_map(
            fn ($tipo) => $formatos[$tipo] < 1 ? $tipo . ';q=' . rtrim(rtrim(number_format($formatos[$tipo], 3, '.', ''), '0'), '.') : $tipo,
            array_keys($formatos),
        );

        return implode(',', [...$valores, 'image/*;q=0.8']);
    }

    /**
     * Pasa por Laravel un archivo privado de Cloudinary (su URL firmada nunca llega al
     * navegador). Por defecto sin caché: al cerrar sesión o perder el permiso deja de abrir.
     */
    private function transmitir(string $url, string $nombre, bool $descargar, array $cache = self::SIN_CACHE, ?string $accept = null, ?\Closure $segunTipo = null)
    {
        $origen = Http::withOptions(['stream' => true])->timeout(30)
            ->when($accept !== null, fn ($http) => $http->withHeaders(['Accept' => $accept]))
            ->get($url);
        if (!$origen->successful()) {
            abort($origen->status() === 404 ? 404 : 502);
        }

        $tipo = $origen->header('Content-Type');
        if ($tipo === '' || str_starts_with($tipo, 'application/octet-stream')) {
            // Los `raw` (Word, Excel…) llegan como octet-stream: el tipo sale de la extensión.
            $tipo = (new ExtensionMimeTypeDetector)->detectMimeTypeFromPath($nombre) ?? 'application/octet-stream';
        }

        // Foto del curso en 1600: el ETag depende del formato que devolvió Cloudinary; con
        // If-None-Match igual, 304 sin enviar el cuerpo (la conexión se cierra sin leerlo).
        if ($segunTipo) {
            $extra = $segunTipo($tipo);
            if ($extra instanceof \Symfony\Component\HttpFoundation\Response) {
                $origen->toPsrResponse()->getBody()->close();

                return $extra;
            }
            $cache = $extra + $cache;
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
     * Foto del curso, ya autorizada (verPublico: sin permiso nunca llega aquí, así que ni la caché
     * ni un 304 se saltan la autorización). Formato negociado por Accept (acceptImagen). El ETag
     * (CacheFotosCurso::etag) lleva el formato REAL de lo que se entrega:
     * - 256/512: el del archivo guardado; si está y coincide con If-None-Match, 304 sin consultar
     *   Cloudinary ni leer el archivo. Si no está, se baja, se guarda y se compara con el que llegó.
     * - 1600: el que devolvió Cloudinary (sin caché del servidor): se le pide, y si coincide se
     *   responde 304 sin mandar el cuerpo al navegador.
     */
    private function fotoCurso(Request $request, CloudinaryUploadsAdapter $adapter, string $ruta, int $ancho, ?string $miniatura, string $publicId)
    {
        $accept = self::acceptImagen((string) $request->header('Accept'));
        $siNoCoincide = (string) $request->header('If-None-Match');
        $conEtag = fn (string $tipo) => ['ETag' => CacheFotosCurso::etag($publicId, $ancho, $tipo)] + self::CACHE_FOTO_CURSO;
        $noModificada = fn (string $tipo) => $siNoCoincide !== '' && CacheFotosCurso::coincide($siNoCoincide, CacheFotosCurso::etag($publicId, $ancho, $tipo))
            ? response('', 304, $conEtag($tipo))
            : null;

        $url = $adapter->recurso($ruta, $miniatura)[2];
        $nombre = basename($ruta);
        if (!in_array($ancho, CacheFotosCurso::ANCHOS, true)) {
            return $this->transmitir($url, $nombre, $request->boolean('descargar'), self::CACHE_FOTO_CURSO, $accept,
                fn (string $tipo) => $noModificada(strtolower(trim(explode(';', $tipo)[0]))) ?? $conEtag(strtolower(trim(explode(';', $tipo)[0]))));
        }

        if (($guardado = CacheFotosCurso::formatoGuardado($publicId, $ancho, $accept)) && ($respuesta = $noModificada($guardado))) {
            return $respuesta;
        }

        [$bytes, $tipo] = app(CacheFotosCurso::class)->obtener($publicId, $ancho, $accept, fn () => $this->bajarImagen($url, $accept));

        return $noModificada($tipo) ?? response($bytes, 200, [
            'Content-Type' => $tipo,
            'Content-Disposition' => HeaderUtils::makeDisposition($request->boolean('descargar') ? 'attachment' : 'inline', $nombre, str_replace('%', '', Str::ascii($nombre))),
            'X-Content-Type-Options' => 'nosniff',
        ] + $conEtag($tipo));
    }

    /**
     * La miniatura entera desde Cloudinary, validada antes de guardarla: 200, una imagen de un
     * formato esperado cuyos bytes coinciden con su Content-Type, y de tamaño razonable. Si no,
     * 404 (no existe) o 502, y no se guarda nada.
     *
     * @return array{0: string, 1: string}
     */
    private function bajarImagen(string $url, string $accept): array
    {
        $origen = Http::timeout(30)->withHeaders(['Accept' => $accept])->get($url);
        if (!$origen->successful()) {
            abort($origen->status() === 404 ? 404 : 502);
        }

        $bytes = $origen->body();
        $tipo = strtolower(trim(explode(';', (string) $origen->header('Content-Type'))[0]));
        if ($bytes === '' || strlen($bytes) > CacheFotosCurso::MAX_BYTES || CacheFotosCurso::formatoDe($bytes) !== $tipo) {
            \Illuminate\Support\Facades\Log::warning('Foto del curso: Cloudinary devolvió algo que no es la imagen esperada', ['tipo' => $tipo, 'bytes' => strlen($bytes)]);
            abort(502);
        }

        return [$bytes, $tipo];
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
            // sesión y permiso en ese momento (una URL firmada no vence). Las fotos de carnet y las
            // imágenes de la raíz (perfil, carnets de SAMI) van firmadas al CDN.
            if ($entrega === 'authenticated' && ArchivosPrivados::esFotoCurso($limpia)) {
                return $this->fotoCurso($request, $adapter, $limpia, $ancho, $miniatura, $id);
            }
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
