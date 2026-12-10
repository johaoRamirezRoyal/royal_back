<?php

namespace Tests\Unit\Carnets;

use App\Mail\GenericMail;
use App\Services\Carnets\CarnetAvisos;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Correos de las solicitudes de carnet (CarnetAvisos): a quién le llega cada aviso y qué no se le
 * cuenta al acudiente. sqlite en memoria y Mail::fake.
 */
class CarnetAvisosTest extends TestCase
{
    private CarnetAvisos $avisos;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.pruebas' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'database.default' => 'pruebas',
            'cache.default' => 'array',
            'app.frontend_url' => 'https://omnia.test',
        ]);
        DB::purge('pruebas');
        // Salvaguarda: esta prueba crea tablas; jamás sobre una base real.
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$partes) => implode('', $partes), -1);
        Mail::fake();

        Schema::create('perfiles', function (Blueprint $t) {
            $t->integer('id_perfil');
            $t->string('tipo');
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id_user');
            $t->string('nombre');
            $t->string('apellido')->nullable();
            $t->string('documento')->nullable();
            $t->integer('perfil');
            $t->string('estado');
            $t->string('correo')->nullable();
            $t->integer('id_curso')->nullable();
        });
        Schema::create('curso', function (Blueprint $t) {
            $t->integer('id');
            $t->string('nombre');
            $t->integer('id_nivel')->nullable();
        });
        Schema::create('cron_modulos', fn (Blueprint $t) => $t->integer('id'));
        Schema::create('cron_opciones', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('id_modulo');
        });
        Schema::create('cron_permisos', function (Blueprint $t) {
            $t->integer('id_perfil');
            $t->integer('id_opcion');
            $t->integer('activo');
        });
        Schema::create('estudiantes_padres', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('id_estudiante');
            $t->integer('id_acudiente');
            $t->integer('activo');
        });
        Schema::create('correos_institucionales', function (Blueprint $t) {
            $t->increments('id');
            $t->string('grupo');
            $t->string('correo');
            $t->boolean('activo');
        });
        (require database_path('migrations/2026_11_04_120000_create_carnet_solicitudes_table.php'))->up();
        (require database_path('migrations/2026_12_10_140000_cobro_reposicion_carnets.php'))->up();

        DB::table('perfiles')->insert([['id_perfil' => 16, 'tipo' => 'ESTUDIANTE'], ['id_perfil' => 5, 'tipo' => 'ADMINISTRATIVO'], ['id_perfil' => 6, 'tipo' => 'ACUDIENTE']]);
        DB::table('cron_modulos')->insert(['id' => 10]);
        DB::table('cron_opciones')->insert([['id' => 144, 'id_modulo' => 10], ['id' => 232, 'id_modulo' => 10]]);
        DB::table('cron_permisos')->insert([
            ['id_perfil' => 5, 'id_opcion' => 144, 'activo' => 1], // administra (imprime) los carnets
            ['id_perfil' => 8, 'id_opcion' => 232, 'activo' => 1], // cobra las reposiciones de todos los niveles
        ]);
        DB::table('curso')->insert(['id' => 7, 'nombre' => 'Sexto B', 'id_nivel' => 3]);
        DB::table('usuarios')->insert([
            ['id_user' => 1, 'nombre' => 'Ana', 'apellido' => 'Ruiz', 'documento' => '111', 'perfil' => 16, 'estado' => 'activo', 'correo' => 'ana@colegio.test', 'id_curso' => 7],
            ['id_user' => 2, 'nombre' => 'Admin', 'apellido' => null, 'documento' => '222', 'perfil' => 5, 'estado' => 'activo', 'correo' => 'carnets@colegio.test', 'id_curso' => null],
            ['id_user' => 3, 'nombre' => 'Coordinadora', 'apellido' => null, 'documento' => '333', 'perfil' => 3, 'estado' => 'activo', 'correo' => 'coord@colegio.test', 'id_curso' => null],
            ['id_user' => 4, 'nombre' => 'Mamá', 'apellido' => null, 'documento' => '444', 'perfil' => 6, 'estado' => 'activo', 'correo' => 'mama@familia.test', 'id_curso' => null],
            ['id_user' => 5, 'nombre' => 'Papá', 'apellido' => null, 'documento' => '555', 'perfil' => 6, 'estado' => 'activo', 'correo' => 'papa@familia.test', 'id_curso' => null],
            ['id_user' => 6, 'nombre' => 'Asistente', 'apellido' => null, 'documento' => '666', 'perfil' => 8, 'estado' => 'activo', 'correo' => 'cobra@colegio.test', 'id_curso' => null],
        ]);
        // El encargado de Carnets registrado en Correos institucionales (sin perfil con la 144: p. ej. Super Admin).
        DB::table('correos_institucionales')->insert(['grupo' => 'CARNETS', 'correo' => 'encargado.carnets@colegio.test', 'activo' => true]);
        DB::table('estudiantes_padres')->insert([
            ['id_estudiante' => 1, 'id_acudiente' => 4, 'activo' => 1],
            ['id_estudiante' => 1, 'id_acudiente' => 5, 'activo' => 0], // vínculo inactivo: no recibe
        ]);

        $this->avisos = app(CarnetAvisos::class);
    }

    private function solicitud(array $cambios = []): int
    {
        return DB::table('carnet_solicitudes')->insertGetId([
            'id_user' => 1, 'tipo' => 'PERDIDA', 'observacion' => 'Nota interna del personal', 'estado' => 'PENDIENTE', 'id_solicita' => 3, 'fecha' => now(),
            'valor' => 15000, 'pago' => 'POR_PAGAR',
            ...$cambios,
        ]);
    }

    public function test_al_crearla_avisa_a_quien_administra_carnets_y_a_los_acudientes_sin_la_observacion(): void
    {
        $this->avisos->solicitudCreada($this->solicitud());
        Mail::assertNothingSent(); // sale al terminar la petición, no mientras se atiende
        $this->avisos->enviarPendientes();
        $this->avisos->enviarPendientes(); // volver a llamarla no repite correos

        // El reporte le llega al encargado del grupo «Carnets institucionales», en el mismo correo que a la 144.
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('encargado.carnets@colegio.test') && $m->hasTo('carnets@colegio.test'));
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('carnets@colegio.test')
            && str_contains($m->contenido, 'Coordinadora pidió un carnet nuevo para Ana Ruiz')
            && str_contains($m->contenido, 'Nota interna del personal')
            && $m->urlBoton === 'https://omnia.test/carnets');
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('mama@familia.test')
            && ! str_contains($m->contenido, 'Nota interna')
            && str_contains($m->contenido, 'Valor de la reposición: $15.000'));
        Mail::assertNotSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('papa@familia.test'));
        // Quien cobra recibe el aviso con el valor y el enlace a «Por pagar».
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('cobra@colegio.test')
            && str_contains($m->contenido, 'Valor: $15.000')
            && $m->urlBoton === 'https://omnia.test/carnets/reportar?tab=por-pagar');
        Mail::assertSentCount(3);
    }

    public function test_con_otro_el_acudiente_recibe_la_descripcion_como_motivo(): void
    {
        // En sqlite el enum no tiene OTRO (se amplía solo en MySQL): se cambia el tipo tras insertar.
        $id = $this->solicitud(['observacion' => 'Se le borró el código de barras']);
        DB::statement('PRAGMA ignore_check_constraints = ON');
        DB::table('carnet_solicitudes')->where('id', $id)->update(['tipo' => 'OTRO']);

        $this->avisos->solicitudCreada($id);

        $this->avisos->enviarPendientes();

        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('mama@familia.test')
            && str_contains($m->contenido, 'Motivo: Se le borró el código de barras'));
    }

    public function test_al_responderla_avisa_a_quien_la_pidio_y_a_los_acudientes(): void
    {
        $id = $this->solicitud(['estado' => 'RECHAZADA', 'respuesta' => 'Ya tiene uno vigente', 'id_atiende' => 2, 'fecha_atencion' => now()]);

        $this->avisos->solicitudRespondida($id);

        $this->avisos->enviarPendientes();

        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('coord@colegio.test')
            && $m->titulo === 'Tu solicitud de carnet fue rechazada'
            && str_contains($m->contenido, 'Ya tiene uno vigente'));
        // A la familia solo le llega que se canceló y que no pague, sin la razón.
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('mama@familia.test')
            && str_contains($m->contenido, 'fue cancelada')
            && str_contains($m->contenido, 'No se debe realizar ningún pago')
            && ! str_contains($m->contenido, 'Ya tiene uno vigente'));
        Mail::assertSentCount(2);

        // Atendida, sí.
        $atendida = $this->solicitud(['estado' => 'ATENDIDA', 'respuesta' => 'Carnet emitido', 'id_atiende' => 2, 'fecha_atencion' => now()]);
        $this->avisos->solicitudRespondida($atendida);
        $this->avisos->enviarPendientes();
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('mama@familia.test') && str_contains($m->contenido, 'fue atendida'));
    }

    public function test_al_confirmar_el_pago_avisa_con_el_recibo_y_al_exentar_con_el_motivo(): void
    {
        $pagada = $this->solicitud(['pago' => 'PAGADO', 'pago_recibo' => 'R-88']);
        $this->avisos->pagoRegistrado($pagada);
        $this->avisos->enviarPendientes();
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('mama@familia.test')
            && str_contains($m->contenido, '$15.000, recibo R-88'));

        $exenta = $this->solicitud(['pago' => 'EXENTO', 'pago_motivo' => 'El carnet salió con el nombre mal escrito']);
        $this->avisos->pagoRegistrado($exenta);
        $this->avisos->enviarPendientes();
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('coord@colegio.test')
            && str_contains($m->contenido, 'no tendrá costo. Motivo: El carnet salió con el nombre mal escrito'));
        // Quien imprime se entera de que ya puede imprimirla.
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('carnets@colegio.test') && str_contains($m->titulo, 'Carnet listo para imprimir'));
        Mail::assertSentCount(6); // quien la pidió, la acudiente y quien imprime, en cada una
    }

    public function test_una_pendiente_no_se_avisa_como_respondida_y_un_fallo_no_lanza(): void
    {
        $this->avisos->solicitudRespondida($this->solicitud());
        $this->avisos->enviarPendientes();
        Mail::assertNothingSent();

        Schema::drop('curso'); // la consulta del aviso falla: se registra y no rompe la solicitud
        $this->avisos->solicitudCreada($this->solicitud(['estado' => 'ATENDIDA']));
        $this->avisos->enviarPendientes();
        Mail::assertNothingSent();
    }
}
