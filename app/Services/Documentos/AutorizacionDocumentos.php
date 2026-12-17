<?php

namespace App\Services\Documentos;

use App\Enums\TipoPerfil;
use App\Models\Admisiones\CitaPsicologia;
use App\Models\Admisiones\Documento;
use App\Models\Admisiones\Inscripcion;
use App\Models\Biblioteca\Libro;
use App\Models\Certificados\DocumentoCertificado;
use App\Models\Certificados\SolCertificado;
use App\Models\CursosAltura\CursoAltura;
use App\Models\CursosAltura\SeguridadSocialTrabajador;
use App\Models\DocumentosVarios\DocumentoVario;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Models\FotosCurso\FotoCurso;
use App\Models\HistoriaClinica\HceObservacionesFirmas;
use App\Models\Instituciones\CartaRecomendacion;
use App\Models\PerfilUsuario\CertificadoFormacion;
use App\Models\PerfilUsuario\ExperienciaLaboral;
use App\Models\PerfilUsuario\FotoPerfil;
use App\Models\PerfilUsuario\ProduccionIntelectual;
use App\Models\PermisosLicencias\Permiso as PermisoLicencia;
use App\Models\ProcesoCompra\Proveedores\ProveedorDocumento;
use App\Models\ProcesoCompra\Solicitudes\Solicitud;
use App\Models\ProcesoCompra\Solicitudes\SolicitudVerificacion;
use App\Models\Recursos\RenovacionDocumento;
use App\Models\Tramites\Tramite;
use App\Models\Tramites\TramiteDocumento;
use App\Models\Usuarios\Firma;
use App\Models\Usuarios\Usuario;
use App\Services\AdminManagement\BasesDatosService;
use App\Services\FotosCurso\FotosCursoService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Quién puede abrir un archivo privado (ArchivosPrivados). Lo llaman /api/privado al canjear
 * el token y /api/public (y sus alias) antes de entregar el archivo: un token, un UUID o un
 * public_id no autorizan nada, solo dicen qué archivo es.
 *
 * Cada carpeta tiene su regla, que busca el registro dueño del archivo en la base del colegio
 * de la sesión y aplica el mismo permiso que el endpoint que lo lista. Sin regla o sin
 * registro: no. Cuatro mecanismos: dueño, permiso del módulo, relación con el registro e
 * institucional (solo fotos de personas, firmas y el listado maestro, cuyo listado ya ve todo
 * el personal; ver docs/contexto/infraestructura.md).
 *
 * `DOCUMENTOS_AUTORIZACION=registrar` deja pasar lo que negaría y lo escribe en el log: para
 * el primer despliegue, y ver qué regla le falta a una pantalla real antes de bloquear.
 */
final class AutorizacionDocumentos
{
    /**
     * Carpeta (como la guarda la BD, sin la del colegio) => regla. En orden: las más
     * específicas primero (formacion/certificados antes que certificados). `url` = la BD guarda
     * la URL completa de Cloudinary (CloudinaryService); `ruta` = guarda la ruta relativa
     * (FileStorageService).
     */
    private const REGLAS = [
        'Admisiones' => ['url', 'admisiones'],
        'historia-clinica' => ['url', 'historiaClinica'],
        'usuarios/firmas' => ['url', 'firma'],
        'Instituciones/CartasRecomendacion' => ['url', 'cartaRecomendacion'],
        'gestion-humana/cursos-altura' => ['ruta', 'cursoAltura'],
        'gestion-humana/seguridad-social' => ['ruta', 'seguridadSocial'],
        'formacion/certificados' => ['ruta', 'formacion'],
        'experiencia-laboral/certificados' => ['ruta', 'experiencia'],
        'certificados' => ['ruta', 'certificado'],
        'produccion-intelectual' => ['ruta', 'produccion'],
        'permisos-licencias' => ['ruta', 'permisoLicencia'],
        'tramites/documentos' => ['ruta', 'tramite'],
        'recursos/documentos' => ['ruta', 'recurso'],
        'documentos-varios' => ['ruta', 'documentoVario'],
        'proveedores/documentos' => ['ruta', 'proveedor'],
        'carnets' => ['ruta', 'fotoPersona'],
        'fotos-curso' => ['ruta', 'fotoCurso'],
    ];

