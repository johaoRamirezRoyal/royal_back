<?php

namespace App\Services\FotosCurso;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Caché en el servidor de las miniaturas (256 y 512) de las fotos del curso, para no pedirle a
 * Cloudinary la misma miniatura en cada petición de cada acudiente. No autoriza nada: quien la
 * usa (DocumentoController::verPublico) ya autorizó con AutorizacionDocumentos. Vive en
 * storage/app/cache-fotos-curso (config cloudinary.cache_fotos_curso.ruta), que no se sirve por
 * la web (solo storage/app/public tiene enlace).
 *
 * Estructura: <raíz>/<sha1(colegio)>/<sha256(versión|public_id)>/<ancho>-<sha1(Accept)>.<formato>
 * - Colegio: la conexión de la sesión; el public_id ya trae además la carpeta del colegio.
 * - Accept: el armado por DocumentoController::acceptImagen (unos pocos valores fijos); la
 *   extensión es el formato real que devolvió Cloudinary (avif, webp, jpg, png).
 * - Versión: la de la transformación; cambiarla invalida todo.
 * Todo es hash: ningún dato del cliente forma una ruta.
 */
final class CacheFotosCurso
{
    /** Anchos que se guardan; el de 1600 va siempre a Cloudinary (pesa ~100 KB y se ve de a una). */
    public const ANCHOS = [256, 512];

    /** Versión de la transformación (w_{ancho},c_limit,f_auto,q_auto): cambiarla invalida la caché y los ETag. */
    private const VERSION = 'v1';

