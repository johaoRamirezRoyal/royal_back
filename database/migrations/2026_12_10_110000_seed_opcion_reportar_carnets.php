<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opción 230 "Carnets — Reportar carnets de estudiantes" (módulo 10, Carnet): la coordinación
 * pide el carnet de cualquier estudiante activo (pérdida, daño, cambio de datos), como el director
 * de grupo lo hace en Mi curso con la 147, y sigue las que pidió. Las atiende quien tiene la 144.
 * Ver CarnetSolicitudController.
 *
 * Sin grants automáticos: se otorga en /permisos (el Super Admin ya la recibe). Id explícito:
 * si ya está ocupado por otra cosa, la migración falla en vez de usar otro en silencio.
 */
return new class extends Migration
{
    private const ID_OPCION = 230;

    private const NOMBRE = 'Carnets — Reportar carnets de estudiantes';

    private const ID_MODULO = 10;

    public function up(): void
    {
        $existente = DB::table('cron_opciones')->where('id', self::ID_OPCION)->value('nombre');

        if ($existente !== null && $existente !== self::NOMBRE) {
            throw new RuntimeException(sprintf(
                'cron_opciones.id %d ya está ocupado por "%s". Ajusta el id aquí, en App\Support\Permiso y en el frontend.',
                self::ID_OPCION,
                $existente,
            ));
        }

        if ($existente === null) {
            DB::table('cron_opciones')->insert([
                'id' => self::ID_OPCION,
                'nombre' => self::NOMBRE,
                'id_modulo' => self::ID_MODULO,
                'activo' => 1,
                'fechareg' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('cron_permisos')->where('id_opcion', self::ID_OPCION)->delete();
        DB::table('cron_opciones')->where('id', self::ID_OPCION)->where('nombre', self::NOMBRE)->delete();
    }
};