    /**
     * `$archivo`: public_id con extensión, con la carpeta del colegio delante (como va en la URL
     * de Cloudinary) o sin ella (disco local).
     */
    public static function puedeVer(Request $request, string $archivo): bool
    {
        $archivo = ltrim($archivo, '/');
        $permitido = self::evaluar($request, $archivo);

        if ($permitido) {
            return true;
        }

        Log::warning('Documento privado denegado', [
            'id_user' => $request->user()?->id_user,
            'sistema' => self::payload('system'),
            'archivo' => $archivo,
            'modo' => self::modo(),
        ]);

        return self::modo() === 'registrar';
    }

    /**
     * Para los endpoints que reciben una ruta del disco de uploads (/api/public, /api/documentos,
     * /api/biblioteca/imagen, /api/noticias/imagen): todos pasan por aquí antes de leer, así que
     * ninguno es una ruta alternativa. Lo público pasa; lo privado, solo con su regla. Lo que
     * sube CloudinaryService nunca se abre por ruta (ArchivosPrivados::soloConToken).
     */
    public static function rutaPermitida(Request $request, \Illuminate\Contracts\Filesystem\Filesystem $disco, string $ruta): bool
    {
        $ruta = ltrim(str_replace('\\', '/', $ruta), '/');
        $adapter = method_exists($disco, 'getAdapter') ? $disco->getAdapter() : null;

        if ($adapter instanceof \App\Services\Cloudinary\CloudinaryUploadsAdapter) {
            [$id, $tipo, , $entrega] = $adapter->recurso($ruta);
            $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));

