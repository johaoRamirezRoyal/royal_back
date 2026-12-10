<?php

namespace Tests\Unit\Carnets;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migración 2026_12_10_130000_marcar_carnets_entregados_estudiantes_con_foto: a quién marca como
 * ENTREGADO, a quién no toca y que down() deja todo como estaba. sqlite en memoria.
 */
class CargaInicialEntregadosTest extends TestCase
{
    private object $migracion;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.pruebas' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'database.default' => 'pruebas',
            'cache.default' => 'array',
        ]);
        DB::purge('pruebas');
        // Salvaguarda: esta prueba crea tablas; jamás sobre una base real.
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        Schema::create('perfiles', function (Blueprint $t) {
            $t->integer('id_perfil');
            $t->string('tipo');
        });
        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id_user');
            $t->integer('perfil');
            $t->string('estado');
            $t->string('foto_carnet')->nullable();
        });
        Schema::create('carnets', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('id_user');
            $t->unsignedSmallInteger('version');
            $t->string('estado');
            $t->dateTime('fecha_emision');
            $t->dateTime('fecha_entrega')->nullable();
            $t->dateTime('fecha_estado')->nullable();
            $t->string('observacion')->nullable();
            $t->unsignedInteger('id_usuario_emite');
            $t->unsignedInteger('id_usuario_estado')->nullable();
        });
        Schema::create('carnet_movimientos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_carnet');
            $t->string('estado');
            $t->dateTime('fecha');
            $t->unsignedInteger('id_usuario')->nullable();
            $t->string('observacion')->nullable();
        });

        DB::table('perfiles')->insert([['id_perfil' => 16, 'tipo' => 'ESTUDIANTE'], ['id_perfil' => 3, 'tipo' => 'DOCENTE']]);
        DB::table('usuarios')->insert([
            ['id_user' => 1, 'perfil' => 16, 'estado' => 'activo', 'foto_carnet' => 'a.png'],   // sin carnet → v1 ENTREGADO
            ['id_user' => 2, 'perfil' => 16, 'estado' => 'activo', 'foto_carnet' => 'b.png'],   // IMPRESO → ENTREGADO
            ['id_user' => 3, 'perfil' => 16, 'estado' => 'activo', 'foto_carnet' => 'c.png'],   // PERDIDO: no se toca
            ['id_user' => 4, 'perfil' => 16, 'estado' => 'activo', 'foto_carnet' => ''],        // sin foto
            ['id_user' => 5, 'perfil' => 16, 'estado' => 'inactivo', 'foto_carnet' => 'e.png'], // inactivo
            ['id_user' => 6, 'perfil' => 3, 'estado' => 'activo', 'foto_carnet' => 'f.png'],    // docente
        ]);
        $hace = '2026-11-01 08:00:00';
        DB::table('carnets')->insert([
            ['id' => 10, 'id_user' => 2, 'version' => 1, 'estado' => 'IMPRESO', 'fecha_emision' => $hace, 'fecha_entrega' => null, 'fecha_estado' => null, 'observacion' => null, 'id_usuario_emite' => 9, 'id_usuario_estado' => null],
            ['id' => 11, 'id_user' => 3, 'version' => 1, 'estado' => 'PERDIDO', 'fecha_emision' => $hace, 'fecha_entrega' => null, 'fecha_estado' => $hace, 'observacion' => 'Se perdió', 'id_usuario_emite' => 9, 'id_usuario_estado' => 9],
        ]);
        DB::table('carnet_movimientos')->insert([
            ['id_carnet' => 10, 'estado' => 'IMPRESO', 'fecha' => $hace, 'id_usuario' => 9, 'observacion' => null],
            ['id_carnet' => 11, 'estado' => 'PERDIDO', 'fecha' => $hace, 'id_usuario' => 9, 'observacion' => 'Se perdió'],
        ]);

        $this->migracion = require database_path('migrations/2026_12_10_130000_marcar_carnets_entregados_estudiantes_con_foto.php');
    }

    private function estados(): array
    {
        return DB::table('carnets')->orderBy('id_user')->pluck('estado', 'id_user')->all();
    }

    public function test_marca_entregados_solo_a_estudiantes_activos_con_foto_y_down_lo_revierte(): void
    {
        $this->migracion->up();

        $this->assertSame([1 => 'ENTREGADO', 2 => 'ENTREGADO', 3 => 'PERDIDO'], $this->estados());
        $nuevo = DB::table('carnets')->where('id_user', 1)->first();
        $this->assertSame(1, (int) $nuevo->version);
        $this->assertNotNull($nuevo->fecha_entrega);
        $this->assertNotNull(DB::table('carnets')->where('id', 10)->value('fecha_entrega'));
        // Un movimiento ENTREGADO por cada carnet tocado.
        $this->assertSame(2, DB::table('carnet_movimientos')->where('estado', 'ENTREGADO')->count());

        $this->migracion->down();

        $this->assertSame([2 => 'IMPRESO', 3 => 'PERDIDO'], $this->estados());
        $this->assertNull(DB::table('carnets')->where('id', 10)->value('fecha_entrega'));
        $this->assertSame(2, DB::table('carnet_movimientos')->count());
    }
}
