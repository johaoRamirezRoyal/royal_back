<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres más generales para las opciones de notas (2026-12-10): con las notas cuantitativas ya no
 * son solo de referentes (p. ej. la 154 también ajusta definitivas numéricas y cierra el periodo
 * en niveles sin referentes). Solo cambia el nombre: los ids, el código y lo asignado a cada perfil
 * siguen igual. Una opción que no exista se salta (la crean sus migraciones de alta).
 */
return new class extends Migration
{
    /** id => [nombre anterior, nombre nuevo] */
    private const NOMBRES = [
        152 => ['Gestión Académica — Consultar notas', 'Gestión Académica — Notas: consultar (todos los cursos)'],
        153 => ['Gestión Académica — Gestionar referentes', 'Gestión Académica — Notas: gestionar (su nivel)'],
        154 => ['Gestión Académica — Aprobar referentes', 'Gestión Académica — Notas: coordinar y cerrar periodo (su nivel)'],
        172 => ['Gestión Académica — Ver registro de boletines (su nivel)', 'Gestión Académica — Notas: registro de boletines (su nivel)'],
        173 => ['Gestión Académica — Ver registro de boletines (todos los niveles)', 'Gestión Académica — Notas: registro de boletines (todos los niveles)'],
    ];

    public function up(): void
    {
        foreach (self::NOMBRES as $id => [, $nuevo]) {
            DB::table('cron_opciones')->where('id', $id)->update(['nombre' => $nuevo]);
        }
    }

    public function down(): void
    {
        foreach (self::NOMBRES as $id => [$anterior]) {
            DB::table('cron_opciones')->where('id', $id)->update(['nombre' => $anterior]);
        }
    }
};
