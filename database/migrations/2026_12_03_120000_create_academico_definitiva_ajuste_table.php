<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas cuantitativas, fase 4: ajuste de coordinación (154 del nivel) a la definitiva de un
 * estudiante en una planilla (curso + asignatura + periodo). Final = ajuste ?? definitiva calculada.
 * El motivo es obligatorio; cada cambio queda en academico_nota_cuantitativa_historial (AJUSTE).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academico_definitiva_ajuste', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_planilla');
            $table->foreign('id_planilla')->references('id')->on('academico_planilla_cuantitativa');
            $table->integer('id_estudiante');
            $table->foreign('id_estudiante')->references('id_user')->on('usuarios');
            $table->decimal('valor', 6, 2);
            $table->string('motivo', 500);
            $table->integer('id_usuario');
            $table->foreign('id_usuario')->references('id_user')->on('usuarios');
            $table->timestamps();

            $table->unique(['id_planilla', 'id_estudiante'], 'uq_definitiva_ajuste');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academico_definitiva_ajuste');
    }
};
