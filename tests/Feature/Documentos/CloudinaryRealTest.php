<?php

namespace Tests\Feature\Documentos;

use App\Services\AdminManagement\BasesDatosService;
use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use App\Services\FotosCurso\CacheFotosCurso;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Cloudinary;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use Tests\TestCase;

/**
 * Archivos privados contra el Cloudinary REAL de config/cloudinary.php (no Http::fake). Solo corre
 * con CLOUDINARY_PRUEBAS_REALES=1:
 *
 *   CLOUDINARY_PRUEBAS_REALES=1 php artisan test tests/Feature/Documentos/CloudinaryRealTest.php
 *
 * Sube archivos generados aquí (una imagen y dos PDF, nada real) a una carpeta propia
 * `omnia-pruebas-claude/<fecha>-<azar>` como `authenticated`, prueba los endpoints con el
 * colegio de prueba (ColegioDePrueba: SQLite en memoria) y al final los borra y confirma con la
 * Admin API que ya no existen. Gasta unas pocas transformaciones y llamadas de la cuenta.
 */
class CloudinaryRealTest extends TestCase
{
    use ColegioDePrueba;

    private string $carpeta;

    private CloudinaryUploadsAdapter $adapter;

    /** @var string[] rutas subidas, para borrarlas al final pase lo que pase */
    private array $subidas = [];

