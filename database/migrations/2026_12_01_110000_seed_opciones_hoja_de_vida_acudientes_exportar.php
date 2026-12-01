<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opciones que acompañan a la 225 «Hoja de vida — Consultar estudiantes» (módulo 15, Gestión
 * Convivencial), sin grants automáticos (se otorgan en /permisos; el Super Admin ya las recibe):
 * - 226 «Hoja de vida — Consultar acudientes»: los acudientes del estudiante con todos sus datos.
 * - 227 «Hoja de vida — Exportar a Excel»: la exportación del listado (la hoja de acudientes pide
 *   también la 226).
 */
return new class extends Migration
{
    private const MODULO = 15; // Gestión Convivencial

    private const OPCIONES = [
        226 => 'Hoja de vida — Consultar acudientes',
        227 => 'Hoja de vida — Exportar a Excel',
    ];

    public function up(): void
    {
        foreach (self::OPCIONES as $id => $nombre) {
            $existente = DB::table('cron_opciones')->where('id', $id)->value('nombre');

            if ($existente !== null && $existente !== $nombre) {
                throw new RuntimeException("cron_opciones.id {$id} ya está ocupado por \"{$existente}\". Ajusta el id aquí y en App\\Support\\Permiso.");
            }

            if ($existente === null) {
                DB::table('cron_opciones')->insert([
                    'id' => $id, 'nombre' => $nombre, 'id_modulo' => self::MODULO, 'activo' => 1, 'fechareg' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('cron_permisos')->whereIn('id_opcion', array_keys(self::OPCIONES))->delete();
        DB::table('cron_opciones')->whereIn('id', array_keys(self::OPCIONES))->delete();
    }
};
