<?php

namespace App\Services\Cloudinary;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Archivos sensibles en Cloudinary (las carpetas de PATRON). Se suben con `type: authenticated`:
 * sin la firma `s--...--` en la URL, Cloudinary responde 401. El disco de uploads además trata
 * como privada la raíz del colegio, ver CloudinaryUploadsAdapter.
 *
 * La firma la pone el backend, nunca el frontend. Una URL firmada no vence (quien la tenga la
 * abre, con sesión o sin ella), así que al navegador solo llegan firmadas las fotos; los
 * documentos pasan por Laravel con sesión (paraCliente, DocumentoController).
 */
final class ArchivosPrivados
{
    /**
     * Sobre el public_id completo (con o sin la carpeta del colegio delante). carnets/plantillas
     * no. `certificados/` cubre también formacion/ y experiencia-laboral/certificados. Si
     * cambia, cambia también `esPrivado` en src/utils/fileUrl.ts (frontend).
     */
    private const PATRON = '#(^|/)(Admisiones|historia-clinica|usuarios/firmas|gestion-humana|certificados'
        . '|produccion-intelectual|permisos-licencias|tramites/documentos|recursos/documentos|documentos-varios|proveedores/documentos'
        // Cartas de recomendación de los jardines: salud, terapias y disciplina de menores.
        . '|Instituciones/CartasRecomendacion)/'
        . '|(^|/)carnets/[^/]+$'
        // Fotos del curso del portal para padres: menores en clase.
        . '|(^|/)fotos-curso/[^/]+$'
        // Firmas y sellos fijos de royal-school (la firma de la directora en el V°B° de inventario,
        // el sello del paz y salvo de biblioteca); los logos siguen públicos.
        . '|(^|/)royal-school/(firma[^/]*|paz-salvo/sello[^/]*)$#';

    public static function esPrivado(string $publicId): bool
    {
        return (bool) preg_match(self::PATRON, $publicId);
    }

    /**
     * Si la carpeta raíz de un colegio ("Bases de datos") contiene el nombre de una carpeta
     * privada (p. ej. "certificados"), la regla volvería privado todo lo de ese colegio.
     */
    public static function chocaConCarpetaPrivada(string $carpeta): bool
    {
        return self::esPrivado(trim($carpeta, '/') . '/_/_');
    }

    /** `type` de Cloudinary para subir, borrar o renombrar este public_id. */
    public static function tipoEntrega(string $publicId): string
    {
        return self::esPrivado($publicId) ? 'authenticated' : 'upload';
    }

    /**
     * URL firmada de un asset `authenticated`. `$archivo` es el public_id con la extensión
     * (en `raw` ya la trae). La firma cubre transformación + archivo, no la versión. Sin `v1/`:
     * esas URLs quedaron con un 404 en el CDN durante la migración del 2026-11-03.
     */
    public static function url(string $cloud, string $secreto, string $tipoRecurso, string $archivo, ?string $transformacion = null): string
    {
        $firmado = implode('/', array_filter([$transformacion, $archivo]));
        $firma = substr(strtr(base64_encode(sha1($firmado . $secreto, true)), '+/', '-_'), 0, 8);

        return "https://res.cloudinary.com/{$cloud}/{$tipoRecurso}/authenticated/s--{$firma}--/"
            . ($transformacion ? "{$transformacion}/" : '') . $archivo;
    }

    /** URL firmada con las credenciales de config/cloudinary.php. */
    public static function firmada(string $tipoRecurso, string $archivo, ?string $transformacion = null): string
    {
        return self::url((string) config('cloudinary.cloud_name'), (string) config('cloudinary.api_secret'), $tipoRecurso, $archivo, $transformacion);
    }

    /**
     * Fotos de carnet: se ven en listas, así que van firmadas directo al CDN y no pasan por
     * Laravel (la firma no vence). Las del curso ya no: son de menores y pasan por Laravel con
     * su regla en cada petición (esFotoCurso, DocumentoController::verPublico). Todo lo demás
     * privado es un documento (ver paraCliente y DocumentoController).
     */
    public static function esFoto(string $publicId): bool
    {
        return (bool) preg_match('#(^|/)carnets/[^/]+$#', $publicId);
    }

    public static function esFotoCurso(string $publicId): bool
    {
        return (bool) preg_match('#(^|/)fotos-curso/[^/]+$#', $publicId);
    }

    /**
     * [tipo, archivo, public_id] si `$url` es la URL de entrega de un archivo privado (como la
     * guarda la BD: con /upload/ si es de antes de la migración, o /authenticated/ sin firmar);
     * null si no. No soporta transformaciones en la URL: la BD nunca las guarda.
     */
    public static function recursoDe(string $url): ?array
    {
        $cloud = (string) config('cloudinary.cloud_name');
        $patron = '#^https?://res\.cloudinary\.com/' . preg_quote($cloud, '#')
            . '/(image|raw)/(upload|authenticated)/(?:s--[\w-]+--/)?(?:v\d+/)?([^?\#]+)$#';

        if ($cloud === '' || ! preg_match($patron, $url, $m)) {
            return null;
        }

        [, $tipo, $entrega, $archivo] = $m;
        $ext = $tipo === 'image' ? pathinfo($archivo, PATHINFO_EXTENSION) : '';
        $publicId = $ext !== '' ? substr($archivo, 0, -strlen($ext) - 1) : $archivo;

        // `authenticated` también es privado aunque no esté en PATRON: la raíz del colegio
        // (cotizaciones y facturas de compras, fotos de perfil), que FileStorageService::url()
        // entrega firmada y antes llegaba así, sin vencer, al navegador.
        return self::esPrivado($publicId) || $entrega === 'authenticated' ? [$tipo, $archivo, $publicId] : null;
    }

