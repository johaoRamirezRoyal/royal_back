<?php

namespace App\Http\Controllers\GestionAcademica;

use App\Enums\TipoPerfil;
use App\Http\Controllers\Controller;
use App\Models\GestionAcademica\EscalaValoracion;
use App\Models\GestionAcademica\Proposito;
use App\Models\Usuarios\NivelAcademico;
use App\Models\GestionAcademica\SistemaEvaluacion;
use App\Services\GestionAcademica\NotasCuantitativasService;
use App\Services\GestionAcademica\NotasService;
use App\Services\Usuarios\PermisosPerfil;
use App\Support\Permiso;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Notas cualitativas y cuantitativas (ver docs/contexto/modulos/notas.md). Controller aparte de
 * GestionAcademicaController: calificar es autoservicio del docente y la consulta (152) no
 * debe abrir nada más del módulo. Lo cuantitativo va en NotasCuantitativasService.
 *
 * - Escala, propósitos, método por nivel y sistemas de evaluación numérica: opción 99.
 * - Referentes y su estado (guardar referentes, ver plan, cambiar estado): los docentes con carga
 *   en el grado (cada uno en sus asignaturas) y quien tenga la 153 (gestionar) o la 154 (aprobar)
 *   en su nivel. El service decide qué acción cabe en cada estado y qué asignaturas edita cada uno.
 */
class NotasController extends Controller implements HasMiddleware
{
    private const REFERENTES = [Permiso::REFERENTES_GESTIONAR, Permiso::REFERENTES_APROBAR];

    /** Registro de boletines: 172 su nivel, 173 todos los niveles. */
    private const BOLETINES = [Permiso::BOLETINES_NIVEL, Permiso::BOLETINES_TODOS];

