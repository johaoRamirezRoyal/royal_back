<?php

namespace Tests\Feature\TareasProgramadas;

use App\Http\Middleware\RevisarLatidoScheduler;
use App\Mail\GenericMail;
use Illuminate\Console\Events\CommandStarting;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use App\Services\TareasProgramadas\AlertasTareasProgramadas;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Un correo por problema (tarea que falla, scheduler detenido) y otro cuando se resuelve. */
class AlertasTareasProgramadasTest extends TestCase
{
    private string $carpetaCache;

    protected function setUp(): void
    {
        parent::setUp();

        // Base principal y caché `file` de prueba: nunca la BD ni la caché locales.
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mysql');
        $this->assertSame('sqlite', DB::connection('mysql')->getDriverName());
        Schema::connection('mysql')->create('correos_institucionales', function ($t) {
            $t->id();
            $t->string('grupo');
            $t->string('nombre')->nullable();
            $t->string('correo');
            $t->boolean('activo')->default(true);
        });
        DB::connection('mysql')->table('correos_institucionales')->insert(['grupo' => 'SISTEMAS_TAREAS', 'correo' => 'sistemas@x.co', 'activo' => true]);

        $this->carpetaCache = sys_get_temp_dir().'/alertas-tareas-'.uniqid();
        config(['cache.stores.file.path' => $this->carpetaCache]);
        Cache::purge('file');

        Mail::fake();
    }

    protected function tearDown(): void
    {
        Cache::store('file')->flush(); // solo la carpeta temporal de este test
        parent::tearDown();
    }

    private function alertas(): AlertasTareasProgramadas
    {
        return app(AlertasTareasProgramadas::class);
    }

    public function test_tarea_que_falla_avisa_una_vez_y_avisa_al_recuperarse(): void
    {
        $this->alertas()->tareaTermino('noticias:enviar-diarias', 'Terminó con código 1.');
        $this->alertas()->tareaTermino('noticias:enviar-diarias', 'Terminó con código 1.');
        Mail::assertSent(GenericMail::class, 1);
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => $m->hasTo('sistemas@x.co') && str_contains($m->titulo, 'Falló'));

        $this->alertas()->tareaTermino('noticias:enviar-diarias', null);
        $this->alertas()->tareaTermino('noticias:enviar-diarias', null);
        Mail::assertSent(GenericMail::class, 2);
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => str_contains($m->titulo, 'Volvió a funcionar'));
    }

    public function test_tarea_que_termina_bien_no_avisa(): void
    {
        $this->alertas()->tareaTermino('asistencia:cerrar-vencidas', null);
        Mail::assertNothingSent();
    }

    public function test_sin_latido_nunca_no_avisa(): void
    {
        $this->alertas()->revisarLatido();
        Mail::assertNothingSent();
    }

    public function test_scheduler_detenido_avisa_una_vez_y_avisa_al_volver(): void
    {
        $this->alertas()->latido();
        $this->alertas()->revisarLatido();
        Mail::assertNothingSent();

        $this->travel(AlertasTareasProgramadas::MINUTOS_SIN_LATIDO + 1)->minutes();
        $this->alertas()->revisarLatido();
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => str_contains($m->titulo, 'dejaron de correr'));

        // Más tarde sigue detenido: no repite el correo.
        $this->travel(30)->minutes();
        $this->alertas()->revisarLatido();
        Mail::assertSent(GenericMail::class, 1);

        $this->alertas()->latido();
        Mail::assertSent(GenericMail::class, 2);
        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => str_contains($m->titulo, 'volvieron a correr'));
    }

    public function test_el_listener_y_el_middleware_estan_conectados(): void
    {
        // Lo que emite `schedule:run` al arrancar (sin correrlo: correría las tareas de verdad).
        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput()));
        event(new CommandStarting('inspire', new ArrayInput([]), new NullOutput()));
        $this->travel(AlertasTareasProgramadas::MINUTOS_SIN_LATIDO + 1)->minutes();

        app(RevisarLatidoScheduler::class)->terminate(request(), response(''));

        Mail::assertSent(GenericMail::class, fn (GenericMail $m) => str_contains($m->titulo, 'dejaron de correr'));
        $this->assertContains(RevisarLatidoScheduler::class, app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['api']);
    }
}
