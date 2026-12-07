<?php

namespace App\Http\Controllers\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Controller;
use App\Models\Areas\Cursos;
use App\Services\GestionAcademica\AsistenciaDiariaService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Asistencia diaria por director de grupo y configuración de la modalidad de asistencia por curso.
 *
 * Controller aparte de GestionAcademicaController a propósito (como la consulta): el director es
 * un docente sin la opción 99, y la consulta se da con la 132. Quién puede tomar la asistencia de
 * un curso (su director, o la 99) lo decide AsistenciaDiariaService, no solo el permiso de ruta.
 */
class AsistenciaDiariaController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            // Toma: docente (el service exige que sea el director del curso) o la 99.
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA], [TipoPerfil::DOCENTE]), only: ['misCursos', 'historial', 'roster', 'guardar']),
            new Middleware(Permiso::ruta([Permiso::CONSULTA_ASISTENCIAS_CLASES, Permiso::GESTION_ACADEMICA]), only: ['index', 'show']),
            // Configuración de la modalidad: solo Gestión Académica (99).
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]), only: ['cambiarCurso', 'previaNivel', 'aplicarNivel']),
        ];
    }

    public function __construct(private AsistenciaDiariaService $service) {}

    private function esAdmin(Request $request): bool
    {
        return PermisosPerfil::tiene($request, Permiso::GESTION_ACADEMICA);
    }

    /** GET /asistencia-diaria/mis-cursos — cursos diarios que dirige (todos con la 99). */
    public function misCursos(Request $request)
    {
        return $this->apiResponse($this->service->misCursos($request->user()->id_user, $this->esAdmin($request)));
    }

    /** GET /asistencia-diaria/historial?fecha_inicio=&fecha_fin= — tomas de sus cursos diarios (máx. 62 días). */
    public function historial(Request $request)
    {
        $data = $request->validate([
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
        ]);
        // El historial se pide por mes: un rango largo sería un listado sin paginar.
        if (Carbon::parse($data['fecha_inicio'])->diffInDays($data['fecha_fin']) > 62) {
            return $this->apiResponse(['error' => true, 'message' => 'El rango no puede pasar de 62 días', 'status' => 422]);
        }

        return $this->apiResponse($this->service->historial($data['fecha_inicio'], $data['fecha_fin'], $request->user()->id_user, $this->esAdmin($request)));
    }

    /** GET /asistencia-diaria/roster?id_curso=&fecha= */
    public function roster(Request $request)
    {
        $data = $request->validate([
            'id_curso' => ['required', 'integer'],
            'fecha' => ['required', 'date_format:Y-m-d'],
        ]);

        return $this->apiResponse($this->service->roster($data['id_curso'], $data['fecha'], $request->user()->id_user, $this->esAdmin($request)));
    }

    /** POST /asistencia-diaria { id_curso, fecha, observacion?, estudiantes: [{id_alumno, estado, observacion?}] } */
    public function guardar(Request $request)
    {
        $data = $request->validate([
            'id_curso' => ['required', 'integer'],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'observacion' => ['nullable', 'string', 'max:255'],
            'estudiantes' => ['present', 'array'],
            'estudiantes.*.id_alumno' => ['required', 'integer'],
            'estudiantes.*.estado' => ['required', Rule::in(['AUSENTE', 'TARDE', 'PERMISO'])],
            'estudiantes.*.observacion' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->apiResponse($this->service->guardar(
            $data['id_curso'],
            $data['fecha'],
            $data['observacion'] ?? null,
            $data['estudiantes'],
            $request->user()->id_user,
            $this->esAdmin($request),
        ));
    }

    /** GET /consulta-asistencias-diaria — fecha_inicio, fecha_fin, id_curso, id_nivel, id_director. */
    public function index(Request $request)
    {
        return $this->apiResponse($this->service->listar(
            $request->only(['s', 'fecha_inicio', 'fecha_fin', 'id_curso', 'id_nivel', 'id_director']),
            (int) $request->input('page', 1),
            min((int) $request->input('per-page', 20), 100),
        ));
    }

    public function show(int $id)
    {
        return $this->apiResponse($this->service->detalle($id));
    }

    /** PUT /modalidad-asistencia/curso/{id} { modalidad } */
    public function cambiarCurso(Request $request, int $id)
    {
        $data = $request->validate(['modalidad' => ['required', Rule::in(Cursos::MODALIDADES)]]);

        return $this->apiResponse($this->service->cambiarCurso($id, $data['modalidad']));
    }

    /** GET /modalidad-asistencia/nivel/{id}/previa?modalidad= — cuántos cursos cambiarían. */
    public function previaNivel(Request $request, int $id)
    {
        $data = $request->validate(['modalidad' => ['required', Rule::in(Cursos::MODALIDADES)]]);

        return $this->apiResponse($this->service->previaNivel($id, $data['modalidad']));
    }

    /** PUT /modalidad-asistencia/nivel/{id} { modalidad } */
    public function aplicarNivel(Request $request, int $id)
    {
        $data = $request->validate(['modalidad' => ['required', Rule::in(Cursos::MODALIDADES)]]);

        return $this->apiResponse($this->service->aplicarNivel($id, $data['modalidad']));
    }
}