    public static function middleware(): array
    {
        return [
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA]), only: [
                'listarEscalas', 'crearEscala', 'actualizarEscala', 'ordenarEscalas',
                'listarPropositos', 'crearProposito', 'actualizarProposito', 'ordenarPropositos', 'tituloPropositoBoletin', 'cambiarTituloPropositoBoletin',
                'listarMetodosNivel', 'cambiarMetodoNivel',
                'listarSistemas', 'crearSistema', 'actualizarSistema', 'asignarSistemaNivel',
            ]),
            new Middleware(Permiso::ruta(self::REFERENTES, [TipoPerfil::DOCENTE]), only: ['guardarReferentes', 'cambiarEstadoPlan']),
            new Middleware(Permiso::ruta(self::REFERENTES), only: ['gradosReferentes']),
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...self::REFERENTES], [TipoPerfil::DOCENTE]), only: ['verPlan', 'vistaCurso', 'boletinesEstudiante', 'vistaCursoCuantitativa', 'historialCuantitativo']),
            // Las fotos del curso también las bajan 172 (su nivel) y 173 (todos) desde el Registro de boletines.
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...self::REFERENTES, ...self::BOLETINES], [TipoPerfil::DOCENTE]), only: ['boletinesCurso']),
            // Asistencia del boletín a mano: el director (tipo Docente) o 154; el service afina.
            new Middleware(Permiso::ruta([Permiso::REFERENTES_APROBAR], [TipoPerfil::DOCENTE]), only: ['guardarAsistenciaManual']),
            new Middleware(Permiso::ruta([], [TipoPerfil::DOCENTE]), only: ['misCursos', 'planilla', 'guardarPlanilla', 'planillaCuantitativa', 'guardarPlanillaCuantitativa', 'crearActividad', 'editarActividad', 'quitarActividad', 'planillaDescriptiva', 'guardarPlanillaDescriptiva', 'guardarObservaciones']),
            new Middleware(Permiso::ruta([Permiso::REFERENTES_APROBAR]), only: ['ajustar', 'ajustarCuantitativa', 'cerrar', 'cerrarNivel', 'reabrirCierre']),
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...self::REFERENTES]), only: ['filtrosCursos']),
            new Middleware(Permiso::ruta([Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, ...self::REFERENTES, ...self::BOLETINES]), only: ['registroBoletines']),
        ];
    }

    public function __construct(private NotasService $service, private NotasCuantitativasService $cuantitativas) {}

    /**
     * Quién pide, para NotasService: si gestiona (153) o aprueba (154) referentes y en qué niveles
     * académicos. Con la 99 (o Super Admin, que la tiene) vale para todos los niveles.
     */
    private function actor(Request $request): array
    {
        $id = $request->user()->id_user;

        return [
            'id' => $id,
            'gestiona' => PermisosPerfil::tiene($request, Permiso::REFERENTES_GESTIONAR),
            'aprueba' => PermisosPerfil::tiene($request, Permiso::REFERENTES_APROBAR),
            'niveles' => PermisosPerfil::tiene($request, Permiso::GESTION_ACADEMICA) ? null : $this->service->nivelesDeUsuario($id),
        ];
    }

    /** ¿Puede ver el curso? Lectura global con 99/152; si no, docente con carga en el grado o 153/154 de su nivel. */
    private function veCurso(Request $request, array $actor, int $idCurso): bool
    {
        return PermisosPerfil::tiene($request, Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR)
            || $this->service->participa($actor, $idCurso);
    }

    private function reglasEscala(): array
    {
        return [
            // Niveles a los que aplica; vacío = escala general.
            'niveles' => ['present', 'array'],
            'niveles.*' => ['integer', 'distinct', 'exists:nivel_academico,id'],
            'nombre' => ['required', 'string', 'max:50'],
            'abreviatura' => ['nullable', 'string', 'max:10'],
            // Equivalencia con la escala nacional (Decreto 1290); null = sin definir.
            'equivalencia_nacional' => ['nullable', Rule::in(EscalaValoracion::EQUIVALENCIAS)],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'color' => ['nullable', 'string', 'max:20'],
            'orden' => ['nullable', 'integer', 'min:0'],
            'activo' => ['nullable', 'boolean'],
        ];
    }

    public function listarEscalas()
    {
        return $this->apiResponse($this->service->listarEscalas());
    }

    public function crearEscala(Request $request)
    {
        return $this->apiResponse($this->service->guardarEscala($request->validate($this->reglasEscala())));
    }

    public function actualizarEscala(Request $request, int $id)
    {
        return $this->apiResponse($this->service->guardarEscala($request->validate($this->reglasEscala()), $id));
    }

    /** { ids: [id...] } en el orden nuevo: cada uno queda con su posición como orden. */
    public function ordenarEscalas(Request $request)
    {
        $body = $request->validate([
            'ids' => ['required', 'array', 'max:50'],
            'ids.*' => ['integer', 'distinct', 'exists:academico_escala_valoracion,id'],
        ]);

        return $this->apiResponse($this->service->ordenar(EscalaValoracion::class, $body['ids']));
    }

    // ─── Propósitos y método por nivel ──────────────────────────

    private function reglasProposito(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:120'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'activo' => ['nullable', 'boolean'],
            // Campos de la evaluación descriptiva (lista completa, en orden). Sin la clave, no se tocan.
            'campos' => ['sometimes', 'array', 'max:20'],
            'campos.*.id' => ['nullable', 'integer'],
            'campos.*.nombre' => ['required', 'string', 'max:80'],
            'campos.*.activo' => ['nullable', 'boolean'],
        ];
    }

    public function listarPropositos()
    {
        return $this->apiResponse($this->service->listarPropositos());
    }

    public function crearProposito(Request $request)
    {
        return $this->apiResponse($this->service->guardarProposito($request->validate($this->reglasProposito())));
    }

    public function actualizarProposito(Request $request, int $id)
    {
        return $this->apiResponse($this->service->guardarProposito($request->validate($this->reglasProposito()), $id));
    }

    /** { ids: [id...] } propósitos en el orden nuevo: cada uno queda con su posición como orden. */
    public function ordenarPropositos(Request $request)
    {
        $body = $request->validate([
            'ids' => ['required', 'array', 'max:50'],
            'ids.*' => ['integer', 'distinct', 'exists:academico_proposito,id'],
        ]);

        return $this->apiResponse($this->service->ordenar(Proposito::class, $body['ids']));
    }

    /** Qué sale como título de cada propósito en el boletín: NOMBRE o DESCRIPCION. */
    public function tituloPropositoBoletin()
    {
        return $this->apiResponse(['error' => false, 'message' => 'Título del propósito en el boletín', 'data' => ['titulo' => NotasService::tituloPropositoBoletin()]]);
    }

    /** { titulo: NOMBRE | DESCRIPCION } */
    public function cambiarTituloPropositoBoletin(Request $request)
    {
        $body = $request->validate(['titulo' => ['required', Rule::in(NotasService::TITULOS_PROPOSITO)]]);

        return $this->apiResponse($this->service->cambiarTituloPropositoBoletin($body['titulo']));
    }

    public function listarMetodosNivel()
    {
        return $this->apiResponse($this->service->listarMetodosNivel());
    }

    /** { metodo: CUALITATIVA | CUANTITATIVA | AMBAS } */
    public function cambiarMetodoNivel(Request $request, int $id)
    {
        $body = $request->validate(['metodo' => ['required', Rule::in(NivelAcademico::METODOS)]]);

        return $this->apiResponse($this->service->cambiarMetodoNivel($id, $body['metodo']));
    }

    // ─── Sistemas de evaluación (notas cuantitativas) ───────────

    /** Forma; las reglas de negocio (100 %, rangos, decimales) las valida CalculoCuantitativo. */
    private function reglasSistema(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:80'],
            'nota_minima' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            'nota_maxima' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            'decimales' => ['required', 'integer', 'between:0,2'],
            'redondeo' => ['required', Rule::in(SistemaEvaluacion::REDONDEOS)],
            'activo' => ['nullable', 'boolean'],
            // Lista completa, en orden. Los que no vienen se desactivan.
            'componentes' => ['required', 'array', 'min:1', 'max:10'],
            'componentes.*.id' => ['nullable', 'integer'],
            'componentes.*.nombre' => ['required', 'string', 'max:80'],
            'componentes.*.abreviatura' => ['nullable', 'string', 'max:10'],
            'componentes.*.descripcion' => ['nullable', 'string', 'max:500'],
            'componentes.*.porcentaje' => ['required', 'numeric', 'min:0', 'max:100'],
            // Opcional: la planilla avisa si el docente creó menos notas en el componente (no impide guardar).
            'componentes.*.minimo_notas' => ['nullable', 'integer', 'between:1,30'],
            // Columnas fijas: las notas del componente las define la institución (descripción de cada una); null = las crea el docente.
            'componentes.*.notas_fijas' => ['nullable', 'array', 'min:1', 'max:30'],
            'componentes.*.notas_fijas.*' => ['required', 'string', 'max:120'],
            'componentes.*.activo' => ['nullable', 'boolean'],
            // Desde qué nota empieza cada desempeño (se reemplazan todos).
            'rangos' => ['required', 'array', 'min:1', 'max:20'],
            'rangos.*.id_escala' => ['required', 'integer', 'exists:academico_escala_valoracion,id'],
            'rangos.*.desde' => ['required', 'numeric', 'min:0', 'max:9999.99'],
        ];
    }

    public function listarSistemas()
    {
        return $this->apiResponse($this->cuantitativas->listarSistemas());
    }

    public function crearSistema(Request $request)
    {
        return $this->apiResponse($this->cuantitativas->guardarSistema($request->validate($this->reglasSistema())));
    }

    public function actualizarSistema(Request $request, int $id)
    {
        return $this->apiResponse($this->cuantitativas->guardarSistema($request->validate($this->reglasSistema()), $id));
    }

    /** { id_sistema_evaluacion: id | null } */
    public function asignarSistemaNivel(Request $request, int $id)
    {
        $body = $request->validate(['id_sistema_evaluacion' => ['present', 'nullable', 'integer']]);

        return $this->apiResponse($this->cuantitativas->asignarSistemaNivel($id, $body['id_sistema_evaluacion']));
    }

    // ─── Referentes ─────────────────────────────────────────────

    private function reglasCursoPeriodo(): array
    {
        return [
            'id_curso' => ['required', 'integer'],
            'id_periodo' => ['required', 'integer'],
        ];
    }

    public function verPlan(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo());
        $actor = $this->actor($request);

        if (! $this->veCurso($request, $actor, $q['id_curso'])) {
            return $this->error('No tienes acceso a los referentes de este grado', 403);
        }

        return $this->apiResponse($this->service->verPlan($actor, $q['id_curso'], $q['id_periodo']));
    }

    /** { id_curso, id_periodo, accion: enviar|retirar|aprobar|devolver|reabrir, id_asignatura? (enviar y retirar), comentario? } */
    public function cambiarEstadoPlan(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'accion' => ['required', 'in:enviar,retirar,aprobar,devolver,reabrir'],
            'id_asignatura' => ['required_if:accion,enviar,retirar', 'nullable', 'integer'],
            'comentario' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->apiResponse($this->service->cambiarEstado(
            $this->actor($request), $body['id_curso'], $body['id_periodo'], $body['accion'], $body['comentario'] ?? null,
            isset($body['id_asignatura']) ? (int) $body['id_asignatura'] : null,
        ));
    }

    /** Grados del nivel de quien gestiona referentes, con el estado de cada plan. ?id_anio=&id_periodo= */
    public function gradosReferentes(Request $request)
    {
        $q = $request->validate(['id_periodo' => ['nullable', 'integer'], 'id_anio' => ['nullable', 'integer']]);

        return $this->apiResponse($this->service->gradosDelNivel($this->actor($request), $q['id_periodo'] ?? null, $q['id_anio'] ?? null));
    }

    /**
     * { id_curso (cualquiera del grado), id_periodo,
     *   referentes: [{ id?, id_proposito, id_asignatura, descripcion, subreferentes?: [{ id?, descripcion }] }] }
     */
    public function guardarReferentes(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'referentes' => ['present', 'array', 'max:100'],
            'referentes.*.id' => ['nullable', 'integer'],
            // Propósito y asignatura (obligatorios; los valida el service contra el grado).
            'referentes.*.id_proposito' => ['required', 'integer'],
            'referentes.*.id_asignatura' => ['required', 'integer'],
            'referentes.*.descripcion' => ['required', 'string', 'max:1000'],
            'referentes.*.subreferentes' => ['nullable', 'array', 'max:30'],
            'referentes.*.subreferentes.*.id' => ['nullable', 'integer'],
            'referentes.*.subreferentes.*.descripcion' => ['required', 'string', 'max:1000'],
        ], [
            'referentes.*.id_proposito.required' => 'Cada referente debe pertenecer a un propósito.',
            'referentes.*.id_asignatura.required' => 'Cada referente debe pertenecer a una asignatura.',
            'referentes.*.descripcion.required' => 'Cada referente necesita una descripción.',
            'referentes.*.subreferentes.*.descripcion.required' => 'Cada subreferente necesita una descripción.',
            'referentes.*.descripcion.max' => 'Un referente no puede superar los 1000 caracteres.',
            'referentes.*.subreferentes.*.descripcion.max' => 'Un subreferente no puede superar los 1000 caracteres.',
        ]);

        // Docentes con carga en el grado o 153/154 del nivel; el service decide según el estado.
        return $this->apiResponse($this->service->guardarReferentes($this->actor($request), $body['id_curso'], $body['id_periodo'], $body['referentes']));
    }

    // ─── Calificación, vista del curso y cierre ─────────────────

    public function misCursos(Request $request)
    {
        return $this->apiResponse($this->service->misCursos($request->user()->id_user));
    }

    /** Cursos para elegir en la vista de curso: todos con 99/152; si no, los del nivel de quien gestiona. */
    public function filtrosCursos(Request $request)
    {
        $actor = $this->actor($request);
        $todos = PermisosPerfil::tiene($request, Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR);

        return $this->apiResponse($this->service->filtrosCursos($todos ? null : $actor['niveles']));
    }

    /** ?id_curso&id_periodo&id_asignatura: la planilla del docente con carga en esa asignatura y curso. */
    public function planilla(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo() + ['id_asignatura' => ['required', 'integer']]);

        return $this->apiResponse($this->service->planilla($request->user()->id_user, $q['id_curso'], $q['id_periodo'], $q['id_asignatura']));
    }

    /** ?id_curso&id_periodo&id_asignatura: planilla numérica del docente con carga en esa asignatura (la crea la primera vez). */
    public function planillaCuantitativa(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo() + ['id_asignatura' => ['required', 'integer']]);

        return $this->apiResponse($this->cuantitativas->planilla($request->user()->id_user, $q['id_curso'], $q['id_periodo'], $q['id_asignatura']));
    }

    /** { id_curso, id_periodo, id_asignatura, notas: [{ id_estudiante, id_actividad, valor|null }] }: solo las celdas que cambiaron. */
    public function guardarPlanillaCuantitativa(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'id_asignatura' => ['required', 'integer'],
            'notas' => ['present', 'array', 'max:5000'],
            'notas.*.id_estudiante' => ['required', 'integer'],
            'notas.*.id_actividad' => ['required', 'integer'],
            // Número con punto ("88.5"); la escala y los decimales los valida CalculoCuantitativo.
            'notas.*.valor' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999.99'],
        ]);

        return $this->apiResponse($this->cuantitativas->guardarPlanilla($request->user()->id_user, $body['id_curso'], $body['id_periodo'], $body['id_asignatura'], $body['notas']));
    }

    /** Curso, periodo y asignatura de la planilla, más los datos de una nota (columna). */
    private function reglasActividad(bool $conDatos): array
    {
        return $this->reglasCursoPeriodo() + ['id_asignatura' => ['required', 'integer']] + ($conDatos ? [
            'descripcion' => ['required', 'string', 'max:120'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
        ] : []);
    }

    /** { id_curso, id_periodo, id_asignatura, id_componente, notas: [{ descripcion, fecha? }] }: una o varias notas nuevas en un componente. */
    public function crearActividad(Request $request)
    {
        $b = $request->validate($this->reglasActividad(false) + [
            'id_componente' => ['required', 'integer'],
            // Una o varias notas, todas o ninguna.
            'notas' => ['required', 'array', 'min:1', 'max:30'],
            'notas.*.descripcion' => ['required', 'string', 'max:120'],
            'notas.*.fecha' => ['nullable', 'date_format:Y-m-d'],
        ], ['notas.*.descripcion.required' => 'Escribe qué es cada nota (su descripción).']);

        return $this->apiResponse($this->cuantitativas->crearActividades($request->user()->id_user, $b['id_curso'], $b['id_periodo'], $b['id_asignatura'], $b['id_componente'], $b['notas']));
    }

    /** { id_curso, id_periodo, id_asignatura, descripcion, fecha? }: cambia la descripción o la fecha de una nota. */
    public function editarActividad(Request $request, int $id)
    {
        $b = $request->validate($this->reglasActividad(true), ['descripcion.required' => 'Escribe qué es la nota (su descripción).']);

        return $this->apiResponse($this->cuantitativas->editarActividad($request->user()->id_user, $b['id_curso'], $b['id_periodo'], $b['id_asignatura'], $id, $b['descripcion'], $b['fecha'] ?? null));
    }

    /** { id_curso, id_periodo, id_asignatura }: quita una nota (con calificaciones, se desactiva). */
    public function quitarActividad(Request $request, int $id)
    {
        $b = $request->validate($this->reglasActividad(false));

        return $this->apiResponse($this->cuantitativas->quitarActividad($request->user()->id_user, $b['id_curso'], $b['id_periodo'], $b['id_asignatura'], $id));
    }

    /** { id_curso, id_periodo, id_asignatura, ids: [id_actividad] }: quita varias notas, todas o ninguna. */
    public function quitarActividades(Request $request)
    {
        $b = $request->validate($this->reglasActividad(false) + [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['required', 'integer'],
        ]);

        return $this->apiResponse($this->cuantitativas->quitarActividades($request->user()->id_user, $b['id_curso'], $b['id_periodo'], $b['id_asignatura'], $b['ids']));
    }

    /** ?id_curso&id_periodo: notas numéricas del curso por asignatura (mismo acceso que /curso). */
    public function vistaCursoCuantitativa(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo());
        $actor = $this->actor($request);
        if (! $this->veCursoCompleto($request, $actor, $q['id_curso'])) {
            return $this->error('No tienes acceso a las notas de este curso', 403);
        }

        return $this->apiResponse($this->cuantitativas->vistaCurso($actor, $q['id_curso'], $q['id_periodo']));
    }

    /** ?id_curso&id_periodo&id_asignatura&id_estudiante: cambios de sus notas y ajustes (mismo acceso que /curso). */
    public function historialCuantitativo(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo() + ['id_asignatura' => ['required', 'integer'], 'id_estudiante' => ['required', 'integer']]);
        if (! $this->veCursoCompleto($request, $this->actor($request), $q['id_curso'])) {
            return $this->error('No tienes acceso a las notas de este curso', 403);
        }

        return $this->apiResponse($this->cuantitativas->historial($q['id_curso'], $q['id_periodo'], $q['id_asignatura'], $q['id_estudiante']));
    }

    /** { id_curso, id_periodo, id_asignatura, id_estudiante, valor|null, motivo }: ajuste de la definitiva (154; el service exige su nivel). */
    public function ajustarCuantitativa(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'id_asignatura' => ['required', 'integer'],
            'id_estudiante' => ['required', 'integer'],
            'valor' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999.99'],
            'motivo' => ['required', 'string', 'max:500'],
        ], ['motivo.required' => 'Escribe el motivo del ajuste.']);

        return $this->apiResponse($this->cuantitativas->ajustar($this->actor($request), $body['id_curso'], $body['id_periodo'], $body['id_asignatura'], $body['id_estudiante'], $body['valor'], $body['motivo']));
    }

    /** { id_curso, id_periodo, id_asignatura, estudiantes: [{ id_estudiante, notas: [{ id_referente, id_escala|null }] }] } */
    /** ?id_curso&id_periodo: planilla descriptiva (grado DESCRIPTIVA) del docente con carga en el curso. */
    public function planillaDescriptiva(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo());

        return $this->apiResponse($this->service->planillaDescriptiva($request->user()->id_user, $q['id_curso'], $q['id_periodo']));
    }

    /** { id_curso, id_periodo, estudiantes: [{ id_estudiante, textos: [{ id_campo, texto|null }] }] } */
    public function guardarPlanillaDescriptiva(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'estudiantes' => ['required', 'array'],
            'estudiantes.*.id_estudiante' => ['required', 'integer', 'distinct'],
            'estudiantes.*.textos' => ['present', 'array'],
            'estudiantes.*.textos.*.id_campo' => ['required', 'integer'],
            'estudiantes.*.textos.*.texto' => ['present', 'nullable', 'string', 'max:3000'],
            // Observación general del director (opcional): la misma del boletín.
            'estudiantes.*.observacion' => ['sometimes', 'nullable', 'string', 'max:3000'],
        ], [
            'estudiantes.*.textos.*.texto.max' => 'Un texto no puede superar los 3000 caracteres.',
            'estudiantes.*.observacion.max' => 'La observación general no puede superar los 3000 caracteres.',
        ]);

        return $this->apiResponse($this->service->guardarPlanillaDescriptiva($request->user()->id_user, $body['id_curso'], $body['id_periodo'], $body['estudiantes']));
    }

    public function guardarPlanilla(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'id_asignatura' => ['required', 'integer'],
            'estudiantes' => ['required', 'array'],
            'estudiantes.*.id_estudiante' => ['required', 'integer', 'distinct'],
            'estudiantes.*.notas' => ['present', 'array'],
            'estudiantes.*.notas.*.id_referente' => ['required', 'integer'],
            'estudiantes.*.notas.*.id_escala' => ['present', 'nullable', 'integer'],
            // Observación interna por referente (opcional; no sale en el boletín).
            'estudiantes.*.observaciones' => ['sometimes', 'array'],
            'estudiantes.*.observaciones.*.id_referente' => ['required', 'integer'],
            'estudiantes.*.observaciones.*.observacion' => ['present', 'nullable', 'string', 'max:2000'],
        ], ['estudiantes.*.observaciones.*.observacion.max' => 'Una observación no puede superar los 2000 caracteres.']);

        return $this->apiResponse($this->service->guardarPlanilla(
            $request->user()->id_user, $body['id_curso'], $body['id_periodo'], $body['id_asignatura'], $body['estudiantes'],
        ));
    }

    /** ?id_curso&id_periodo: todo lo calificado en el curso. Director del curso, 153/154 de su nivel, 99 o 152. */
    public function vistaCurso(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo());
        $actor = $this->actor($request);

        if (! $this->veCursoCompleto($request, $actor, $q['id_curso'])) {
            return $this->error('No tienes acceso a las notas de este curso', 403);
        }

        return $this->apiResponse($this->service->vistaCurso($actor, $q['id_curso'], $q['id_periodo']));
    }

    /** ¿Ve todo lo calificado en el curso? 99/152, 153/154 de su nivel o su director de grupo. */
    private function veCursoCompleto(Request $request, array $actor, int $idCurso): bool
    {
        return PermisosPerfil::tiene($request, Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR)
            || $this->service->gestionaCurso($actor, $idCurso)
            || $this->service->dirige($actor['id'], $idCurso);
    }

    /** Registro de boletines en todos los niveles: 99, 152 o 173. */
    private static function boletinesDeTodos(Request $request): bool
    {
        return PermisosPerfil::tiene($request, Permiso::GESTION_ACADEMICA, Permiso::NOTAS_CONSULTAR, Permiso::BOLETINES_TODOS);
    }

    /**
     * ?id_anio&id_periodo: registro de boletines del periodo (cada curso con su cierre o sin cerrar;
     * en un año pasado, solo los cerrados). 99, 152 y 173 ven todos los cursos; 153, 154 y 172, los
     * de su nivel.
     */
    public function registroBoletines(Request $request)
    {
        $q = $request->validate(['id_periodo' => ['nullable', 'integer'], 'id_anio' => ['nullable', 'integer']]);

        return $this->apiResponse($this->service->registroBoletines(
            self::boletinesDeTodos($request) ? null : $this->actor($request)['niveles'],
            $q['id_periodo'] ?? null,
            $q['id_anio'] ?? null,
        ));
    }

    /** ?id_curso&id_periodo: las fotos de boletín guardadas al cerrar (el PDF lo arma el frontend). */
    public function boletinesCurso(Request $request)
    {
        $q = $request->validate($this->reglasCursoPeriodo() + ['vista_previa' => ['sometimes', 'boolean']]);
        $actor = $this->actor($request);
        // Desde el Registro de boletines: 173 cualquier curso; 172 los de su nivel.
        $porRegistro = self::boletinesDeTodos($request)
            || (PermisosPerfil::tiene($request, Permiso::BOLETINES_NIVEL) && $this->service->cursoEnNiveles($actor['niveles'], $q['id_curso']));

        // La vista previa (notas aún sin cerrar) también la descarga el Registro: decisión del colegio, 2026-11-20.
        if (! $porRegistro && ! $this->veCursoCompleto($request, $actor, $q['id_curso'])) {
            return $this->error('No tienes acceso a las notas de este curso', 403);
        }

        return $this->apiResponse($this->service->boletinesDelCurso($q['id_curso'], $q['id_periodo'], (bool) ($q['vista_previa'] ?? false)));
    }

    /** ?id_estudiante: su historial de boletines, solo de los cursos que quien pide puede ver. */
    public function boletinesEstudiante(Request $request)
    {
        $q = $request->validate(['id_estudiante' => ['required', 'integer']]);
        $actor = $this->actor($request);

        return $this->apiResponse($this->service->boletinesDelEstudiante(
            $q['id_estudiante'],
            fn (int $idCurso) => $this->veCursoCompleto($request, $actor, $idCurso),
        ));
    }

    /** { id_curso, id_periodo, observaciones: [{ id_estudiante, observacion|null }] } (director del curso). */
    public function guardarObservaciones(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'observaciones' => ['required', 'array'],
            'observaciones.*.id_estudiante' => ['required', 'integer', 'distinct'],
            'observaciones.*.observacion' => ['present', 'nullable', 'string', 'max:3000'],
        ], [
            'observaciones.*.observacion.max' => 'Una observación no puede superar los 3000 caracteres.',
        ]);

        return $this->apiResponse($this->service->guardarObservaciones($request->user()->id_user, $body['id_curso'], $body['id_periodo'], $body['observaciones']));
    }

    /**
     * { id_curso, id_periodo, estudiantes: [{ id_estudiante, inasistencias|null, llegadas_tarde|null }] }:
     * asistencia del boletín a mano, solo donde no hay registros (director en plazo o 154).
     */
    public function guardarAsistenciaManual(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'estudiantes' => ['required', 'array'],
            'estudiantes.*.id_estudiante' => ['required', 'integer', 'distinct'],
            'estudiantes.*.inasistencias' => ['present', 'nullable', 'integer', 'min:0', 'max:365'],
            'estudiantes.*.llegadas_tarde' => ['present', 'nullable', 'integer', 'min:0', 'max:365'],
        ], [
            'estudiantes.*.inasistencias.max' => 'Las inasistencias no pueden pasar de 365.',
            'estudiantes.*.llegadas_tarde.max' => 'Las llegadas tarde no pueden pasar de 365.',
        ]);

        return $this->apiResponse($this->service->guardarAsistenciaManual($this->actor($request), $body['id_curso'], $body['id_periodo'], $body['estudiantes']));
    }

    /** { id_curso, id_periodo, id_estudiante, id_referente, id_escala|null } (154 del nivel). */
    public function ajustar(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo() + [
            'id_estudiante' => ['required', 'integer'],
            'id_referente' => ['required', 'integer'],
            'id_escala' => ['present', 'nullable', 'integer'],
        ]);

        return $this->apiResponse($this->service->ajustar(
            $this->actor($request), $body['id_curso'], $body['id_periodo'], $body['id_estudiante'], $body['id_referente'], $body['id_escala'],
        ));
    }

    /** { id_curso, id_periodo }: cierra el periodo en el curso y guarda los boletines (154 del nivel). */
    public function cerrar(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo());

        return $this->apiResponse($this->service->cerrar($this->actor($request), $body['id_curso'], $body['id_periodo']));
    }

    /**
     * { id_nivel, id_periodo }: cierre general, el periodo en todos los cursos del nivel (154 de ese
     * nivel). Responde { cerrados: [{ curso, boletines, sin_nota }], saltados: [{ curso, motivo }] }.
     */
    public function cerrarNivel(Request $request)
    {
        $body = $request->validate([
            'id_nivel' => ['required', 'integer', 'exists:nivel_academico,id'],
            'id_periodo' => ['required', 'integer'],
        ]);

        return $this->apiResponse($this->service->cerrarNivel($this->actor($request), $body['id_nivel'], $body['id_periodo']));
    }

    /** { id_curso, id_periodo }: reabre el periodo en el curso; borra sus boletines (154 del nivel). */
    public function reabrirCierre(Request $request)
    {
        $body = $request->validate($this->reglasCursoPeriodo());

        return $this->apiResponse($this->service->reabrirCierre($this->actor($request), $body['id_curso'], $body['id_periodo']));
    }
}
