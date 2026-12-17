<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opciones 231 y 232 (módulo 10, Carnet): confirmar el pago de las reposiciones de carnet o
 * exentarlas. Lo hace quien recibe el pago (la asistente de nivel), no quien imprime (144). La 231
 * solo sobre estudiantes de su nivel (usuarios.id_nivel / id_nivel_2 contra el nivel del curso); la
 * 232, todos. Ver CarnetSolicitudController.
 *
 * Sin grants automáticos: se otorgan en /permisos (el Super Admin ya las recibe). Ids explícitos:
 * si alguno ya está ocupado por otra cosa, la migración falla en vez de usar otro en silencio.
 */
return new class extends Migration
{
    private const OPCIONES = [
        231 => 'Carnets — Confirmar pago de reposiciones (su nivel)',
        232 => 'Carnets — Confirmar pago de reposiciones (todos los niveles)',
    ];

    private const ID_MODULO = 10;

    public function up(): void
    {
        foreach (self::OPCIONES as $id => $nombre) {
            $existente = DB::table('cron_opciones')->where('id', $id)->value('nombre');

            if ($existente !== null && $existente !== $nombre) {
                throw new RuntimeException(sprintf(
                    'cron_opciones.id %d ya está ocupado por "%s". Ajusta el id aquí, en App\Support\Permiso y en el frontend.',
                    $id,
                    $existente,
                ));
            }

            if ($existente === null) {
                DB::table('cron_opciones')->insert([
                    'id' => $id, 'nombre' => $nombre, 'id_modulo' => self::ID_MODULO, 'activo' => 1, 'fechareg' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::OPCIONES as $id => $nombre) {
            DB::table('cron_permisos')->where('id_opcion', $id)->delete();
            DB::table('cron_opciones')->where('id', $id)->where('nombre', $nombre)->delete();
        }
    }
};
