<?php

namespace Tests\Feature\Documentos;

use App\Http\Middleware\LogActividadMiddleware;
use App\Http\Middleware\LogDominioMiddleware;
use App\Http\Middleware\ModoMantenimiento;
use App\Http\Middleware\PaginaAccesoNavegador;
use App\Models\Usuarios\Usuario;
use App\Services\Cloudinary\ArchivosPrivados;
use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use Cloudinary\Cloudinary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Autorización de archivos privados contra los endpoints reales (rutas, middlewares, JWT en
 * cookie), con SQLite en memoria: nunca la BD local. Cloudinary con Http::fake; en los rechazos
 * se comprueba además que no se le pidió nada.
 *
 * Usuarios: 1 personal con opción 22 (Admisiones), 2 personal sin opciones, 3 acudiente de
 * admisiones (inscripción 1), 4 otro acudiente (inscripción 2), 5 acudiente del portal (hijo 6),
 * 6 estudiante con foto de carnet, 7 estudiante ajeno.
 */
class AutorizacionDocumentosTest extends TestCase
{
    private const CARPETA = 'pruebas'; // carpeta del colegio de la conexión `pruebas`

    private string $docAdmision = 'pruebas/Admisiones/documentos/1/cedula_abc.pdf';

    protected function setUp(): void
    {
        parent::setUp();

        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
        config([
            'database.connections.pruebas' => $sqlite,
            'database.connections.admin_management' => $sqlite,
            'database.default' => 'pruebas',
            'cloudinary.cloud_name' => 'nube',
            'cloudinary.api_secret' => 's',
            'cloudinary.autorizacion_documentos' => 'bloquear',
            'filesystems.uploads_disk' => 'prueba',
            // La caché local es de archivos: la lista negra de JWT y las sesiones cerradas no deben
            // escribirse ahí.
            'cache.default' => 'array',
        ]);
        DB::purge('pruebas');
        DB::purge('admin_management');
        // Salvaguarda: estas pruebas crean tablas; jamás sobre una base real.
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        $adapter = new CloudinaryUploadsAdapter(new Cloudinary('cloudinary://k:s@nube'), self::CARPETA);
        Storage::set('prueba', new FilesystemAdapter(new Filesystem($adapter), $adapter));

        $this->withoutMiddleware([LogActividadMiddleware::class, LogDominioMiddleware::class, ModoMantenimiento::class, PaginaAccesoNavegador::class]);
        Http::fake(fn () => Http::response('CONTENIDO', 200, ['Content-Type' => 'application/pdf']));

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

    private function noSeConsultoCloudinary(): void
    {
        Http::assertNothingSent();
    }

    // ── 1. Sin sesión ───────────────────────────────────────────

    public function test_sin_sesion_ningun_endpoint_de_archivos_entrega_nada(): void
    {
        $enlace = $this->enlace($this->jwt(1), "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");
        $this->sinSesion();

        foreach ([$enlace, '/api/public/gestion-humana/cursos-altura/cert.pdf', '/api/documentos?directorio=gestion-humana/cursos-altura&nombre_documento=cert.pdf',
            '/api/noticias/imagen/gestion-humana/cursos-altura/cert.pdf', '/api/biblioteca/imagen/gestion-humana/cert.pdf'] as $ruta) {
            $respuesta = $this->call('GET', $ruta, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $this->assertSame(401, $respuesta->getStatusCode(), $ruta);
            $this->assertStringNotContainsString('CONTENIDO', (string) $respuesta->getContent(), $ruta);
        }
        $this->noSeConsultoCloudinary();
    }

    // ── 2. Con permiso vigente ──────────────────────────────────

    public function test_el_personal_autorizado_ve_el_documento_sin_cache_ni_credenciales(): void
    {
        $jwt = $this->jwt(1);
        $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");

        $respuesta = $this->como($jwt)->get($enlace)->assertOk();

        $this->assertSame('CONTENIDO', $respuesta->streamedContent());
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $respuesta->headers->get('Pragma'));
        $this->assertStringNotContainsString('cloudinary', strtolower(json_encode($respuesta->headers->all())));
        // El enlace no lleva la firma ni el public_id a la vista.
        $this->assertStringNotContainsString('s--', $enlace);
        $this->assertStringNotContainsString('Admisiones', $enlace);
    }

    public function test_el_acudiente_ve_el_documento_de_su_inscripcion(): void
    {
        $jwt = $this->jwt(3, 'admissions', null);
        $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}", 'admissions');

        $this->assertSame('CONTENIDO', $this->como($jwt, 'admissions')->get($enlace)->assertOk()->streamedContent());
    }

