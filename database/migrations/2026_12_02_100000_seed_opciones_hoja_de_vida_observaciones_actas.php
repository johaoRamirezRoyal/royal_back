<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pestañas de la hoja de vida del estudiante (módulo 15, Gestión Convivencial), sin grants
 * automáticos (se otorgan en /permisos; el Super Admin ya las recibe). Cada una, sola, abre la
 * lista de todos los estudiantes y su pestaña, solo lectura y de un estudiante a la vez; no
 * abren los módulos de Observaciones ni de Registro de actas:
 * - 228 «Hoja de vida — Consultar observaciones»: todas las observaciones del estudiante.
 * - 229 «Hoja de vida — Consultar actas»: todas las actas del estudiante.
 */
return new class extends Migration
{
    private const MODULO = 15; // Gestión Convivencial

    private const OPCIONES = [
        228 => 'Hoja de vida — Consultar observaciones',
        229 => 'Hoja de vida — Consultar actas',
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
