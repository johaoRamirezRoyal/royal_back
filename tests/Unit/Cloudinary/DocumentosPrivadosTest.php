<?php

namespace Tests\Unit\Cloudinary;

use App\Http\Controllers\Documentos\DocumentoController;
use App\Services\Cloudinary\ArchivosPrivados;
use App\Services\Cloudinary\CloudinaryUploadsAdapter;
use Cloudinary\Cloudinary;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Tests\TestCase;

/**
 * Los documentos privados pasan por Laravel (no vence una URL firmada: seguiría abriendo
 * después de cerrar sesión); las fotos se redirigen a la firmada sin guardar el 302.
 */
class DocumentosPrivadosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudinary.cloud_name' => 'nube', 'cloudinary.api_secret' => 's', 'filesystems.uploads_disk' => 'prueba']);

        $adapter = new CloudinaryUploadsAdapter(new Cloudinary('cloudinary://k:s@nube'), 'royal');
        Storage::set('prueba', new FilesystemAdapter(new Filesystem($adapter), $adapter));
    }

    public function test_un_token_alterado_o_de_formato_viejo_no_se_lee(): void
    {
        $this->assertNull(ArchivosPrivados::leerToken('nada'));
        $this->assertNull(ArchivosPrivados::leerToken(''));
        $viejo = rtrim(strtr(\Illuminate\Support\Facades\Crypt::encryptString('raw|royal/Admisiones/documentos/1/acta.docx'), '+/', '-_'), '=');
        $this->assertNull(ArchivosPrivados::leerToken($viejo));
        // Sin sesión no hay con qué canjearlo.
        $this->assertNull(ArchivosPrivados::canjear($viejo));
    }

    /** Sin sesión, un documento del JSON no se vuelve enlace: sale sin firmar (Cloudinary da 401). */
    public function test_sin_sesion_paraCliente_no_emite_enlace(): void
    {
        $url = 'https://res.cloudinary.com/nube/raw/upload/royal/Admisiones/documentos/1/acta.docx';
        $this->assertSame($url, ArchivosPrivados::paraCliente($url));
    }

    /** La raíz del colegio entregada firmada por FileStorageService::url() también es privada. */
    public function test_una_url_authenticated_de_la_raiz_es_privada(): void
    {
        $this->assertSame(['image', 'royal/cotizacion.pdf', 'royal/cotizacion'], ArchivosPrivados::recursoDe('https://res.cloudinary.com/nube/image/authenticated/s--abc12345--/royal/cotizacion.pdf'));
        $this->assertNull(ArchivosPrivados::recursoDe('https://res.cloudinary.com/nube/image/upload/royal/logo.png'));
    }

    public function test_por_ruta_no_abren_las_carpetas_que_solo_van_con_token(): void
    {
        Http::fake(); // Ni siquiera se consulta a Cloudinary.
        $controlador = app(DocumentoController::class);

        foreach ([
            'Instituciones/CartasRecomendacion/carta-recomendacion-1.pdf',
            'Admisiones/documentos/7/cedula.pdf',
            'Adm.isiones/documentos/7/cedula.pdf', // el adaptador quita el punto: misma carpeta
            'historia-clinica/firmas/firma.png',
            'usuarios/firmas/firma_1_abc.jpg',
        ] as $ruta) {
            try {
                $controlador->verPublico(new Request, $ruta);
                $this->fail("{$ruta} abrió");
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(404, $e->getStatusCode(), $ruta);
            }

            $respuesta = $controlador->descargar(new Request(['directorio' => dirname($ruta), 'nombre_documento' => basename($ruta)]));
            $this->assertSame(404, $respuesta->getStatusCode(), $ruta);
        }
        Http::assertNothingSent();
    }

    public function test_la_url_guardada_no_lleva_firma(): void
    {
        $this->assertSame(
            'https://res.cloudinary.com/nube/image/authenticated/v1/royal/usuarios/firmas/f.jpg',
            ArchivosPrivados::sinFirma('https://res.cloudinary.com/nube/image/authenticated/s--Ab1-x_9Z--/v1/royal/usuarios/firmas/f.jpg')
        );
    }

}
