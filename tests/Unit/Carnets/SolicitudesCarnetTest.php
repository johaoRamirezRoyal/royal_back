<?php

namespace Tests\Unit\Carnets;

use App\Services\Carnets\CarnetAvisos;
use App\Services\Carnets\CarnetService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Solicitudes de carnet (CarnetService::solicitar / responderSolicitud / seguimiento): solo para
 * quien lleva carnet y ya tiene impreso el primero, una pendiente por persona, responder una sola
 * vez y el seguimiento de la más reciente a la más antigua. sqlite en memoria.
 */
class SolicitudesCarnetTest extends TestCase
{
    private CarnetService $servicio;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$partes) => implode('', $partes), -1);

        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id_user');
            $t->string('nombre');
            $t->string('apellido')->nullable();
            $t->integer('perfil');
            $t->string('estado')->default('activo');
            $t->string('documento')->nullable();
            $t->integer('id_curso')->nullable();
        });
        Schema::create('curso', function (Blueprint $t) {
            $t->integer('id');
            $t->string('nombre');
            $t->integer('id_nivel')->nullable();
        });
        Schema::create('carnets', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('id_user');
            $t->string('estado');
        });
        (require database_path('migrations/2026_11_04_120000_create_carnet_solicitudes_table.php'))->up();
        (require database_path('migrations/2026_12_10_140000_cobro_reposicion_carnets.php'))->up();
        DB::table('configuracion_carnets')->update(['valor_reposicion' => 15000]);
        // Quién lleva carnet se decide por perfiles.tipo, no por el número de perfil.
        Schema::create('perfiles', function (Blueprint $t) {
            $t->integer('id_perfil');
            $t->string('tipo');
        });
        DB::table('perfiles')->insert([
            ['id_perfil' => 16, 'tipo' => 'ESTUDIANTE'],
            ['id_perfil' => 6, 'tipo' => 'ACUDIENTE'],
        ]);

        DB::table('usuarios')->insert([
            ['id_user' => 1, 'nombre' => 'Ana', 'apellido' => null, 'perfil' => 16, 'estado' => 'activo'],
            ['id_user' => 2, 'nombre' => 'Acudiente', 'apellido' => null, 'perfil' => 6, 'estado' => 'activo'], // no lleva carnet
            ['id_user' => 3, 'nombre' => 'Beto', 'apellido' => null, 'perfil' => 16, 'estado' => 'activo'], // aún sin carnet impreso
        ]);
        DB::table('carnets')->insert(['id_user' => 1, 'estado' => 'ENTREGADO']);

        // Los correos tienen su propio test (CarnetAvisosTest).
        $this->mock(CarnetAvisos::class)->shouldIgnoreMissing();
        $this->servicio = app(CarnetService::class);
    }

    public function test_una_sola_solicitud_pendiente_por_persona(): void
    {
        $this->assertFalse($this->servicio->solicitar(1, 'PERDIDA', 'Se le cayó', 1)['error']);

        $repetida = $this->servicio->solicitar(1, 'DANO', null, 1);
        $this->assertTrue($repetida['error']);
        $this->assertSame(1, DB::table('carnet_solicitudes')->count());
    }

    public function test_no_se_pide_carnet_para_quien_no_lo_lleva(): void
    {
        $this->assertTrue($this->servicio->solicitar(2, 'PERDIDA', null, 2)['error']);
    }

    public function test_sin_primer_carnet_impreso_no_se_solicita(): void
    {
        $r = $this->servicio->solicitar(3, 'PERDIDA', null, 3);

        $this->assertTrue($r['error']);
        $this->assertStringContainsString('primer carnet', $r['message']);
        $this->assertSame(0, DB::table('carnet_solicitudes')->count());
    }

    public function test_reportar_solo_estudiantes_y_seguimiento_de_quien_reporto(): void
    {
        // Opción 230: solo se reporta a estudiantes activos (el acudiente no lleva carnet).
        $this->assertTrue($this->servicio->esEstudiante(1));
        $this->assertFalse($this->servicio->esEstudiante(2));

        $mia = $this->servicio->solicitar(1, 'PERDIDA', null, 9)['data']['id'];
        DB::table('carnets')->insert(['id_user' => 3, 'estado' => 'ENTREGADO']);
        $this->servicio->solicitar(3, 'DANO', null, 1); // la pidió otro

        $reportadas = collect($this->servicio->seguimiento(null, 50, 9)['data']);
        $this->assertSame([$mia], $reportadas->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_sin_valor_definido_no_se_acepta_y_con_valor_queda_por_pagar(): void
    {
        DB::table('configuracion_carnets')->update(['valor_reposicion' => null]);
        $this->assertStringContainsString('valor de la reposición', $this->servicio->solicitar(1, 'PERDIDA', null, 1)['message']);

        $this->servicio->cambiarValorReposicion(15000);
        $id = $this->servicio->solicitar(1, 'PERDIDA', null, 1)['data']['id'];
        $this->servicio->cambiarValorReposicion(20000); // la solicitud ya creada conserva su valor

        $s = DB::table('carnet_solicitudes')->find($id);
        $this->assertSame(15000, (int) $s->valor);
        $this->assertSame('POR_PAGAR', $s->pago);
    }

    public function test_pago_y_exencion_solo_sobre_una_por_pagar_y_pagada_no_se_rechaza(): void
    {
        $id = $this->servicio->solicitar(1, 'DANO', null, 1)['data']['id'];
        // Por pagar no se atiende: se cerraría sin cobro y dejaría imprimir.
        $this->assertTrue($this->servicio->responderSolicitud($id, 'ATENDIDA', null, 9)['error']);
        // Rechazarla pide la razón (todo rechazo).
        $this->assertStringContainsString('razón', $this->servicio->responderSolicitud($id, 'RECHAZADA', '  ', 9)['message']);
        $this->assertSame('PENDIENTE', DB::table('carnet_solicitudes')->where('id', $id)->value('estado'));

        // El número del comprobante lo asigna el servidor; la respuesta trae lo que se dibuja en él.
        $pago = $this->servicio->registrarPago($id, 'PAGADO', null, 9);
        $numero = sprintf('CR-%06d', $id);
        $this->assertFalse($pago['error']);
        $this->assertSame([$numero, 'Ana', 15000], [$pago['data']->pago_recibo, $pago['data']->nombre, (int) $pago['data']->valor]);
        $this->assertSame($numero, DB::table('carnet_solicitudes')->where('id', $id)->value('pago_recibo'));
        $this->assertTrue($this->servicio->registrarPago($id, 'EXENTO', 'Error del colegio', 9)['error']); // ya no está por pagar

        $rechazo = $this->servicio->responderSolicitud($id, 'RECHAZADA', null, 9);
        $this->assertTrue($rechazo['error']);
        $this->assertSame('PENDIENTE', DB::table('carnet_solicitudes')->where('id', $id)->value('estado'));
        $this->assertFalse($this->servicio->responderSolicitud($id, 'ATENDIDA', null, 9)['error']);
    }

    public function test_rechazar_una_exenta_tambien_pide_la_razon(): void
    {
        $id = $this->servicio->solicitar(1, 'PERDIDA', null, 1)['data']['id'];
        $this->servicio->registrarPago($id, 'EXENTO', 'Error del colegio', 9);

        $this->assertTrue($this->servicio->responderSolicitud($id, 'RECHAZADA', null, 9)['error']);
        $this->assertFalse($this->servicio->responderSolicitud($id, 'RECHAZADA', 'Apareció el carnet', 9)['error']);
        $this->assertSame('Apareció el carnet', DB::table('carnet_solicitudes')->where('id', $id)->value('respuesta'));
    }

    public function test_al_emitir_se_atienden_solo_los_reportes_marcados(): void
    {
        DB::table('carnets')->insert(['id_user' => 3, 'estado' => 'ENTREGADO']);
        $deAna = $this->servicio->solicitar(1, 'DANO', null, 1)['data']['id'];
        $deBeto = $this->servicio->solicitar(3, 'PERDIDA', null, 3)['data']['id'];
        $estado = fn ($id) => DB::table('carnet_solicitudes')->where('id', $id)->value('estado');

        // Lista vacía: ninguno.
        $this->assertSame([], $this->servicio->atenderAlEmitir([1, 3], [], null, 9));
        $this->assertSame(['PENDIENTE', 'PENDIENTE'], [$estado($deAna), $estado($deBeto)]);

        // Algunos: solo esos, con la respuesta (o "Carnet emitido").
        $this->assertSame([$deAna], $this->servicio->atenderAlEmitir([1, 3], [$deAna], 'Entregado en coordinación', 9));
        $this->assertSame(['ATENDIDA', 'PENDIENTE'], [$estado($deAna), $estado($deBeto)]);
        $this->assertSame('Entregado en coordinación', DB::table('carnet_solicitudes')->where('id', $deAna)->value('respuesta'));

        // Sin el campo (cliente anterior): todos los pendientes de esas personas.
        $this->assertSame([$deBeto], $this->servicio->atenderAlEmitir([1, 3], null, null, 9));
        $this->assertSame('Carnet emitido', DB::table('carnet_solicitudes')->where('id', $deBeto)->value('respuesta'));
    }

    public function test_un_pago_confirmado_en_medio_no_termina_rechazado(): void
    {
        $id = $this->servicio->solicitar(1, 'PERDIDA', null, 1)['data']['id'];
        // La asistente confirma el pago justo después de que el rechazo leyó "por pagar" y antes de que
        // escriba: se simula al terminar esa lectura. La escritura ya no la encuentra rechazable.
        $hecho = false;
        DB::listen(function ($consulta) use (&$hecho, $id) {
            if (! $hecho && str_starts_with($consulta->sql, 'select "pago" from "carnet_solicitudes"')) {
                $hecho = true;
                DB::table('carnet_solicitudes')->where('id', $id)->update(['pago' => 'PAGADO', 'pago_recibo' => 'R-7']);
            }
        });

        $r = $this->servicio->responderSolicitud($id, 'RECHAZADA', 'Ya no lo necesita', 9);

        $this->assertTrue($hecho, 'la lectura del pago debió ocurrir');
        $this->assertStringContainsString('se acaba de pagar', $r['message']);

        $this->assertTrue($r['error']);
        $this->assertSame('PENDIENTE', DB::table('carnet_solicitudes')->where('id', $id)->value('estado'));
    }

    public function test_relacion_de_pagos_solo_pagados_y_exentos_del_rango(): void
    {
        DB::table('carnets')->insert(['id_user' => 3, 'estado' => 'ENTREGADO']);
        $pagada = $this->servicio->solicitar(1, 'PERDIDA', null, 1)['data']['id'];
        $exenta = $this->servicio->solicitar(3, 'DANO', null, 3)['data']['id'];
        $this->servicio->registrarPago($pagada, 'PAGADO', null, 9);
        $this->servicio->registrarPago($exenta, 'EXENTO', 'Error del colegio', 9);
        // Otra por pagar (no sale) y un pago fuera del rango.
        DB::table('carnet_solicitudes')->where('id', $exenta)->update(['pago_fecha' => '2026-11-30 23:59:59']);
        DB::table('carnet_solicitudes')->where('id', $pagada)->update(['pago_fecha' => '2026-12-01 00:00:00']);

        $hoy = $this->servicio->pagosRegistrados('2026-12-01', '2026-12-31')['data'];
        $this->assertSame([$pagada], collect($hoy)->pluck('id')->map(fn ($v) => (int) $v)->all()); // el límite inferior se incluye

        $todo = collect($this->servicio->pagosRegistrados('2026-11-30', '2026-12-01')['data']);
        $this->assertSame(['EXENTO', 'PAGADO'], $todo->pluck('pago')->all()); // del más antiguo al más reciente
    }

    public function test_responder_cierra_la_pendiente_una_sola_vez_y_queda_en_el_seguimiento(): void
    {
        $id = $this->servicio->solicitar(1, 'CAMBIO_DATOS', null, 1)['data']['id'];

        $this->assertFalse($this->servicio->responderSolicitud($id, 'RECHAZADA', 'Datos iguales', 9)['error']);
        $this->assertTrue($this->servicio->responderSolicitud($id, 'ATENDIDA', null, 9)['error']);

        // Ya sin pendiente, se puede volver a pedir; el seguimiento trae las dos, la nueva primero.
        $nueva = $this->servicio->solicitar(1, 'PERDIDA', null, 1)['data']['id'];
        $seguimiento = collect($this->servicio->seguimiento([1])['data']);

        $this->assertSame([$nueva, $id], $seguimiento->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['PENDIENTE', 'RECHAZADA'], $seguimiento->pluck('estado')->all());
        $this->assertSame('Datos iguales', $seguimiento->last()->respuesta);
    }
}
