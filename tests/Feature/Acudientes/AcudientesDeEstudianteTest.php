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
 * Filtro «estudiante» de la lista de Acudientes: solo los acudientes con vínculo activo a ese
 * estudiante. Contra la base real, en una transacción (ver ImportarAcudientesTest).
 */
class AcudientesDeEstudianteTest extends TestCase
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

    public function test_filtra_los_acudientes_con_vinculo_activo_del_estudiante(): void
    {
        $estudiante = Usuario::whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))->first();
        if (! $estudiante) {
            $this->markTestSkipped('No hay estudiantes.');
        }
        EstudiantesPadre::where('id_estudiante', $estudiante->id_user)->delete();

        $crear = fn (string $doc) => Usuario::create([
            'documento' => $doc, 'nombre' => 'Acu', 'apellido' => $doc, 'correo' => "$doc@prueba.test",
            'perfil' => Perfil::idParaCrear(TipoPerfil::ACUDIENTE), 'estado' => 'activo', 'pass' => 'x',
        ]);
        $mama = $crear('9999000301');
        $papa = $crear('9999000302');
        $exVinculo = $crear('9999000303');
        $crear('9999000304'); // sin vínculo

        EstudiantesPadre::create(['id_estudiante' => $estudiante->id_user, 'id_acudiente' => $mama->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $estudiante->id_user, 'id_acudiente' => $papa->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $estudiante->id_user, 'id_acudiente' => $exVinculo->id_user, 'activo' => 0]);

        $res = app(UsuariosServices::class)->mostrarAcudientesPaginados(50, null, null, estudiante: $estudiante->id_user);

        $this->assertFalse($res['error']);
        $this->assertEqualsCanonicalizing([$mama->id_user, $papa->id_user], collect($res['data']->items())->pluck('id_user')->all());
    }
}
