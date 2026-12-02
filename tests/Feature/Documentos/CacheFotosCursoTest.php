<?php

namespace Tests\Feature\Documentos;

use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use App\Services\FileStorageService;
use App\Services\FotosCurso\CacheFotosCurso;
use App\Services\FotosCurso\FotosCursoService;
use Cloudinary\Cloudinary;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Tests\TestCase;

/**
 * Caché del servidor de miniaturas de fotos del curso (CacheFotosCurso) y ETag/304, contra los
 * endpoints reales, con SQLite en memoria, Cloudinary simulado y una carpeta temporal propia.
 * La foto: fotos-curso/clase.jpg (public_id pruebas/fotos-curso/clase), publicación del docente 2
 * en el curso 1, donde está el hijo (6) del acudiente 5.
 */
class CacheFotosCursoTest extends TestCase
{
    use ColegioDePrueba;

    private const PUBLIC_ID = 'pruebas/fotos-curso/clase';

    private const BYTES = [
        'image/avif' => "\0\0\0\x1CftypavifFOTO",
        'image/webp' => 'RIFF0000WEBPFOTO',
        'image/jpeg' => "\xFF\xD8\xFFFOTO",
    ];

    /** Respuesta que dará el Cloudinary simulado (null = como f_auto, según el Accept). */
    private ?\Closure $respuesta = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cloudinary.cloud_name' => 'nube', 'cloudinary.api_secret' => 's']);
        $this->prepararColegio();
        $adapter = new CloudinaryUploadsAdapter(new Cloudinary('cloudinary://k:s@nube'), 'pruebas');
        Storage::set('prueba', new FilesystemAdapter(new Filesystem($adapter), $adapter));
        $this->mock(FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));

        Http::fake(function ($peticion) {
            if ($this->respuesta) {
                return ($this->respuesta)($peticion);
            }
            $accept = $peticion->header('Accept')[0] ?? '';
            $tipo = str_starts_with($accept, 'image/avif') ? 'image/avif' : (str_starts_with($accept, 'image/webp') ? 'image/webp' : 'image/jpeg');

            return Http::response(self::BYTES[$tipo], 200, ['Content-Type' => $tipo]);
        });
    }

    private function foto(string $jwt, int $w = 256, array $cabeceras = [])
    {
        return $this->como($jwt)->withHeaders($cabeceras)->get("/api/public/fotos-curso/clase.jpg?w={$w}");
    }

    private function guardadas(): array
    {
        $raiz = CacheFotosCurso::raiz();

        return is_dir($raiz) ? array_map(fn ($f) => $f->getFilename(), File::allFiles($raiz)) : [];
    }

    // 1, 2 y 6. Primera vez de Cloudinary y se guarda; después, de la caché.
    public function test_primera_de_cloudinary_y_despues_de_la_caché(): void
    {
        $padre = $this->jwt(5);

        $primera = $this->foto($padre)->assertOk();
        Http::assertSentCount(1);
        $this->assertSame(self::BYTES['image/jpeg'], $primera->getContent());
        $this->assertCount(1, $this->guardadas());
        $this->assertStringEndsWith('.jpg', $this->guardadas()[0]);

        $segunda = $this->foto($padre)->assertOk();
        Http::assertSentCount(1); // no volvió a Cloudinary
        $this->assertSame(self::BYTES['image/jpeg'], $segunda->getContent());
        $this->assertSame('image/jpeg', $segunda->headers->get('Content-Type'));
        $this->assertSame('max-age=300, private', $segunda->headers->get('Cache-Control'));
        $this->assertStringContainsString('Cookie, Accept', (string) $segunda->headers->get('Vary'));
        $this->assertSame($primera->headers->get('ETag'), $segunda->headers->get('ETag'));
        $this->assertNull($segunda->headers->get('Location'));

        // Otro usuario autorizado (el autor) también la recibe de la caché.
        $this->foto($this->jwt(2))->assertOk();
        Http::assertSentCount(1);
    }

    // 4. Separada por tamaño y por formato negociado.
    public function test_separada_por_tamaño_y_formato(): void
    {
        $padre = $this->jwt(5);
        $this->foto($padre, 256);
        $this->foto($padre, 512);
        $this->foto($padre, 256, ['Accept' => 'image/avif,image/webp']);
        $this->foto($padre, 256, ['Accept' => 'image/webp']);
        Http::assertSentCount(4);

        $archivos = $this->guardadas();
        $formatos = array_map(fn ($f) => pathinfo($f, PATHINFO_EXTENSION), $archivos);
        sort($formatos);
        $this->assertSame(['avif', 'jpg', 'jpg', 'webp'], $formatos); // jpg: 256 y 512
        $this->assertCount(4, array_unique($archivos));

        // 1600 nunca se guarda.
        $this->foto($padre, 1600);
        $this->assertCount(4, $this->guardadas());
    }

    // 3. Separada por colegio: la misma foto en otro colegio es otra entrada.
    public function test_separada_por_colegio(): void
    {
        $esta = CacheFotosCurso::base(self::PUBLIC_ID, 256, 'image/*;q=0.8');
        $etag = CacheFotosCurso::etag(self::PUBLIC_ID, 256, 'image/jpeg');
        $this->foto($this->jwt(5))->assertOk();

        config(['database.default' => 'otro_colegio']);
        $this->assertNotSame($esta, CacheFotosCurso::base(self::PUBLIC_ID, 256, 'image/*;q=0.8'));
        $this->assertNotSame($etag, CacheFotosCurso::etag(self::PUBLIC_ID, 256, 'image/jpeg'));

        // Desde el otro colegio la guardada no se lee: se vuelve a bajar.
        $bajadas = 0;
        app(CacheFotosCurso::class)->obtener(self::PUBLIC_ID, 256, 'image/*;q=0.8', function () use (&$bajadas) {
            $bajadas++;

            return [self::BYTES['image/jpeg'], 'image/jpeg'];
        });
        $this->assertSame(1, $bajadas);
        config(['database.default' => 'pruebas']);
    }

    // 7 y 8. La caché no autoriza: sin permiso, o al perder el vínculo, 404 aunque esté guardada.
    public function test_sin_permiso_no_sale_de_la_caché(): void
    {
        $this->foto($this->jwt(5))->assertOk();
        $this->assertCount(1, $this->guardadas());

        $ajeno = $this->foto($this->jwt(1))->assertNotFound();
        $this->assertStringNotContainsString('FOTO', (string) $ajeno->getContent());

        DB::table('estudiantes_padres')->where('id_acudiente', 5)->update(['activo' => 0]);
        $this->assertStringNotContainsString('FOTO', (string) $this->foto($this->jwt(5))->assertNotFound()->getContent());
        Http::assertSentCount(1);
    }

    // 9. 304 tras autorizar, sin cuerpo; mismas cabeceras. 256/512: sin Cloudinary (formato del
    // archivo guardado). 1600: le pregunta el formato a Cloudinary, pero no manda el cuerpo.
    public function test_304_con_el_etag_vigente(): void
    {
        $padre = $this->jwt(5);
        foreach ([256 => 0, 1600 => 1] as $w => $pedidosPor304) {
            $etag = $this->foto($padre, $w)->assertOk()->headers->get('ETag');
            $this->assertMatchesRegularExpression('#^W/"fc-[0-9a-f]{32}"$#', $etag, 'ETag débil');
            $condiciones = [$etag, substr($etag, 2), "\"otro\", {$etag}", '*']; // débil, fuerte, lista, *

            foreach ($condiciones as $condicion) {
                $enviadas = count(Http::recorded());
                $r = $this->foto($padre, $w, ['If-None-Match' => $condicion])->assertStatus(304);
                $this->assertSame('', $r->getContent());
                $this->assertSame($etag, $r->headers->get('ETag'));
                $this->assertSame('max-age=300, private', $r->headers->get('Cache-Control'));
                $this->assertStringContainsString('Cookie, Accept', (string) $r->headers->get('Vary'));
                $this->assertCount($enviadas + $pedidosPor304, Http::recorded(), "w={$w} «{$condicion}»: pedidos a Cloudinary por el 304");
            }

            // Otro Accept es otra representación: otro ETag, no 304.
            $this->foto($padre, $w, ['If-None-Match' => $etag, 'Accept' => 'image/webp'])->assertOk();
        }
    }

    // 7, 8 y 10. Sin permiso nunca 304, en ningún tamaño: primero se autoriza (y no se consulta
    // Cloudinary ni la caché).
    public function test_sin_permiso_no_hay_304(): void
    {
        $etags = [256 => $this->foto($this->jwt(5), 256)->assertOk()->headers->get('ETag'), 1600 => $this->foto($this->jwt(5), 1600)->assertOk()->headers->get('ETag')];
        $enviadas = count(Http::recorded());

        foreach ($etags as $w => $etag) {
            $this->foto($this->jwt(1), $w, ['If-None-Match' => $etag])->assertNotFound(); // personal sin relación
            $this->sinSesion();
            $this->withHeaders(['If-None-Match' => $etag])->getJson("/api/public/fotos-curso/clase.jpg?w={$w}")->assertUnauthorized(); // sin sesión
        }

        // Vínculo del acudiente revocado.
        DB::table('estudiantes_padres')->where('id_acudiente', 5)->update(['activo' => 0]);
        foreach ($etags as $w => $etag) {
            $this->foto($this->jwt(5), $w, ['If-None-Match' => $etag])->assertNotFound();
            $this->foto($this->jwt(5), $w, ['If-None-Match' => '*'])->assertNotFound();
        }

        // Vínculo de vuelta, pero el hijo cambia de curso.
        DB::table('estudiantes_padres')->where('id_acudiente', 5)->update(['activo' => 1]);
        DB::table('usuarios')->where('id_user', 6)->update(['id_curso' => 2]);
        foreach ($etags as $w => $etag) {
            $this->foto($this->jwt(5), $w, ['If-None-Match' => $etag])->assertNotFound();
        }

        $this->assertCount($enviadas, Http::recorded(), 'ningún rechazo consultó Cloudinary');
    }

    // 1, 2, 3 y 4. El ETag identifica la representación: recurso, ancho, formato real, versión
    // y colegio; débil.
    public function test_etag_identifica_la_representación(): void
    {
        $etag = fn (string $version, string $id, int $w, string $formato) => (new \ReflectionMethod(CacheFotosCurso::class, 'etagDe'))->invoke(null, $version, $id, $w, $formato);
        $base = CacheFotosCurso::etag(self::PUBLIC_ID, 256, 'image/jpeg');

        $this->assertStringStartsWith('W/"fc-', $base);
        $this->assertSame($base, CacheFotosCurso::etag(self::PUBLIC_ID, 256, 'image/jpeg'), 'mismo recurso, ancho y formato');
        $this->assertSame($base, $etag('v1', self::PUBLIC_ID, 256, 'image/jpeg'), 'la versión actual es v1');
        foreach (['image/webp', 'image/avif', 'image/png'] as $formato) {
            $this->assertNotSame($base, CacheFotosCurso::etag(self::PUBLIC_ID, 256, $formato), "formato {$formato}");
        }
        $this->assertNotSame($base, CacheFotosCurso::etag(self::PUBLIC_ID, 512, 'image/jpeg'), 'ancho');
        $this->assertNotSame($base, CacheFotosCurso::etag('pruebas/fotos-curso/otra', 256, 'image/jpeg'), 'recurso');
        $this->assertNotSame($base, $etag('v2', self::PUBLIC_ID, 256, 'image/jpeg'), 'versión');
        config(['database.default' => 'otro_colegio']);
        $this->assertNotSame($base, CacheFotosCurso::etag(self::PUBLIC_ID, 256, 'image/jpeg'), 'colegio');
        config(['database.default' => 'pruebas']);

        // De extremo a extremo: Accept distintos que terminan en el mismo formato dan el mismo ETag;
        // formatos distintos, ETag distinto.
        $jpeg1 = $this->foto($this->jwt(5), 256, ['Accept' => 'image/jpeg'])->headers->get('ETag');
        $jpeg2 = $this->foto($this->jwt(5), 256, ['Accept' => 'image/png,image/*'])->headers->get('ETag');
        $webp = $this->foto($this->jwt(5), 256, ['Accept' => 'image/webp'])->headers->get('ETag');
        $avif = $this->foto($this->jwt(5), 256, ['Accept' => 'image/avif'])->headers->get('ETag');
        $this->assertSame($jpeg1, $jpeg2);
        $this->assertCount(3, array_unique([$jpeg1, $webp, $avif]));
    }

    // M1 en 1600: si Cloudinary cambia el formato que entrega para el mismo Accept, el ETag cambia
    // (no hay 304 con el viejo) y lleva el formato que de verdad se entregó.
    public function test_1600_etag_sigue_al_formato_real(): void
    {
        $padre = $this->jwt(5);
        $accept = ['Accept' => 'image/avif,image/webp'];
        $this->respuesta = fn () => Http::response(self::BYTES['image/webp'], 200, ['Content-Type' => 'image/webp']);
        $webp = $this->foto($padre, 1600, $accept)->assertOk();
        $this->assertSame(CacheFotosCurso::etag(self::PUBLIC_ID, 1600, 'image/webp'), $webp->headers->get('ETag'));

        // Cloudinary empieza a entregar AVIF (p. ej., se activa en la cuenta).
        $this->respuesta = fn () => Http::response(self::BYTES['image/avif'], 200, ['Content-Type' => 'image/avif; charset=binary']);
        $avif = $this->foto($padre, 1600, $accept + ['If-None-Match' => $webp->headers->get('ETag')])->assertOk();
        $this->assertSame('image/avif; charset=binary', $avif->headers->get('Content-Type'));
        $this->assertSame(CacheFotosCurso::etag(self::PUBLIC_ID, 1600, 'image/avif'), $avif->headers->get('ETag'));
        $this->assertSame(self::BYTES['image/avif'], $avif->streamedContent());

        // Y con el ETag nuevo, 304.
        $this->foto($padre, 1600, $accept + ['If-None-Match' => $avif->headers->get('ETag')])->assertStatus(304);
        $this->assertCount(0, $this->guardadas(), '1600 no se guarda en el servidor');
    }

    // 5 y 6. Accept equivalentes en otro orden: la misma variante (una descarga); con otras
    // preferencias (q), variantes distintas.
    public function test_variantes_por_accept(): void
    {
        $padre = $this->jwt(5);
        $chrome = 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8';
        $safari = 'image/webp,image/avif,image/jxl,image/heic,video/*;q=0.8,image/png,image/svg+xml,image/*;q=0.8,*/*;q=0.5';

        $c = $this->foto($padre, 256, ['Accept' => $chrome])->assertOk();
        $s = $this->foto($padre, 256, ['Accept' => $safari])->assertOk();
        Http::assertSentCount(1);
        $this->assertCount(1, $this->guardadas(), 'Chrome y Safari comparten la variante');
        $this->assertSame($c->headers->get('ETag'), $s->headers->get('ETag'));
        $this->foto($padre, 256, ['Accept' => 'image/avif;q=0.5, image/webp;q=0.9'])->assertOk();
        $this->foto($padre, 256, ['Accept' => 'image/webp;q=0.9,image/avif;q=0.50'])->assertOk(); // mismo, otro orden y otra escritura
        Http::assertSentCount(2);
        $this->assertCount(2, $this->guardadas());

        // Otras preferencias: otra variante, aunque los formatos sean los mismos.
        $this->foto($padre, 256, ['Accept' => 'image/avif;q=0.9, image/webp;q=0.5'])->assertOk();
        Http::assertSentCount(3);
        $this->assertCount(3, $this->guardadas());

        // Lo que llega a Cloudinary es siempre la forma canónica, con sus q.
        $enviados = array_map(fn ($par) => $par[0]->header('Accept')[0], Http::recorded()->all());
        $this->assertSame([
            'image/avif,image/webp,image/*;q=0.8',
            'image/webp;q=0.9,image/avif;q=0.5,image/*;q=0.8',
            'image/avif;q=0.9,image/webp;q=0.5,image/*;q=0.8',
        ], $enviados);
    }

    // 11. Al borrar la foto se borran sus miniaturas guardadas (y solo esas).
    public function test_borrar_la_foto_invalida_su_caché(): void
    {
        $padre = $this->jwt(5);
        $this->foto($padre, 256);
        $this->foto($padre, 512);
        $otra = CacheFotosCurso::base('pruebas/fotos-curso/otra', 256, 'image/*;q=0.8') . '.jpg';
        File::ensureDirectoryExists(dirname($otra));
        File::put($otra, self::BYTES['image/jpeg']);
        $this->assertCount(3, $this->guardadas());

        $archivos = \Mockery::mock(FileStorageService::class);
        $archivos->shouldReceive('eliminar')->with('fotos-curso/clase.jpg')->once();
        $servicio = new FotosCursoService($archivos, app(\App\Services\GestionAcademica\CargaAcademicaService::class), app(\App\Services\AnioEscolar\AnioEscolarServices::class));
        (new \ReflectionMethod($servicio, 'borrarArchivos'))->invoke($servicio, ['fotos-curso/clase.jpg']);

        $this->assertSame([basename($otra)], $this->guardadas(), 'solo quedan las de la otra foto');
    }

    // 12. Limpieza: borra lo viejo de la caché y nada fuera de ella.
    public function test_limpieza_de_archivos_viejos(): void
    {
        $this->foto($this->jwt(5), 256);
        $this->foto($this->jwt(5), 512);
        [$vieja, $nueva] = File::allFiles(CacheFotosCurso::raiz());
        touch($vieja->getPathname(), time() - 31 * 86400);
        $temporal = dirname($vieja->getPathname()) . '/abandonado.tmp';
        File::put($temporal, 'x');
        touch($temporal, time() - 2 * 3600);
        $ajeno = sys_get_temp_dir() . '/omnia-ajeno-' . bin2hex(random_bytes(4)) . '.jpg';
        File::put($ajeno, 'no es de la caché');
        touch($ajeno, time() - 365 * 86400);

        $this->artisan('fotos-curso:limpiar-cache', ['--dias' => 30])->expectsOutput('Archivos borrados: 2')->assertSuccessful();

        $this->assertFileDoesNotExist($vieja->getPathname());
        $this->assertFileDoesNotExist($temporal);
        $this->assertFileExists($nueva->getPathname());
        $this->assertFileExists($ajeno, 'fuera de la raíz no se toca');
        File::delete($ajeno);
        $this->artisan('fotos-curso:limpiar-cache', ['--dias' => 0])->assertFailed();
    }

    // 13. Respuestas inválidas o errores de Cloudinary: no se guarda nada.
    public function test_errores_de_cloudinary_no_se_guardan(): void
    {
        $casos = [
            [fn () => Http::response('', 500), 502],
            [fn () => Http::response('no existe', 404), 404],
            [fn () => Http::response('<html>error</html>', 200, ['Content-Type' => 'text/html']), 502],
            [fn () => Http::response(self::BYTES['image/jpeg'], 200, ['Content-Type' => 'image/webp']), 502], // tipo y bytes no coinciden
            [fn () => Http::response('', 200, ['Content-Type' => 'image/jpeg']), 502],
        ];

        foreach ($casos as $i => [$respuesta, $estado]) {
            $this->respuesta = $respuesta;
            $this->foto($this->jwt(5))->assertStatus($estado);
            $this->assertSame([], $this->guardadas(), "caso {$i}");
        }

        $this->respuesta = null; // Cloudinary vuelve: ahora sí se guarda
        $this->foto($this->jwt(5))->assertOk();
        $this->assertCount(1, $this->guardadas());

        // Un archivo dañado en la caché no se sirve: se borra y se vuelve a bajar.
        File::put(File::allFiles(CacheFotosCurso::raiz())[0]->getPathname(), 'dañado');
        $this->assertSame(self::BYTES['image/jpeg'], $this->foto($this->jwt(5))->assertOk()->getContent());
    }

    // 5. Concurrencia: con la misma miniatura bajándose en otra petición.
    public function test_otra_peticion_la_esta_bajando(): void
    {
        $base = CacheFotosCurso::base(self::PUBLIC_ID, 256, 'image/*;q=0.8');
        $bloqueo = Cache::lock('fotos-curso:' . basename(dirname($base)) . ':' . basename($base), 30);
        $this->assertTrue($bloqueo->get(), 'otra petición tiene el bloqueo');

        // Si la otra ya la guardó cuando se agota la espera, se usa la guardada: ninguna descarga.
        File::ensureDirectoryExists(dirname($base));
        File::put("{$base}.jpg", self::BYTES['image/jpeg']);
        $this->foto($this->jwt(5))->assertOk();
        Http::assertNothingSent();

        // Si todavía no está, no se queda colgada: la baja una vez y la sirve.
        File::delete("{$base}.jpg");
        $this->foto($this->jwt(5))->assertOk();
        Http::assertSentCount(1);
        $bloqueo->release();

        // Con el bloqueo libre, dos peticiones seguidas = una sola descarga.
        File::delete("{$base}.jpg");
        $this->foto($this->jwt(5))->assertOk();
        $this->foto($this->jwt(5))->assertOk();
        Http::assertSentCount(2);
    }

    // 14. Los archivos guardados no son públicos.
    public function test_la_caché_no_es_publica(): void
    {
        $porDefecto = storage_path('app/cache-fotos-curso');
        $this->assertSame($porDefecto, (require base_path('config/cloudinary.php'))['cache_fotos_curso']['ruta']);
        $this->assertStringStartsNotWith(storage_path('app/public'), $porDefecto);
        $this->assertStringStartsNotWith(public_path(), $porDefecto);

        // Sin sesión, aun con la miniatura guardada, no sale.
        $this->foto($this->jwt(5))->assertOk();
        $this->sinSesion();
        $this->getJson('/api/public/fotos-curso/clase.jpg?w=256')->assertUnauthorized();

        // Los nombres son hashes: ni la ruta ni el public_id aparecen.
        foreach (File::allFiles(CacheFotosCurso::raiz()) as $archivo) {
            $this->assertStringNotContainsString('clase', $archivo->getPathname());
            $this->assertStringNotContainsString('fotos-curso', substr($archivo->getPathname(), strlen(CacheFotosCurso::raiz())));
        }
    }
}
