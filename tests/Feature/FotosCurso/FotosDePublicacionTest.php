<?php

namespace Tests\Feature\FotosCurso;

use App\Models\FotosCurso\FotoCurso;
use App\Models\FotosCurso\PublicacionFotosCurso;
use App\Services\FotosCurso\FotosCursoService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Fotos de una publicación ya hecha: agregar (agregarFoto, solo el autor, de a una, hasta MAX_FOTOS)
 * y borrar una (eliminarFoto). Contra la base real, en una transacción; el disco es falso.
 */
class FotosDePublicacionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $env = file_get_contents(base_path('.env'));
        preg_match('/^DB_DATABASE=(.*)$/m', $env, $match);
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.database', trim($match[1] ?? 'laravel', " \t\n\r\0\x0B\"'"));
        Config::set('filesystems.uploads_disk', 'public');
        Storage::fake('public');
        DB::purge('mysql');
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_solo_el_autor_agrega_de_a_una_hasta_el_tope(): void
    {
        $anio = DB::table('anio_escolar')->value('id') ?? 1;
        $publicacion = PublicacionFotosCurso::create([
            'id_anio_escolar' => $anio, 'id_docente' => 999001, 'id_asignatura' => null,
            'fecha' => now()->toDateString(), 'descripcion' => 'Prueba', 'confirma_autorizacion' => true,
        ]);
        foreach (range(0, FotosCursoService::MAX_FOTOS - 2) as $orden) {
            FotoCurso::create(['id_publicacion' => $publicacion->id, 'ruta' => "fotos-curso/prueba-$orden.jpg", 'orden' => $orden]);
        }
        $servicio = app(FotosCursoService::class);
        $foto = fn () => UploadedFile::fake()->image('foto.jpg', 40, 30);

        // Otro docente no puede.
        $ajeno = $servicio->agregarFoto($publicacion->id, $foto(), 999002);
        $this->assertSame(403, $ajeno['status']);

        // El autor agrega la que falta: queda al final y en el disco.
        $ok = $servicio->agregarFoto($publicacion->id, $foto(), 999001);
        $this->assertFalse($ok['error']);
        $this->assertCount(FotosCursoService::MAX_FOTOS, $ok['data']['fotos']);
        $nueva = FotoCurso::where('id_publicacion', $publicacion->id)->orderByDesc('orden')->first();
        $this->assertSame(FotosCursoService::MAX_FOTOS - 1, (int) $nueva->orden);
        Storage::disk('public')->assertExists($nueva->ruta);

        // En el tope ya no entra ninguna, y no se sube el archivo.
        $archivosAntes = count(Storage::disk('public')->allFiles('fotos-curso'));
        $lleno = $servicio->agregarFoto($publicacion->id, $foto(), 999001);
        $this->assertSame(422, $lleno['status']);
        $this->assertSame(FotosCursoService::MAX_FOTOS, FotoCurso::where('id_publicacion', $publicacion->id)->count());
        $this->assertCount($archivosAntes, Storage::disk('public')->allFiles('fotos-curso'));
    }

    public function test_borrar_una_foto_quita_solo_esa_y_nunca_la_ultima(): void
    {
        $anio = DB::table('anio_escolar')->value('id') ?? 1;
        $publicacion = PublicacionFotosCurso::create([
            'id_anio_escolar' => $anio, 'id_docente' => 999001, 'id_asignatura' => null,
            'fecha' => now()->toDateString(), 'descripcion' => 'Prueba', 'confirma_autorizacion' => true,
        ]);
        $servicio = app(FotosCursoService::class);
        $servicio->agregarFoto($publicacion->id, UploadedFile::fake()->image('a.jpg'), 999001);
        $servicio->agregarFoto($publicacion->id, UploadedFile::fake()->image('b.jpg'), 999001);
        [$primera, $segunda] = FotoCurso::where('id_publicacion', $publicacion->id)->orderBy('orden')->get()->all();

        // Otro docente no puede; la 174 (moderador) sí.
        $this->assertSame(403, $servicio->eliminarFoto($publicacion->id, $primera->id, 999002, false)['status']);
        $ok = $servicio->eliminarFoto($publicacion->id, $primera->id, 999002, true);
        $this->assertFalse($ok['error']);
        $this->assertSame([$segunda->id], array_column($ok['data']['fotos']->all(), 'id'));
        Storage::disk('public')->assertMissing($primera->ruta);

        // La última no se borra (se borra la publicación); una foto de otra publicación no existe aquí.
        $this->assertSame(422, $servicio->eliminarFoto($publicacion->id, $segunda->id, 999001, false)['status']);
        $this->assertSame(404, $servicio->eliminarFoto($publicacion->id + 1, $segunda->id, 999001, false)['status']);
    }
}
