<?php

namespace Tests\Feature\Documentos;

use App\Services\Cloudinary\ArchivosPrivados;
use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use Cloudinary\Cloudinary;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Autorización de archivos privados contra los endpoints reales (rutas, middlewares, JWT en
 * cookie), en el colegio de prueba (ColegioDePrueba: SQLite en memoria). Cloudinary simulado con
 * Http::fake; en los rechazos se comprueba además que no se le pidió nada. Contra Cloudinary
 * real: CloudinaryRealTest.
 */
class AutorizacionDocumentosTest extends TestCase
{
    use ColegioDePrueba;

    private const CARPETA = 'pruebas'; // carpeta del colegio de la conexión `pruebas`

    protected function setUp(): void
    {
        parent::setUp();

        config(['cloudinary.cloud_name' => 'nube', 'cloudinary.api_secret' => 's']);
        $this->prepararColegio();

        $adapter = new CloudinaryUploadsAdapter(new Cloudinary('cloudinary://k:s@nube'), self::CARPETA);
        Storage::set('prueba', new FilesystemAdapter(new Filesystem($adapter), $adapter));
        // Como f_auto: el formato según el Accept que le llega; sin Accept de imagen, un PDF.
        Http::fake(function ($peticion) {
            $accept = $peticion->header('Accept')[0] ?? '';
            $tipo = match (true) {
                str_starts_with($accept, 'image/avif') => 'image/avif',
                str_starts_with($accept, 'image/webp') => 'image/webp',
                str_contains($accept, 'image/*') => 'image/jpeg',
                default => 'application/pdf',
            };

            return Http::response(self::BYTES[$tipo], 200, ['Content-Type' => $tipo]);
        });
    }

    /** Lo que "devuelve Cloudinary": la firma real de cada formato seguida de CONTENIDO. */
    private const BYTES = [
        'image/avif' => "\0\0\0\x1CftypavifCONTENIDO",
        'image/webp' => 'RIFF0000WEBPCONTENIDO',
        'image/jpeg' => "\xFF\xD8\xFFCONTENIDO",
        'application/pdf' => 'CONTENIDO',
    ];

    /** El cuerpo, venga en streaming (1600, documentos) o entero (256/512, de la caché). */
    private function cuerpo($respuesta): string
    {
        return $respuesta->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $respuesta->streamedContent() : (string) $respuesta->getContent();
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
        $this->assertSame(self::BYTES['image/jpeg'], $this->cuerpo($respuesta));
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

    /**
     * Formato de la foto del curso: a Cloudinary le llega un Accept armado por el backend (AVIF,
     * WebP con q > 0 y el respaldo image/*), nunca el del cliente tal cual; el Content-Type es el
     * que devuelve Cloudinary. Los documentos no cambian.
     */
    public function test_fotos_del_curso_negocian_avif_y_webp(): void
    {
        $this->mock(\App\Services\FotosCurso\FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));
        $padre = $this->jwt(5);
        $casos = [
            'image/avif,image/webp,image/apng,image/*,*/*;q=0.8' => ['image/avif,image/webp,image/*;q=0.8', 'image/avif'], // Chrome
            'image/webp,*/*' => ['image/webp,image/*;q=0.8', 'image/webp'], // sin AVIF
            'image/jpeg' => ['image/*;q=0.8', 'image/jpeg'], // ni AVIF ni WebP
            '' => ['image/*;q=0.8', 'image/jpeg'],
            'image/webp;q=0.9, image/avif;q=0.5, */*;q=0.1' => ['image/webp;q=0.9,image/avif;q=0.5,image/*;q=0.8', 'image/webp'], // prioridades: se conservan los q
            'image/avif;q=0, image/webp' => ['image/webp,image/*;q=0.8', 'image/webp'], // q=0 excluye
            'image/avif, text/html, foo/bar;w_9999' => ['image/avif,image/*;q=0.8', 'image/avif'], // lo demás se descarta
        ];

        foreach ($casos as $delCliente => [$aCloudinary, $tipo]) {
            $antes = count(Http::recorded());
            $respuesta = $this->como($padre)->withHeader('Accept', $delCliente)->get('/api/public/fotos-curso/clase.jpg?w=1600')->assertOk(); // 1600: sin caché del servidor, cada pedido llega a Cloudinary

            [$peticion] = Http::recorded()[$antes];
            $this->assertSame([$aCloudinary], $peticion->header('Accept'), "Accept a Cloudinary para «{$delCliente}»");
            $this->assertStringContainsString('/w_1600,c_limit,f_auto,q_auto/', $peticion->url(), 'solo la transformación permitida');
            $this->assertSame($tipo, $respuesta->headers->get('Content-Type'), "Content-Type para «{$delCliente}»");
            $this->assertSame('max-age=300, private', $respuesta->headers->get('Cache-Control'));
            $this->assertStringContainsString('Cookie, Accept', (string) $respuesta->headers->get('Vary')); // CORS suma Origin
            $this->assertNull($respuesta->headers->get('Location'));
            $this->assertStringNotContainsString('cloudinary', strtolower(json_encode($respuesta->headers->all())));
        }

        // Sin permiso o con un tamaño no permitido: 404, sin consultar Cloudinary.
        $antes = count(Http::recorded());
        $this->como($this->jwt(1))->withHeader('Accept', 'image/avif')->get('/api/public/fotos-curso/clase.jpg?w=512')->assertNotFound();
        $this->como($padre)->withHeader('Accept', 'image/avif')->get('/api/public/fotos-curso/clase.jpg?w=300')->assertNotFound();
        $this->assertCount($antes, Http::recorded());

        // Un documento (PDF) no negocia formato: a Cloudinary no le llega el Accept de imagen.
        $antes = count(Http::recorded());
        $pdf = $this->como($this->jwt(2))->withHeader('Accept', 'image/avif,image/webp')->get('/api/public/gestion-humana/cursos-altura/cert.pdf')->assertOk();
        [$peticion] = Http::recorded()[$antes];
        $this->assertStringNotContainsString('image/', implode(',', $peticion->header('Accept')));
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('Accept', (string) $pdf->headers->get('Vary'));
    }

