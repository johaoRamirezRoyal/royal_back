<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobro de la reposición de carnets. `configuracion_carnets` (singleton, id=1, como
 * configuracion_reservas): `valor_reposicion`, un solo valor estándar en pesos; null = aún sin
 * definir, y mientras tanto no se aceptan solicitudes. En `carnet_solicitudes`, el cobro de cada una:
 * `valor` (el vigente al pedirla, no cambia si cambia la tarifa), `pago` POR_PAGAR → PAGADO
 * (con recibo) | EXENTO (con motivo), cuándo y quién lo registró. Las solicitudes anteriores quedan
 * con `pago` null: no tienen cobro ni bloquean la impresión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuracion_carnets', function (Blueprint $table) {
            $table->integer('id')->autoIncrement(); // autoIncrement ya es la clave primaria
            $table->unsignedInteger('valor_reposicion')->nullable();
            $table->timestamp('fecha_updated')->nullable();
        });
        DB::table('configuracion_carnets')->insert(['id' => 1]);

        Schema::table('carnet_solicitudes', function (Blueprint $table) {
            $table->unsignedInteger('valor')->nullable();
            $table->enum('pago', ['POR_PAGAR', 'PAGADO', 'EXENTO'])->nullable()->index();
            $table->string('pago_recibo', 60)->nullable();
            $table->string('pago_motivo', 255)->nullable();
            $table->dateTime('pago_fecha')->nullable();
            $table->unsignedInteger('id_pago')->nullable(); // quién confirmó el pago o la exención
        });
    }

    public function down(): void
    {
        Schema::table('carnet_solicitudes', function (Blueprint $table) {
            $table->dropIndex(['pago']);
            $table->dropColumn(['valor', 'pago', 'pago_recibo', 'pago_motivo', 'pago_fecha', 'id_pago']);
        });
        Schema::dropIfExists('configuracion_carnets');
    }
};
