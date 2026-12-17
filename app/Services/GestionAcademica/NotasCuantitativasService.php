<?php

namespace App\Services\GestionAcademica;

use App\Models\AnioEscolar\PeriodoAcademico;
use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\Actividad;
use App\Models\GestionAcademica\CierrePeriodo;
use App\Models\GestionAcademica\DefinitivaAjuste;
use App\Models\GestionAcademica\EscalaValoracion;
use App\Models\GestionAcademica\NotaCuantitativa;
use App\Models\GestionAcademica\NotaCuantitativaHistorial;
use App\Models\GestionAcademica\ObservacionGeneral;
use App\Models\GestionAcademica\PlanillaCuantitativa;
use App\Models\GestionAcademica\SistemaEvaluacion;
use App\Models\GestionAcademica\SistemaEvaluacionComponente;
use App\Models\GestionAcademica\SistemaEvaluacionRango;
use App\Models\Usuarios\NivelAcademico;
use App\Models\Usuarios\Usuario;
use App\Services\Service;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Notas cuantitativas (ver docs/contexto/modulos/notas.md y, en el frontend,
 * docs/plan-notas-cuantitativas.md). Fase 1: los sistemas de evaluación (escala numérica,
 * componentes y rangos de desempeño) y cuál usa cada nivel. Fase 3: la planilla del docente
 * (columnas por componente, notas e historial). Los cálculos viven en CalculoCuantitativo.
 *
 * No inyecta NotasService (NotasService inyectará a este para la foto del boletín): lo compartido
 * se llama por sus métodos estáticos, como NotasService::escalaDelNivel.
 */
class NotasCuantitativasService extends Service
{
    // ─── Planilla del docente (fase 3) ──────────────────────────

