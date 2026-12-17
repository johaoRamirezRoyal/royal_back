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

    public function test_filtrar_por_curso_trae_a_los_acudientes_con_un_hijo_activo_en_el_curso(): void
    {
        $cursos = DB::table('curso')->orderBy('id')->limit(2)->pluck('id');
        if ($cursos->count() < 2) {
            $this->markTestSkipped('La base no tiene dos cursos.');
        }
        [$curso, $otroCurso] = $cursos->all();

        $crear = fn (string $doc, TipoPerfil $tipo) => Usuario::create([
            'documento' => $doc, 'nombre' => 'Acu', 'apellido' => 'Zqxprueba', 'correo' => "$doc@prueba.test",
            'perfil' => Perfil::idParaCrear($tipo), 'estado' => 'activo', 'pass' => 'x',
        ]);
        $hijo = $crear('9999000310', TipoPerfil::ESTUDIANTE);
        $otroHijo = $crear('9999000311', TipoPerfil::ESTUDIANTE);
        DB::table('usuarios')->where('id_user', $hijo->id_user)->update(['id_curso' => $curso]);
        DB::table('usuarios')->where('id_user', $otroHijo->id_user)->update(['id_curso' => $otroCurso]);
        $mama = $crear('9999000312', TipoPerfil::ACUDIENTE);
        $deOtroCurso = $crear('9999000313', TipoPerfil::ACUDIENTE);
        $exVinculo = $crear('9999000314', TipoPerfil::ACUDIENTE);

        EstudiantesPadre::create(['id_estudiante' => $hijo->id_user, 'id_acudiente' => $mama->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $otroHijo->id_user, 'id_acudiente' => $deOtroCurso->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $hijo->id_user, 'id_acudiente' => $exVinculo->id_user, 'activo' => 0]);
        // Un retirado conserva su curso y su vínculo: ni él ni su acudiente cuentan.
        $retirado = $crear('9999000315', TipoPerfil::ESTUDIANTE);
        DB::table('usuarios')->where('id_user', $retirado->id_user)->update(['id_curso' => $curso, 'estado' => 'inactivo']);
        $deRetirado = $crear('9999000316', TipoPerfil::ACUDIENTE);
        EstudiantesPadre::create(['id_estudiante' => $retirado->id_user, 'id_acudiente' => $deRetirado->id_user]);
        EstudiantesPadre::create(['id_estudiante' => $retirado->id_user, 'id_acudiente' => $mama->id_user]);

        // Acotado a los acudientes de prueba con la búsqueda por apellido.
        $ids = collect(app(UsuariosServices::class)
            ->mostrarAcudientesPaginados(50, 'Zqxprueba', null, idCurso: (int) $curso)['data']->items())->pluck('id_user')->all();

        $this->assertSame([$mama->id_user], $ids);

        // Con `conHijos`, cada acudiente trae el nombre y curso de sus hijos con vínculo activo.
        $filas = collect(app(UsuariosServices::class)
            ->mostrarAcudientesPaginados(50, 'Zqxprueba', null, conHijos: true)['data']->items())->keyBy('id_user');
        $this->assertSame(
            [['id_user' => $hijo->id_user, 'nombre' => 'Acu Zqxprueba', 'curso' => DB::table('curso')->where('id', $curso)->value('nombre')]],
            $filas[$mama->id_user]->hijos->all(),
        );
        $this->assertSame([], $filas[$exVinculo->id_user]->hijos->all());
        $this->assertSame([], $filas[$deRetirado->id_user]->hijos->all());
        $this->assertArrayNotHasKey('hijos_count', $filas[$mama->id_user]->toArray());

        // Con filtro de curso, el hijo de ese curso va primero aunque por nombre fuera después.
        $hermano = Usuario::create([
            'documento' => '9999000317', 'nombre' => 'Aaa', 'apellido' => 'Zqxprueba', 'correo' => '9999000317@prueba.test',
            'perfil' => Perfil::idParaCrear(TipoPerfil::ESTUDIANTE), 'estado' => 'activo', 'pass' => 'x',
        ]);
        DB::table('usuarios')->where('id_user', $hermano->id_user)->update(['id_curso' => $otroCurso]);
        EstudiantesPadre::create(['id_estudiante' => $hermano->id_user, 'id_acudiente' => $mama->id_user]);
        $conCurso = collect(app(UsuariosServices::class)
            ->mostrarAcudientesPaginados(50, 'Zqxprueba', null, idCurso: (int) $curso, conHijos: true)['data']->items())->keyBy('id_user');
        $this->assertSame([$hijo->id_user, $hermano->id_user], $conCurso[$mama->id_user]->hijos->pluck('id_user')->all());

    }

}

