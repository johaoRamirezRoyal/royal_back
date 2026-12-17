<?php

namespace Tests\Feature\Documentos;

use App\Http\Middleware\LogActividadMiddleware;
use App\Http\Middleware\LogDominioMiddleware;
use App\Http\Middleware\ModoMantenimiento;
use App\Http\Middleware\PaginaAccesoNavegador;
use App\Models\Usuarios\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Un colegio de prueba en SQLite en memoria (nunca la BD local), con usuarios, permisos y
 * registros dueños de archivos, y sesiones por JWT en cookie como las del login. Lo usan
 * AutorizacionDocumentosTest (Cloudinary simulado) y CloudinaryRealTest.
 *
 * Usuarios: 1 personal con opción 22 (Admisiones), 2 personal sin opciones, 3 acudiente de
 * admisiones (inscripción 1), 4 otro acudiente (inscripción 2), 5 acudiente del portal (hijo 6),
 * 6 estudiante con foto de carnet, 7 estudiante ajeno.
 */
trait ColegioDePrueba
{
    private string $docAdmision = 'pruebas/Admisiones/documentos/1/cedula_abc.pdf';

    private function prepararColegio(): void
    {
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
        config([
            'database.connections.pruebas' => $sqlite,
            'database.connections.admin_management' => $sqlite,
            'database.default' => 'pruebas',
            'cloudinary.autorizacion_documentos' => 'bloquear',
            'filesystems.uploads_disk' => 'prueba',
            // La caché local es de archivos: la lista negra de JWT y las sesiones cerradas no deben
            // escribirse ahí.
            'cache.default' => 'array',
            // Miniaturas de fotos del curso: una carpeta temporal propia, nunca storage/app.
            'cloudinary.cache_fotos_curso.ruta' => $cacheFotos = sys_get_temp_dir() . '/omnia-pruebas-cache-fotos-' . bin2hex(random_bytes(6)),
            'cloudinary.cache_fotos_curso.espera' => 0,
        ]);
        $this->beforeApplicationDestroyed(fn () => \Illuminate\Support\Facades\File::deleteDirectory($cacheFotos));
        DB::purge('pruebas');
        DB::purge('admin_management');
        // Salvaguarda: estas pruebas crean tablas; jamás sobre una base real.
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        $this->withoutMiddleware([LogActividadMiddleware::class, LogDominioMiddleware::class, ModoMantenimiento::class, PaginaAccesoNavegador::class]);

        $this->esquema();
        $this->datos();

        // Devuelve tal cual el texto que mande el cliente: un campo libre que se guarda y se lista.
        Route::middleware(['api', 'auth:api'])->get('/api/compartido/prueba-eco', fn () => response()->json(['texto' => request('t')]));
    }

