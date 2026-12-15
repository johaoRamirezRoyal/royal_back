<?php

namespace Tests\Feature\Permisos;

use App\Http\Requests\Usuarios\RegistrarUsuarioRequest;
use App\Support\Permiso;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Documentos\ColegioDePrueba;
use Tests\TestCase;

/**
 * Con la opción Usuarios no basta para dar el perfil Super Admin ni para tocar una cuenta que lo tiene.
 * Usuario 1: personal con la opción; 90 y 91: Super Admin; 7: estudiante. SQLite en memoria.
 */
class SoloSuperAdminTest extends TestCase
{
    use ColegioDePrueba;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararColegio();

        Schema::table('usuarios', function (Blueprint $t) {
            foreach (['apellido', 'documento', 'telefono', 'estado', 'fecha_editado'] as $columna) {
                $t->string($columna)->nullable();
            }
            $t->integer('id_nivel')->nullable();
        });
        Schema::table('perfiles', fn (Blueprint $t) => $t->string('nombre')->nullable());
        Schema::create('nivel', fn (Blueprint $t) => [$t->integer('id'), $t->string('nombre')]);
        DB::table('nivel')->insert(['id' => 1, 'nombre' => 'Primaria']);

        $perfil = DB::table('usuarios')->where('id_user', 1)->value('perfil');
        DB::table('perfiles')->insertOrIgnore(['id_perfil' => 1, 'tipo' => 'ADMINISTRATIVO']);
        DB::table('cron_opciones')->insertOrIgnore(['id' => Permiso::USUARIOS, 'id_modulo' => DB::table('cron_modulos')->value('id')]);
        DB::table('cron_permisos')->insert(['id_perfil' => $perfil, 'id_opcion' => Permiso::USUARIOS, 'activo' => 1]);
        DB::table('usuarios')->insert([
            ['id_user' => 90, 'nombre' => 'Super', 'perfil' => 1, 'documento' => '9000090', 'estado' => 'activo'],
            ['id_user' => 91, 'nombre' => 'Super 2', 'perfil' => 1, 'documento' => '9000091', 'estado' => 'activo'],
        ]);
    }

    public function test_con_la_opcion_usuarios_no_se_asigna_ni_se_toca_un_super_admin(): void
    {
        $this->como($this->jwt(1));

        // La base de prueba no tiene dominio institucional: sin las reglas del correo, la petición llega al controller.
        $this->app->bind(RegistrarUsuarioRequest::class, fn () => new class extends RegistrarUsuarioRequest
        {
            public function rules(): array
            {
                return [];
            }
        });
        $this->postJson('/api/usuarios', ['nombre' => 'Otro', 'correo' => 'otro@prueba.test', 'perfil' => 1])
            ->assertForbidden()
            ->assertSee('Solo un Super Admin');
        $this->putJson('/api/usuarios/1', ['perfil' => 1])->assertForbidden();
        $this->putJson('/api/usuarios/7', ['perfil' => '1'])->assertForbidden();
        $this->putJson('/api/usuarios/90', ['pass' => 'otraclave123'])->assertForbidden();
        $this->putJson('/api/usuarios/estado', ['ids' => [7, 90], 'estado' => 'inactivo'])->assertForbidden();
        $this->post('/api/usuarios/importar', ['archivo' => $this->csv('7000001'), 'perfil' => 1], ['Accept' => 'application/json'])->assertForbidden();

        $this->assertSame([90, 91], DB::table('usuarios')->where('perfil', 1)->orderBy('id_user')->pluck('id_user')->all());
        $this->assertNull(DB::table('usuarios')->where('id_user', 90)->value('pass'));
        $this->assertSame('activo', DB::table('usuarios')->where('id_user', 90)->value('estado'));
    }

    public function test_el_excel_no_actualiza_la_fila_de_un_super_admin(): void
    {
        $perfil = DB::table('usuarios')->where('id_user', 7)->value('perfil');

        $this->como($this->jwt(1))
            ->post('/api/usuarios/importar', ['archivo' => $this->csv('9000090'), 'perfil' => $perfil], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.errores.0.mensaje', 'Solo un Super Admin puede modificar a otro Super Admin.');

        $this->assertSame('Super', DB::table('usuarios')->where('id_user', 90)->value('nombre'));
    }

    public function test_lo_demas_sigue_igual_y_el_super_admin_si_puede(): void
    {
        $this->como($this->jwt(1))->putJson('/api/usuarios/7', ['nombre' => 'Nuevo'])->assertOk()->assertJsonPath('error', false);

        $this->como($this->jwt(90))->putJson('/api/usuarios/91', ['nombre' => 'Editado'])->assertOk()->assertJsonPath('error', false);
        $this->putJson('/api/usuarios/7', ['perfil' => 1])->assertOk()->assertJsonPath('error', false);

        $this->assertSame('Editado', DB::table('usuarios')->where('id_user', 91)->value('nombre'));
        $this->assertSame(1, (int) DB::table('usuarios')->where('id_user', 7)->value('perfil'));
    }

    private function csv(string $documento): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('usuarios.csv', "documento,nombre,apellido,correo,telefono,nivel,curso\n$documento,Otro,Nombre,otro@royalschool.edu.co,,Primaria,\n");
    }
}
