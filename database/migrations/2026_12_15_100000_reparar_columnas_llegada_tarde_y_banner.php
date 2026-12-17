<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega las columnas de 2026_09_21_160000 (asistencia_gestion) en las bases donde esa migración
 * figura como corrida en `migrations` pero su DDL nunca se ejecutó: `migrate` no la reintenta.
 * Donde ya existen, no hace nada.
 *
 * El nombre menciona el banner porque su primera versión también tocaba `banner_informativo`. Era
 * un error: esa tabla vive en `admin_management` y fallaba en los colegios que no la tienen. No se
 * renombra porque ya pudo quedar registrada en alguna base.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('asistencia_gestion', 'correo_llegada_tarde')) {
            Schema::table('asistencia_gestion', fn (Blueprint $table) => $table->string('correo_llegada_tarde', 20)->nullable());
        }

        if (! Schema::hasColumn('asistencia_gestion', 'correo_llegada_tarde_at')) {
            Schema::table('asistencia_gestion', fn (Blueprint $table) => $table->dateTime('correo_llegada_tarde_at')->nullable());
        }
    }

    public function down(): void
    {
        // Las columnas son de la migración original: su down() las quita.
    }
};
