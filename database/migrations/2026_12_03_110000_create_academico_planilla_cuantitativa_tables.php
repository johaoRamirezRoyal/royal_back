<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas cuantitativas, fase 3: la planilla del docente (ver docs/contexto/modulos/notas.md).
 *
 * - academico_planilla_cuantitativa: una por curso + asignatura + periodo, con la foto JSON de la
 *   configuración del sistema al crearla (cambiar después el sistema no la toca).
 * - academico_actividad: las columnas de la planilla, cada una de un componente. Con notas no se
 *   borran: se desactivan.
 * - academico_nota_cuantitativa: la nota de un estudiante en una actividad. Celda vacía = no hay
 *   fila (nunca un cero). id_curso = el curso al calificar.
 * - academico_nota_cuantitativa_historial: cada cambio (NOTA; AJUSTE en la fase 4). Solo inserciones.
 *
 * id_curso, id_asignatura e id_periodo_academico sin FK: curso y periodo_academico son MyISAM en
 * algunas bases (y academico_asignatura también); los valida NotasCuantitativasService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academico_planilla_cuantitativa', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_curso');
            $table->integer('id_asignatura');
            $table->integer('id_periodo_academico');
            $table->integer('id_sistema');
            $table->foreign('id_sistema')->references('id')->on('academico_sistema_evaluacion');
            $table->json('configuracion');
            $table->timestamps();

            $table->unique(['id_curso', 'id_asignatura', 'id_periodo_academico'], 'uq_planilla_cuantitativa');
            $table->index(['id_curso', 'id_periodo_academico'], 'ix_planilla_cuantitativa_curso_periodo');
        });

        Schema::create('academico_actividad', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_planilla');
            $table->foreign('id_planilla')->references('id')->on('academico_planilla_cuantitativa');
            $table->integer('id_componente');
            $table->foreign('id_componente')->references('id')->on('academico_sistema_evaluacion_componente');
            $table->string('nombre', 60);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('academico_nota_cuantitativa', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_actividad');
            $table->foreign('id_actividad')->references('id')->on('academico_actividad');
            $table->integer('id_estudiante');
            $table->foreign('id_estudiante')->references('id_user')->on('usuarios');
            $table->integer('id_curso');
            $table->decimal('valor', 6, 2);
            $table->integer('id_docente');
            $table->foreign('id_docente')->references('id_user')->on('usuarios');
            $table->timestamps();

            $table->unique(['id_actividad', 'id_estudiante'], 'uq_nota_cuantitativa');
            $table->index('id_curso', 'ix_nota_cuantitativa_curso');
        });

        Schema::create('academico_nota_cuantitativa_historial', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_planilla');
            $table->foreign('id_planilla')->references('id')->on('academico_planilla_cuantitativa');
            $table->integer('id_estudiante');
            $table->integer('id_actividad')->nullable();
            $table->string('tipo', 10);
            $table->decimal('valor_anterior', 6, 2)->nullable();
            $table->decimal('valor_nuevo', 6, 2)->nullable();
            $table->string('motivo', 500)->nullable();
            $table->integer('id_usuario');
            $table->boolean('fuera_de_plazo')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['id_planilla', 'id_estudiante'], 'ix_historial_cuantitativo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academico_nota_cuantitativa_historial');
        Schema::dropIfExists('academico_nota_cuantitativa');
        Schema::dropIfExists('academico_actividad');
        Schema::dropIfExists('academico_planilla_cuantitativa');
    }
};
