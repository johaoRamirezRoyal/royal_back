<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opción 225 «Hoja de vida — Consultar estudiantes» (módulo 15, Gestión Convivencial): ver la
 * hoja de vida de cualquier estudiante activo y la información de sus docentes (director de
 * grupo y docentes de la carga académica de su curso). Solo lectura: no da Observaciones ni
 * Actas. Sin grants automáticos: se otorga en /permisos (el Super Admin ya la recibe).
 * Id después de la 224 (Catálogos de usuarios); 176–179 son de Cafetería (feat/cafeteria).
 */
return new class extends Migration
{
    private const ID = 225;
    private const NOMBRE = 'Hoja de vida — Consultar estudiantes';
    private const MODULO = 15; // Gestión Convivencial

    public function up(): void
    {
        $existente = DB::table('cron_opciones')->where('id', self::ID)->value('nombre');

        if ($existente !== null && $existente !== self::NOMBRE) {
            throw new RuntimeException('cron_opciones.id ' . self::ID . " ya está ocupado por \"{$existente}\". Ajusta el id aquí y en App\\Support\\Permiso.");
        }

        if ($existente === null) {
            DB::table('cron_opciones')->insert([
                'id' => self::ID, 'nombre' => self::NOMBRE, 'id_modulo' => self::MODULO, 'activo' => 1, 'fechareg' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('cron_permisos')->where('id_opcion', self::ID)->delete();
        DB::table('cron_opciones')->where('id', self::ID)->delete();
    }
};
