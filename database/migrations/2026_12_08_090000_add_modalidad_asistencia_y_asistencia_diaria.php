<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Modalidad de asistencia por curso: POR_CLASE (la de siempre, por franja de horario) o
     * DIARIA (un solo registro por curso y fecha, a cargo del director de grupo). Todo curso
     * existente queda POR_CLASE. La diaria guarda, como la de clase, solo las excepciones
     * (AUSENTE, TARDE, PERMISO): quien no tiene fila estuvo presente.
     * Sin FK hacia `curso` (puede ser MyISAM en algunas BD), igual que curso.id_director.
     */
    public function up(): void
    {
        Schema::table('curso', function (Blueprint $table) {
            $table->string('modalidad_asistencia', 20)->default('POR_CLASE');
        });

        Schema::create('academico_asistencia_diaria', function (Blueprint $table) {
            $table->integer('id')->autoIncrement()->primary();
            $table->integer('id_curso');
            $table->date('fecha');
            $table->string('observacion', 255)->nullable();
            $table->integer('id_registrador');
            $table->integer('id_modificador')->nullable();
            $table->timestamps();

            $table->unique(['id_curso', 'fecha'], 'uq_asistencia_diaria_curso_fecha');
            $table->index('fecha', 'idx_asistencia_diaria_fecha');
        });

        Schema::create('academico_asistencia_diaria_estudiante', function (Blueprint $table) {
            $table->integer('id')->autoIncrement()->primary();

            $table->integer('id_asistencia_diaria');
            $table->foreign('id_asistencia_diaria', 'fk_asist_diaria_est_diaria')->references('id')->on('academico_asistencia_diaria')->cascadeOnDelete();

            $table->integer('id_alumno');
            $table->foreign('id_alumno', 'fk_asist_diaria_est_alumno')->references('id_user')->on('usuarios')->cascadeOnDelete();

            $table->string('estado', 20);
            $table->string('observacion', 255)->nullable();

            $table->unique(['id_asistencia_diaria', 'id_alumno'], 'uq_asist_diaria_est_diaria_alumno');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academico_asistencia_diaria_estudiante');
        Schema::dropIfExists('academico_asistencia_diaria');

        Schema::table('curso', function (Blueprint $table) {
            $table->dropColumn('modalidad_asistencia');
        });
    }
};