    private const EXTENSIONES = ['image/avif' => 'avif', 'image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /** Más que esto no es una miniatura de 512: no se guarda. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public static function raiz(): string
    {
        return rtrim((string) config('cloudinary.cache_fotos_curso.ruta'), '/\\');
    }

    /**
     * Validador de la representación: colegio, recurso, ancho, formato real (el del archivo
     * guardado o el que devolvió Cloudinary) y versión de la transformación; un hash, sin datos
     * legibles. Débil (`W/`): dos descargas de la misma foto, ancho y formato son la misma imagen,
     * pero Cloudinary no garantiza bytes idénticos (otro servidor, otra descarga tras la limpieza),
     * y un ETag fuerte lo afirmaría. Para If-None-Match vale la comparación débil (RFC 9110).
     */
    public static function etag(string $publicId, int $ancho, string $formato): string
    {
        return self::etagDe(self::VERSION, $publicId, $ancho, $formato);
    }

    private static function etagDe(string $version, string $publicId, int $ancho, string $formato): string
    {
        return 'W/"fc-' . substr(hash('sha256', implode('|', [$version, config('database.default'), $publicId, $ancho, $formato])), 0, 32) . '"';
    }

    /**
     * ¿Algún valor de If-None-Match coincide con `$etag`? Comparación débil: sin el prefijo `W/`
     * de ninguno de los dos; `*` coincide con cualquiera.
     */
    public static function coincide(string $ifNoneMatch, string $etag): bool
    {
        $opaco = fn (string $v) => preg_replace('#^W/#', '', trim($v));
        foreach (explode(',', $ifNoneMatch) as $valor) {
            if ($opaco($valor) === '*' || $opaco($valor) === $opaco($etag)) {
                return true;
            }
        }

        return false;
    }

    /** Formato (Content-Type) de la variante ya guardada, sin leerla; null si no está. */
    public static function formatoGuardado(string $publicId, int $ancho, string $accept): ?string
    {
        $base = self::base($publicId, $ancho, $accept);
        foreach (self::EXTENSIONES as $tipo => $ext) {
            if (is_file("{$base}.{$ext}")) {
                return $tipo;
            }
        }

        return null;
    }

    /** Formato por los primeros bytes; null si no es una imagen de las esperadas. */
    public static function formatoDe(string $bytes): ?string
    {
        return match (true) {
            in_array(substr($bytes, 4, 8), ['ftypavif', 'ftypavis'], true) => 'image/avif',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            default => null,
        };
    }

    private static function dirRecurso(string $publicId): string
    {
        return self::raiz() . '/' . sha1('colegio|' . config('database.default')) . '/' . hash('sha256', self::VERSION . '|' . $publicId);
    }

    /** Ruta sin extensión de una variante (ancho + Accept) del recurso. */
    public static function base(string $publicId, int $ancho, string $accept): string
    {
        return self::dirRecurso($publicId) . "/{$ancho}-" . substr(sha1($accept), 0, 16);
    }

    /**
     * [bytes, Content-Type] de la variante: de la caché, o de `$descargar` (que ya validó la
     * respuesta de Cloudinary) y se guarda. Un bloqueo por variante evita que peticiones
     * simultáneas la bajen varias veces: la segunda espera y la lee de la caché.
     *
     * @param  Closure(): array{0: string, 1: string}  $descargar
     * @return array{0: string, 1: string}
     */
    public function obtener(string $publicId, int $ancho, string $accept, Closure $descargar): array
    {
        $base = self::base($publicId, $ancho, $accept);
        if ($guardada = $this->leer($base)) {
            return $guardada;
        }

        $leerOBajar = fn () => $this->leer($base) ?? $this->guardar($base, $descargar());

        // Sin bloqueos en el store de caché: se sigue sin esperar (lo peor es una descarga de más;
        // el renombrado es atómico, nunca se sirve un archivo a medias).
        if (! Cache::getStore() instanceof LockProvider) {
            return $leerOBajar();
        }

        try {
            // block() libera el bloqueo al terminar, también si $descargar lanza (404/502). El
            // bloqueo vence solo a los 30 s si el proceso muere con él tomado.
            return Cache::lock('fotos-curso:' . basename(dirname($base)) . ':' . basename($base), 30)
                ->block((int) config('cloudinary.cache_fotos_curso.espera', 10), $leerOBajar);
        } catch (LockTimeoutException) {
            // Otra petición la está bajando hace demasiado: se sigue sin esperar más.
            Log::info('Caché de fotos del curso: espera agotada, se descarga igual', ['clave' => basename($base)]);

            return $leerOBajar();
        }
    }

    /** @return array{0: string, 1: string}|null */
    private function leer(string $base): ?array
    {
        foreach (self::EXTENSIONES as $tipo => $ext) {
            if (! is_file("{$base}.{$ext}")) {
                continue;
            }

            $bytes = @file_get_contents("{$base}.{$ext}");
            if (is_string($bytes) && self::formatoDe($bytes) === $tipo) {
                return [$bytes, $tipo];
            }

            @unlink("{$base}.{$ext}"); // dañado o truncado: se vuelve a bajar
        }

        return null;
    }

    /** @param  array{0: string, 1: string}  $imagen */
    private function guardar(string $base, array $imagen): array
    {
        [$bytes, $tipo] = $imagen;
        $ext = self::EXTENSIONES[$tipo] ?? null;
        if (! $ext || self::formatoDe($bytes) !== $tipo || strlen($bytes) > self::MAX_BYTES) {
            return $imagen; // no se guarda lo que no se pudo validar
        }

        // Temporal en el mismo directorio y renombrado: nadie lee nunca un archivo a medias.
        $temporal = "{$base}." . bin2hex(random_bytes(6)) . '.tmp';
        $ok = (is_dir(dirname($base)) || @mkdir(dirname($base), 0700, true))
            && @file_put_contents($temporal, $bytes) !== false
            && @rename($temporal, "{$base}.{$ext}");

        if (! $ok) {
            @unlink($temporal);
            Log::warning('Caché de fotos del curso: no se pudo guardar', ['clave' => basename($base)]);
        }

        return $imagen;
    }

    /** Borra todas las variantes guardadas de un recurso (al borrar la foto). */
    public static function olvidar(string $publicId): void
    {
        $dir = self::dirRecurso($publicId);
        if (! is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $archivo) {
            if (is_file($archivo) && ! @unlink($archivo)) {
                Log::warning('Caché de fotos del curso: no se pudo borrar una variante', ['recurso' => basename($dir)]);
            }
        }
        @rmdir($dir);
    }

    /**
     * Borra lo guardado hace más de `$dias` (y los temporales de más de una hora). Así una foto
     * borrada directo en Cloudinary, sin pasar por la app, no queda para siempre. Solo toca la
     * raíz de esta caché. Devuelve cuántos archivos borró.
     */
    public static function limpiar(int $dias): int
    {
        $raiz = self::raiz();
        if ($raiz === '' || ! is_dir($raiz)) {
            return 0;
        }

        $limite = time() - $dias * 86400;
        $limiteTemporal = time() - 3600;
        $borrados = 0;
        $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($archivos as $archivo) {
            if ($archivo->isDir()) {
                @rmdir($archivo->getPathname()); // solo si quedó vacío
                continue;
            }

            $vencido = str_ends_with($archivo->getFilename(), '.tmp') ? $archivo->getMTime() < $limiteTemporal : $archivo->getMTime() < $limite;
            if (! $vencido) {
                continue;
            }

            if (@unlink($archivo->getPathname())) {
                $borrados++;
            } else {
                Log::warning('Caché de fotos del curso: no se pudo borrar un archivo vencido', ['archivo' => $archivo->getFilename()]);
            }
        }

        return $borrados;
    }
}
