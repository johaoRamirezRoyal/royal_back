<?php

use App\Enums\TipoPerfil;
use App\Models\Usuarios\Perfil;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Carga inicial de entregas: los estudiantes activos con foto de carnet ya recibieron su carnet
 * (impreso fuera del sistema o sin registrar la entrega). Para cada uno:
 * - sin ningún carnet: se crea la versión 1 ya ENTREGADA;
 * - con el último carnet por entregar (IMPRESO o REIMPRESO): pasa a ENTREGADO.
 * Los que ya están ENTREGADOS, PERDIDOS o ANULADOS no se tocan, ni sus solicitudes.
 *
 * Cada cambio deja su movimiento en `carnet_movimientos` con la observación MARCA y sin usuario
 * (lo hizo el sistema): así el historial lo explica y `down()` sabe qué revertir.
 */
return new class extends Migration
{
    public const MARCA = 'Entrega registrada en la carga inicial (estudiante con foto)';

    /** `carnets.id_usuario_emite` no admite null: 0 = el sistema (el historial lo muestra sin nombre). */
    private const SISTEMA = 0;

    public function up(): void
    {
        $ahora = now();
        $conFoto = DB::table('usuarios')
            ->where('estado', 'activo')
            ->whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))
            ->whereNotNull('foto_carnet')->where('foto_carnet', '<>', '')
            ->pluck('id_user');

        DB::transaction(function () use ($conFoto, $ahora) {
            $conCarnet = DB::table('carnets')->whereIn('id_user', $conFoto)->distinct()->pluck('id_user');
            $ultimos = DB::table('carnets')->selectRaw('MAX(id) AS id')->whereIn('id_user', $conFoto)->groupBy('id_user')->pluck('id');

            // Por entregar → ENTREGADO.
            $porEntregar = DB::table('carnets')->whereIn('id', $ultimos)->whereIn('estado', ['IMPRESO', 'REIMPRESO'])->pluck('id');
            foreach ($porEntregar->chunk(500) as $ids) {
                DB::table('carnets')->whereIn('id', $ids)->update([
                    'estado' => 'ENTREGADO', 'fecha_entrega' => $ahora, 'fecha_estado' => $ahora, 'observacion' => self::MARCA, 'id_usuario_estado' => null,
                ]);
            }

            // Sin carnet → versión 1 ENTREGADA.
            $sinCarnet = $conFoto->diff($conCarnet)->values();
            foreach ($sinCarnet->chunk(500) as $ids) {
                DB::table('carnets')->insert($ids->map(fn ($id) => [
                    'id_user' => $id, 'version' => 1, 'estado' => 'ENTREGADO', 'fecha_emision' => $ahora, 'fecha_entrega' => $ahora,
                    'fecha_estado' => $ahora, 'observacion' => self::MARCA, 'id_usuario_emite' => self::SISTEMA, 'id_usuario_estado' => null,
                ])->all());
            }

            // Un movimiento ENTREGADO por cada carnet tocado (los dos grupos llevan la marca y esta fecha).
            $tocados = DB::table('carnets')->where('observacion', self::MARCA)->where('fecha_estado', $ahora)->pluck('id');
            foreach ($tocados->chunk(500) as $ids) {
                DB::table('carnet_movimientos')->insert($ids->map(fn ($id) => [
                    'id_carnet' => $id, 'estado' => 'ENTREGADO', 'fecha' => $ahora, 'id_usuario' => null, 'observacion' => self::MARCA,
                ])->all());
            }
        });
    }

    /**
     * Revierte con los movimientos de la marca: el carnet creado aquí (sin movimientos anteriores) se
     * borra (sus movimientos caen en cascada); el que estaba por entregar vuelve a su estado anterior.
     * Su `observacion` previa no se guardó: queda en null.
     */
    public function down(): void
    {
        DB::transaction(function () {
            $idsCarnet = DB::table('carnet_movimientos')->where('observacion', self::MARCA)->pluck('id_carnet')->unique();

            foreach ($idsCarnet as $idCarnet) {
                $anterior = DB::table('carnet_movimientos')
                    ->where('id_carnet', $idCarnet)
                    ->where(fn ($q) => $q->whereNull('observacion')->orWhere('observacion', '<>', self::MARCA))
                    ->orderByDesc('id')->first();

                if (! $anterior) {
                    DB::table('carnet_movimientos')->where('id_carnet', $idCarnet)->delete();
                    DB::table('carnets')->where('id', $idCarnet)->delete();
                    continue;
                }

                DB::table('carnet_movimientos')->where('id_carnet', $idCarnet)->where('observacion', self::MARCA)->delete();
                DB::table('carnets')->where('id', $idCarnet)->update([
                    'estado' => $anterior->estado, 'fecha_entrega' => null, 'fecha_estado' => null, 'observacion' => null, 'id_usuario_estado' => null,
                ]);
            }
        });
    }
};
