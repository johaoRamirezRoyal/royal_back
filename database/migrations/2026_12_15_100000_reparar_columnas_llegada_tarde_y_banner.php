<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega las columnas de 2026_09_21_160000 (asistencia_gestion) y 2026_09_17_120000
 * (banner_informativo) en las bases donde esas migraciones figuran como corridas en
 * `migrations` pero su DDL nunca se ejecutó: `migrate` no las reintenta. Donde ya existen, no
 * hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->agregarFaltantes('asistencia_gestion', [
            'correo_llegada_tarde' => fn (Blueprint $table) => $table->string('correo_llegada_tarde', 20)->nullable(),
            'correo_llegada_tarde_at' => fn (Blueprint $table) => $table->dateTime('correo_llegada_tarde_at')->nullable(),
        ]);

        $this->agregarFaltantes('banner_informativo', [
            'enviar_correo' => fn (Blueprint $table) => $table->boolean('enviar_correo')->default(false),
            'destinatario_correo' => fn (Blueprint $table) => $table->string('destinatario_correo', 190)->nullable(),
            'mostrar_modal' => fn (Blueprint $table) => $table->boolean('mostrar_modal')->default(false),
        ]);
    }

    public function down(): void
    {
        // Las columnas son de las migraciones originales: su down() las quita.
    }

    /** @param  array<string, Closure(Blueprint): mixed>  $columnas */
    private function agregarFaltantes(string $tabla, array $columnas): void
    {
        $faltantes = array_filter($columnas, fn (string $columna) => ! Schema::hasColumn($tabla, $columna), ARRAY_FILTER_USE_KEY);

        if ($faltantes === []) {
            return;
        }

        Schema::table($tabla, function (Blueprint $table) use ($faltantes) {
            foreach ($faltantes as $agregar) {
                $agregar($table);
            }
        });
    }
};
