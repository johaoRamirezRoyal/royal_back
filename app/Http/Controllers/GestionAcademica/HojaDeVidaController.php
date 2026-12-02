<?php

namespace App\Http\Controllers\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Concerns\VerificaPermisos;
use App\Http\Controllers\Controller;
use App\Models\Areas\Cursos;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Models\GestionAcademica\CargaAcademica;
use App\Models\Usuarios\Perfil;
use App\Models\Usuarios\Usuario;
use App\Services\Usuarios\PermisosPerfil;

use App\Support\Permiso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Hoja de vida del estudiante, solo lectura de cualquier estudiante activo: con la opción 225
 * «Hoja de vida — Consultar estudiantes», sus docentes; con la 226 «Consultar acudientes» (sola o
 * con la 225), sus acudientes con todos sus datos; con la 225 y la 227, la exportación a Excel.
 * La lista y la ficha se abren con cualquiera de Permiso::HOJA_DE_VIDA_ENTRADA (también la 228
 * y la 229, cuyas observaciones y actas salen de sus controllers). Observaciones y actas siguen saliendo
 * de sus propios endpoints, con sus propios permisos.
 */
class HojaDeVidaController extends Controller
{
    use VerificaPermisos;

    /** Más estudiantes por exportación no caben en una petición razonable. */
    private const MAXIMO_EXPORTAR = 5000;

