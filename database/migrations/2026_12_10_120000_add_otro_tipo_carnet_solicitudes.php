<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tipo de solicitud de carnet «OTRO» (CarnetService::TIPOS_SOLICITUD): con él la observación es
 * obligatoria (CarnetSolicitudController::store). Solo MySQL: el enum se amplía con MODIFY; en los
 * tests (sqlite) la tabla se crea desde la migración original.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE carnet_solicitudes MODIFY tipo ENUM('PRIMERA_VEZ', 'PERDIDA', 'DANO', 'CAMBIO_DATOS', 'OTRO') NOT NULL");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // Las de tipo OTRO no caben en el enum anterior: se pasan a CAMBIO_DATOS antes de quitarlo.
        DB::table('carnet_solicitudes')->where('tipo', 'OTRO')->update(['tipo' => 'CAMBIO_DATOS']);
        DB::statement("ALTER TABLE carnet_solicitudes MODIFY tipo ENUM('PRIMERA_VEZ', 'PERDIDA', 'DANO', 'CAMBIO_DATOS') NOT NULL");
    }
};