    /**
     * Planilla numérica del docente en un curso, una asignatura y un periodo. La crea la primera vez
     * (solo quien la califica: el docente con carga), con la foto de la configuración del sistema
     * del nivel y las columnas de cada componente. Promedios, definitiva y desempeño los calcula
     * CalculoCuantitativo.
     */
    public function planilla(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura): array
    {
        try {
            $ctx = self::contexto($idDocente, $idCurso, $idPeriodo, $idAsignatura);
            if (isset($ctx['error'])) {
                return $ctx;
            }
            $planilla = self::planillaDe($idCurso, $idAsignatura, $idPeriodo);
            // Solo se crea en plazo: abrir un periodo que aún no empieza (o uno vencido sin notas)
            // congelaría hoy la configuración de una planilla que nadie puede llenar todavía.
            if (! $planilla && ! NotasService::periodoEditable($ctx['periodo'])) {
                $nombre = $ctx['periodo']->nombre ?? 'Este periodo';

                return ['error' => true, 'message' => $ctx['periodo']->fecha_inicio > now()->toDateString()
                    ? "«{$nombre}» aún no empieza: su planilla se abre cuando empiece el plazo para notas."
                    : "«{$nombre}» ya pasó su plazo para notas y esta asignatura no tiene notas numéricas en él."];
            }
            $planilla = $planilla ? self::actualizarSinCalificar($planilla, $ctx) : self::crearPlanilla($ctx['curso'], $idAsignatura, $idPeriodo);
            if (is_array($planilla)) {
                return $planilla;
            }

            return ['error' => false, 'message' => 'Planilla', 'data' => self::datosPlanilla($planilla, $ctx)];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /**
     * Guarda notas de la planilla: solo las celdas que vienen (`valor` null = borrarla). Todo o nada:
     * si una no vale (columna ajena, estudiante que no es del curso, fuera de la escala o con más
     * decimales), no se guarda ninguna. Cada cambio deja su fila en el historial. En plazo y sin
     * cierre. Responde la planilla recalculada.
     *
     * @param  array<int, array{id_estudiante: int, id_actividad: int, valor: mixed}>  $notas
     */
    public function guardarPlanilla(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura, array $notas): array
    {
        try {
            $ctx = self::contexto($idDocente, $idCurso, $idPeriodo, $idAsignatura);
            if (isset($ctx['error'])) {
                return $ctx;
            }
            if ($error = NotasService::errorSiCerrado($idCurso, $idPeriodo)) {
                return $error;
            }
            if (! NotasService::periodoEditable($ctx['periodo'])) {
                return ['error' => true, 'message' => 'El periodo está cerrado para notas: ya pasó su fecha límite o aún no empieza.'];
            }
            $planilla = self::planillaDe($idCurso, $idAsignatura, $idPeriodo);
            if (! $planilla) {
                return ['error' => true, 'message' => 'La planilla no existe todavía: ábrela antes de guardar.'];
            }
            // La primera nota fija la configuración: que sea la vigente, también si el docente la tenía abierta de antes.
            $planilla = self::actualizarSinCalificar($planilla, $ctx);

            $config = $planilla->configuracion;
            $componentes = collect($config['componentes'])->keyBy('id');
            $actividades = Actividad::where('id_planilla', $planilla->id)->where('activo', true)->get(['id', 'id_componente', 'nombre'])->keyBy('id');
            $estudiantes = NotasService::estudiantesDe($idCurso, $idPeriodo)->keyBy('id_user');

            $cambios = [];
            foreach ($notas as $n) {
                $actividad = $actividades->get((int) $n['id_actividad']);
                $estudiante = $estudiantes->get((int) $n['id_estudiante']);
                if (! $actividad) {
                    return self::COLUMNA_CAMBIO;
                }
                if (! $estudiante) {
                    return ['error' => true, 'message' => 'No se guardó ninguna nota: uno de los estudiantes no está en este curso.'];
                }
                $valor = $n['valor'] ?? null;
                if ($valor !== null && ($error = CalculoCuantitativo::errorDeNota($config, $valor))) {
                    // Algunos estudiantes tienen apellido "." o espacios de más.
                    $nombre = collect([$estudiante['nombre'], $estudiante['apellido']])->map(fn ($x) => trim((string) $x))->reject(fn ($x) => $x === '' || $x === '.')->implode(' ');
                    $donde = "{$nombre}, ".($componentes[$actividad->id_componente]['nombre'] ?? '').' · '.$actividad->nombre;

                    return ['error' => true, 'message' => "No se guardó ninguna nota. {$donde}: {$error}"];
                }
                $cambios["{$estudiante['id_user']}-{$actividad->id}"] = [$estudiante['id_user'], $actividad->id, $valor === null ? null : CalculoCuantitativo::aCentesimas($valor)];
            }

            $guardadas = DB::transaction(function () use ($cambios, $planilla, $idCurso, $idDocente) {
                // Bloquea la planilla (como crear y quitar notas) y vuelve a mirar las columnas: si otro
                // docente quitó una entre la validación y aquí, sus notas caerían en una columna que no cuenta.
                if ($error = self::bloquearYErrorSiCerrado($planilla)) {
                    return $error;
                }
                $idsActividad = array_values(array_unique(array_column($cambios, 1)));
                if (Actividad::whereIn('id', $idsActividad)->where('activo', true)->count() !== count($idsActividad)) {
                    return null;
                }
                $existentes = NotaCuantitativa::whereIn('id_actividad', array_unique(array_column($cambios, 1)))
                    ->whereIn('id_estudiante', array_unique(array_column($cambios, 0)))->get()
                    ->keyBy(fn (NotaCuantitativa $n) => "{$n->id_estudiante}-{$n->id_actividad}");
                // En bloque (unas pocas consultas sin importar cuántas celdas): una grilla pegada desde
                // Excel son cientos de celdas, y celda por celda eran 2 consultas cada una.
                $borrar = $guardar = $historial = [];
                $ahora = now();
                foreach ($cambios as $clave => [$idEstudiante, $idActividad, $nuevo]) {
                    $nota = $existentes->get($clave);
                    $antes = $nota ? CalculoCuantitativo::aCentesimas($nota->valor) : null;
                    if ($antes === $nuevo) {
                        continue;
                    }
                    if ($nuevo === null) {
                        $borrar[] = $nota->id;
                    } else {
                        $guardar[] = ['id_actividad' => $idActividad, 'id_estudiante' => $idEstudiante, 'id_curso' => $idCurso, 'valor' => self::decimal($nuevo), 'id_docente' => $idDocente];
                    }
                    $historial[] = [
                        'id_planilla' => $planilla->id, 'id_estudiante' => $idEstudiante, 'id_actividad' => $idActividad, 'tipo' => NotaCuantitativaHistorial::NOTA,
                        'valor_anterior' => $antes === null ? null : self::decimal($antes), 'valor_nuevo' => $nuevo === null ? null : self::decimal($nuevo),
                        'motivo' => null, 'id_usuario' => $idDocente, 'fuera_de_plazo' => false, 'created_at' => $ahora,
                    ];
                }
                foreach (array_chunk($borrar, 500) as $ids) {
                    NotaCuantitativa::whereIn('id', $ids)->delete();
                }
                // upsert sobre el unique (actividad, estudiante); Eloquent pone created_at/updated_at.
                foreach (array_chunk($guardar, 500) as $filas) {
                    NotaCuantitativa::upsert($filas, ['id_actividad', 'id_estudiante'], ['valor', 'id_docente', 'id_curso', 'updated_at']);
                }
                foreach (array_chunk($historial, 500) as $filas) {
                    NotaCuantitativaHistorial::insert($filas);
                }

                return count($historial);
            });
            if (is_array($guardadas)) {
                return $guardadas;
            }
            if ($guardadas === null) {
                return self::COLUMNA_CAMBIO;
            }

            return ['error' => false, 'message' => $guardadas === 0 ? 'No había cambios que guardar' : ($guardadas === 1 ? '1 nota guardada' : "{$guardadas} notas guardadas"),
                'data' => self::datosPlanilla($planilla, $ctx)];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    // ─── Notas (columnas) que crea el docente ────────────────────

    /**
     * 409: la planilla cambió (p. ej. otro docente de la asignatura quitó esa nota). El frontend la
     * recarga conservando lo demás que estaba sin guardar.
     */
    private const COLUMNA_CAMBIO = ['error' => true, 'status' => 409, 'message' => 'No se guardó ninguna nota: una de las columnas ya no está en la planilla (otro docente la quitó o cambió). Se recargó la planilla: revisa y guarda de nuevo.'];

    /** Hasta cuántas notas activas tiene un componente en una planilla. */
    private const MAX_NOTAS = 30;

    private const MSJ_FIJAS = 'Las notas de este componente las define la institución: se califica en ellas, pero no se agregan, editan ni quitan desde la planilla.';

    /** ¿El componente tiene columnas fijas en esta planilla? Según su foto: marcarlo después no cambia las ya creadas. */
    private static function esFijo(PlanillaCuantitativa $planilla, int $idComponente): bool
    {
        return ! empty(collect($planilla->configuracion['componentes'])->firstWhere('id', $idComponente)['notas_fijas'] ?? null);
    }

    /**
     * Agrega una o varias notas (columnas) a un componente de la planilla, todas o ninguna: cada una es
     * "Nota N" con la descripción que escribe el docente y fecha opcional. N sigue al mayor número usado
     * (también de las quitadas), para no repetirse.
     *
     * @param  array<int, array{descripcion: string, fecha?: ?string}>  $notas
     */
    public function crearActividades(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura, int $idComponente, array $notas): array
    {
        try {
            $ctx = self::planillaEditable($idDocente, $idCurso, $idPeriodo, $idAsignatura);
            if (isset($ctx['error'])) {
                return $ctx;
            }
            $planilla = $ctx['planilla'];
            if (! collect($planilla->configuracion['componentes'])->contains('id', $idComponente)) {
                return ['error' => true, 'message' => 'Ese componente no es de esta planilla.'];
            }
            if (self::esFijo($planilla, $idComponente)) {
                return ['error' => true, 'message' => self::MSJ_FIJAS];
            }
            $notas = array_map(fn ($n) => ['descripcion' => trim((string) ($n['descripcion'] ?? '')), 'fecha' => $n['fecha'] ?? null], $notas);
            if (! $notas || in_array('', array_column($notas, 'descripcion'), true)) {
                return ['error' => true, 'message' => 'Escribe qué es cada nota (su descripción).'];
            }

            $error = DB::transaction(function () use ($planilla, $idComponente, $notas) {
                // Bloquea la planilla: dos creaciones a la vez se hacen una tras otra (el bloqueo de las
                // filas del componente no cubre el caso de que aún no tenga ninguna).
                if ($error = self::bloquearYErrorSiCerrado($planilla)) {
                    return $error['message'];
                }
                $delComponente = Actividad::where('id_planilla', $planilla->id)->where('id_componente', $idComponente)->lockForUpdate()->get(['id', 'nombre', 'activo']);
                $activas = $delComponente->where('activo', true)->count();
                if ($activas + count($notas) > self::MAX_NOTAS) {
                    return 'Un componente admite hasta '.self::MAX_NOTAS." notas: tiene {$activas} y se pidieron ".count($notas).'.';
                }
                // El mayor número usado + 1 (no la cantidad: una nota borrada dejaría un número repetido).
                $numero = (int) $delComponente->map(fn (Actividad $a) => (int) preg_replace('/\D/', '', $a->nombre))->max();
                $orden = (int) Actividad::where('id_planilla', $planilla->id)->max('orden');
                foreach ($notas as $n) {
                    Actividad::create([
                        'id_planilla' => $planilla->id, 'id_componente' => $idComponente,
                        'nombre' => 'Nota '.(++$numero), 'descripcion' => $n['descripcion'], 'fecha' => $n['fecha'],
                        'orden' => ++$orden,
                    ]);
                }

                return null;
            });

            return $error
                ? ['error' => true, 'message' => $error]
                : ['error' => false, 'message' => count($notas) === 1 ? 'Nota agregada' : count($notas).' notas agregadas', 'data' => self::datosPlanilla($planilla, $ctx)];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /** Cambia la descripción o la fecha de una nota activa de la planilla. */
    public function editarActividad(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura, int $idActividad, string $descripcion, ?string $fecha): array
    {
        try {
            $ctx = self::planillaEditable($idDocente, $idCurso, $idPeriodo, $idAsignatura);
            if (isset($ctx['error'])) {
                return $ctx;
            }
            $actividad = Actividad::where('id_planilla', $ctx['planilla']->id)->where('activo', true)->find($idActividad);
            if (! $actividad) {
                return ['error' => true, 'message' => 'Esa nota no es de esta planilla o ya se quitó.'];
            }
            if (self::esFijo($ctx['planilla'], $actividad->id_componente)) {
                return ['error' => true, 'message' => self::MSJ_FIJAS];
            }
            $descripcion = trim($descripcion);
            if ($descripcion === '') {
                return ['error' => true, 'message' => 'Escribe qué es la nota (su descripción).'];
            }
            $actividad->update(['descripcion' => $descripcion, 'fecha' => $fecha]);

            return ['error' => false, 'message' => 'Nota actualizada', 'data' => self::datosPlanilla($ctx['planilla'], $ctx)];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /**
     * Quita una o varias notas de la planilla, todas o ninguna. Con calificaciones se desactiva: deja de
     * contar en el promedio, pero sus notas y su historial se conservan; sin ellas se borra. Las de
     * componentes fijos no se tocan.
     *
     * @param  array<int, int>  $ids
     */
    public function quitarActividades(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura, array $ids): array
    {
        try {
            $ctx = self::planillaEditable($idDocente, $idCurso, $idPeriodo, $idAsignatura);
            if (isset($ctx['error'])) {
                return $ctx;
            }
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $planilla = $ctx['planilla'];
            // Con la planilla bloqueada (como guardar y crear): un guardado en curso termina antes, así
            // que "¿tiene notas?" no cambia entre la consulta y el borrado.
            $conNotas = DB::transaction(function () use ($ids, $planilla) {
                if ($error = self::bloquearYErrorSiCerrado($planilla)) {
                    return $error['message'];
                }
                $actividades = Actividad::where('id_planilla', $planilla->id)->where('activo', true)->whereIn('id', $ids)->get();
                if (! $ids || $actividades->count() !== count($ids)) {
                    return count($ids) === 1 ? 'Esa nota no es de esta planilla o ya se quitó.' : 'No se quitó ninguna: una de las notas no es de esta planilla o ya se quitó.';
                }
                if ($actividades->contains(fn (Actividad $a) => self::esFijo($planilla, $a->id_componente))) {
                    return self::MSJ_FIJAS;
                }
                $conNotas = NotaCuantitativa::whereIn('id_actividad', $ids)->distinct()->pluck('id_actividad')->map(fn ($x) => (int) $x)->all();
                Actividad::whereIn('id', $conNotas)->update(['activo' => false]);
                Actividad::whereIn('id', array_diff($ids, $conNotas))->delete();

                return $conNotas;
            });
            if (is_string($conNotas)) {
                return ['error' => true, 'message' => $conNotas];
            }

            $n = count($ids);
            $quitadas = $n === 1 ? 'Nota quitada' : "{$n} notas quitadas";

            return ['error' => false, 'message' => $conNotas
                ? "{$quitadas}: sus calificaciones ya no cuentan en el promedio y quedan guardadas en el historial."
                : $quitadas, 'data' => self::datosPlanilla($ctx['planilla'], $ctx)];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /** Contexto para cambiar las columnas: el de la planilla, en plazo, sin cierre y con la planilla ya creada. */
    private static function planillaEditable(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura): array
    {
        $ctx = self::contexto($idDocente, $idCurso, $idPeriodo, $idAsignatura);
        if (isset($ctx['error'])) {
            return $ctx;
        }
        if ($error = NotasService::errorSiCerrado($idCurso, $idPeriodo)) {
            return $error;
        }
        if (! NotasService::periodoEditable($ctx['periodo'])) {
            return ['error' => true, 'message' => 'El periodo está cerrado para notas: ya pasó su fecha límite o aún no empieza.'];
        }
        $planilla = self::planillaDe($idCurso, $idAsignatura, $idPeriodo);

        return $planilla ? $ctx + ['planilla' => $planilla] : ['error' => true, 'message' => 'La planilla no existe todavía: ábrela primero.'];
    }

    /**
     * Curso, periodo y asignatura de una planilla, validados: curso activo con grado cuyo nivel
     * califica con nota, periodo existente y carga activa del docente en esa asignatura del curso.
     *
     * @return array{curso: Cursos, periodo: PeriodoAcademico, asignatura: object}|array{error: true, message: string}
     */
    private static function contexto(int $idDocente, int $idCurso, int $idPeriodo, int $idAsignatura): array
    {
        $curso = Cursos::with(['nivel:id,nombre,metodo_calificacion,id_sistema_evaluacion', 'grado:id,nombre', 'director:id_user,nombre,apellido'])
            ->find($idCurso, ['id', 'nombre', 'id_nivel', 'id_grado', 'id_director', 'activo']);
        if (! $curso || ! $curso->activo) {
            return ['error' => true, 'message' => 'Curso no encontrado'];
        }
        if (! NivelAcademico::califNumerica($curso->nivel?->metodo_calificacion)) {
            return ['error' => true, 'message' => 'El nivel de este curso no se califica con nota numérica.'];
        }
        if ($curso->id_grado === null) {
            return ['error' => true, 'message' => 'Este curso no tiene grado: asígnaselo en Cursos.'];
        }
        $periodo = PeriodoAcademico::find($idPeriodo);
        if (! $periodo) {
            return ['error' => true, 'message' => 'Periodo no encontrado'];
        }
        if (! NotasService::asignaturasConCarga($idDocente, $idCurso)->contains($idAsignatura)) {
            return ['error' => true, 'message' => 'No tienes carga académica en esa asignatura en este curso.'];
        }
        $asignatura = DB::table('academico_asignatura')->where('id', $idAsignatura)->first(['id', 'nombre']);

        return ['curso' => $curso, 'periodo' => $periodo, 'asignatura' => $asignatura];
    }

    private static function planillaDe(int $idCurso, int $idAsignatura, int $idPeriodo): ?PlanillaCuantitativa
    {
        return PlanillaCuantitativa::where('id_curso', $idCurso)->where('id_asignatura', $idAsignatura)->where('id_periodo_academico', $idPeriodo)->first();
    }

    /**
     * Crea la planilla con la foto de la configuración y **sin columnas**: el docente crea las notas de
     * cada componente (`crearActividades`). Si el nivel no tiene sistema, o su sistema ya no cubre la
     * escala del nivel, no se crea (fail-closed). Dos aperturas a la vez: el unique deja una y se relee.
     */
    private static function crearPlanilla(Cursos $curso, int $idAsignatura, int $idPeriodo): PlanillaCuantitativa|array
    {
        $sistema = self::sistemaDelNivel($curso->nivel);
        if (is_array($sistema)) {
            return $sistema;
        }

        try {
            return DB::transaction(function () use ($curso, $idAsignatura, $idPeriodo, $sistema) {
                $foto = self::fotoConfiguracion($sistema);
                $planilla = PlanillaCuantitativa::create([
                    'id_curso' => $curso->id, 'id_asignatura' => $idAsignatura, 'id_periodo_academico' => $idPeriodo,
                    'id_sistema' => $sistema->id, 'configuracion' => $foto,
                ]);
                self::crearNotasFijas($planilla);

                return $planilla;
            });
        } catch (QueryException $e) {
            // Otra petición la creó entre la búsqueda y el insert (unique curso + asignatura + periodo).
            return self::planillaDe($curso->id, $idAsignatura, $idPeriodo) ?? throw $e;
        }
    }

    /** El sistema con que califica el nivel, o el error si no tiene uno activo que cubra su escala. */
    private static function sistemaDelNivel(?NivelAcademico $nivel): SistemaEvaluacion|array
    {
        $sistema = $nivel?->id_sistema_evaluacion ? SistemaEvaluacion::with(['componentes', 'rangos'])->find($nivel->id_sistema_evaluacion) : null;
        if (! $sistema || ! $sistema->activo) {
            return ['error' => true, 'message' => "El nivel «{$nivel?->nombre}» no tiene un sistema de evaluación numérica. Coordinación lo asigna en Configuración académica → Método de calificación."];
        }
        if ($error = self::errorDeCobertura($sistema->rangos->pluck('id_escala')->all(), $nivel)) {
            return ['error' => true, 'message' => "El sistema de evaluación del nivel no está completo: {$error}"];
        }

        return $sistema;
    }

    /** Los componentes con columnas fijas traen sus notas ya creadas (las define la institución). */
    private static function crearNotasFijas(PlanillaCuantitativa $planilla): void
    {
        $orden = 0;
        foreach ($planilla->configuracion['componentes'] as $c) {
            foreach ($c['notas_fijas'] ?? [] as $i => $descripcion) {
                Actividad::create([
                    'id_planilla' => $planilla->id, 'id_componente' => $c['id'],
                    'nombre' => 'Nota '.($i + 1), 'descripcion' => $descripcion, 'orden' => ++$orden,
                ]);
            }
        }
    }

    /**
     * Al abrir (o calificar por primera vez) una planilla sin historial, en plazo y sin cierre, toma la
     * configuración vigente del nivel: así una corrección del sistema llega a las que solo se abrieron.
     * Con la primera nota o ajuste queda fija. Las notas fijas se crean de nuevo; las del docente se
     * conservan, salvo las de un componente que ya no está o que pasó a ser fijo: se desactivan, y reaparecen si el
     * componente vuelve a ser del docente.
     */
    private static function actualizarSinCalificar(PlanillaCuantitativa $planilla, array $ctx): PlanillaCuantitativa
    {
        $sistema = NotasService::periodoEditable($ctx['periodo']) ? self::sistemaDelNivel($ctx['curso']->nivel) : null;
        if (! $sistema instanceof SistemaEvaluacion) {
            return $planilla;
        }
        $foto = self::fotoConfiguracion($sistema);
        if ($planilla->configuracion == $foto) {
            return $planilla;
        }

        return DB::transaction(function () use ($planilla, $sistema, $foto) {
            if (self::bloquearYErrorSiCerrado($planilla) || NotaCuantitativaHistorial::where('id_planilla', $planilla->id)->exists()) {
                return $planilla;
            }
            $planilla->refresh();
            $fijas = fn (array $config) => collect($config['componentes'])->filter(fn ($c) => ! empty($c['notas_fijas']))->pluck('id');
            $delDocente = collect($foto['componentes'])->pluck('id')->diff($fijas($foto));
            Actividad::where('id_planilla', $planilla->id)->where('activo', true)->whereIn('id_componente', $fijas($planilla->configuracion))->delete();
            Actividad::where('id_planilla', $planilla->id)->whereNotIn('id_componente', $delDocente)->update(['activo' => false]);
            // Sin calificaciones, las desactivadas son las que ocultó otro cambio: si su componente vuelve, reaparecen.
            Actividad::where('id_planilla', $planilla->id)->whereIn('id_componente', $delDocente)->update(['activo' => true]);
            $planilla->update(['id_sistema' => $sistema->id, 'configuracion' => $foto]);
            self::crearNotasFijas($planilla);

            return $planilla;
        });
    }

    /**
     * Notas (columnas) del docente que ocultó un cambio del sistema (`actualizarSinCalificar`), para
     * avisarle hasta que empiece a calificar. Son las desactivadas sin ninguna nota: al quitar una, el
     * docente la borra si no tiene notas y solo la desactiva si las tiene.
     *
     * @return array<int, array{descripcion: string, componente: ?string}>
     */
    private static function notasOcultas(PlanillaCuantitativa $planilla): array
    {
        $ocultas = DB::table('academico_actividad as a')
            ->leftJoin('academico_sistema_evaluacion_componente as c', 'c.id', '=', 'a.id_componente')
            ->where('a.id_planilla', $planilla->id)->where('a.activo', false)
            ->whereNotExists(fn ($q) => $q->from('academico_nota_cuantitativa as n')->whereColumn('n.id_actividad', 'a.id'))
            ->orderBy('a.orden')->get(['a.nombre', 'a.descripcion', 'c.nombre as componente']);
        if ($ocultas->isEmpty() || NotaCuantitativaHistorial::where('id_planilla', $planilla->id)->exists()) {
            return [];
        }

        return $ocultas->map(fn ($a) => ['descripcion' => $a->descripcion ?: $a->nombre, 'componente' => $a->componente])->all();
    }

    /** Bloquea las planillas de un curso en un periodo hasta el fin de la transacción (la usa el cierre). */
    public static function bloquearPlanillas(int $idCurso, int $idPeriodo): void
    {
        PlanillaCuantitativa::where('id_curso', $idCurso)->where('id_periodo_academico', $idPeriodo)->lockForUpdate()->get(['id']);
    }

    /**
     * Dentro de una transacción y antes de leer nada: bloquea la planilla y vuelve a mirar el cierre,
     * que pudo ocurrir desde la primera validación.
     */
    private static function bloquearYErrorSiCerrado(PlanillaCuantitativa $planilla): ?array
    {
        PlanillaCuantitativa::whereKey($planilla->id)->lockForUpdate()->first(['id']);

        return NotasService::errorSiCerrado($planilla->id_curso, $planilla->id_periodo_academico);
    }

    /**
     * La configuración del sistema tal como queda en la planilla (enteros, ver configDe) más los
     * nombres para mostrar: componentes activos con nombre, sigla, porcentaje y mínimo de notas, y
     * los rangos con el nombre, la sigla y el color de su desempeño.
     */
    public static function fotoConfiguracion(SistemaEvaluacion $s): array
    {
        $config = self::configDe($s);
        $escala = EscalaValoracion::whereIn('id', array_column($config['rangos'], 'id_escala'))->get(['id', 'nombre', 'abreviatura', 'color'])->keyBy('id');

        // array_merge, no `+`: los componentes y rangos con nombre reemplazan a los de configDe.
        return array_merge(['sistema' => ['id' => $s->id, 'nombre' => $s->nombre]], $config, [
            'componentes' => $s->componentes->where('activo', true)->map(fn ($c) => [
                'id' => (int) $c->id, 'nombre' => $c->nombre, 'abreviatura' => $c->abreviatura,
                'porcentaje' => CalculoCuantitativo::aCentesimas($c->porcentaje), 'minimo_notas' => $c->minimo_notas === null ? null : (int) $c->minimo_notas,
                // Columnas fijas (descripciones) o null. Queda en la foto: marcarlas después no cambia las planillas ya creadas.
                'notas_fijas' => $c->notas_fijas ?: null,
            ])->values()->all(),
            'rangos' => array_map(fn ($r) => $r + [
                'nombre' => $escala->get($r['id_escala'])?->nombre ?? '—',
                'abreviatura' => $escala->get($r['id_escala'])?->abreviatura,
                'color' => $escala->get($r['id_escala'])?->color,
            ], $config['rangos']),
        ]);
    }

    /** Lo que ve la planilla: ficha, sistema, componentes con sus columnas, rangos y cada estudiante con sus notas y su resultado. */
    private static function datosPlanilla(PlanillaCuantitativa $planilla, array $ctx): array
    {
        ['curso' => $curso, 'periodo' => $periodo, 'asignatura' => $asignatura] = $ctx;
        $config = $planilla->configuracion;
        $estudiantes = NotasService::estudiantesDe($curso->id, $periodo->id);
        ['actividades' => $actividades, 'estudiantes' => $calculo] = self::calcular($planilla, $estudiantes->pluck('id_user')->all());
        $rangos = collect($config['rangos'])->keyBy('id_escala');
        $cerrado = NotasService::errorSiCerrado($curso->id, $periodo->id) !== null;
        $enPlazo = NotasService::periodoEditable($periodo);
        $n = fn (?int $c) => CalculoCuantitativo::aNumero($c);
        // El mínimo de notas solo avisa (no entra en el cálculo): se lee del sistema vigente, no de la foto,
        // para que fijarlo a mitad de periodo llegue también a las planillas ya creadas.
        $minimos = SistemaEvaluacionComponente::whereIn('id', array_column($config['componentes'], 'id'))->pluck('minimo_notas', 'id');

        return [
            'curso' => ['id' => $curso->id, 'nombre' => $curso->nombre],
            'grado' => $curso->grado?->nombre,
            'asignatura' => ['id' => (int) $asignatura->id, 'nombre' => $asignatura->nombre],
            'director' => $curso->director ? trim("{$curso->director->nombre} {$curso->director->apellido}") : null,
            'periodo' => ['id' => $periodo->id, 'nombre' => $periodo->nombre, 'fecha_limite_notas' => $periodo->fecha_limite_notas ?? $periodo->fecha_fin],
            'periodo_editable' => $enPlazo,
            'cerrado' => $cerrado,
            'editable' => $enPlazo && ! $cerrado,
            'sistema' => [
                'nombre' => $config['sistema']['nombre'] ?? null,
                'minima' => $n($config['minima']), 'maxima' => $n($config['maxima']),
                'decimales' => $config['decimales'], 'redondeo' => $config['redondeo'],
            ],
            'componentes' => collect($config['componentes'])->map(fn ($c) => [
                'id' => $c['id'], 'nombre' => $c['nombre'], 'abreviatura' => $c['abreviatura'], 'porcentaje' => $n($c['porcentaje']),
                'minimo_notas' => isset($minimos[$c['id']]) ? (int) $minimos[$c['id']] : null,
                // Columnas fijas (las define la institución): el docente califica pero no agrega, edita ni quita.
                'fijas' => ! empty($c['notas_fijas'] ?? null),
                'actividades' => $actividades->where('id_componente', $c['id'])->map(fn (Actividad $a) => ['id' => $a->id, 'nombre' => $a->nombre, 'descripcion' => $a->descripcion, 'fecha' => $a->fecha?->format('Y-m-d')])->values(),
            ])->values(),
            'notas_ocultas' => self::notasOcultas($planilla),
            'rangos' => array_map(fn ($r) => [
                'id_escala' => $r['id_escala'], 'nombre' => $rangos[$r['id_escala']]['nombre'] ?? '—',
                'abreviatura' => $rangos[$r['id_escala']]['abreviatura'] ?? null, 'color' => $rangos[$r['id_escala']]['color'] ?? null,
                'desde' => $n($r['desde']), 'hasta' => $n($r['hasta']),
            ], CalculoCuantitativo::rangosConHasta($config)),
            'estudiantes' => $estudiantes->map(fn ($e) => collect($e)->only(['id_user', 'nombre', 'apellido', 'documento', 'foto_carnet', 'en_curso'])->all() + [
                // id_actividad → nota (objeto aunque esté vacío).
                'notas' => (object) array_map($n, $calculo[$e['id_user']]['notas']),
                'resultado' => $calculo[$e['id_user']]['resultado'],
            ])->values(),
        ];
    }

    /**
     * Notas y resultado de cada estudiante en una planilla (la planilla del docente y Notas del curso
     * usan este mismo cálculo): CalculoCuantitativo con la configuración de la planilla, más el ajuste
     * de coordinación si lo hay.
     *
     * @param  array<int, int>  $idsEstudiante
     * @return array{actividades: Collection, estudiantes: array<int, array{notas: array<int, int>, resultado: array}>}
     */
    private static function calcular(PlanillaCuantitativa $planilla, array $idsEstudiante): array
    {
        $config = $planilla->configuracion;
        $actividades = Actividad::where('id_planilla', $planilla->id)->where('activo', true)->orderBy('orden')->orderBy('id')->get(['id', 'id_componente', 'nombre', 'descripcion', 'fecha']);
        $mapa = $actividades->mapWithKeys(fn (Actividad $a) => [$a->id => $a->id_componente])->all();
        $notas = NotaCuantitativa::whereIn('id_actividad', array_keys($mapa))->whereIn('id_estudiante', $idsEstudiante)
            ->get(['id_actividad', 'id_estudiante', 'valor'])->groupBy('id_estudiante');
        $ajustes = DefinitivaAjuste::where('id_planilla', $planilla->id)->whereIn('id_estudiante', $idsEstudiante)->get()->keyBy('id_estudiante');
        $quienes = Usuario::whereIn('id_user', $ajustes->pluck('id_usuario')->unique())->get(['id_user', 'nombre', 'apellido'])->keyBy('id_user');

        $estudiantes = [];
        foreach ($idsEstudiante as $id) {
            $suyas = ($notas[$id] ?? collect())->mapWithKeys(fn ($x) => [(int) $x->id_actividad => CalculoCuantitativo::aCentesimas($x->valor)])->all();
            $estudiantes[$id] = ['notas' => $suyas, 'resultado' => self::formatoResultado($config, CalculoCuantitativo::resultado($config, $mapa, $suyas), $ajustes->get($id), $quienes)];
        }

        return ['actividades' => $actividades, 'estudiantes' => $estudiantes];
    }

    /** El resultado del motor para la API: números, desempeño con nombre y color, el ajuste y lo que vale (`final`). */
    private static function formatoResultado(array $config, array $r, ?DefinitivaAjuste $ajuste, Collection $quienes): array
    {
        $n = fn (?int $c) => CalculoCuantitativo::aNumero($c);
        $rangos = collect($config['rangos'])->keyBy('id_escala');
        $desempeno = function (?int $id) use ($rangos) {
            $x = $id === null ? null : $rangos->get($id);

            return $x ? ['id' => $x['id_escala'], 'nombre' => $x['nombre'], 'abreviatura' => $x['abreviatura'], 'color' => $x['color'], 'descripcion' => null] : null;
        };
        $ajustado = $ajuste ? CalculoCuantitativo::aCentesimas($ajuste->valor) : null;
        $quien = $ajuste ? $quienes->get($ajuste->id_usuario) : null;

        return [
            // Cada componente con su promedio y el desempeño de ese promedio (mismos rangos y motor; solo informativo:
            // el desempeño que vale es el de la definitiva).
            'componentes' => (object) array_map(fn ($c) => [
                'promedio' => $n($c['promedio']), 'registradas' => $c['registradas'], 'total' => $c['total'],
                'desempeno' => $desempeno($c['promedio'] === null ? null : CalculoCuantitativo::desempeno($config, $c['promedio'])),
            ], $r['componentes']),
            'acumulado' => $n($r['acumulado']),
            'definitiva' => $n($r['definitiva']),
            'estado' => $r['estado'],
            'desempeno' => $desempeno($r['id_escala']),
            'ajuste' => $ajuste ? [
                'valor' => $n($ajustado), 'motivo' => $ajuste->motivo,
                'por' => $quien ? trim("{$quien->nombre} {$quien->apellido}") : null, 'fecha' => $ajuste->updated_at?->toIso8601String(),
            ] : null,
            // Lo que vale (boletín): el ajuste si lo hay; si no, la definitiva (solo existe completa).
            'final' => $n($ajustado ?? $r['definitiva']),
            'desempeno_final' => $desempeno($ajustado !== null ? CalculoCuantitativo::desempeno($config, $ajustado) : $r['id_escala']),
        ];
    }

    // ─── Notas del curso y ajuste de coordinación (fase 4) ──────

    /**
     * Notas numéricas de un curso en un periodo, por asignatura (las que tienen carga activa en el
     * curso y las que ya tienen planilla): para el director, 153/154 de su nivel, 99 y 152 (el
     * controller decide el acceso). Cada celda es el resultado de la planilla (mismo cálculo que la
     * del docente), con el ajuste. `puede.ajustar`: 154 del nivel y sin cierre (sin mirar el plazo).
     */
    public function vistaCurso(array $actor, int $idCurso, int $idPeriodo): array
    {
        try {
            $curso = Cursos::with(['nivel:id,nombre,metodo_calificacion,id_sistema_evaluacion', 'grado:id,nombre', 'director:id_user,nombre,apellido'])
                ->find($idCurso, ['id', 'nombre', 'id_nivel', 'id_grado', 'id_director', 'activo']);
            if (! $curso || ! NivelAcademico::califNumerica($curso->nivel?->metodo_calificacion) || $curso->id_grado === null) {
                return ['error' => true, 'message' => 'Este curso no se califica con nota numérica (o no tiene grado).'];
            }
            $periodo = PeriodoAcademico::find($idPeriodo);
            if (! $periodo) {
                return ['error' => true, 'message' => 'Periodo no encontrado'];
            }

            ['planillas' => $planillas, 'docentes' => $docentes, 'asignaturas' => $asignaturas] = self::asignaturasDelCurso($idCurso, $idPeriodo);
            $estudiantes = NotasService::estudiantesDe($idCurso, $idPeriodo);
            $ids = $estudiantes->pluck('id_user')->all();
            $calculos = $planillas->map(fn (PlanillaCuantitativa $p) => self::calcular($p, $ids));
            $calculo = $calculos->map(fn ($c) => $c['estudiantes']);
            $cierre = CierrePeriodo::with('usuario:id_user,nombre,apellido')->where('id_curso', $idCurso)->where('id_periodo_academico', $idPeriodo)->first();
            $cerrado = $cierre !== null;
            $aprueba = NotasService::apruebaEnNivel($actor, $curso);
            // Solo numérico: el cierre se hace aquí. En AMBAS se cierra desde la parte cualitativa (plan aprobado).
            $soloNumerica = $curso->nivel?->metodo_calificacion === NivelAcademico::CUANTITATIVA;
            $n = fn (?int $c) => CalculoCuantitativo::aNumero($c);
            // Solo numérico: la observación general y la asistencia del boletín se escriben aquí (en Ambas, en Referentes).
            $esDirector = $curso->id_director !== null && (int) $curso->id_director === $actor['id'];
            $editable = NotasService::periodoEditable($periodo);
            // En AMBAS no se muestran aquí: no se consultan (null).
            $observaciones = $soloNumerica ? ObservacionGeneral::whereIn('id_estudiante', $ids)->where('id_periodo_academico', $idPeriodo)->pluck('observacion', 'id_estudiante') : collect();
            $asistencia = $soloNumerica ? app(NotasService::class)->asistenciaDe(collect($ids), $periodo) : collect();

            // La leyenda, con el sistema que hoy tiene el nivel (cada planilla calcula con el suyo).
            $sistema = $curso->nivel?->id_sistema_evaluacion ? SistemaEvaluacion::with(['componentes', 'rangos'])->find($curso->nivel->id_sistema_evaluacion) : null;
            $leyenda = $sistema ? self::fotoConfiguracion($sistema) : null;

            return ['error' => false, 'message' => 'Notas numéricas del curso', 'data' => [
                'curso' => ['id' => $curso->id, 'nombre' => $curso->nombre],
                'grado' => $curso->grado?->nombre,
                'director' => $curso->director ? trim("{$curso->director->nombre} {$curso->director->apellido}") : null,
                'periodo' => ['id' => $periodo->id, 'nombre' => $periodo->nombre, 'fecha_limite_notas' => $periodo->fecha_limite_notas ?? $periodo->fecha_fin],
                'periodo_editable' => NotasService::periodoEditable($periodo),
                'cerrado' => $cerrado,
                'cierre' => $cierre ? ['fecha' => $cierre->fecha, 'usuario' => $cierre->usuario ? trim("{$cierre->usuario->nombre} {$cierre->usuario->apellido}") : null] : null,
                'puede' => [
                    'ajustar' => $aprueba && ! $cerrado,
                    // 154 del nivel (como el cierre cualitativo); sin plan que aprobar.
                    'cerrar' => $soloNumerica && $aprueba && ! $cerrado,
                    'reabrir_cierre' => $soloNumerica && $aprueba && $cerrado,
                    // Como en Notas del curso de referentes: observar el director en plazo; asistencia también 154.
                    'observar' => $soloNumerica && $esDirector && $editable && ! $cerrado,
                    'asistencia' => $soloNumerica && (($esDirector && $editable) || $aprueba) && ! $cerrado,
                ],
                'rangos' => $leyenda ? array_map(fn ($r) => [
                    'id_escala' => $r['id_escala'], 'nombre' => collect($leyenda['rangos'])->firstWhere('id_escala', $r['id_escala'])['nombre'] ?? '—',
                    'abreviatura' => collect($leyenda['rangos'])->firstWhere('id_escala', $r['id_escala'])['abreviatura'] ?? null,
                    'color' => collect($leyenda['rangos'])->firstWhere('id_escala', $r['id_escala'])['color'] ?? null,
                    'desde' => $n($r['desde']), 'hasta' => $n($r['hasta']),
                ], CalculoCuantitativo::rangosConHasta($leyenda)) : [],
                'asignaturas' => $asignaturas->map(function ($a) use ($docentes, $planillas, $calculos, $n) {
                    $config = $planillas->get($a->id)?->configuracion;

                    return [
                        'id' => (int) $a->id, 'nombre' => $a->nombre, 'docente' => $docentes[$a->id] ?? null,
                        // La escala con que se ajusta (la de su planilla); null = aún no tiene planilla.
                        'escala' => $config ? ['minima' => $n($config['minima']), 'maxima' => $n($config['maxima']), 'decimales' => $config['decimales']] : null,
                        // Notas (columnas) activas de su planilla: 0 = la planilla existe pero el docente aún no creó notas.
                        'notas' => $calculos->has($a->id) ? $calculos[$a->id]['actividades']->count() : 0,
                    ];
                })->values(),
                'estudiantes' => $estudiantes->map(fn ($e) => collect($e)->only(['id_user', 'nombre', 'apellido', 'documento', 'foto_carnet', 'en_curso'])->all() + [
                    'observacion' => $observaciones[$e['id_user']] ?? null,
                    'asistencia' => $asistencia[$e['id_user']] ?? null,
                    // id_asignatura → resultado (solo las que tienen planilla).
                    'notas' => (object) $calculo->map(fn ($porEst) => $porEst[$e['id_user']]['resultado'])->all(),
                ])->values(),
            ]];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /**
     * Las asignaturas numéricas de un curso en un periodo: las que tienen carga activa en el curso y
     * las que ya tienen planilla, por nombre, con sus docentes (id_asignatura → "Nombre, Nombre").
     *
     * @return array{planillas: Collection, docentes: Collection, asignaturas: Collection}
     */
    private static function asignaturasDelCurso(int $idCurso, int $idPeriodo): array
    {
        $planillas = PlanillaCuantitativa::where('id_curso', $idCurso)->where('id_periodo_academico', $idPeriodo)->get()->keyBy('id_asignatura');
        $docentes = NotasService::consultaCarga()->join('usuarios as u', 'u.id_user', '=', 'da.id_docente')
            ->where('c.id_curso', $idCurso)->distinct()->get(['da.id_asignatura', 'u.nombre', 'u.apellido'])
            ->groupBy('id_asignatura')
            ->map(fn ($filas) => $filas->map(fn ($u) => trim(preg_replace('/\s+/', ' ', "{$u->nombre} {$u->apellido}")))->implode(', '));
        $asignaturas = DB::table('academico_asignatura')->whereIn('id', $docentes->keys()->merge($planillas->keys())->unique()->values())
            ->orderBy('nombre')->get(['id', 'nombre']);

        return ['planillas' => $planillas, 'docentes' => $docentes, 'asignaturas' => $asignaturas];
    }

    /**
     * Cursos con algo calificado en el periodo: una nota en una columna activa o un ajuste de
     * coordinación. Que exista la planilla no basta: se crea cuando el docente la abre.
     *
     * @param  Collection<int, int>  $idsCurso
     * @return Collection<int, int> con los id_curso como llaves
     */
    public static function cursosConNotas(Collection $idsCurso, int $idPeriodo): Collection
    {
        return DB::table('academico_planilla_cuantitativa as p')
            ->where('p.id_periodo_academico', $idPeriodo)->whereIn('p.id_curso', $idsCurso)
            ->where(fn ($q) => $q
                ->whereExists(fn ($q) => $q->from('academico_actividad as a')
                    ->join('academico_nota_cuantitativa as n', 'n.id_actividad', '=', 'a.id')
                    ->whereColumn('a.id_planilla', 'p.id')->where('a.activo', true))
                ->orWhereExists(fn ($q) => $q->from('academico_definitiva_ajuste as d')->whereColumn('d.id_planilla', 'p.id')))
            ->distinct()->pluck('p.id_curso')->flip();
    }

    /**
     * Lo numérico del boletín (el bloque `cuantitativa` de la foto del cierre), por estudiante: la leyenda
     * del sistema y, por asignatura, cada componente con su promedio, la definitiva que vale (el ajuste si
     * lo hay), la calculada y el desempeño. Todo sale de la configuración guardada en cada planilla, no
     * del sistema vivo. Una asignatura sin planilla o incompleta va con `definitiva` null: el boletín
     * muestra "—" y el cierre la cuenta en `sin_definitiva` (decisión 5: avisa, no impide).
     *
     * @param  array<int, int>  $idsEstudiante
     * @return array<int, array{bloque: array, sin_definitiva: int}> por id_estudiante
     */
    public static function paraBoletin(Cursos $curso, PeriodoAcademico $periodo, array $idsEstudiante): array
    {
        ['planillas' => $planillas, 'docentes' => $docentes, 'asignaturas' => $asignaturas] = self::asignaturasDelCurso($curso->id, $periodo->id);
        $calculos = $planillas->map(fn (PlanillaCuantitativa $p) => self::calcular($p, $idsEstudiante)['estudiantes']);
        $n = fn (?int $c) => CalculoCuantitativo::aNumero($c);

        // La leyenda: la de la primera planilla; sin planillas, la del sistema que hoy tiene el nivel.
        $nivel = NivelAcademico::find($curso->id_nivel, ['id', 'id_sistema_evaluacion']);
        $sistemaVivo = $planillas->isEmpty() && $nivel?->id_sistema_evaluacion ? SistemaEvaluacion::with(['componentes', 'rangos'])->find($nivel->id_sistema_evaluacion) : null;
        $config = $planillas->first()?->configuracion ?? ($sistemaVivo ? self::fotoConfiguracion($sistemaVivo) : null);
        $equivalencias = $config ? EscalaValoracion::whereIn('id', array_column($config['rangos'], 'id_escala'))->pluck('equivalencia_nacional', 'id') : collect();
        $leyenda = [
            'sistema' => $config ? ['nombre' => $config['sistema']['nombre'] ?? null, 'minima' => $n($config['minima']), 'maxima' => $n($config['maxima']), 'decimales' => $config['decimales']] : null,
            'rangos' => $config ? array_map(fn ($r) => [
                'nombre' => collect($config['rangos'])->firstWhere('id_escala', $r['id_escala'])['nombre'] ?? '—',
                'abreviatura' => collect($config['rangos'])->firstWhere('id_escala', $r['id_escala'])['abreviatura'] ?? null,
                'desde' => $n($r['desde']), 'hasta' => $n($r['hasta']),
                'equivalencia_nacional' => $equivalencias[$r['id_escala']] ?? null,
            ], CalculoCuantitativo::rangosConHasta($config)) : [],
        ];

        $porEstudiante = [];
        foreach ($idsEstudiante as $id) {
            $filas = $asignaturas->map(function ($a) use ($planillas, $calculos, $docentes, $id, $n) {
                $planilla = $planillas->get($a->id);
                $r = $planilla ? $calculos[$a->id][$id]['resultado'] : null;
                $promedios = $r ? (array) $r['componentes'] : [];
                $desempeno = $r['desempeno_final'] ?? null;

                return [
                    'asignatura' => $a->nombre,
                    'docente' => $docentes[$a->id] ?? null,
                    'decimales' => $planilla ? $planilla->configuracion['decimales'] : null,
                    'componentes' => $planilla ? array_map(fn ($c) => [
                        'nombre' => $c['nombre'], 'abreviatura' => $c['abreviatura'] ?? null, 'porcentaje' => $n($c['porcentaje']),
                        'promedio' => $promedios[$c['id']]['promedio'] ?? null,
                    ], $planilla->configuracion['componentes']) : [],
                    'definitiva' => $r['final'] ?? null,
                    'calculada' => $r['definitiva'] ?? null,
                    'ajustada' => ($r['ajuste'] ?? null) !== null,
                    'estado' => $r['estado'] ?? CalculoCuantitativo::SIN_NOTAS,
                    'desempeno' => $desempeno ? ['nombre' => $desempeno['nombre'], 'abreviatura' => $desempeno['abreviatura'], 'color' => $desempeno['color']] : null,
                ];
            })->values()->all();
            $porEstudiante[$id] = [
                'bloque' => $leyenda + ['asignaturas' => $filas],
                'sin_definitiva' => count(array_filter($filas, fn ($f) => $f['definitiva'] === null)),
            ];
        }

        return $porEstudiante;
    }

    /**
     * Ajuste de coordinación a la definitiva de un estudiante en una asignatura (`valor` null lo quita
     * y vuelve a valer la calculada). Solo 154 del nivel del curso, sin cierre y **sin mirar el plazo**
     * (corrige después de la fecha límite); el motivo es obligatorio. La asignatura tiene que tener
     * planilla. Queda en el historial (AJUSTE, con el motivo y si fue fuera de plazo).
     */
    public function ajustar(array $actor, int $idCurso, int $idPeriodo, int $idAsignatura, int $idEstudiante, mixed $valor, string $motivo): array
    {
        try {
            $curso = Cursos::with('nivel:id,nombre,metodo_calificacion,id_sistema_evaluacion')->find($idCurso, ['id', 'id_nivel', 'id_grado', 'activo']);
            $periodo = PeriodoAcademico::find($idPeriodo);
            if (! $curso || ! $periodo) {
                return ['error' => true, 'message' => 'Curso o periodo no encontrado'];
            }
            if (! NivelAcademico::califNumerica($curso->nivel?->metodo_calificacion)) {
                return ['error' => true, 'message' => 'Este curso no se califica con nota numérica: no tiene definitivas que ajustar.'];
            }
            if (! NotasService::apruebaEnNivel($actor, $curso)) {
                return ['error' => true, 'message' => 'Solo coordinación del nivel (opción 154) ajusta definitivas.'];
            }
            if ($error = NotasService::errorSiCerrado($idCurso, $idPeriodo)) {
                return $error;
            }
            $planilla = self::planillaDe($idCurso, $idAsignatura, $idPeriodo);
            if (! $planilla) {
                return ['error' => true, 'message' => 'Esta asignatura aún no tiene planilla en el periodo: no hay definitiva que ajustar.'];
            }
            // Como la primera nota: un ajuste también fija la configuración.
            $planilla = self::actualizarSinCalificar($planilla, ['curso' => $curso, 'periodo' => $periodo]);
            if (! NotasService::estudiantesDe($idCurso, $idPeriodo)->contains('id_user', $idEstudiante)) {
                return ['error' => true, 'message' => 'El estudiante no está en este curso.'];
            }
            $config = $planilla->configuracion;
            if ($valor !== null && ($error = CalculoCuantitativo::errorDeNota($config, $valor))) {
                return ['error' => true, 'message' => $error];
            }
            $motivo = trim($motivo);
            if ($motivo === '') {
                return ['error' => true, 'message' => 'Escribe el motivo del ajuste.'];
            }

            $nuevo = $valor === null ? null : CalculoCuantitativo::aCentesimas($valor);
            $mensaje = DB::transaction(function () use ($planilla, $idEstudiante, $nuevo, $motivo, $actor, $periodo) {
                if ($error = self::bloquearYErrorSiCerrado($planilla)) {
                    return $error;
                }
                $ajuste = DefinitivaAjuste::where('id_planilla', $planilla->id)->where('id_estudiante', $idEstudiante)->lockForUpdate()->first();
                $antes = $ajuste ? CalculoCuantitativo::aCentesimas($ajuste->valor) : null;
                if ($nuevo === null && ! $ajuste) {
                    return null;
                }
                if ($nuevo === null) {
                    $ajuste->delete();
                } else {
                    DefinitivaAjuste::updateOrCreate(
                        ['id_planilla' => $planilla->id, 'id_estudiante' => $idEstudiante],
                        ['valor' => self::decimal($nuevo), 'motivo' => $motivo, 'id_usuario' => $actor['id']],
                    );
                }
                NotaCuantitativaHistorial::create([
                    'id_planilla' => $planilla->id, 'id_estudiante' => $idEstudiante, 'id_actividad' => null, 'tipo' => NotaCuantitativaHistorial::AJUSTE,
                    'valor_anterior' => $antes === null ? null : self::decimal($antes), 'valor_nuevo' => $nuevo === null ? null : self::decimal($nuevo),
                    'motivo' => $motivo, 'id_usuario' => $actor['id'], 'fuera_de_plazo' => ! NotasService::periodoEditable($periodo),
                ]);

                return $nuevo === null ? 'Ajuste quitado: vuelve a valer la definitiva calculada' : 'Definitiva ajustada a '.CalculoCuantitativo::texto($nuevo);
            });

            if (is_array($mensaje)) {
                return $mensaje;
            }

            return $mensaje === null
                ? ['error' => true, 'message' => 'Ese estudiante no tiene un ajuste que quitar.']
                : ['error' => false, 'message' => $mensaje];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /** Cambios de las notas y de los ajustes de un estudiante en una planilla, lo más reciente primero. */
    public function historial(int $idCurso, int $idPeriodo, int $idAsignatura, int $idEstudiante): array
    {
        try {
            $planilla = self::planillaDe($idCurso, $idAsignatura, $idPeriodo);
            if (! $planilla) {
                return ['error' => false, 'message' => 'Sin historial', 'data' => []];
            }
            $componentes = collect($planilla->configuracion['componentes'])->keyBy('id');
            // Todas, también las quitadas: su historial se sigue viendo.
            $actividades = Actividad::where('id_planilla', $planilla->id)->get(['id', 'id_componente', 'nombre', 'descripcion', 'activo'])->keyBy('id');
            $filas = NotaCuantitativaHistorial::where('id_planilla', $planilla->id)->where('id_estudiante', $idEstudiante)->orderByDesc('id')->limit(200)->get();
            $quienes = Usuario::whereIn('id_user', $filas->pluck('id_usuario')->unique())->get(['id_user', 'nombre', 'apellido'])->keyBy('id_user');
            $n = fn ($v) => $v === null ? null : CalculoCuantitativo::aNumero(CalculoCuantitativo::aCentesimas($v));

            return ['error' => false, 'message' => 'Historial', 'data' => $filas->map(function (NotaCuantitativaHistorial $h) use ($actividades, $componentes, $quienes, $n) {
                $a = $h->id_actividad ? $actividades->get($h->id_actividad) : null;
                $c = $a ? $componentes->get($a->id_componente) : null;
                $quien = $quienes->get($h->id_usuario);

                return [
                    'tipo' => $h->tipo,
                    // Por su descripción, como la nombra la planilla (la tabla numera N1, N2… por posición,
                    // así que "Nota N" no coincidiría tras quitar una); "(quitada)" si ya no está activa.
                    'nota' => $a ? trim(($c['abreviatura'] ?? $c['nombre'] ?? '').' · '.($a->descripcion ?: $a->nombre), ' ·').($a->activo ? '' : ' (quitada)') : null,
                    'antes' => $n($h->valor_anterior), 'despues' => $n($h->valor_nuevo),
                    'motivo' => $h->motivo, 'fuera_de_plazo' => (bool) $h->fuera_de_plazo,
                    'por' => $quien ? trim("{$quien->nombre} {$quien->apellido}") : null,
                    'fecha' => $h->created_at?->toIso8601String(),
                ];
            })->values()];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /**
     * Respuesta ante una excepción. Un error de base de datos (consulta, clave foránea, bloqueo) no se
     * muestra tal cual: el mensaje traería el SQL, la base y el host. Se registra en el log y se responde
     * un texto genérico; los demás errores conservan su mensaje.
     */
    private static function fallo(Throwable $e): array
    {
        if ($e instanceof QueryException) {
            report($e);

            return ['error' => true, 'message' => 'No se pudo completar la operación por un error al guardar los datos. Intenta de nuevo; si se repite, avisa a soporte.'];
        }

        return ['error' => true, 'message' => $e->getMessage()];
    }

    /** Centésimas → texto decimal para guardar (8895 → "88.95"). */
    private static function decimal(int $centesimas): string
    {
        return sprintf('%d.%02d', intdiv($centesimas, 100), $centesimas % 100);
    }
    // ─── Sistemas de evaluación (Configuración académica, 99) ────

    /** Sistemas con sus componentes (también los inactivos), rangos y los niveles que los usan. */
    public function listarSistemas(): array
    {
        try {
            $niveles = NivelAcademico::whereNotNull('id_sistema_evaluacion')->orderBy('id')->get(['id', 'nombre', 'id_sistema_evaluacion'])
                ->groupBy('id_sistema_evaluacion');
            $data = SistemaEvaluacion::with(['componentes', 'rangos'])->orderBy('nombre')->get()
                ->map(fn (SistemaEvaluacion $s) => self::formato($s) + [
                    'niveles' => ($niveles[$s->id] ?? collect())->map(fn ($n) => ['id' => $n->id, 'nombre' => $n->nombre])->values(),
                ]);

            return ['error' => false, 'message' => 'Sistemas de evaluación', 'data' => $data];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /**
     * Crea o actualiza un sistema con sus componentes y rangos (las listas completas, en orden).
     * Componentes: los que traen id se actualizan, los nuevos se crean y los que no vienen se
     * desactivan (no se borran: las planillas los usarán). Rangos: se reemplazan.
     * Valida la configuración (CalculoCuantitativo::errorDeConfiguracion) y, si ya lo usan niveles,
     * que sus rangos sigan cubriendo la escala de cada uno; uno en uso no se desactiva.
     *
     * @param  array{nombre: string, nota_minima: mixed, nota_maxima: mixed, decimales: int, redondeo: string, activo?: bool,
     *     componentes: array<int, array{id?: ?int, nombre: string, abreviatura?: ?string, descripcion?: ?string, porcentaje: mixed, minimo_notas?: ?int, activo?: bool}>,
     *     rangos: array<int, array{id_escala: int, desde: mixed}>}  $data
     */
    public function guardarSistema(array $data, ?int $id = null): array
    {
        try {
            $sistema = $id ? SistemaEvaluacion::find($id) : new SistemaEvaluacion;
            if (! $sistema) {
                return ['error' => true, 'message' => 'No se encontró el sistema de evaluación'];
            }

            $config = self::configDeDatos($data);
            if (is_string($config)) {
                return ['error' => true, 'message' => $config];
            }
            if ($error = CalculoCuantitativo::errorDeConfiguracion($config)) {
                return ['error' => true, 'message' => $error];
            }
            if (count(array_unique(array_column($data['rangos'], 'id_escala'))) !== count($data['rangos'])) {
                return ['error' => true, 'message' => 'Cada desempeño va una sola vez en los rangos.'];
            }

            $niveles = $id ? NivelAcademico::where('id_sistema_evaluacion', $id)->get(['id', 'nombre']) : collect();
            if ($niveles->isNotEmpty() && ! ($data['activo'] ?? true)) {
                return ['error' => true, 'message' => 'Lo usan '.$niveles->pluck('nombre')->implode(', ').': asígnales otro sistema antes de desactivarlo.'];
            }
            foreach ($niveles as $nivel) {
                if ($error = self::errorDeCobertura(array_column($data['rangos'], 'id_escala'), $nivel)) {
                    return ['error' => true, 'message' => $error];
                }
            }

            DB::transaction(function () use ($sistema, $data) {
                $sistema->fill(collect($data)->only(['nombre', 'nota_minima', 'nota_maxima', 'decimales', 'redondeo', 'activo'])->all())->save();

                $existentes = SistemaEvaluacionComponente::where('id_sistema', $sistema->id)->get()->keyBy('id');
                $vienen = [];
                foreach (array_values($data['componentes']) as $orden => $c) {
                    // Columnas fijas: descripciones sin vacías; sin ninguna = las crea el docente. El
                    // mínimo no aplica (la institución ya fija cuántas son).
                    $fijas = collect($c['notas_fijas'] ?? [])->map(fn ($d) => trim((string) $d))->filter()->values()->all() ?: null;
                    $componente = isset($c['id']) ? $existentes->get($c['id']) : null;
                    $componente ??= new SistemaEvaluacionComponente(['id_sistema' => $sistema->id]);
                    $componente->fill([
                        'nombre' => trim($c['nombre']),
                        'abreviatura' => self::textoOpcional($c['abreviatura'] ?? null),
                        'descripcion' => self::textoOpcional($c['descripcion'] ?? null),
                        'porcentaje' => $c['porcentaje'],
                        'minimo_notas' => $fijas === null ? ($c['minimo_notas'] ?? null) : null,
                        'notas_fijas' => $fijas,
                        'orden' => $orden + 1,
                        'activo' => $c['activo'] ?? true,
                    ])->save();
                    $vienen[] = $componente->id;
                }
                SistemaEvaluacionComponente::where('id_sistema', $sistema->id)->whereNotIn('id', $vienen)->update(['activo' => false]);

                SistemaEvaluacionRango::where('id_sistema', $sistema->id)->delete();
                foreach ($data['rangos'] as $r) {
                    SistemaEvaluacionRango::create(['id_sistema' => $sistema->id, 'id_escala' => $r['id_escala'], 'desde' => $r['desde']]);
                }
            });

            return ['error' => false, 'message' => $id ? 'Sistema de evaluación actualizado' : 'Sistema de evaluación creado', 'data' => ['id' => $sistema->id]];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    /**
     * Qué sistema usa un nivel (null = ninguno). Debe estar activo y tener un rango para cada
     * desempeño activo de la escala del nivel, y ninguno de otra escala: si no, una nota podría
     * quedar sin desempeño o con uno que el nivel no usa.
     */
    public function asignarSistemaNivel(int $idNivel, ?int $idSistema): array
    {
        try {
            $nivel = NivelAcademico::find($idNivel);
            if (! $nivel) {
                return ['error' => true, 'message' => 'No se encontró el nivel'];
            }
            if ($idSistema !== null) {
                $sistema = SistemaEvaluacion::with('rangos')->find($idSistema);
                if (! $sistema || ! $sistema->activo) {
                    return ['error' => true, 'message' => 'Ese sistema de evaluación no existe o está inactivo.'];
                }
                if ($error = self::errorDeCobertura($sistema->rangos->pluck('id_escala')->all(), $nivel)) {
                    return ['error' => true, 'message' => $error];
                }
            }
            $nivel->update(['id_sistema_evaluacion' => $idSistema]);

            return ['error' => false, 'message' => $idSistema === null
                ? "{$nivel->nombre}: sin sistema de evaluación"
                : "{$nivel->nombre}: usa «{$sistema->nombre}»", 'data' => $nivel->only(['id', 'nombre', 'metodo_calificacion', 'id_sistema_evaluacion'])];
        } catch (Throwable $e) {
            return self::fallo($e);
        }
    }

    // ─── Configuración para el motor ────────────────────────────

    /** La configuración de un sistema en enteros, como la recibe CalculoCuantitativo (solo componentes activos). */
    public static function configDe(SistemaEvaluacion $s): array
    {
        $s->loadMissing(['componentes', 'rangos']);

        return [
            'minima' => CalculoCuantitativo::aCentesimas($s->nota_minima),
            'maxima' => CalculoCuantitativo::aCentesimas($s->nota_maxima),
            'decimales' => (int) $s->decimales,
            'redondeo' => $s->redondeo,
            'componentes' => $s->componentes->where('activo', true)
                ->map(fn ($c) => ['id' => (int) $c->id, 'porcentaje' => CalculoCuantitativo::aCentesimas($c->porcentaje)])->values()->all(),
            'rangos' => $s->rangos->map(fn ($r) => ['id_escala' => (int) $r->id_escala, 'desde' => CalculoCuantitativo::aCentesimas($r->desde)])->values()->all(),
        ];
    }

    /** Lo recibido al guardar, en la forma de configDe; o el mensaje si un número no se puede leer. */
    private static function configDeDatos(array $data): array|string
    {
        $c = fn ($v) => CalculoCuantitativo::aCentesimas($v);
        $config = [
            'minima' => $c($data['nota_minima']),
            'maxima' => $c($data['nota_maxima']),
            'decimales' => (int) $data['decimales'],
            'redondeo' => $data['redondeo'],
            'componentes' => collect($data['componentes'])->filter(fn ($x) => $x['activo'] ?? true)
                ->map(fn ($x, $i) => ['id' => (int) ($x['id'] ?? -$i - 1), 'porcentaje' => $c($x['porcentaje'])])->values()->all(),
            'rangos' => collect($data['rangos'])->map(fn ($r) => ['id_escala' => (int) $r['id_escala'], 'desde' => $c($r['desde'])])->all(),
        ];
        $numeros = [$config['minima'], $config['maxima'], ...array_column($config['componentes'], 'porcentaje'), ...array_column($config['rangos'], 'desde')];

        return in_array(null, $numeros, true) ? 'Las notas y los porcentajes se escriben con hasta 2 decimales.' : $config;
    }

    /**
     * ¿Los niveles con sistema de evaluación (todos, o los de `$idsNiveles`) siguen teniendo un rango
     * para cada desempeño activo de su escala? Lo llama NotasService::guardarEscala dentro de su
     * transacción, ya con el cambio hecho: si un desempeño nuevo, desactivado o movido de nivel deja
     * un sistema sin cubrir la escala, el mensaje para rechazarlo; si no, null.
     *
     * @param  array<int, int>|null  $idsNiveles  null = todos (cambió la escala general)
     */
    public static function errorDeCoberturaDeNiveles(?array $idsNiveles): ?string
    {
        $niveles = NivelAcademico::whereNotNull('id_sistema_evaluacion')
            ->when($idsNiveles !== null, fn ($q) => $q->whereIn('id', $idsNiveles ?: [0]))
            ->orderBy('id')->get(['id', 'nombre', 'id_sistema_evaluacion']);
        $sistemas = SistemaEvaluacion::with('rangos')->whereIn('id', $niveles->pluck('id_sistema_evaluacion'))->get()->keyBy('id');

        foreach ($niveles as $nivel) {
            $sistema = $sistemas->get($nivel->id_sistema_evaluacion);
            $error = self::errorDeCobertura($sistema?->rangos->pluck('id_escala')->all() ?? [], $nivel);
            if ($error) {
                return "{$error} Ese nivel usa el sistema «".($sistema?->nombre ?? '—').'». Para cambiar la escala: 1) en Método de calificación, deja «Sin sistema» los niveles que lo usan; 2) cambia la escala y luego los rangos del sistema; 3) vuelve a asignarlo.';
            }
        }

        return null;
    }

    /**
     * ¿Los rangos (ids de desempeño) cubren exactamente la escala activa del nivel? Mensaje con lo
     * que falta o sobra, o null.
     *
     * @param  array<int, int>  $idsEscala
     */
    private static function errorDeCobertura(array $idsEscala, NivelAcademico $nivel): ?string
    {
        $escala = NotasService::escalaDelNivel($nivel->id)->pluck('nombre', 'id');
        $rangos = collect($idsEscala)->map(fn ($id) => (int) $id);
        $faltan = $escala->keys()->map(fn ($id) => (int) $id)->diff($rangos);
        $sobran = $rangos->diff($escala->keys()->map(fn ($id) => (int) $id));

        if ($faltan->isNotEmpty()) {
            return "{$nivel->nombre}: falta desde qué nota empieza ".$faltan->map(fn ($id) => "«{$escala[$id]}»")->implode(', ').'.';
        }
        if ($sobran->isNotEmpty()) {
            $nombres = EscalaValoracion::whereIn('id', $sobran)->pluck('nombre')->map(fn ($n) => "«{$n}»")->implode(', ');

            return "{$nivel->nombre}: {$nombres} no ".($sobran->count() === 1 ? 'es' : 'son').' de la escala activa de este nivel (Configuración académica → Escala de valoración).';
        }

        return null;
    }

    private static function formato(SistemaEvaluacion $s): array
    {
        return [
            'id' => $s->id,
            'nombre' => $s->nombre,
            'nota_minima' => (float) $s->nota_minima,
            'nota_maxima' => (float) $s->nota_maxima,
            'decimales' => (int) $s->decimales,
            'redondeo' => $s->redondeo,
            'activo' => (bool) $s->activo,
            'componentes' => $s->componentes->map(fn ($c) => [
                'id' => $c->id, 'nombre' => $c->nombre, 'abreviatura' => $c->abreviatura, 'descripcion' => $c->descripcion,
                'porcentaje' => (float) $c->porcentaje, 'minimo_notas' => $c->minimo_notas === null ? null : (int) $c->minimo_notas, 'notas_fijas' => $c->notas_fijas ?: null, 'calculo' => $c->calculo,
                'orden' => (int) $c->orden, 'activo' => (bool) $c->activo,
            ])->values(),
            'rangos' => $s->rangos->map(fn ($r) => ['id_escala' => (int) $r->id_escala, 'desde' => (float) $r->desde])->values(),
        ];
    }

    private static function textoOpcional(?string $texto): ?string
    {
        $t = trim((string) $texto);

        return $t === '' ? null : $t;
    }
}
