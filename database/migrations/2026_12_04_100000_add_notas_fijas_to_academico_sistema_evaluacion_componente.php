<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas cuantitativas: componentes con columnas fijas (decisión del colegio, 2026-12-04). Con
 * `notas_fijas` (lista de descripciones), la institución define las notas del componente: toda planilla
 * nueva las trae creadas y el docente califica en ellas pero no agrega, edita ni quita columnas ahí.
 * null = las crea el docente (como hasta ahora).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->json('notas_fijas')->nullable()->after('minimo_notas');
        });
    }

    public function down(): void
    {
        Schema::table('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->dropColumn('notas_fijas');
        });
    }
};
