<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índice en `fotos_curso_fotos.ruta` (2026-12-01). Las fotos del curso pasan por Laravel y cada
 * miniatura busca su foto por la ruta para autorizarla (AutorizacionDocumentos::fotoCurso): sin
 * índice, cada petición recorría la tabla completa (EXPLAIN: type=ALL), y crece con cada foto
 * publicada. Solo agrega el índice (sin cambiar datos); se omite si ya existe.
 */
return new class extends Migration
{
    private const NOMBRE = 'fotos_curso_fotos_ruta_index';

    public function up(): void
    {
        if (! Schema::hasIndex('fotos_curso_fotos', ['ruta'])) {
            Schema::table('fotos_curso_fotos', fn (Blueprint $t) => $t->index('ruta', self::NOMBRE));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('fotos_curso_fotos', self::NOMBRE)) {
            Schema::table('fotos_curso_fotos', fn (Blueprint $t) => $t->dropIndex(self::NOMBRE));
        }
    }
};
