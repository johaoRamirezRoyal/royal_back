<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un bloque con asistencia tomada se retira en vez de borrarse (HorarioClase::quitar): la
 * asistencia se busca a través de su bloque y sin él desaparecía de las consultas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('academico_horario_clase', 'deleted_at')) {
            Schema::table('academico_horario_clase', fn (Blueprint $table) => $table->softDeletes());
        }
    }

    public function down(): void
    {
        Schema::table('academico_horario_clase', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