    // ── 3. Sin permiso / registro ajeno ─────────────────────────

    public function test_el_personal_sin_la_opcion_no_ve_documentos_de_admisiones(): void
    {
        $jwt = $this->jwt(2);
        $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");

        $this->como($jwt)->get($enlace)->assertNotFound();
        $this->noSeConsultoCloudinary();
    }

    public function test_el_acudiente_no_ve_el_documento_de_otra_familia(): void
    {
        $jwt = $this->jwt(4, 'admissions', null);
        $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}", 'admissions');

        $this->como($jwt, 'admissions')->get($enlace)->assertNotFound();
        $this->noSeConsultoCloudinary();
    }

    // ── 4. Tokens: otra sesión, otro colegio, viejos, revocación ─

    public function test_el_enlace_no_sirve_en_otra_sesion_ni_para_otro_usuario(): void
    {
        $enlace = $this->enlace($this->jwt(1, 'general', 'sid-a'), "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");

        $this->como($this->jwt(1, 'general', 'sid-b'))->get($enlace)->assertNotFound(); // mismo usuario, otra sesión
        DB::table('cron_permisos')->insert(['id_perfil' => 11, 'id_opcion' => 22, 'activo' => 1]);
        $this->como($this->jwt(2, 'general', 'sid-a'))->get($enlace)->assertNotFound(); // otro usuario con permiso
        $this->noSeConsultoCloudinary();
    }

    public function test_la_cookie_del_acudiente_no_canjea_un_enlace_del_personal(): void
    {
        $enlace = $this->enlace($this->jwt(1), "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");

        // El enlace es del sistema general: con solo la cookie de admisiones no hay sesión.
        $this->como($this->jwt(3, 'admissions', null), 'admissions')->getJson($enlace)->assertUnauthorized();
        $this->noSeConsultoCloudinary();
    }

    public function test_un_enlace_de_otro_colegio_o_viejo_no_abre(): void
    {
        $jwt = $this->jwt(1);
        $sid = 'sid-a';
        $exp = now()->addHour()->timestamp;
        $cifrar = fn (string $texto) => '/api/privado/' . rtrim(strtr(Crypt::encryptString($texto), '+/', '-_'), '=') . '/c.pdf';

        $this->como($jwt)->get($cifrar("image|otro_colegio|{$exp}|1|general|{$sid}|{$this->docAdmision}"))->assertNotFound();
        $this->como($jwt)->get($cifrar("image|pruebas|" . now()->subMinute()->timestamp . "|1|general|{$sid}|{$this->docAdmision}"))->assertNotFound();
        // Formatos viejos: ni se leen, así que no eligen sesión (401). Tampoco entregan nada.
        $this->assertContains($this->como($jwt)->get($cifrar("image|pruebas|{$exp}|{$this->docAdmision}"))->getStatusCode(), [401, 404]); // ronda 1
        $this->assertContains($this->como($jwt)->get($cifrar("image|{$this->docAdmision}"))->getStatusCode(), [401, 404]); // original
        $this->noSeConsultoCloudinary();
    }

    public function test_al_perder_el_permiso_el_enlace_deja_de_abrir(): void
    {
        $jwt = $this->jwt(1);
        $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");
        $this->como($jwt)->get($enlace)->assertOk();

        DB::table('cron_permisos')->where('id_perfil', 10)->update(['activo' => 0]);

        $this->como($jwt)->get($enlace)->assertNotFound();
    }

    public function test_al_cerrar_sesion_o_revocarla_el_enlace_deja_de_abrir(): void
    {
        $jwt = $this->jwt(1);
        $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");

        // Sesión cerrada desde administración o por máximo de dispositivos (SesionesActivasService).
        Cache::put('sesiones_activas:pruebas:1', ['cerradas' => ['sid-a' => now()->timestamp]]);
        $this->como($jwt)->getJson($enlace)->assertUnauthorized();
        Cache::forget('sesiones_activas:pruebas:1');

        // Logout: el JWT queda en la lista negra.
        $jwt2 = $this->jwt(1, 'general', 'sid-c');
        $enlace2 = $this->enlace($jwt2, "https://res.cloudinary.com/nube/image/upload/{$this->docAdmision}");
        JWTAuth::setToken($jwt2)->invalidate();
        $this->como($jwt2)->getJson($enlace2)->assertUnauthorized();
        $this->noSeConsultoCloudinary();
    }

    // ── 5. URLs arbitrarias (campos libres, parámetros) ─────────

    public function test_una_url_ajena_en_un_campo_libre_no_da_acceso(): void
    {
        $jwt = $this->jwt(1);

        // Documento de otro colegio y de otro módulo sin registro en este: el enlace se emite
        // (el middleware no sabe de dónde salió el texto), pero al canjearlo no hay registro.
        foreach (['otro/Admisiones/documentos/1/cedula_abc.pdf', 'pruebas/gestion-humana/cursos-altura/no-existe.pdf', 'royal-school/firma.png'] as $archivo) {
            $enlace = $this->enlace($jwt, "https://res.cloudinary.com/nube/image/upload/{$archivo}");
            $this->como($jwt)->get($enlace)->assertNotFound();
        }

        // Una foto de otro colegio ni siquiera se firma: sale tal cual (Cloudinary da 401).
        $foto = 'https://res.cloudinary.com/nube/image/upload/otro/carnets/x.jpg';
        $this->assertSame($foto, $this->como($jwt)->getJson('/api/compartido/prueba-eco?t=' . rawurlencode($foto))->json('texto'));
        $this->noSeConsultoCloudinary();
    }

    public function test_visualizar_documento_no_acepta_un_public_id_ajeno(): void
    {
        $acudiente = $this->jwt(3, 'admissions', null);
        $base = '/api/admisiones/visualizarDocumento?format=pdf&public_id=';

        // Otro colegio / otro módulo: no hay registro en este colegio.
        $this->como($acudiente, 'admissions')->getJson($base . rawurlencode('otro/Admisiones/documentos/1/cedula_abc'))->assertNotFound();
        $this->como($acudiente, 'admissions')->getJson($base . rawurlencode('pruebas/gestion-humana/cursos-altura/cert'))->assertNotFound();
        // Otra familia: lo frena InscripcionDelAcudiente.
        $this->como($acudiente, 'admissions')->getJson($base . rawurlencode('pruebas/Admisiones/documentos/2/cedula_xyz'))->assertForbidden();

        // El suyo: la URL sale del registro y llega como enlace de /api/privado.
        $url = $this->como($acudiente, 'admissions')->getJson($base . rawurlencode('pruebas/Admisiones/documentos/1/cedula_abc'))->assertOk()->json('data.url');
        $this->assertStringStartsWith(url('/api/privado/'), $url);
        $this->noSeConsultoCloudinary();
    }

    // ── 6. Historia clínica ─────────────────────────────────────

    public function test_historia_clinica_pide_opcion_de_admisiones_al_personal(): void
    {
        $sinOpcion = $this->jwt(2);
        $conOpcion = $this->jwt(1);
        $base = '/api/compartido/historia-clinica/remision';

        $this->como($sinOpcion)->getJson("{$base}?id_inscripcion=1")->assertForbidden();
        $this->como($sinOpcion)->postJson($base, ['id_inscripcion' => 1])->assertForbidden();
        $this->como($sinOpcion)->putJson($base, ['id' => 1, 'id_inscripcion' => 1])->assertForbidden();
        $this->como($sinOpcion)->deleteJson($base, ['id' => 1])->assertForbidden();
        $this->assertSame(2, DB::table('hce_remisiones')->count(), 'no se borró nada');

        $this->assertNotSame(403, $this->como($conOpcion)->getJson("{$base}?id_inscripcion=1")->getStatusCode());
    }

    public function test_historia_clinica_el_acudiente_no_cambia_de_inscripcion(): void
    {
        $acudiente = $this->jwt(3, 'admissions', null);

        $this->como($acudiente, 'admissions')->getJson('/api/compartido/historia-clinica/remision?id_inscripcion=2')->assertForbidden();
        $this->como($acudiente, 'admissions')->deleteJson('/api/compartido/historia-clinica/remision', ['id' => 2])->assertForbidden();
        $this->assertNotSame(403, $this->como($acudiente, 'admissions')->getJson('/api/compartido/historia-clinica/remision?id_inscripcion=1')->getStatusCode());
    }

    // ── 7. Documentos varios ────────────────────────────────────

    public function test_documentos_varios_solo_del_usuario_de_la_sesion(): void
    {
        $yo = $this->jwt(1);

        $lista = $this->como($yo)->getJson('/api/documentos-varios?id_usuario=2')->json('data');
        $this->assertSame(['documentos-varios/mio.pdf'], array_column($lista, 'nombre_doc'));

        $this->como($yo)->deleteJson('/api/documentos-varios', ['id' => 2])->assertNotFound();
        $this->como($yo)->deleteJson('/api/documentos-varios/usuario?id_usuario=2')->assertOk();

        $this->assertSame([2], DB::table('documentos_varios')->pluck('id_user')->all(), 'el ajeno sigue; el propio se borró');
    }

    // ── 8. Rutas alternativas ───────────────────────────────────

    public function test_las_rutas_por_ruta_aplican_la_misma_regla(): void
    {
        $sinPermiso = $this->jwt(1); // tiene 22, no 143 (cursos de altura) ni es el dueño
        $rutas = [
            '/api/public/gestion-humana/cursos-altura/cert.pdf',
            '/api/documentos?directorio=gestion-humana/cursos-altura&nombre_documento=cert.pdf',
            '/api/noticias/imagen/gestion-humana/cursos-altura/cert.pdf',
            '/api/biblioteca/imagen/gestion-humana/cursos-altura/cert.pdf',
            '/api/public/Admisiones/documentos/1/cedula_abc.pdf', // por ruta, nunca (solo enlace)
        ];

        foreach ($rutas as $ruta) {
            $this->assertSame(404, $this->como($sinPermiso)->getJson($ruta)->getStatusCode(), $ruta);
        }
        $this->noSeConsultoCloudinary();

        // El dueño del certificado sí, por /api/public (sin caché).
        $respuesta = $this->como($this->jwt(2))->get('/api/public/gestion-humana/cursos-altura/cert.pdf')->assertOk();
        $this->assertSame('CONTENIDO', $respuesta->streamedContent());
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
    }

    public function test_fotos_de_carnet_personal_acudiente_del_portal_y_ajenos(): void
    {
        // Personal: sí (redirige a la firmada sin guardar el 302).
        $this->como($this->jwt(2))->get('/api/public/carnets/ajeno.jpg?w=128')->assertRedirect()->assertHeader('Cache-Control', 'no-store, private');
        // Acudiente del portal: la de su hijo sí, la de otro estudiante no.
        $this->como($this->jwt(5))->get('/api/public/carnets/hijo.jpg?w=128')->assertRedirect();
        $this->como($this->jwt(5))->get('/api/public/carnets/ajeno.jpg?w=128')->assertNotFound();
        // Foto que no es de nadie: no.
        $this->como($this->jwt(2))->get('/api/public/carnets/huerfana.jpg')->assertNotFound();
    }

    /** Fotos del curso: por Laravel (nunca la URL firmada), con su regla en cada petición. */
    public function test_fotos_del_curso_pasan_por_laravel_con_su_regla(): void
    {
        // Sin carga académica en estas tablas: ningún docente lo es por carga.
        $this->mock(\App\Services\FotosCurso\FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));
        $ruta = '/api/public/fotos-curso/clase.jpg?w=256';

        // El acudiente del portal con un hijo en el curso: la miniatura, sin redirigir al CDN.
        $respuesta = $this->como($this->jwt(5))->get($ruta)->assertOk();
        $this->assertSame('CONTENIDO', $respuesta->streamedContent());
        $this->assertSame('max-age=300, private', $respuesta->headers->get('Cache-Control'));
        $this->assertNull($respuesta->headers->get('Location'));
        Http::assertSent(fn ($peticion) => str_contains($peticion->url(), '/image/authenticated/s--')
            && str_contains($peticion->url(), '/w_256,c_limit,f_auto,q_auto/pruebas/fotos-curso/clase.jpg'));

        // El autor también; la vista grande (1600) es un ancho permitido.
        $this->como($this->jwt(2))->get('/api/public/fotos-curso/clase.jpg?w=1600')->assertOk();

        // Sin relación con el curso: personal sin la opción 174 ni carga, y un acudiente sin hijos ahí.
        Http::fake(fn () => Http::response('CONTENIDO', 200));
        $this->como($this->jwt(1))->get($ruta)->assertNotFound();
        DB::table('estudiantes_padres')->insert(['id_acudiente' => 5, 'id_estudiante' => 7, 'activo' => 0]);
        DB::table('usuarios')->insert(['id_user' => 8, 'perfil' => 30]);
        $this->como($this->jwt(8))->get($ruta)->assertNotFound();
        $this->noSeConsultoCloudinary();

        // Al perder la relación (el hijo cambia de curso), deja de verse.
        DB::table('usuarios')->where('id_user', 6)->update(['id_curso' => 2]);
        $this->como($this->jwt(5))->get($ruta)->assertNotFound();
    }

    /** Solo 256, 512 y 1600; y la ruta no se puede torcer hacia otra foto u otro recurso. */
    public function test_fotos_del_curso_tamanos_y_rutas_manipuladas(): void
    {
        $this->mock(\App\Services\FotosCurso\FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));
        $padre = $this->jwt(5); // con permiso sobre fotos-curso/clase.jpg

        // Tamaños fuera de la lista (o sin `w`): antes salía el original completo por PHP.
        foreach (['', '?w=', '?w=64', '?w=128', '?w=999', '?w=-1', '?w=256.5x'] as $q) {
            $this->assertSame(404, $this->como($padre)->get("/api/public/fotos-curso/clase.jpg{$q}")->getStatusCode(), $q ?: 'sin w');
        }

        // Ruta manipulada: otra extensión, doble barra, traversal, mayúsculas, otra carpeta.
        foreach ([
            '/api/public/fotos-curso/clase.png?w=256',
            '/api/public/fotos-curso/../carnets/hijo.jpg?w=256',
            '/api/public/fotos-curso/clase.jpg/..%2F..%2Fcarnets%2Fajeno.jpg?w=256',
        ] as $ruta) {
            $respuesta = $this->como($padre)->get($ruta);
            $this->assertContains($respuesta->getStatusCode(), [404], $ruta);
        }
        // La doble barra se normaliza a la misma foto: la ve quien ya podía, no quien no.
        $this->como($this->jwt(1))->get('/api/public/fotos-curso//clase.jpg?w=256')->assertNotFound();

        // Otra capitalización o una subcarpeta es otro public_id fuera de lo privado: se redirige a
        // su URL pública sin firma, que no existe en Cloudinary. Nada se firma ni se transmite.
        foreach (['/api/public/Fotos-Curso/clase.jpg?w=256', '/api/public/fotos-curso/sub/clase.jpg?w=256'] as $ruta) {
            $respuesta = $this->como($padre)->get($ruta);
            $this->assertStringNotContainsString('s--', (string) $respuesta->headers->get('Location'), $ruta);
            $this->assertStringNotContainsString('CONTENIDO', (string) $respuesta->getContent(), $ruta);
        }
        $this->noSeConsultoCloudinary();
    }

    /** Cabeceras: 5 minutos solo en el navegador de esa sesión (Vary: Cookie); los errores, sin caché. */
    public function test_fotos_del_curso_cabeceras_de_cache(): void
    {
        $this->mock(\App\Services\FotosCurso\FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));

        $ok = $this->como($this->jwt(5))->get('/api/public/fotos-curso/clase.jpg?w=512')->assertOk();
        $this->assertSame('max-age=300, private', $ok->headers->get('Cache-Control'));
        $this->assertStringContainsString('Cookie', (string) $ok->headers->get('Vary'));
        $this->assertNull($ok->headers->get('Location'));

        $negado = $this->como($this->jwt(1))->get('/api/public/fotos-curso/clase.jpg?w=512')->assertNotFound();
        $this->assertStringNotContainsString('max-age', (string) $negado->headers->get('Cache-Control'));
    }

    /** El moderador (174) ve todas; al quitarle la opción, deja de ver las que no son suyas. */
    public function test_fotos_del_curso_moderador_y_revocacion(): void
    {
        $this->mock(\App\Services\FotosCurso\FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));
        DB::table('cron_permisos')->insert(['id_perfil' => 10, 'id_opcion' => 174, 'activo' => 1]);
        $moderador = $this->jwt(1);

        $this->como($moderador)->get('/api/public/fotos-curso/clase.jpg?w=256')->assertOk();

        DB::table('cron_permisos')->where('id_opcion', 174)->update(['activo' => 0]);
        $this->como($moderador)->get('/api/public/fotos-curso/clase.jpg?w=256')->assertNotFound();
    }

    /** El JSON de fotos del curso ya no trae URLs firmadas. */
    public function test_el_json_de_fotos_del_curso_no_trae_urls_firmadas(): void
    {
        $vista = (new \ReflectionMethod(\App\Services\FotosCurso\FotosCursoService::class, 'paraVista'))
            ->invoke(app(\App\Services\FotosCurso\FotosCursoService::class), \App\Models\FotosCurso\PublicacionFotosCurso::with(['fotos', 'cursos'])->findOrFail(1));

        $this->assertSame([['id' => 1, 'ruta' => 'fotos-curso/clase.jpg']], $vista['fotos']->toArray());
        $this->assertStringNotContainsString('cloudinary', json_encode($vista));
    }

    // ── 9. Modo registrar ───────────────────────────────────────

    public function test_en_modo_registrar_deja_pasar_y_lo_anota(): void
    {
        config(['cloudinary.autorizacion_documentos' => 'registrar']);
        \Illuminate\Support\Facades\Log::spy();

        $this->como($this->jwt(1))->get('/api/public/gestion-humana/cursos-altura/cert.pdf')->assertOk();

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje) => $mensaje === 'Documento privado denegado')->once();
    }
}
