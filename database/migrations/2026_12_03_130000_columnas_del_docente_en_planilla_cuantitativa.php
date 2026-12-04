<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas cuantitativas: el docente crea las notas (columnas) de su planilla (decisión del colegio,
 * 2026-12-03). Ver docs/contexto/modulos/notas.md.
 *
 * - academico_actividad: `descripcion` (qué es la nota, la escribe el docente) y `fecha` opcional.
 *   Las columnas que ya existían quedan sin descripción ("Nota 1"...): el docente se la pone.
 * - academico_sistema_evaluacion_componente: `cantidad_notas` (columnas con que arrancaba la
 *   planilla) se reemplaza por `minimo_notas` (opcional): la planilla avisa si el docente creó menos.
 *   No se copia el valor: eran columnas iniciales, no un mínimo del SIEE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academico_actividad', function (Blueprint $table) {
            $table->string('descripcion', 120)->nullable()->after('nombre');
            $table->date('fecha')->nullable()->after('descripcion');
        });

        Schema::table('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->unsignedTinyInteger('minimo_notas')->nullable()->after('porcentaje');
        });
        Schema::table('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->dropColumn('cantidad_notas');
        });
    }

    public function down(): void
    {
        Schema::table('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->unsignedTinyInteger('cantidad_notas')->default(1)->after('porcentaje');
        });
        Schema::table('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->dropColumn('minimo_notas');
        });
        Schema::table('academico_actividad', function (Blueprint $table) {
            $table->dropColumn(['descripcion', 'fecha']);
        });
    }
};