            return ! \App\Services\Cloudinary\ArchivosPrivados::soloConToken($id)
                && ($entrega !== 'authenticated' || self::puedeVer($request, $id . ($tipo === 'image' && $ext !== '' ? ".{$ext}" : '')));
        }

        // Disco local (desarrollo): la misma regla de qué es privado que en Cloudinary.
        $privado = ! str_contains($ruta, '/') || \App\Services\Cloudinary\ArchivosPrivados::esPrivado($ruta);

        return ! $privado || self::puedeVer($request, $ruta);
    }

    /** Lo usa visualizarDocumento (Admisiones), que ya tiene el registro. */
    public static function puedeVerDocumentoAdmision(Request $request, Documento $documento): bool
    {
        return self::accesoInscripcion($request, (int) $documento->id_inscripcion);
    }

    private static function modo(): string
    {
        return config('cloudinary.autorizacion_documentos', 'bloquear') === 'registrar' ? 'registrar' : 'bloquear';
    }

    private static function evaluar(Request $request, string $archivo): bool
    {
        if (! $request->user()) {
            return false;
        }

        foreach (self::REGLAS as $carpeta => [$guarda, $regla]) {
            if (! preg_match('#(?:^|/)(' . preg_quote($carpeta, '#') . '/.+)$#', $archivo, $m)) {
                continue;
            }

            if ($guarda === 'ruta' && ! self::esDelColegio(substr($archivo, 0, -strlen($m[1])))) {
                return false;
            }

            // `url`: se compara el archivo completo (con la carpeta del colegio) contra la URL
            // guardada: con solo la ruta relativa, el "cedula.pdf" de la inscripción 7 de otro
            // colegio coincidiría con el de este.
            return self::$regla($request, $guarda === 'url' ? $archivo : $m[1]);
        }

        // Raíz del colegio: los archivos de antes de las carpetas (SAMI) y fotos de perfil; ver raiz().
        $corte = strrpos($archivo, '/');
        $prefijo = $corte === false ? '' : substr($archivo, 0, $corte + 1);
        $nombre = $corte === false ? $archivo : substr($archivo, $corte + 1);

        return self::esDelColegio($prefijo) && self::raiz($request, $nombre);
    }

    /**
     * Lo que va antes de la carpeta es la del colegio de la sesión (vacío en el disco local).
     * El disco de uploads siempre arma la ruta con la actual (CloudinaryUploadsAdapter).
     */
    private static function esDelColegio(string $prefijo): bool
    {
        $prefijo = trim($prefijo, '/');

        return $prefijo === '' || $prefijo === BasesDatosService::carpeta((string) config('database.default'));
    }

    // ── Quién es ────────────────────────────────────────────────

    private static function payload(string $claim): mixed
    {
        try {
            return auth('api')->payload()->get($claim);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Personal del colegio: no acudiente (de admisiones ni del portal), estudiante ni externo. */
    private static function esPersonal(Request $request): bool
    {
        $usuario = $request->user();

        if (PermisosPerfil::esAcudiente() || ! $usuario instanceof Usuario) {
            return false;
        }

        return (int) $usuario->perfil === Permiso::PERFIL_SUPER_ADMIN
            || $usuario->esTipo(TipoPerfil::ADMINISTRATIVO, TipoPerfil::DOCENTE, TipoPerfil::OPERATIVO);
    }

    /** Personal con alguna de las opciones (el Super Admin las tiene todas menos las restrictivas). */
    private static function personalCon(Request $request, int ...$opciones): bool
    {
        return self::esPersonal($request) && PermisosPerfil::tiene($request, ...$opciones);
    }

    private static function esYo(Request $request, mixed $idUser): bool
    {
        return $idUser !== null && (int) $idUser === (int) $request->user()->id_user;
    }

    /** Acudiente de admisiones dueño de la inscripción, o personal de Admisiones. */
    private static function accesoInscripcion(Request $request, int $idInscripcion): bool
    {
        if (PermisosPerfil::esAcudiente()) {
            return Inscripcion::whereKey($idInscripcion)->where('id_usuario_registro', $request->user()->id_user)->exists();
        }

        return self::personalCon($request, ...Permiso::ADMISIONES_PERSONAL)
            && Inscripcion::whereKey($idInscripcion)->exists();
    }

    /** Hijos activos del acudiente del portal para padres. */
    private static function hijos(Request $request): array
    {
        return EstudiantesPadre::where('id_acudiente', $request->user()->id_user)->where('activo', 1)->pluck('id_estudiante')->all();
    }

    // ── Búsqueda del registro ───────────────────────────────────

    /** Fila cuya columna con la URL de Cloudinary termina en `$archivo` (con o sin firma ni versión). */
    private static function porUrl(Builder $consulta, string $columna, string $archivo): ?object
    {
        // Sin escapar: `_` en LIKE solo amplía la búsqueda (y el escape cambia entre motores);
        // la coincidencia exacta la decide str_ends_with. Los nombres saneados no traen `%`.
        return $consulta->where($columna, 'like', '%/' . $archivo)->get()
            ->first(fn ($fila) => str_ends_with((string) $fila->{$columna}, '/' . $archivo));
    }

    // ── Reglas por carpeta ──────────────────────────────────────

    private static function admisiones(Request $request, string $archivo): bool
    {
        $registro = self::porUrl(Documento::query(), 'url_archivo', $archivo)
            ?? self::porUrl(CitaPsicologia::query(), 'doc_observacion', $archivo);

        if ($registro) {
            return self::accesoInscripcion($request, (int) $registro->id_inscripcion);
        }

        // Firma manual de una cita (Admisiones/CitasPsicologia/{id}/firma): es una fila de firmas.
        return self::firma($request, $archivo);
    }

    private static function historiaClinica(Request $request, string $archivo): bool
    {
        $registro = self::porUrl(HceObservacionesFirmas::query(), 'firma_padre_url', $archivo)
            ?? self::porUrl(HceObservacionesFirmas::query(), 'firma_madre_url', $archivo);

        return $registro !== null && self::accesoInscripcion($request, (int) $registro->id_inscripcion);
    }

    /**
     * Firma de una persona. La ve su dueño; el personal, porque va en documentos oficiales de
     * varios módulos (boletines, V°B° de inventario, historia clínica) que se arman en el
     * navegador; el acudiente, la de la psicóloga en la historia de su inscripción.
     */
    private static function firma(Request $request, string $archivo): bool
    {
        $firma = self::porUrl(Firma::query(), 'url', $archivo);

        if (! $firma) {
            return false;
        }

        if (self::esYo($request, $firma->id_user) || self::esPersonal($request)) {
            return true;
        }

        return PermisosPerfil::esAcudiente()
            && HceObservacionesFirmas::where('id_firma_psicologa', $firma->id)
                ->whereIn('id_inscripcion', Inscripcion::where('id_usuario_registro', $request->user()->id_user)->select('id'))
                ->exists();
    }

    private static function cartaRecomendacion(Request $request, string $archivo): bool
    {
        return self::personalCon($request, Permiso::INSTITUCIONES_GESTION, Permiso::INSTITUCIONES_LECTURA)
            && self::porUrl(CartaRecomendacion::query(), 'documento_url', $archivo) !== null;
    }

    private static function cursoAltura(Request $request, string $ruta): bool
    {
        $curso = CursoAltura::where('ruta_certificado', $ruta)->first();

        return $curso && (self::esYo($request, $curso->id_user) || self::personalCon($request, Permiso::CURSOS_ALTURA));
    }

    private static function seguridadSocial(Request $request, string $ruta): bool
    {
        $registro = SeguridadSocialTrabajador::where(fn ($q) => $q->where('ruta_eps', $ruta)->orWhere('ruta_afp', $ruta)->orWhere('ruta_arl', $ruta))->first();

        return $registro && (self::esYo($request, $registro->id_user) || self::personalCon($request, Permiso::SEGURIDAD_SOCIAL));
    }

    private static function formacion(Request $request, string $ruta): bool
    {
        return self::esYo($request, CertificadoFormacion::where('nombre_archivo', $ruta)->value('id_user'));
    }

    private static function experiencia(Request $request, string $ruta): bool
    {
        return self::esYo($request, ExperienciaLaboral::where('certificado_trabajo', $ruta)->value('id_user'));
    }

    private static function produccion(Request $request, string $ruta): bool
    {
        return self::esYo($request, ProduccionIntelectual::where('evidencia_pdf', $ruta)->value('id_user'));
    }

    private static function documentoVario(Request $request, string $ruta): bool
    {
        return self::esYo($request, DocumentoVario::where('nombre_doc', $ruta)->value('id_user'));
    }

    /** Certificado laboral: quien lo pidió, o quien atiende las solicitudes. */
    private static function certificado(Request $request, string $ruta): bool
    {
        $idSolicitud = DocumentoCertificado::where('nombre', $ruta)->value('id_sol');

        return $idSolicitud !== null
            && (self::esYo($request, SolCertificado::whereKey($idSolicitud)->value('id_user')) || self::personalCon($request, Permiso::CERTIFICADOS_LISTADO));
    }

    private static function permisoLicencia(Request $request, string $ruta): bool
    {
        $permiso = PermisoLicencia::where('evidencia_permiso', $ruta)->first();

        return $permiso && (self::esYo($request, $permiso->id_user)
            || self::personalCon($request, Permiso::PERMISOS_LICENCIAS_LISTADO, Permiso::PERMISOS_LICENCIAS_DETALLE, Permiso::PERMISOS_LICENCIAS_APROBAR));
    }

    private static function tramite(Request $request, string $ruta): bool
    {
        $idTramite = TramiteDocumento::where('archivo', $ruta)->value('id_tramite');

        return $idTramite !== null
            && (self::esYo($request, Tramite::whereKey($idTramite)->value('id_user')) || self::personalCon($request, Permiso::TRAMITES_LISTADO));
    }

    /** Listado maestro: GET /recursos/documentos lo ve todo el personal (sin opción). */
    private static function recurso(Request $request, string $ruta): bool
    {
        return self::esPersonal($request) && RenovacionDocumento::where('evidencia', $ruta)->exists();
    }

    private static function proveedor(Request $request, string $ruta): bool
    {
        return self::personalCon($request, Permiso::PROVEEDORES, Permiso::COMPRAS_LISTADO_SOLICITUDES)
            && ProveedorDocumento::where('nombre', $ruta)->exists();
    }

    /**
     * Foto de una persona (carnet, perfil). El personal la ve en listas de casi todos los módulos
     * (asistencia, cursos, enfermería, carnets, cumpleaños); la persona, la suya; el acudiente
     * del portal, la de sus hijos.
     */
    private static function fotoPersona(Request $request, string $ruta): bool
    {
        $idUsers = Usuario::where('foto_carnet', $ruta)->pluck('id_user')
            ->merge(FotoPerfil::where('nombre_foto', $ruta)->pluck('id_user'));

        if ($idUsers->isEmpty()) {
            return false;
        }

        return self::esPersonal($request)
            || $idUsers->contains(fn ($id) => self::esYo($request, $id))
            || $idUsers->intersect(self::hijos($request))->isNotEmpty();
    }

    /** Lo mismo que listan /fotos-curso (docente del curso, autor, moderador) y el portal (hijo en el curso). */
    private static function fotoCurso(Request $request, string $ruta): bool
    {
        $publicacion = FotoCurso::where('ruta', $ruta)->first()?->publicacion;

        if (! $publicacion) {
            return false;
        }

        $cursos = $publicacion->cursos()->pluck('fotos_curso_publicacion_curso.id_curso')->map(fn ($id) => (int) $id);

        if (self::esPersonal($request)) {
            $yo = (int) $request->user()->id_user;

            return (int) $publicacion->id_docente === $yo
                || PermisosPerfil::tiene($request, Permiso::FOTOS_CURSO_GESTIONAR)
                || $cursos->contains(fn ($id) => app(FotosCursoService::class)->esDocenteDelCurso($yo, $id));
        }

        $hijos = self::hijos($request);

        return $hijos !== [] && Usuario::whereIn('id_user', $hijos)->whereIn('id_curso', $cursos)->exists();
    }

    /**
     * Raíz del colegio. Ahí están casi todos los archivos de antes de las carpetas (los de SAMI):
     * la BD los guarda sin carpeta (`<hash>_experiencia.pdf`, evidencias de permisos, trámites,
     * proveedores, facturas en .png…). No se sabe de qué módulo es por la ruta, así que se prueba
     * cada regla de las que guardan ruta, con el nombre tal cual; basta que una lo permita. Las
     * fotos primero: son las más pedidas (listas). Sin registro en ninguna tabla, no.
     */
    private const REGLAS_RAIZ = [
        'fotoPersona', 'portadaLibro', 'documentoVario', 'formacion', 'experiencia', 'produccion', 'permisoLicencia',
        'tramite', 'certificado', 'recurso', 'proveedor', 'cursoAltura', 'seguridadSocial', 'compra',
    ];

    private static function raiz(Request $request, string $nombre): bool
    {
        foreach (self::REGLAS_RAIZ as $regla) {
            if (self::$regla($request, $nombre)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Portada de un libro de la biblioteca. Las de SAMI quedaron en la raíz (`<hash>.jpg`); las nuevas
     * van a `biblioteca/`, que es pública. Mismo permiso que el módulo (Biblioteca, 20).
     */
    private static function portadaLibro(Request $request, string $ruta): bool
    {
        return Libro::where('foto', $ruta)->exists() && self::personalCon($request, Permiso::BIBLIOTECA);
    }

    /** Cotización o factura de una solicitud de compras (hoy todas en la raíz del colegio). */
    private static function compra(Request $request, string $ruta): bool
    {
        $esCompra = Solicitud::where('cotizacion_doc', $ruta)->exists()
            || SolicitudVerificacion::where('factura_doc', $ruta)->exists();

        return $esCompra && self::personalCon(
            $request,
            Permiso::COMPRAS_GESTION,
            Permiso::COMPRAS_LISTADO_SOLICITUDES,
            Permiso::COMPRAS_TODOS_LOS_NIVELES,
            Permiso::COMPRAS_GENERAR_SOLICITUDES,
            Permiso::COMPRAS_VENTAS,
            Permiso::COORDINACION_NIVEL,
            Permiso::PROVEEDORES,
        );
    }
}