    /** La URL de un archivo privado, firmada (para que la descargue el propio backend); cualquier otra, tal cual. */
    public static function firmar(string $url): string
    {
        $privado = self::recursoDe($url);

        return $privado ? self::firmada($privado[0], $privado[1]) : $url;
    }

    /**
     * Lo que recibe el navegador en el JSON (FirmarArchivosPrivados, con sesión). Un documento
     * va por GET /api/privado/{token}/{nombre}: el token es una referencia cifrada al archivo
     * atada a quien lo recibió (usuario, sistema, sesión, colegio y vencimiento del JWT), no un
     * permiso: al canjearlo se vuelve a autorizar (AutorizacionDocumentos). El nombre con su
     * extensión va al final: el frontend decide imagen o PDF por cómo termina la URL.
     *
     * Una foto, firmada al CDN (rendimiento en listas; la firma no vence, ver
     * docs/ARCHIVOS_PRIVADOS_CLOUDINARY_2026_11_03.md), y solo si es de la carpeta del colegio de
     * la sesión: una URL ajena que aparezca en un campo de texto no se firma.
     */
    public static function paraCliente(string $url): string
    {
        $privado = self::recursoDe($url);
        if (!$privado) {
            return $url;
        }

        if (self::esFoto($privado[2])) {
            $carpeta = \App\Services\AdminManagement\BasesDatosService::carpeta((string) config('database.default'));

            return str_starts_with($privado[2], "{$carpeta}/") ? self::firmada($privado[0], $privado[1]) : $url;
        }

        $sesion = self::sesionActual();
        if (!$sesion) {
            return $url; // Sin sesión no hay a quién atarlo: sale sin firmar (Cloudinary da 401).
        }

        $datos = [$privado[0], $sesion['conexion'], $sesion['vence'], $sesion['usuario'], $sesion['sistema'], $sesion['sesion'], $privado[1]];
        $token = rtrim(strtr(Crypt::encryptString(implode('|', $datos)), '+/', '-_'), '=');

        return url("/api/privado/{$token}/" . rawurlencode(basename($privado[1])));
    }

    /**
     * Quién es la petición, según su JWT: usuario, sistema, sesión (`sid`; los de admisiones no
     * lo traen y se usa el `jti`), colegio y vencimiento. null sin sesión.
     *
     * @return array{usuario: int, sistema: string, sesion: string, conexion: string, vence: int}|null
     */
    private static function sesionActual(): ?array
    {
        try {
            $payload = auth('api')->payload();
        } catch (\Throwable) {
            return null;
        }

        $sesion = (string) ($payload->get('sid') ?? $payload->get('jti') ?? '');

        return $sesion === '' ? null : [
            'usuario' => (int) $payload->get('sub'), // id_user (JWTSubject)
            'sistema' => (string) $payload->get('system'),
            'sesion' => $sesion,
            'conexion' => (string) config('database.default'),
            'vence' => (int) $payload->get('exp'),
        ];
    }

    /**
     * Lee el token sin validarlo (JwtFromCookie lo usa para elegir la cookie de su sistema).
     *
     * @return array{tipo: string, conexion: string, vence: int, usuario: int, sistema: string, sesion: string, archivo: string}|null
     */
    public static function leerToken(string $token): ?array
    {
        try {
            $partes = explode('|', Crypt::decryptString(strtr($token, '-_', '+/')), 7);
        } catch (DecryptException) {
            return null;
        }

        if (count($partes) !== 7 || !in_array($partes[0], ['image', 'raw'], true) || $partes[6] === '') {
            return null; // Incluye los formatos anteriores, sin usuario ni sesión.
        }

        return array_combine(['tipo', 'conexion', 'vence', 'usuario', 'sistema', 'sesion', 'archivo'], $partes);
    }

    /**
     * [tipo, archivo] si el token es de esta misma sesión (usuario, sistema, sid, colegio) y no
     * venció; si no, null. Otra sesión, aun del mismo usuario, no lo canjea. La autorización
     * sobre el archivo la decide después AutorizacionDocumentos, en cada canje.
     */
    public static function canjear(string $token): ?array
    {
        $datos = self::leerToken($token);
        $sesion = self::sesionActual();

        if (!$datos || !$sesion) {
            return null;
        }

        $coincide = (int) $datos['usuario'] === $sesion['usuario']
            && $datos['sistema'] === $sesion['sistema']
            && hash_equals($datos['sesion'], $sesion['sesion'])
            && $datos['conexion'] === $sesion['conexion']
            && (int) $datos['vence'] >= now()->timestamp;

        return $coincide ? [$datos['tipo'], $datos['archivo']] : null;
    }

    /** La URL sin la firma `s--...--/`: Cloudinary la devuelve firmada al subir y la firma no vence. */
    public static function sinFirma(string $url): string
    {
        return preg_replace('#/authenticated/s--[\w-]+--/#', '/authenticated/', $url);
    }

    /**
     * Carpetas que sube CloudinaryService (la BD guarda la URL completa): al navegador llegan
     * como token de /api/privado, que entrega un endpoint con permiso. Por ruta (/api/public y
     * similares) no se abren: con cualquier sesión del personal se podían adivinar
     * (carta-recomendacion-{id}.pdf, nombres originales de Admisiones).
     */
    public static function soloConToken(string $publicId): bool
    {
        return (bool) preg_match('#(^|/)(Admisiones|Instituciones/CartasRecomendacion|historia-clinica|usuarios/firmas)/#', $publicId);
    }
}