    /**
     * Documentos en la raíz del colegio (los de SAMI, sin carpeta: así está la mayoría). Caso de
     * producción del 2026-12-02: /api/public/519e…_experiencia.pdf daba 404 a su dueño porque la
     * raíz solo reconocía fotos y compras. Ahora se busca en cada tabla y decide la regla del módulo.
     */
    public function test_documentos_de_la_raiz_del_colegio(): void
    {
        $experiencia = '519e53237550a0228ee491e1f3efe3e4_experiencia.pdf';
        DB::table('experiencia_laboral')->insert(['id_user' => 2, 'certificado_trabajo' => $experiencia]);
        DB::table('documentos_varios')->insert(['id' => 3, 'id_user' => 2, 'tipo_doc' => 'cv', 'nombre_doc' => 'abc_vario.pdf']);
        DB::table('permiso')->insert(['id_user' => 2, 'evidencia_permiso' => 'beca_Salud.jpg']);
        DB::table('tramite')->insert(['id' => 1, 'id_user' => 2]);
        DB::table('tramite_documentos')->insert(['id_tramite' => 1, 'archivo' => 'tramite123.pdf']);

        $duenio = $this->jwt(2);
        $otro = $this->jwt(1); // personal con la opción 22, sin relación con esos documentos

        // El dueño: el caso reportado (con ?c=2&descargar=1, como lo pide el frontend) y los demás.
        $respuesta = $this->como($duenio)->get("/api/public/{$experiencia}?c=2&descargar=1")->assertOk();
        $this->assertSame('CONTENIDO', $respuesta->streamedContent());
        $this->assertStringStartsWith('attachment', $respuesta->headers->get('Content-Disposition'));
        $this->como($duenio)->get('/api/public/abc_vario.pdf')->assertOk();
        $this->como($duenio)->get('/api/public/tramite123.pdf')->assertOk();
        $this->como($duenio)->get('/api/public/beca_Salud.jpg')->assertRedirect(); // imagen de la raíz: firmada al CDN

        // Otro usuario, y un archivo de la raíz que no está en ninguna tabla: 404 sin Cloudinary.
        $antes = count(Http::recorded());
        foreach (["/api/public/{$experiencia}", '/api/public/abc_vario.pdf', '/api/public/tramite123.pdf', '/api/public/beca_Salud.jpg', '/api/public/no-esta-en-ninguna.pdf'] as $ruta) {
            $this->assertSame(404, $this->como($otro)->get($ruta)->getStatusCode(), $ruta);
        }
        $this->como($duenio)->get('/api/public/no-esta-en-ninguna.pdf')->assertNotFound();
        $this->assertCount($antes, Http::recorded());

        // Con la opción del módulo, el personal sí ve el trámite ajeno (TRAMITES_LISTADO = 77).
        DB::table('cron_opciones')->insert(['id' => 77, 'id_modulo' => 1]);
        DB::table('cron_permisos')->insert(['id_perfil' => 10, 'id_opcion' => 77, 'activo' => 1]);
        $this->como($this->jwt(1))->get('/api/public/tramite123.pdf')->assertOk();
    }

    /**
     * Portadas de libros de SAMI, en la raíz del colegio. Caso de producción del 2026-12-04: la
     * Biblioteca no mostraba sus imágenes porque la raíz no tenía regla para los libros.
     */
    public function test_portada_de_libro_en_la_raiz(): void
    {
        DB::table('biblioteca_libros')->insert(['foto' => '2ae8c4cdc75116034566b963f4faa101.jpg']);
        $ruta = '/api/public/2ae8c4cdc75116034566b963f4faa101.jpg?c=2';

        // Sin la opción Biblioteca (20), no.
        $this->assertSame(404, $this->como($this->jwt(1))->get($ruta)->getStatusCode());

        DB::table('cron_opciones')->insert(['id' => 20, 'id_modulo' => 1]);
        DB::table('cron_permisos')->insert(['id_perfil' => 10, 'id_opcion' => 20, 'activo' => 1]);
        $this->como($this->jwt(1))->get($ruta)->assertRedirect(); // imagen de la raíz: firmada al CDN
        // Con la opción, un archivo de la raíz que no es de ningún libro sigue negado.
        $this->assertSame(404, $this->como($this->jwt(1))->get('/api/public/no-es-de-un-libro.jpg')->getStatusCode());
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
