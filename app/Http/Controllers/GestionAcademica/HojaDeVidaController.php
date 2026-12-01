<?php

namespace App\Http\Controllers\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Concerns\VerificaPermisos;
use App\Http\Controllers\Controller;
use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\CargaAcademica;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Support\Permiso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hoja de vida del estudiante con la opción 225 «Hoja de vida — Consultar estudiantes»: solo
 * lectura de cualquier estudiante activo y de sus docentes. Observaciones, actas y acudientes
 * siguen saliendo de sus propios endpoints, con sus propios permisos.
 */
class HojaDeVidaController extends Controller
{
    use VerificaPermisos;

    /** GET /api/gestion-convivencial/hoja-de-vida/estudiantes: todos los estudiantes activos. */
    public function estudiantes(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::HOJA_DE_VIDA_CONSULTAR)) {
            return $rechazo;
        }

        $estudiantes = Usuario::query()
            ->select(['usuarios.id_user', 'usuarios.nombre', 'usuarios.apellido', 'usuarios.documento', 'usuarios.id_curso', 'usuarios.foto_carnet', 'c.nombre as curso'])
            ->leftJoin('curso as c', 'c.id', '=', 'usuarios.id_curso')
            ->whereIn('usuarios.perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))
            ->where('usuarios.estado', 'activo')
            ->orderBy('usuarios.nombre')
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id_user,
                'nombre' => trim("$e->nombre $e->apellido"),
                'documento' => $e->documento,
                'id_curso' => $e->id_curso,
                'curso' => $e->curso,
                'foto_carnet' => $e->foto_carnet,
            ]);

        return $this->success('Estudiantes', $estudiantes);
    }

    /**
     * GET /api/gestion-convivencial/hoja-de-vida/estudiantes/{id}: ficha del estudiante y sus
     * docentes: el director de grupo y los de la carga académica activa de su curso (cada uno
     * con sus asignaturas en ese curso y sus datos de contacto).
     */
    public function estudiante(Request $request, int $idEstudiante): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, Permiso::HOJA_DE_VIDA_CONSULTAR)) {
            return $rechazo;
        }

        $estudiante = Usuario::query()
            ->whereIn('perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))
            ->where('estado', 'activo')
            ->find($idEstudiante, ['id_user', 'nombre', 'apellido', 'documento', 'correo', 'id_curso', 'foto_carnet']);

        if (! $estudiante) {
            return $this->error('No se encontró al estudiante', 404);
        }

        $curso = $estudiante->id_curso ? Cursos::with('nivel:id,nombre')->find($estudiante->id_curso, ['id', 'nombre', 'id_nivel', 'id_director']) : null;

        // Docente => asignaturas que dicta en el curso. La carga puede ir por docente-asignatura
        // (lo normal) o "suelta" con el docente directo y sin asignatura.
        $asignaturas = [];
        if ($curso) {
            CargaAcademica::with('docenteAsignatura.asignatura:id,nombre')
                ->where('id_curso', $curso->id)
                ->where('activo', 1)
                ->get()
                ->each(function (CargaAcademica $carga) use (&$asignaturas) {
                    $idDocente = $carga->id_docente_efectivo;
                    if (! $idDocente) {
                        return;
                    }
                    $asignaturas[$idDocente] ??= [];
                    $nombre = $carga->docenteAsignatura?->asignatura?->nombre;
                    if ($nombre && ! in_array($nombre, $asignaturas[$idDocente], true)) {
                        $asignaturas[$idDocente][] = $nombre;
                    }
                });
        }

        $idDirector = $curso?->id_director;
        $ids = array_values(array_unique(array_filter([...array_keys($asignaturas), $idDirector])));

        $docentes = Usuario::query()
            ->whereIn('id_user', $ids)
            ->get(['id_user', 'nombre', 'apellido', 'documento', 'correo', 'telefono', 'foto_carnet', 'estado'])
            ->map(fn (Usuario $d) => [
                'id_user' => $d->id_user,
                'nombre' => trim("$d->nombre $d->apellido"),
                'documento' => $d->documento,
                'correo' => $d->correo,
                'telefono' => $d->telefono,
                'foto_carnet' => $d->foto_carnet,
                'activo' => $d->estado === 'activo',
                'director' => $d->id_user === $idDirector,
                'asignaturas' => collect($asignaturas[$d->id_user] ?? [])->sort()->values(),
            ])
            // El director primero; luego por nombre.
            ->sortBy(fn ($d) => [$d['director'] ? 0 : 1, $d['nombre']])
            ->values();

        return $this->success('Hoja de vida', [
            'estudiante' => [
                'id' => $estudiante->id_user,
                'nombre' => trim("$estudiante->nombre $estudiante->apellido"),
                'documento' => $estudiante->documento,
                'correo' => $estudiante->correo,
                'id_curso' => $curso?->id,
                'curso' => $curso?->nombre,
                'nivel' => $curso?->nivel?->nombre,
                'foto_carnet' => $estudiante->foto_carnet,
            ],
            'docentes' => $docentes,
        ]);
    }
}