    /** GET /api/gestion-convivencial/hoja-de-vida/estudiantes: todos los estudiantes activos. */
    public function estudiantes(Request $request): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, ...Permiso::HOJA_DE_VIDA_ENTRADA)) {
            return $rechazo;
        }

        $estudiantes = $this->fichas()->map(fn (array $e) => collect($e)->only(['id', 'nombre', 'documento', 'id_curso', 'curso', 'foto_carnet']));

        return $this->success('Estudiantes', $estudiantes->values());
    }

    /**
     * GET /api/gestion-convivencial/hoja-de-vida/estudiantes/{id}: ficha del estudiante; solo con
     * la 225, sus docentes (director de grupo y carga académica activa de su curso), y solo con la
     * 226, sus acudientes (vínculo activo, con todos sus datos). Sin la opción, su clave no va.
     */
    public function estudiante(Request $request, int $idEstudiante): JsonResponse
    {
        if ($rechazo = $this->sinAcceso($request, ...Permiso::HOJA_DE_VIDA_ENTRADA)) {
            return $rechazo;
        }

        $ficha = $this->fichas([$idEstudiante])->first();
        if (! $ficha) {
            return $this->error('No se encontró al estudiante', 404);
        }

        return $this->success('Hoja de vida', [
            'estudiante' => $ficha,
            ...(PermisosPerfil::tiene($request, Permiso::HOJA_DE_VIDA_CONSULTAR)
                ? ['docentes' => $ficha['id_curso'] ? ($this->docentesPorCurso([$ficha['id_curso']])[$ficha['id_curso']] ?? []) : []]
                : []),
            ...(PermisosPerfil::tiene($request, Permiso::HOJA_DE_VIDA_ACUDIENTES)
                ? ['acudientes' => $this->acudientesPorEstudiante([$idEstudiante])[$idEstudiante] ?? []]
                : []),
        ]);
    }

    /**
     * POST /api/gestion-convivencial/hoja-de-vida/exportar { ids: number[], incluir: ("estudiantes"|"docentes"|"acudientes")[] }:
     * las filas de cada hoja del Excel, solo de las secciones pedidas. `ids` son los estudiantes
     * que la lista muestra (ya filtrados por curso en el navegador). Pide la 225 y la 227; la hoja
     * de acudientes, también la 226.
     */
    public function exportar(Request $request): JsonResponse
    {
        if (! PermisosPerfil::tiene($request, Permiso::HOJA_DE_VIDA_CONSULTAR) || ! PermisosPerfil::tiene($request, Permiso::HOJA_DE_VIDA_EXPORTAR)) {
            return $this->error('No tienes permiso para esta acción', 403);
        }

        $datos = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:' . self::MAXIMO_EXPORTAR],
            'ids.*' => ['integer'],
            'incluir' => ['required', 'array', 'min:1'],
            'incluir.*' => [Rule::in(['estudiantes', 'docentes', 'acudientes'])],
        ], [
            'ids.required' => 'No hay estudiantes para exportar.',
            'ids.max' => 'Exporta hasta ' . self::MAXIMO_EXPORTAR . ' estudiantes a la vez: filtra por curso.',
            'incluir.required' => 'Elige al menos una sección para exportar.',
        ]);

        $incluir = array_flip($datos['incluir']);
        if (isset($incluir['acudientes']) && ! PermisosPerfil::tiene($request, Permiso::HOJA_DE_VIDA_ACUDIENTES)) {
            return $this->error('No tienes permiso para exportar los acudientes', 403);
        }
        $fichas = $this->fichas(array_map('intval', $datos['ids']));
        // Lo del estudiante que encabeza cada fila de las hojas de docentes y acudientes.
        $de = fn (array $e) => ['estudiante' => $e['nombre'], 'documento_estudiante' => $e['documento'], 'curso' => $e['curso']];

        $resultado = [];
        if (isset($incluir['estudiantes'])) {
            $resultado['estudiantes'] = $fichas->map(fn (array $e) => collect($e)->only(['nombre', 'documento', 'correo', 'curso', 'nivel']))->values();
        }
        if (isset($incluir['docentes'])) {
            $porCurso = $this->docentesPorCurso($fichas->pluck('id_curso')->filter()->unique()->values()->all());
            $resultado['docentes'] = $fichas->flatMap(fn (array $e) => collect($porCurso[$e['id_curso']] ?? [])->map(fn (array $d) => [
                ...$de($e),
                'docente' => $d['nombre'],
                'rol' => $d['director'] ? 'Director de grupo' : 'Docente',
                'asignaturas' => implode(', ', $d['asignaturas']),
                'documento' => $d['documento'],
                'correo' => $d['correo'],
                'telefono' => $d['telefono'],
            ]))->values();
        }
        if (isset($incluir['acudientes'])) {
            $porEstudiante = $this->acudientesPorEstudiante($fichas->pluck('id')->all());
            $resultado['acudientes'] = $fichas->flatMap(fn (array $e) => collect($porEstudiante[$e['id']] ?? [])->map(fn (array $a) => [
                ...$de($e),
                'acudiente' => $a['nombre'],
                'responsable' => $a['responsable'] ? 'Sí' : 'No',
                ...collect($a)->only(['documento', 'lugar_expedicion', 'correo', 'telefono', 'celular', 'direccion', 'ciudad'])->all(),
                'estado' => $a['activo'] ? 'Activo' : 'Inactivo',
            ]))->values();
        }

        return $this->success('Hojas de vida', $resultado);
    }

    /** Estudiantes activos (todos o los de `$ids`) con su curso y nivel, por nombre. */
    private function fichas(?array $ids = null)
    {
        return Usuario::query()
            ->select(['usuarios.id_user', 'usuarios.nombre', 'usuarios.apellido', 'usuarios.documento', 'usuarios.correo', 'usuarios.id_curso', 'usuarios.foto_carnet', 'c.nombre as curso', 'n.nombre as nivel'])
            ->leftJoin('curso as c', 'c.id', '=', 'usuarios.id_curso')
            ->leftJoin('nivel_academico as n', 'n.id', '=', 'c.id_nivel')
            ->whereIn('usuarios.perfil', Perfil::idsDeTipo(TipoPerfil::ESTUDIANTE))
            ->where('usuarios.estado', 'activo')
            ->when($ids !== null, fn ($q) => $q->whereIn('usuarios.id_user', $ids))
            ->orderBy('usuarios.nombre')
            ->orderBy('usuarios.apellido')
            // Filas planas: sin hidratar un modelo Usuario por estudiante (todos, al listar o exportar).
            ->toBase()
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id_user,
                'nombre' => trim("$e->nombre $e->apellido"),
                'documento' => $e->documento,
                'correo' => $e->correo,
                'id_curso' => $e->id_curso,
                'curso' => $e->curso,
                'nivel' => $e->nivel,
                'foto_carnet' => $e->foto_carnet,
            ]);
    }

    /**
     * Docentes de cada curso: el director de grupo primero y luego, por nombre, los de la carga
     * académica activa (directa o por docente-asignatura), con las asignaturas que dictan ahí.
     *
     * @return array<int, list<array<string, mixed>>> id_curso => docentes
     */
    private function docentesPorCurso(array $idsCursos): array
    {
        if (! $idsCursos) {
            return [];
        }

        $directores = Cursos::whereIn('id', $idsCursos)->pluck('id_director', 'id');
        // id_curso => id_docente => asignaturas
        $asignaturas = [];
        foreach ($directores as $idCurso => $idDirector) {
            if ($idDirector) {
                $asignaturas[$idCurso][$idDirector] = [];
            }
        }
        CargaAcademica::with('docenteAsignatura.asignatura:id,nombre')
            ->whereIn('id_curso', $idsCursos)
            ->where('activo', 1)
            ->get()
            ->each(function (CargaAcademica $carga) use (&$asignaturas) {
                $idDocente = $carga->id_docente_efectivo;
                if (! $idDocente) {
                    return;
                }
                $asignaturas[$carga->id_curso][$idDocente] ??= [];
                $nombre = $carga->docenteAsignatura?->asignatura?->nombre;
                if ($nombre && ! in_array($nombre, $asignaturas[$carga->id_curso][$idDocente], true)) {
                    $asignaturas[$carga->id_curso][$idDocente][] = $nombre;
                }
            });

        $ids = collect($asignaturas)->flatMap(fn ($porDocente) => array_keys($porDocente))->unique()->all();
        $usuarios = Usuario::whereIn('id_user', $ids)
            ->get(['id_user', 'nombre', 'apellido', 'documento', 'correo', 'telefono', 'foto_carnet', 'estado'])
            ->keyBy('id_user');

        $resultado = [];
        foreach ($asignaturas as $idCurso => $porDocente) {
            $resultado[$idCurso] = collect($porDocente)
                ->map(function (array $lista, int $idDocente) use ($usuarios, $directores, $idCurso) {
                    $d = $usuarios[$idDocente] ?? null;
                    if (! $d) {
                        return null;
                    }
                    sort($lista);

                    return [
                        'id_user' => $d->id_user,
                        'nombre' => trim("$d->nombre $d->apellido"),
                        'documento' => $d->documento,
                        'correo' => $d->correo,
                        'telefono' => $d->telefono,
                        'foto_carnet' => $d->foto_carnet,
                        'activo' => $d->estado === 'activo',
                        'director' => $d->id_user === ($directores[$idCurso] ?? null),
                        'asignaturas' => $lista,
                    ];
                })
                ->filter()
                ->sortBy(fn ($d) => [$d['director'] ? 0 : 1, $d['nombre']])
                ->values()
                ->all();
        }

        return $resultado;
    }

    /**
     * Acudientes con vínculo activo de cada estudiante: datos del usuario y del vínculo.
     *
     * @return array<int, list<array<string, mixed>>> id_estudiante => acudientes
     */
    private function acudientesPorEstudiante(array $idsEstudiantes): array
    {
        if (! $idsEstudiantes) {
            return [];
        }

        return EstudiantesPadre::query()
            ->select([
                'estudiantes_padres.id_estudiante',
                'estudiantes_padres.lugar_expedicion',
                'estudiantes_padres.direccion',
                'estudiantes_padres.ciudad',
                'estudiantes_padres.celular',
                'estudiantes_padres.responsable',
                'a.id_user', 'a.nombre', 'a.apellido', 'a.documento', 'a.correo', 'a.telefono', 'a.estado',
            ])
            ->join('usuarios as a', 'a.id_user', '=', 'estudiantes_padres.id_acudiente')
            ->whereIn('estudiantes_padres.id_estudiante', $idsEstudiantes)
            ->where('estudiantes_padres.activo', 1)
            ->orderBy('a.nombre')
            ->toBase()
            ->get()

            ->groupBy('id_estudiante')
            ->map(fn ($filas) => $filas->unique('id_user')->map(fn ($a) => [
                'id_user' => $a->id_user,
                'nombre' => trim("$a->nombre $a->apellido"),
                'documento' => $a->documento,
                'correo' => $a->correo,
                'telefono' => $a->telefono,
                'celular' => $a->celular,
                'direccion' => $a->direccion,
                'ciudad' => $a->ciudad,
                'lugar_expedicion' => $a->lugar_expedicion,
                'responsable' => (bool) $a->responsable,
                'activo' => $a->estado === 'activo',
            ])->values()->all())
            ->all();
    }
}
