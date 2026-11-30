<?php

namespace Tests\Feature\Acudientes;

use App\Enums\TipoPerfil;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\Usuarios\UsuariosServices;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Búsqueda de la lista de Acudientes: el nombre o documento de un hijo (vínculo activo) trae a
 * todos sus acudientes. Solo con `buscarPorHijo` (el módulo Acudientes); Vinculación no la usa.
 * Contra la base real, en una transacción (ver ImportarAcudientesTest).
 */
class BuscarAcudientesPorHijoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $env = file_get_contents(base_path('.env'));
        preg_match('/^DB_DATABASE=(.*)$/m', $env, $match);
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.database', trim($match[1] ?? 'laravel', " \t\n\r\0\x0B\"'"));
        DB::purge('mysql');
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_buscar_un_hijo_trae_a_sus_acudientes_con_vinculo_activo(): void
    {
        $crear = fn (string $doc, TipoPerfil $tipo, string $nombre = 'Acu') => Usuario::create([
            'documento' => $doc, 'nombre' => $nombre, 'apellido' => 'Zqxprueba', 'correo' => "$doc@prueba.test",
            'perfil' => Perfil::idParaCrear($tipo), 'estado' => 'activo', 'pass' => 'x',
        ]);
        $hijo = $crear('9999000300', TipoPerfil::ESTUDIANTE, 'Hijoqx');
        $mama = $crear('9999000301', TipoPerfil::ACUDIENTE);
        $papa = $crear('9999000302', TipoPerfil::ACUDIENTE);
        $exVinculo = $crear('9999000303', TipoPerfil::ACUDIENTE);

        EstudiantesPadre::create(['id_estudiante' => $hijo->id_user, 'id_acudiente' => $mama->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $hijo->id_user, 'id_acudiente' => $papa->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $hijo->id_user, 'id_acudiente' => $exVinculo->id_user, 'activo' => 0]);

        $ids = fn (string $s, bool $porHijo) => collect(app(UsuariosServices::class)
            ->mostrarAcudientesPaginados(50, $s, null, buscarPorHijo: $porHijo)['data']->items())->pluck('id_user')->all();

        // Por documento y por nombre + apellido del hijo.
        $this->assertEqualsCanonicalizing([$mama->id_user, $papa->id_user], $ids('9999000300', true));
        $this->assertEqualsCanonicalizing([$mama->id_user, $papa->id_user], $ids('Hijoqx Zqxprueba', true));
        // Sin la opción solo busca en los datos del acudiente.
        $this->assertSame([], $ids('9999000300', false));
        // Lo del acudiente se sigue encontrando.
        $this->assertSame([$papa->id_user], $ids('9999000302', true));
    }
}
