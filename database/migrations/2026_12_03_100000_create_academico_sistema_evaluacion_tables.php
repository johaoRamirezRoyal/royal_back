<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas cuantitativas, fase 1: el sistema de evaluación numérica (ver docs/contexto/modulos/notas.md
 * y el plan en el frontend, docs/plan-notas-cuantitativas.md).
 *
 * - academico_sistema_evaluacion: escala numérica (mínima, máxima, decimales, redondeo). Varios
 *   niveles pueden usar el mismo.
 * - academico_sistema_evaluacion_componente: componentes con su porcentaje y cuántas notas trae
 *   cada uno por defecto. No se borran: se desactivan.
 * - academico_sistema_evaluacion_rango: desde qué nota empieza cada desempeño de la escala. Solo el
 *   límite inferior: el superior es el inicio del siguiente (sin vacíos ni solapes posibles).
 * - nivel_academico.id_sistema_evaluacion: qué sistema usa el nivel. Sin FK: nivel_academico se
 *   creó sin engine y en producción es MyISAM; lo valida NotasCuantitativasService.
 * - academico_escala_valoracion.equivalencia_nacional: SUPERIOR | ALTO | BASICO | BAJO (Decreto
 *   1290). Del desempeño, no del número.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academico_sistema_evaluacion', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->string('nombre', 80);
            $table->decimal('nota_minima', 6, 2);
            $table->decimal('nota_maxima', 6, 2);
            $table->unsignedTinyInteger('decimales')->default(1);
            $table->string('redondeo', 15)->default('MITAD_ARRIBA');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('academico_sistema_evaluacion_componente', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_sistema');
            $table->foreign('id_sistema')->references('id')->on('academico_sistema_evaluacion');
            $table->string('nombre', 80);
            $table->string('abreviatura', 10)->nullable();
            $table->string('descripcion', 500)->nullable();
            $table->decimal('porcentaje', 5, 2);
            $table->unsignedTinyInteger('cantidad_notas')->default(1);
            $table->string('calculo', 15)->default('PROMEDIO');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('academico_sistema_evaluacion_rango', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_sistema');
            $table->foreign('id_sistema')->references('id')->on('academico_sistema_evaluacion')->cascadeOnDelete();
            $table->integer('id_escala');
            $table->foreign('id_escala')->references('id')->on('academico_escala_valoracion');
            $table->decimal('desde', 6, 2);
            $table->timestamps();

            $table->unique(['id_sistema', 'id_escala'], 'uq_rango_sistema_escala');
            $table->unique(['id_sistema', 'desde'], 'uq_rango_sistema_desde');
        });

        Schema::table('nivel_academico', function (Blueprint $table) {
            $table->integer('id_sistema_evaluacion')->nullable()->after('metodo_calificacion');
        });

        Schema::table('academico_escala_valoracion', function (Blueprint $table) {
            $table->string('equivalencia_nacional', 10)->nullable()->after('abreviatura');
        });
    }

    public function down(): void
    {
        Schema::table('academico_escala_valoracion', function (Blueprint $table) {
            $table->dropColumn('equivalencia_nacional');
        });
        Schema::table('nivel_academico', function (Blueprint $table) {
            $table->dropColumn('id_sistema_evaluacion');
        });
        Schema::dropIfExists('academico_sistema_evaluacion_rango');
        Schema::dropIfExists('academico_sistema_evaluacion_componente');
        Schema::dropIfExists('academico_sistema_evaluacion');
    }
};