    private function esquema(): void
    {
        $tablas = [
            'usuarios' => fn (Blueprint $t) => [$t->integer('id_user')->primary(), $t->string('nombre')->nullable(), $t->string('correo')->nullable(), $t->integer('perfil'), $t->integer('id_curso')->nullable(), $t->string('foto_carnet')->nullable(), $t->string('pass')->nullable()],
            'perfiles' => fn (Blueprint $t) => [$t->integer('id_perfil')->primary(), $t->string('tipo')],
            'cron_modulos' => fn (Blueprint $t) => [$t->integer('id')->primary()],
            'cron_opciones' => fn (Blueprint $t) => [$t->integer('id')->primary(), $t->integer('id_modulo')],
            'cron_permisos' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_perfil'), $t->integer('id_opcion'), $t->integer('activo')],
            'admisiones_inscripciones' => fn (Blueprint $t) => [$t->integer('id')->primary(), $t->integer('id_usuario_registro')],
            'admisiones_documentos' => fn (Blueprint $t) => [$t->integer('id')->primary(), $t->integer('id_inscripcion'), $t->integer('id_tipo_documento')->nullable(), $t->string('nombre_original')->nullable(), $t->string('url_archivo'), $t->string('public_id'), $t->string('formato')->nullable(), $t->integer('peso')->nullable(), $t->string('fecha_registro')->nullable()],
            'admisiones_citas_psicologia' => fn (Blueprint $t) => [$t->integer('id')->primary(), $t->integer('id_inscripcion'), $t->string('doc_observacion')->nullable()],
            'hce_remisiones' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_inscripcion')],
            'hce_observaciones_firmas' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_inscripcion'), $t->string('firma_padre_url')->nullable(), $t->string('firma_madre_url')->nullable(), $t->integer('id_firma_psicologa')->nullable()],
            'firmas' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('url'), $t->integer('activo')->default(1)],
            'documentos_varios' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('tipo_doc'), $t->string('nombre_doc')->nullable(), $t->timestamps()],
            'cursos_altura' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('ruta_certificado')->nullable(), $t->integer('activo')->default(1)],
            'estudiantes_padres' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_acudiente'), $t->integer('id_estudiante'), $t->integer('activo')],
            'foto_perfil' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('nombre_foto'), $t->integer('activo')->default(1)],
            'fotos_curso_publicaciones' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_docente'), $t->integer('id_anio_escolar')->nullable(), $t->integer('id_asignatura')->nullable(), $t->string('fecha')->nullable(), $t->string('descripcion')->nullable(), $t->integer('confirma_autorizacion')->nullable(), $t->timestamps()],
            'fotos_curso_fotos' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_publicacion'), $t->string('ruta'), $t->integer('orden')->default(0), $t->timestamps()],
            'fotos_curso_publicacion_curso' => fn (Blueprint $t) => [$t->integer('id_publicacion'), $t->integer('id_curso')],
            'curso' => fn (Blueprint $t) => [$t->integer('id')->primary(), $t->string('nombre')],
            // Tablas con rutas de archivos (las que prueba AutorizacionDocumentos para la raíz).
            'certificado_formacion' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('nombre_archivo')],
            'experiencia_laboral' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('certificado_trabajo')->nullable()],
            'produccion_intelectual' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('evidencia_pdf')->nullable()],
            'permiso' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('evidencia_permiso')->nullable()],
            'tramite' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user')],
            'tramite_documentos' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_tramite'), $t->string('archivo')],
            'sol_certificados' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user')],
            'documentos' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_sol'), $t->string('nombre')],
            'renovacion_documentos' => fn (Blueprint $t) => [$t->increments('id'), $t->string('evidencia')->nullable()],
            'proveedor_documento' => fn (Blueprint $t) => [$t->increments('id'), $t->string('nombre')],
            'seguridad_social_trabajador' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_user'), $t->string('ruta_eps')->nullable(), $t->string('ruta_afp')->nullable(), $t->string('ruta_arl')->nullable()],
            'solicitudes' => fn (Blueprint $t) => [$t->increments('id'), $t->string('cotizacion_doc')->nullable()],
            'solicitud_verificacion' => fn (Blueprint $t) => [$t->increments('id'), $t->integer('id_solicitud'), $t->string('factura_doc')->nullable()],
            'biblioteca_libros' => fn (Blueprint $t) => [$t->increments('id'), $t->string('foto')->nullable()],
        ];

        foreach ($tablas as $tabla => $columnas) {
            Schema::create($tabla, fn (Blueprint $t) => $columnas($t));
        }
    }

    private function datos(): void
    {
        DB::table('perfiles')->insert([
            ['id_perfil' => 10, 'tipo' => 'ADMINISTRATIVO'],
            ['id_perfil' => 11, 'tipo' => 'DOCENTE'],
            ['id_perfil' => 30, 'tipo' => 'ACUDIENTE'],
            ['id_perfil' => 16, 'tipo' => 'ESTUDIANTE'],
        ]);
        DB::table('cron_modulos')->insert(['id' => 1]);
        DB::table('cron_opciones')->insert([['id' => 22, 'id_modulo' => 1], ['id' => 143, 'id_modulo' => 1], ['id' => 174, 'id_modulo' => 1]]);
        DB::table('cron_permisos')->insert(['id_perfil' => 10, 'id_opcion' => 22, 'activo' => 1]);
        DB::table('usuarios')->insert([
            ['id_user' => 1, 'perfil' => 10, 'id_curso' => null, 'foto_carnet' => null],
            ['id_user' => 2, 'perfil' => 11, 'id_curso' => null, 'foto_carnet' => null],
            ['id_user' => 3, 'perfil' => 30, 'id_curso' => null, 'foto_carnet' => null],
            ['id_user' => 4, 'perfil' => 30, 'id_curso' => null, 'foto_carnet' => null],
            ['id_user' => 5, 'perfil' => 30, 'id_curso' => null, 'foto_carnet' => null],
            ['id_user' => 6, 'perfil' => 16, 'id_curso' => 1, 'foto_carnet' => 'carnets/hijo.jpg'],
            ['id_user' => 7, 'perfil' => 16, 'id_curso' => 1, 'foto_carnet' => 'carnets/ajeno.jpg'],
        ]);
        DB::table('estudiantes_padres')->insert(['id_acudiente' => 5, 'id_estudiante' => 6, 'activo' => 1]);
        DB::table('admisiones_inscripciones')->insert([['id' => 1, 'id_usuario_registro' => 3], ['id' => 2, 'id_usuario_registro' => 4]]);
        DB::table('admisiones_documentos')->insert([
            ['id' => 1, 'id_inscripcion' => 1, 'url_archivo' => "https://res.cloudinary.com/nube/image/authenticated/v1/{$this->docAdmision}", 'public_id' => 'pruebas/Admisiones/documentos/1/cedula_abc', 'formato' => 'pdf'],
            ['id' => 2, 'id_inscripcion' => 2, 'url_archivo' => 'https://res.cloudinary.com/nube/image/authenticated/v1/pruebas/Admisiones/documentos/2/cedula_xyz.pdf', 'public_id' => 'pruebas/Admisiones/documentos/2/cedula_xyz', 'formato' => 'pdf'],
        ]);
        DB::table('hce_remisiones')->insert([['id_inscripcion' => 1], ['id_inscripcion' => 2]]);
        DB::table('documentos_varios')->insert([
            ['id' => 1, 'id_user' => 1, 'tipo_doc' => 'cv', 'nombre_doc' => 'documentos-varios/mio.pdf'],
            ['id' => 2, 'id_user' => 2, 'tipo_doc' => 'cv', 'nombre_doc' => 'documentos-varios/ajeno.pdf'],
        ]);
        DB::table('cursos_altura')->insert(['id_user' => 2, 'ruta_certificado' => 'gestion-humana/cursos-altura/cert.pdf']);
        // Publicación del docente 2 en el curso 1 (el del hijo del acudiente 5).
        DB::table('fotos_curso_publicaciones')->insert(['id' => 1, 'id_docente' => 2, 'fecha' => '2026-11-30']);
        DB::table('fotos_curso_fotos')->insert(['id_publicacion' => 1, 'ruta' => 'fotos-curso/clase.jpg']);
        DB::table('fotos_curso_publicacion_curso')->insert(['id_publicacion' => 1, 'id_curso' => 1]);
        DB::table('curso')->insert([['id' => 1, 'nombre' => 'Primero A'], ['id' => 2, 'nombre' => 'Segundo A']]);
    }

    // ── Sesiones ────────────────────────────────────────────────

    /** JWT como lo emite el login: sistema, colegio y sesión. */
    private function jwt(int $idUser, string $sistema = 'general', ?string $sid = 'sid-a'): string
    {
        JWTAuth::factory()->emptyClaims();

        return JWTAuth::claims(array_filter(['system' => $sistema, 'db_connection' => 'pruebas', 'sid' => $sid, 'user_id' => $idUser]))
            ->fromUser(Usuario::findOrFail($idUser));
    }

    /** Una sola cookie por petición: la del navegador de esa sesión (las de antes no se arrastran). */
    private function como(string $jwt, string $sistema = 'general'): static
    {
        $this->sinSesion();

        return $this->withCredentials()->withUnencryptedCookie($sistema === 'general' ? 'token' : 'admissions_token', $jwt);
    }

    private function sinSesion(): static
    {
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        // Cada petición real arranca limpia; aquí la app sigue viva: el guard y JWT recordarían
        // el usuario y el token de la petición anterior.
        $this->app['auth']->forgetGuards();
        foreach (['tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.parser'] as $servicio) {
            $this->app->forgetInstance($servicio);
        }
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();

        return $this;
    }

    /** Enlace /api/privado que esa sesión recibe en un JSON para `$url`. */
    private function enlace(string $jwt, string $url, string $sistema = 'general'): string
    {
        $texto = $this->como($jwt, $sistema)->getJson('/api/compartido/prueba-eco?t=' . rawurlencode($url))->assertOk()->json('texto');
        $this->assertStringStartsWith(url('/api/privado/'), $texto, 'el JSON debía traer un enlace de /api/privado');

        return parse_url($texto, PHP_URL_PATH);
    }
}
