<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para las consultas de Acudientes y Hoja de vida (2026-12-01). `estudiantes_padres` solo
 * tenía la clave primaria: el conteo de hijos de cada acudiente (subconsulta correlacionada de la
 * lista), los hijos de una página, el filtro por curso, la búsqueda por hijo y los acudientes de
 * la hoja de vida y su exportación recorrían la tabla completa (EXPLAIN: type=ALL). En `usuarios`,
 * filtrar por perfil/estado y por curso también la recorría entera.
 * Solo agrega índices (sin cambiar datos); cada uno se omite si ya existe.
 */
return new class extends Migration
{
    private const INDICES = [
        'estudiantes_padres' => [
            'estudiantes_padres_id_acudiente_activo_index' => ['id_acudiente', 'activo'],
            'estudiantes_padres_id_estudiante_activo_index' => ['id_estudiante', 'activo'],
        ],
        'usuarios' => [
            'usuarios_perfil_estado_index' => ['perfil', 'estado'],
            'usuarios_id_curso_index' => ['id_curso'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDICES as $tabla => $indices) {
            foreach ($indices as $nombre => $columnas) {
                if (! Schema::hasIndex($tabla, $columnas)) {
                    Schema::table($tabla, fn (Blueprint $t) => $t->index($columnas, $nombre));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDICES as $tabla => $indices) {
            foreach ($indices as $nombre => $columnas) {
                if (Schema::hasIndex($tabla, $nombre)) {
                    Schema::table($tabla, fn (Blueprint $t) => $t->dropIndex($nombre));
                }
            }
        }
    }
};