    /** @var string[] URLs que el backend pidió por Http (Cloudinary) */
    private array $peticiones = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('CLOUDINARY_PRUEBAS_REALES') || ! config('cloudinary.api_secret') || ! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('Solo con CLOUDINARY_PRUEBAS_REALES=1, credenciales de Cloudinary y GD.');
        }

        $this->prepararColegio();
        $this->carpeta = 'omnia-pruebas-claude/' . now()->format('Ymd-His') . '-' . Str::lower(Str::random(6));
        // La carpeta del colegio de la conexión `pruebas` es la de esta corrida (no `royal`).
        (new \ReflectionProperty(BasesDatosService::class, 'carpetas'))->setValue(null, ['pruebas' => $this->carpeta]);

        $this->adapter = new CloudinaryUploadsAdapter(new Cloudinary([
            'cloud' => ['cloud_name' => config('cloudinary.cloud_name'), 'api_key' => config('cloudinary.api_key'), 'api_secret' => config('cloudinary.api_secret')],
            'url' => ['secure' => true],
        ]), $this->carpeta);
        Storage::set('prueba', new FilesystemAdapter(new Filesystem($this->adapter), $this->adapter));

        // Sin carga académica en el colegio de prueba: ningún docente lo es por carga.
        $this->mock(\App\Services\FotosCurso\FotosCursoService::class, fn ($m) => $m->shouldReceive('esDocenteDelCurso')->andReturn(false));
        Event::listen(RequestSending::class, fn (RequestSending $e) => $this->peticiones[] = $e->request->url());
    }

    protected function tearDown(): void
    {
        foreach ($this->subidas as $ruta) {
            Storage::disk('prueba')->delete($ruta);
        }
        (new \ReflectionProperty(BasesDatosService::class, 'carpetas'))->setValue(null, []);

        parent::tearDown();
    }

    private function subir(string $ruta, string $bytes): void
    {
        Storage::disk('prueba')->put($ruta, $bytes);
        $this->subidas[] = $ruta;
    }

    private function jpeg(int $ancho, int $alto): string
    {
        // Con textura, como una foto: con un color plano todos los formatos pesan casi nada.
        $imagen = imagecreatetruecolor($ancho, $alto);
        mt_srand(42);
        for ($i = 0; $i < 3000; $i++) {
            $color = imagecolorallocatealpha($imagen, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(20, 90));
            imagefilledellipse($imagen, mt_rand(0, $ancho), mt_rand(0, $alto), mt_rand(10, 160), mt_rand(10, 160), $color);
        }
        imagestring($imagen, 5, 20, 20, 'OMNIA prueba ' . now()->toDateTimeString(), imagecolorallocate($imagen, 255, 255, 255));
        ob_start();
        imagejpeg($imagen, null, 85);

        return (string) ob_get_clean();
    }

    /** PDF mínimo válido de una página. */
    private function pdf(string $texto): string
    {
        $contenido = "BT /F1 18 Tf 50 750 Td ({$texto}) Tj ET";
        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length ' . strlen($contenido) . " >>\nstream\n{$contenido}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $i => $objeto) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$objeto}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objetos) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    /** El cuerpo, venga en streaming (1600, documentos) o entero (256/512, de la caché del servidor). */
    private function cuerpo($respuesta): string
    {
        return $respuesta->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $respuesta->streamedContent() : (string) $respuesta->getContent();
    }

    /** Lo que el backend pidió a Cloudinary durante `$accion`. */
    private function pedidasDurante(callable $accion): array
    {
        $antes = count($this->peticiones);
        $accion();

        return array_slice($this->peticiones, $antes);
    }

    public function test_contra_cloudinary_real(): void
    {
        $nube = config('cloudinary.cloud_name');
        $uuid = (string) Str::uuid();
        $foto = "fotos-curso/{$uuid}.jpg";
        $certificado = "gestion-humana/cursos-altura/{$uuid}.pdf";
        $acta = 'Admisiones/documentos/1/acta_' . Str::lower(Str::random(8)) . '.pdf';

        $this->subir($foto, $this->jpeg(1200, 800));
        $this->subir($certificado, $this->pdf('Certificado de prueba OMNIA'));
        $this->subir($acta, $this->pdf('Acta de prueba OMNIA'));

        DB::table('fotos_curso_fotos')->insert(['id_publicacion' => 1, 'ruta' => $foto]);
        DB::table('cursos_altura')->insert(['id_user' => 2, 'ruta_certificado' => $certificado]);
        DB::table('admisiones_documentos')->insert(['id' => 3, 'id_inscripcion' => 1, 'url_archivo' => "https://res.cloudinary.com/{$nube}/image/authenticated/{$this->carpeta}/{$acta}", 'public_id' => "{$this->carpeta}/" . substr($acta, 0, -4), 'formato' => 'pdf']);

        // 1. Se subieron como `authenticated`: sin firma, Cloudinary no los entrega.
        $idFoto = "{$this->carpeta}/fotos-curso/{$uuid}";
        $this->assertNotSame(200, Http::get("https://res.cloudinary.com/{$nube}/image/upload/{$idFoto}.jpg")->status(), 'pública');
        $this->assertNotSame(200, Http::get("https://res.cloudinary.com/{$nube}/image/authenticated/{$idFoto}.jpg")->status(), 'authenticated sin firma');
        $this->assertSame(200, Http::get($this->adapter->recurso($foto)[2])->status(), 'firmada (la que usa el backend)');

        // 2. Foto del curso: el acudiente con un hijo en el curso, por Laravel, en los tres tamaños.
        $padre = $this->jwt(5);
        foreach ([256 => 256, 512 => 512, 1600 => 1200] as $w => $anchoEsperado) {
            $inicio = microtime(true);
            $respuesta = $this->como($padre)->get("/api/public/{$foto}?w={$w}")->assertOk();
            $bytes = $this->cuerpo($respuesta);
            $ms = (microtime(true) - $inicio) * 1000;
            $medidas = getimagesizefromstring($bytes);

            $this->assertNotFalse($medidas, "w={$w}: no es una imagen");
            $this->assertSame($anchoEsperado, $medidas[0], "w={$w}: ancho");
            $this->assertStringStartsWith('image/', (string) $respuesta->headers->get('Content-Type'));
            $this->assertSame('max-age=300, private', $respuesta->headers->get('Cache-Control'));
            $this->assertStringContainsString('Cookie', (string) $respuesta->headers->get('Vary'));
            $this->assertNull($respuesta->headers->get('Location'), 'no redirige al CDN');
            // Segunda vez: la miniatura ya existe en Cloudinary (el caso normal del portal).
            $inicio = microtime(true);
            $this->como($padre)->get("/api/public/{$foto}?w={$w}")->assertOk();
            $msCaliente = (microtime(true) - $inicio) * 1000;
            fwrite(STDERR, sprintf("  foto w=%d → %dx%d, %s, %d bytes, 1.ª %.0f ms / 2.ª %.0f ms (autorizar + Cloudinary + transmitir)\n", $w, $medidas[0], $medidas[1], $respuesta->headers->get('Content-Type'), strlen($bytes), $ms, $msCaliente));
        }

        // 2b. Formato según el Accept del navegador (f_auto). El Content-Type tiene que ser el de
        // los bytes que llegaron, y uno que el navegador acepte.
        $formatoDe = fn (string $b) => match (true) {
            substr($b, 4, 8) === 'ftypavif' || substr($b, 4, 8) === 'ftypavis' => 'image/avif',
            str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($b, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($b, "\x89PNG") => 'image/png',
            default => 'desconocido',
        };
        $casos = [
            'image/avif' => ['image/avif', 'image/webp', 'image/jpeg', 'image/png'],
            'image/webp' => ['image/webp', 'image/jpeg', 'image/png'],
            'image/jpeg' => ['image/jpeg', 'image/png'],
            'image/avif,image/webp,image/apng,image/*,*/*;q=0.8' => ['image/avif', 'image/webp', 'image/jpeg', 'image/png'],
            'image/webp;q=0.9, image/avif;q=0.5, */*;q=0.1' => ['image/avif', 'image/webp', 'image/jpeg', 'image/png'],
            'image/avif;q=0, image/webp' => ['image/webp', 'image/jpeg', 'image/png'],
        ];
        foreach ([256, 512, 1600] as $w) {
            foreach ($casos as $accept => $permitidos) {
                $respuesta = $this->como($padre)->withHeader('Accept', $accept)->get("/api/public/{$foto}?w={$w}")->assertOk();
                $bytes = $this->cuerpo($respuesta);
                $tipo = (string) $respuesta->headers->get('Content-Type');

                $this->assertSame($formatoDe($bytes), $tipo, "w={$w} «{$accept}»: Content-Type distinto de los bytes");
                $this->assertContains($tipo, $permitidos, "w={$w} «{$accept}»: formato que el navegador no acepta");
                $this->assertStringContainsString('Cookie, Accept', (string) $respuesta->headers->get('Vary'));
                $this->assertSame('max-age=300, private', $respuesta->headers->get('Cache-Control'));
                $this->assertNull($respuesta->headers->get('Location'));
                $this->assertStringNotContainsString('res.cloudinary.com', $bytes);
                fwrite(STDERR, sprintf("  w=%-4d %-52s → %-10s %7d bytes\n", $w, "«{$accept}»", $tipo, strlen($bytes)));
            }
        }

        // 2c. Caché del servidor y 304, contra Cloudinary real: 14 pedidos de la misma miniatura
        // (14 fotos de una grilla vistas por 14 acudientes, en pequeño).
        File::deleteDirectory(CacheFotosCurso::raiz());
        $chrome = ['Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8'];
        $tiempos = [];
        $pedidas = $this->pedidasDurante(function () use ($padre, $foto, $chrome, &$tiempos) {
            for ($i = 0; $i < 14; $i++) {
                $inicio = microtime(true);
                $this->como($padre)->withHeaders($chrome)->get("/api/public/{$foto}?w=256")->assertOk();
                $tiempos[] = (microtime(true) - $inicio) * 1000;
            }
        });
        $this->assertCount(1, $pedidas, 'con caché del servidor: una sola descarga para 14 pedidos');
        $etag = $this->como($padre)->withHeaders($chrome)->get("/api/public/{$foto}?w=256")->headers->get('ETag');
        $inicio = microtime(true);
        $pedidas304 = $this->pedidasDurante(fn () => $this->como($padre)->withHeaders($chrome + ['If-None-Match' => $etag])->get("/api/public/{$foto}?w=256")->assertStatus(304));
        $ms304 = (microtime(true) - $inicio) * 1000;
        $this->assertSame([], $pedidas304);
        fwrite(STDERR, sprintf("  caché del servidor (w=256, 14 pedidos): %d descarga(s) de Cloudinary; 1.º %.0f ms, siguientes mediana %.0f ms; 304: %.0f ms sin Cloudinary\n",
            count($pedidas), $tiempos[0], (fn ($t) => (sort($t) ? $t[intdiv(count($t), 2)] : 0))(array_slice($tiempos, 1)), $ms304));

        // 3. Sin permiso: 404 y Laravel ni siquiera le pregunta a Cloudinary.
        $pedidas = $this->pedidasDurante(fn () => $this->como($this->jwt(1))->get("/api/public/{$foto}?w=256")->assertNotFound());
        $this->assertSame([], $pedidas, 'sin permiso no se consulta Cloudinary');
        $pedidas = $this->pedidasDurante(fn () => $this->como($padre)->withHeader('Accept', 'image/avif')->get("/api/public/{$foto}?w=300")->assertNotFound());
        $this->assertSame([], $pedidas, 'tamaño no permitido no se consulta Cloudinary');
        $pedidas = $this->pedidasDurante(fn () => $this->como($padre)->get("/api/public/{$foto}")->assertNotFound());
        $this->assertSame([], $pedidas, 'sin `w` no se consulta Cloudinary');

        // 4. Documento por ruta (gestión humana): el dueño lo recibe sin caché; otro, 404 sin consultar.
        // Aun pidiendo AVIF, el PDF llega como PDF (los documentos no negocian formato).
        $respuesta = $this->como($this->jwt(2))->withHeader('Accept', 'image/avif,image/webp')->get("/api/public/{$certificado}")->assertOk();
        $this->assertStringStartsWith('%PDF', $respuesta->streamedContent());
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        $pedidas = $this->pedidasDurante(fn () => $this->como($this->jwt(1))->get("/api/public/{$certificado}")->assertNotFound());
        $this->assertSame([], $pedidas);

        // 5. Documento por enlace de /api/privado (Admisiones): personal con la opción 22 sí; el
        // enlace en otra sesión, no; y el acudiente de otra inscripción, no.
        $personal = $this->jwt(1);
        $url = "https://res.cloudinary.com/{$nube}/image/authenticated/{$this->carpeta}/{$acta}";
        $enlace = $this->enlace($personal, $url);
        $this->assertStringNotContainsString('cloudinary', $enlace);
        $respuesta = $this->como($personal)->get($enlace)->assertOk();
        $this->assertStringStartsWith('%PDF', $respuesta->streamedContent());
        $this->assertSame('no-cache', $respuesta->headers->get('Pragma'));
        $pedidas = $this->pedidasDurante(fn () => $this->como($this->jwt(1, 'general', 'otra-sesion'))->get($enlace)->assertNotFound());
        $this->assertSame([], $pedidas, 'enlace en otra sesión');
        $ajeno = $this->jwt(4, 'admissions', null);
        $pedidas = $this->pedidasDurante(fn () => $this->como($ajeno, 'admissions')->get($this->enlace($ajeno, $url, 'admissions'))->assertNotFound());
        $this->assertSame([], $pedidas, 'acudiente de otra inscripción');

        // 6. Al borrar, dejan de existir en Cloudinary (Admin API, no la caché del CDN).
        foreach ($this->subidas as $ruta) {
            Storage::disk('prueba')->delete($ruta);
        }
        $admin = (new Cloudinary(['cloud' => ['cloud_name' => $nube, 'api_key' => config('cloudinary.api_key'), 'api_secret' => config('cloudinary.api_secret')]]))->adminApi();
        foreach ($this->subidas as $ruta) {
            [$id, $tipo] = $this->adapter->recurso($ruta);
            try {
                $admin->asset($id, ['resource_type' => $tipo, 'type' => 'authenticated']);
                $this->fail("{$id} sigue en Cloudinary");
            } catch (NotFound) {
                $this->addToAssertionCount(1);
            }
        }
        $this->subidas = [];
    }
}
