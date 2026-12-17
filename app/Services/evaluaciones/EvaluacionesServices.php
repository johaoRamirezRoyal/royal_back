<?php

namespace App\Services\evaluaciones;

use App\Services\Usuarios\PermisosPerfil;
use App\Enums\TipoPerfil;
use App\Models\Usuarios\Perfil;
use App\Models\Evaluaciones\Evaluacion;
use App\Models\Evaluaciones\EvaluacionNivel;
use App\Models\Evaluaciones\EvaluacionOpcionPregunta;
use App\Models\Evaluaciones\EvaluacionPregunta;
use App\Models\Evaluaciones\EvaluacionRespuestaEvaluacion;
use App\Models\Evaluaciones\EvaluacionRespuestaPregunta;
use App\Models\Evaluaciones\EvaluacionSeccion;
use App\Models\Evaluaciones\EvaluacionServicio;
use App\Models\Evaluaciones\EvaluacionTipoPregunta;
use App\Models\Evaluaciones\EvaluacionTipoPreguntaOpcion;
use App\Models\AnioEscolar\Anio;
use App\Models\AnioEscolar\Periodo;
use App\Models\Usuarios\Usuario;
use App\Services\AnioEscolar\AnioEscolarServices;
use App\Services\AnioEscolar\PeriodoServices;
use App\Services\MailService;
use App\Mail\EvaluacionRespuestaMail;
use App\Services\Documentos\DocumentoPdfService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Support\Permiso;

class EvaluacionesServices
{
    public function __construct(
        private PeriodoServices $periodoServices,
        private AnioEscolarServices $anioEscolarServices,
    ) {}

    // Coordinadores (perfil 26) solo pueden evaluar dentro de su propio nivel
    // (usuarios.id_nivel); el resto de perfiles con acceso administrativo al
    // módulo (Super Admin, Gestión Humana, Administrador, etc.) no tiene esa
    // restricción — ver AGENTS.md, sección "Evaluaciones".

    // Administración total del módulo (161, antes Super Admin, Administrador y Recursos
    // Humanos): ve/edita cualquier evaluación y respuesta, sin restricción de nivel ni de
    // creador. Realizar cualquier evaluación activa (162, antes Super Admin y Recursos
    // Humanos). Super Admin tiene las dos.

    // Perfiles cuyos usuarios no tienen un nivel institucional real (usuarios.id_nivel
    // queda en NULL/0 para todos ellos) — Proveedor (17) son empresas externas, no
    // personal asignado a un nivel académico/administrativo. Si una evaluación con uno
    // de estos perfiles además tiene niveles configurados (ej. el usuario seleccionó un
    // nivel sin darse cuenta de que no aplica), el filtro de nivel se ignora para ellos
    // en vez de dejar la lista de evaluables vacía.
    private const TIPOS_SIN_NIVEL = [TipoPerfil::PROVEEDOR];

    /** Acceso administrativo pleno al módulo: ve/edita cualquier respuesta sin restricción de nivel/propiedad. */
    private function esAdminEvaluaciones(Usuario $u): bool
    {
        return PermisosPerfil::perfilTiene($u->perfil, Permiso::EVALUACIONES_ADMIN_TOTAL);
    }

    /**
     * Quién puede VER una respuesta ya guardada (detalle, PDF, reenviar correo): admin pleno,
     * el coordinador de su mismo nivel (`id_nivel` de la respuesta, no necesariamente quien la
     * creó), o el propio usuario evaluado consultando su resultado.
     */
    private function puedeVerRespuesta(Usuario $solicitante, EvaluacionRespuestaEvaluacion $respuesta): bool
    {
        if ($this->esAdminEvaluaciones($solicitante)) return true;

        if (PermisosPerfil::perfilTiene($solicitante->perfil, Permiso::COORDINACION_NIVEL)) {
            return (int) $respuesta->id_nivel === (int) $solicitante->id_nivel;
        }

        return (int) $respuesta->id_evaluado === (int) $solicitante->id_user;
    }

    /** Quién puede EDITAR una respuesta ya guardada: admin pleno, o quien la creó originalmente. */
    private function puedeEditarRespuesta(Usuario $solicitante, EvaluacionRespuestaEvaluacion $respuesta): bool
    {
        return $this->esAdminEvaluaciones($solicitante)
            || (int) $respuesta->id_user === (int) $solicitante->id_user;
    }

    /** Adjunta `foto_url` (pública, del disco de uploads) a partir de la relación `fotoPerfil` ya cargada. */
    private function adjuntarFotoUrl(?Usuario $usuario): void
    {
        if (!$usuario || !$usuario->relationLoaded('fotoPerfil')) return;

        $foto = $usuario->fotoPerfil->first();
        $usuario->setAttribute(
            'foto_url',
            $foto ? Storage::disk(config('filesystems.uploads_disk', 'public'))->url($foto->nombre_foto) : null
        );
    }

    /** Info básica + foto de un usuario evaluable/evaluado, para el encabezado de las pantallas de Realizar/Resultados. */
    public function obtenerUsuarioEvaluado(int $idUsuario): array
    {
        try {
            $usuario = Usuario::with([
                'perfilRelacion:id_perfil,nombre',
                'nivelRelacion:id,nombre',
                'fotoPerfil' => fn ($q) => $q->activas()->latest('id'),
            ])
                ->select(['id_user', 'nombre', 'apellido', 'documento', 'correo', 'perfil', 'id_nivel'])
                ->find($idUsuario);

            if (!$usuario) return ['error' => true, 'message' => 'Usuario no encontrado', 'status' => 404];

            $this->adjuntarFotoUrl($usuario);

            return ['error' => false, 'message' => 'ok', 'data' => $usuario];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Query base de usuarios evaluables de una evaluación: perfil + nivel (con la excepción de TIPOS_SIN_NIVEL) + activos. */
    private function usuariosEvaluablesQuery($perfilesEvaluables, $nivelesEvaluacion)
    {
        $query = Usuario::whereIn('perfil', $perfilesEvaluables)->where('estado', 'activo');

        if ($nivelesEvaluacion->isNotEmpty()) {
            $query->where(function ($q) use ($nivelesEvaluacion) {
                $q->whereIn('id_nivel', $nivelesEvaluacion)
                  ->orWhereIn('perfil', Perfil::idsDeTipo(...self::TIPOS_SIN_NIVEL));
            });
        }

        return $query;
    }

    // ─── Catálogo de servicios ───────────────────────────────────

    public function listarServicios(): array
    {
        try {
            $data = EvaluacionServicio::where('activo', 1)->orderBy('nombre')->get();
            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function crearServicio(array $datos): array
    {
        try {
            $servicio = EvaluacionServicio::create($datos);
            return ['error' => false, 'message' => 'Servicio creado', 'data' => $servicio];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function actualizarServicio(int $id, array $datos): array
    {
        try {
            $servicio = EvaluacionServicio::find($id);
            if (!$servicio) return ['error' => true, 'message' => 'Servicio no encontrado', 'status' => 404];

            $servicio->update($datos);
            return ['error' => false, 'message' => 'Servicio actualizado', 'data' => $servicio];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function eliminarServicio(int $id): array
    {
        try {
            $servicio = EvaluacionServicio::find($id);
            if (!$servicio) return ['error' => true, 'message' => 'Servicio no encontrado', 'status' => 404];

            $servicio->update(['activo' => 0]);
            return ['error' => false, 'message' => 'Servicio desactivado'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Catálogo de tipos de pregunta ──────────────────────────

    public function listarTiposPregunta(): array
    {
        try {
            $data = EvaluacionTipoPregunta::with('opciones')->orderBy('nombre')->get();
            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Tipo nuevo creado desde la UI: el slug se deriva del nombre. El frontend solo trata
     * de forma especial `texto_libre`/`seleccion_multiple`; cualquier otro slug se responde
     * como selección única usando las opciones de la pregunta.
     */
    public function crearTipoPregunta(string $nombre): array
    {
        try {
            $slug = Str::slug($nombre, '_');
            if ($slug === '') return ['error' => true, 'message' => 'Nombre inválido', 'status' => 422];
            if (EvaluacionTipoPregunta::where('slug', $slug)->exists()) {
                return ['error' => true, 'message' => 'Ya existe un tipo de pregunta con ese nombre', 'status' => 422];
            }

            $tipo = EvaluacionTipoPregunta::create(['nombre' => $nombre, 'slug' => $slug]);
            return ['error' => false, 'message' => 'Tipo de pregunta creado', 'data' => $tipo->load('opciones')];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Opciones por defecto de un tipo de pregunta ─────────────
    // Solo alimentan el autocompletado al crear preguntas (Evaluaciones y Encuestas);
    // cambiarlas no modifica las opciones ya copiadas a preguntas existentes.

    public function crearOpcionTipoPregunta(int $idTipo, array $datos): array
    {
        try {
            if (!EvaluacionTipoPregunta::find($idTipo)) {
                return ['error' => true, 'message' => 'Tipo de pregunta no encontrado', 'status' => 404];
            }

            $datos['orden'] ??= (int) EvaluacionTipoPreguntaOpcion::where('id_tipo_pregunta', $idTipo)->max('orden') + 1;
            $opcion = EvaluacionTipoPreguntaOpcion::create($datos + ['id_tipo_pregunta' => $idTipo]);
            return ['error' => false, 'message' => 'Opción creada', 'data' => $opcion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function actualizarOpcionTipoPregunta(int $id, array $datos): array
    {
        try {
            $opcion = EvaluacionTipoPreguntaOpcion::find($id);
            if (!$opcion) return ['error' => true, 'message' => 'Opción no encontrada', 'status' => 404];

            $opcion->update($datos);
            return ['error' => false, 'message' => 'Opción actualizada', 'data' => $opcion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function eliminarOpcionTipoPregunta(int $id): array
    {
        try {
            $opcion = EvaluacionTipoPreguntaOpcion::find($id);
            if (!$opcion) return ['error' => true, 'message' => 'Opción no encontrada', 'status' => 404];

            $opcion->delete();
            return ['error' => false, 'message' => 'Opción eliminada'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Evaluaciones (CRUD + estructura completa) ───────────────

    /**
     * Listado de evaluaciones para la pantalla de configuración. Super Admin (1),
     * Administrador (2) y Gestión Humana (8) ven todas; el resto solo ve las que creó o las
     * de su propio nivel (o sin nivel configurado, que aplican a todos) — mismo criterio de
     * scoping que listarDisponiblesParaCoordinador. Sin la excepción del creador, quien
     * creaba una evaluación para un nivel distinto al suyo no podía volver a verla.
     */
    public function listar(array $filtros, ?Usuario $solicitante = null): array
    {
        try {
            $query = Evaluacion::with(['servicio', 'niveles', 'perfiles', 'secciones'])
                ->withCount('respuestas');

            if ($solicitante && ! $this->esAdminEvaluaciones($solicitante)) {
                $idNivel = $solicitante->id_nivel;
                $query->where(function ($q) use ($solicitante, $idNivel) {
                    $q->where('id_user', $solicitante->id_user)
                      ->orWhereDoesntHave('niveles')
                      ->orWhereHas('niveles', fn ($nq) => $nq->where('nivel.id', $idNivel));
                });
            }

            if (!empty($filtros['id_servicio'])) {
                $idServicio = is_array($filtros['id_servicio']) ? $filtros['id_servicio'] : [$filtros['id_servicio']];
                $query->whereIn('id_servicio', $idServicio);
            }
            if (isset($filtros['activo']) && $filtros['activo'] !== '') {
                $activo = is_array($filtros['activo']) ? $filtros['activo'] : [$filtros['activo']];
                $query->whereIn('activo', $activo);
            }
            if (!empty($filtros['s'])) {
                $busqueda = $filtros['s'];
                $query->where(function ($q) use ($busqueda) {
                    $q->where('titulo', 'like', "%{$busqueda}%")
                      ->orWhere('descripcion', 'like', "%{$busqueda}%");
                });
            }
            // Para el paso "elegí una evaluación" de la pantalla de Resultados: solo
            // evaluaciones que ya tienen al menos una respuesta registrada.
            if (!empty($filtros['con_respuestas'])) {
                $query->having('respuestas_count', '>', 0);
            }

            $query->orderBy('created_at', 'desc');

            $perPage = $filtros['per-page'] ?? 15;
            $data = $query->paginate($perPage);

            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Evaluaciones que un coordinador puede realizar: las que él mismo creó, o las que
     * incluyen su propio nivel entre los niveles configurados. Super Admin (perfil 1) ve
     * todas las activas sin restricción — ver requerimiento original del módulo.
     */
    public function listarDisponiblesParaCoordinador(Usuario $solicitante): array
    {
        try {
            // Las encuestas de satisfacción no se "realizan" sobre un tercero — viven
            // aparte en misEncuestasSatisfaccion(), autoservicio sin listado de evaluables.
            $query = Evaluacion::with(['servicio', 'niveles', 'perfiles'])
                ->where('activo', 1)
                ->where('es_satisfaccion', false);

            if (! PermisosPerfil::perfilTiene($solicitante->perfil, Permiso::EVALUACIONES_REALIZAR_TODAS)) {
                $idNivel = $solicitante->id_nivel;
                $query->where(function ($q) use ($solicitante, $idNivel) {
                    $q->where('id_user', $solicitante->id_user)
                      ->orWhereHas('niveles', fn ($nq) => $nq->where('nivel.id', $idNivel));
                });
            }

            $evaluaciones = $query->orderBy('created_at', 'desc')->get();

            $periodo = $this->periodoServices->resolverActivo();

            $data = $evaluaciones->map(function (Evaluacion $evaluacion) use ($periodo) {
                $perfilesEvaluables = $evaluacion->perfiles->pluck('id_perfil');
                $nivelesEvaluacion = $evaluacion->niveles->pluck('id');

                $evaluablesCount = $perfilesEvaluables->isEmpty()
                    ? 0
                    : $this->usuariosEvaluablesQuery($perfilesEvaluables, $nivelesEvaluacion)->count();

                $evaluadosCount = $periodo
                    ? EvaluacionRespuestaEvaluacion::where('id_evaluacion', $evaluacion->id)
                        ->where('id_periodo', $periodo->id)
                        ->count()
                    : 0;

                $evaluacion->setAttribute('evaluables_count', $evaluablesCount);
                $evaluacion->setAttribute('evaluados_count', $evaluadosCount);

                return $evaluacion;
            });

            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Encuestas de satisfacción activas donde el propio solicitante (por su perfil+nivel)
     * puede autoresponder — mismo criterio perfil+nivel que usuariosEvaluablesQuery, pero
     * evaluado contra un único usuario en vez de producir un listado.
     */
    public function misEncuestasSatisfaccion(Usuario $solicitante): array
    {
        try {
            $evaluaciones = Evaluacion::with(['servicio', 'niveles', 'perfiles'])
                ->where('activo', 1)
                ->where('es_satisfaccion', true)
                ->get()
                ->filter(function (Evaluacion $evaluacion) use ($solicitante) {
                    $perfilesEvaluables = $evaluacion->perfiles->pluck('id_perfil');
                    if ($perfilesEvaluables->isEmpty() || !$perfilesEvaluables->contains((int) $solicitante->perfil)) {
                        return false;
                    }

                    $nivelesEvaluacion = $evaluacion->niveles->pluck('id');
                    if ($nivelesEvaluacion->isEmpty()) return true;
                    if (in_array((int) $solicitante->perfil, Perfil::idsDeTipo(...self::TIPOS_SIN_NIVEL), true)) return true;

                    return $nivelesEvaluacion->contains((int) $solicitante->id_nivel);
                })
                ->values();

            $periodo = $this->periodoServices->resolverActivo();

            $data = $evaluaciones->map(function (Evaluacion $evaluacion) use ($periodo, $solicitante) {
                $yaRespondida = $periodo
                    ? EvaluacionRespuestaEvaluacion::where('id_evaluacion', $evaluacion->id)
                        ->where('id_evaluado', $solicitante->id_user)
                        ->where('id_periodo', $periodo->id)
                        ->exists()
                    : false;

                $evaluacion->setAttribute('ya_respondida', $yaRespondida);

                return $evaluacion;
            });

            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function obtenerPorId(int $id): array
    {
        try {
            $evaluacion = Evaluacion::with([
                'servicio',
                'niveles',
                'perfiles',
                'secciones.preguntas' => fn ($q) => $q->withCount('respuestas'),
                'secciones.preguntas.tipo',
                'secciones.preguntas.opciones',
            ])->withCount('respuestas')->find($id);

            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            return ['error' => false, 'message' => 'ok', 'data' => $evaluacion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function crear(array $datos): array
    {
        try {
            if (!empty($datos['secciones'])) {
                $sumaPorcentajes = array_sum(array_column($datos['secciones'], 'porcentaje'));
                if ($sumaPorcentajes > 100.01) {
                    return ['error' => true, 'message' => 'La suma de los porcentajes de las secciones no puede superar el 100%', 'status' => 422];
                }
            }

            return DB::transaction(function () use ($datos) {
                $evaluacion = Evaluacion::create([
                    'titulo' => $datos['titulo'],
                    'descripcion' => $datos['descripcion'] ?? null,
                    'id_servicio' => $datos['id_servicio'],
                    'id_user' => $datos['id_user'],
                    'activo' => $datos['activo'] ?? 1,
                    'es_satisfaccion' => $datos['es_satisfaccion'] ?? false,
                    'fecha_inicio' => $datos['fecha_inicio'] ?? null,
                    'fecha_fin' => $datos['fecha_fin'] ?? null,
                ]);

                if (!empty($datos['niveles'])) {
                    $evaluacion->niveles()->sync($datos['niveles']);
                }

                if (!empty($datos['perfiles'])) {
                    $evaluacion->perfiles()->sync($datos['perfiles']);
                }

                if (!empty($datos['secciones'])) {
                    foreach ($datos['secciones'] as $idx => $secData) {
                        $seccion = $evaluacion->secciones()->create([
                            'titulo' => $secData['titulo'],
                            'descripcion' => $secData['descripcion'] ?? null,
                            'porcentaje' => $secData['porcentaje'] ?? 0,
                            'permite_no_aplica' => $secData['permite_no_aplica'] ?? 0,
                            'orden' => $secData['orden'] ?? $idx,
                            'activo' => $secData['activo'] ?? 1,
                        ]);

                        if (!empty($secData['preguntas'])) {
                            foreach ($secData['preguntas'] as $pregIdx => $pregData) {
                                $pregunta = $seccion->preguntas()->create([
                                    'id_tipo_pregunta' => $pregData['id_tipo_pregunta'],
                                    'texto' => $pregData['texto'],
                                    'obligatoria' => $pregData['obligatoria'] ?? 1,
                                    'permite_comentario' => $pregData['permite_comentario'] ?? 0,
                                    'permite_no_aplica' => $pregData['permite_no_aplica'] ?? 0,
                                    'orden' => $pregData['orden'] ?? $pregIdx,
                                ]);

                                if (!empty($pregData['opciones'])) {
                                    foreach ($pregData['opciones'] as $optIdx => $optData) {
                                        $pregunta->opciones()->create([
                                            'texto' => $optData['texto'],
                                            'valor' => $optData['valor'],
                                            'orden' => $optData['orden'] ?? $optIdx,
                                        ]);
                                    }
                                }
                            }
                        }
                    }
                }

                return ['error' => false, 'message' => 'Evaluación creada', 'data' => $evaluacion->fresh(['servicio', 'niveles', 'perfiles', 'secciones.preguntas.tipo', 'secciones.preguntas.opciones'])];
            });
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function actualizar(int $id, array $datos): array
    {
        try {
            return DB::transaction(function () use ($id, $datos) {
                $evaluacion = Evaluacion::find($id);
                if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

                $evaluacion->update([
                    'titulo' => $datos['titulo'] ?? $evaluacion->titulo,
                    'descripcion' => $datos['descripcion'] ?? $evaluacion->descripcion,
                    'id_servicio' => $datos['id_servicio'] ?? $evaluacion->id_servicio,
                    'activo' => $datos['activo'] ?? $evaluacion->activo,
                    'es_satisfaccion' => $datos['es_satisfaccion'] ?? $evaluacion->es_satisfaccion,
                    'fecha_inicio' => $datos['fecha_inicio'] ?? $evaluacion->fecha_inicio,
                    'fecha_fin' => $datos['fecha_fin'] ?? $evaluacion->fecha_fin,
                ]);

                if (array_key_exists('niveles', $datos)) {
                    $evaluacion->niveles()->sync($datos['niveles'] ?? []);
                }

                if (array_key_exists('perfiles', $datos)) {
                    $evaluacion->perfiles()->sync($datos['perfiles'] ?? []);
                }

                return ['error' => false, 'message' => 'Evaluación actualizada', 'data' => $evaluacion->fresh(['servicio', 'niveles', 'perfiles'])];
            });
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function eliminar(int $id): array
    {
        try {
            $evaluacion = Evaluacion::find($id);
            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            $evaluacion->delete();
            return ['error' => false, 'message' => 'Evaluación eliminada'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function toggleActivo(int $id): array
    {
        try {
            $evaluacion = Evaluacion::find($id);
            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            $evaluacion->update(['activo' => $evaluacion->activo ? 0 : 1]);
            return ['error' => false, 'message' => $evaluacion->activo ? 'Evaluación activada' : 'Evaluación desactivada', 'data' => ['activo' => $evaluacion->activo]];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Crea una copia de la evaluación (secciones, preguntas, opciones, niveles y
     * perfiles) titulada "<título> (Copia n)". Queda inactiva para poder ajustarla
     * antes de que los coordinadores la vean. Reusa crear() con el mismo payload
     * anidado que envía el frontend al crear una evaluación nueva.
     */
    public function duplicar(int $id, int $idUser): array
    {
        try {
            $original = Evaluacion::with(['niveles', 'perfiles', 'secciones.preguntas.opciones'])->find($id);
            if (!$original) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            // Copiar una copia sigue la numeración de la original, no "(Copia 1) (Copia 1)".
            $base = preg_replace('/ \(Copia \d+\)$/', '', $original->titulo);
            $n = 1;
            do {
                $sufijo = " (Copia $n)";
                $titulo = mb_substr($base, 0, 255 - mb_strlen($sufijo)) . $sufijo;
                $n++;
            } while (Evaluacion::withTrashed()->where('titulo', $titulo)->exists());

            $resultado = $this->crear([
                'titulo' => $titulo,
                'descripcion' => $original->descripcion,
                'id_servicio' => $original->id_servicio,
                'id_user' => $idUser,
                'activo' => 0,
                'es_satisfaccion' => $original->es_satisfaccion,
                'fecha_inicio' => $original->fecha_inicio,
                'fecha_fin' => $original->fecha_fin,
                'niveles' => $original->niveles->pluck('id')->all(),
                'perfiles' => $original->perfiles->pluck('id_perfil')->all(),
                'secciones' => $original->secciones->map(fn ($s) => [
                    'titulo' => $s->titulo,
                    'descripcion' => $s->descripcion,
                    'porcentaje' => $s->porcentaje,
                    'permite_no_aplica' => $s->permite_no_aplica,
                    'orden' => $s->orden,
                    'activo' => $s->activo,
                    'preguntas' => $s->preguntas->map(fn ($p) => [
                        'id_tipo_pregunta' => $p->id_tipo_pregunta,
                        'texto' => $p->texto,
                        'obligatoria' => $p->obligatoria,
                        'permite_comentario' => $p->permite_comentario,
                        'permite_no_aplica' => $p->permite_no_aplica,
                        'orden' => $p->orden,
                        'opciones' => $p->opciones->map(fn ($o) => [
                            'texto' => $o->texto,
                            'valor' => $o->valor,
                            'orden' => $o->orden,
                        ])->all(),
                    ])->all(),
                ])->all(),
            ]);

            if (!$resultado['error']) $resultado['message'] = 'Evaluación duplicada';
            return $resultado;
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Usuarios que pueden ser evaluados en una evaluación, cruzando los
     * perfiles y niveles configurados en ella contra la tabla `usuarios`.
     * Si el solicitante es Coordinador (perfil 26), se restringe además a su
     * propio nivel (un coordinador de primaria no puede evaluar docentes de
     * bachillerato aunque la evaluación cubra varios niveles).
     */
    public function obtenerEvaluables(int $idEvaluacion, Usuario $solicitante): array
    {
        try {
            $evaluacion = Evaluacion::with(['perfiles', 'niveles'])->find($idEvaluacion);
            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            // Encuesta de satisfacción: perfiles/niveles significan "quién puede
            // autoresponder", no "a quién evaluar" — no hay listado de evaluables.
            if ($evaluacion->es_satisfaccion) {
                return ['error' => false, 'message' => 'ok', 'data' => []];
            }

            $perfilesEvaluables = $evaluacion->perfiles->pluck('id_perfil');
            if ($perfilesEvaluables->isEmpty()) {
                return ['error' => false, 'message' => 'ok', 'data' => []];
            }

            $nivelesEvaluacion = $evaluacion->niveles->pluck('id');
            $query = $this->usuariosEvaluablesQuery($perfilesEvaluables, $nivelesEvaluacion);

            if (PermisosPerfil::perfilTiene($solicitante->perfil, Permiso::COORDINACION_NIVEL)) {
                $query->where(function ($q) use ($solicitante) {
                    $q->where('id_nivel', $solicitante->id_nivel)
                      ->orWhereIn('perfil', Perfil::idsDeTipo(...self::TIPOS_SIN_NIVEL));
                });
            }

            $data = $query->select(['id_user', 'nombre', 'apellido', 'documento', 'perfil', 'id_nivel'])
                ->orderBy('nombre')
                ->get();

            // Última evaluación registrada a cada usuario para ESTA evaluación, sin importar
            // el periodo. Es la fuente tanto del flag `evaluado`/`id_respuesta` (así "Editar
            // respuesta"/"Reenviar correo"/"Descargar PDF" en el frontend siempre operan
            // sobre la evaluación más reciente, sin importar en qué periodo se hizo — "Evaluar"
            // sigue disponible aparte para registrar una nueva en un periodo distinto) como de
            // la columna informativa "Última evaluación" del listado (ver frontend
            // Detalle.tsx). El año escolar sale de `anioEscolar` (guardado en la respuesta al
            // momento de enviarla, ver enviarRespuesta), NO de `periodo.anioEscolar` — el año
            // de `periodos` es un catálogo legacy aparte que puede no coincidir.
            $ultimasEvaluaciones = EvaluacionRespuestaEvaluacion::where('id_evaluacion', $idEvaluacion)
                ->whereIn('id_evaluado', $data->pluck('id_user'))
                ->with(['periodo', 'anioEscolar'])
                ->orderByDesc('completada_en')
                ->get()
                ->groupBy('id_evaluado');

            $data->each(function (Usuario $usuario) use ($ultimasEvaluaciones) {
                $ultima = $ultimasEvaluaciones->get($usuario->id_user)?->first();
                $usuario->setAttribute('evaluado', (bool) $ultima);
                $usuario->setAttribute('id_respuesta', $ultima?->id);

                $usuario->setAttribute('ultima_evaluacion', $ultima ? [
                    'id' => $ultima->id,
                    'id_periodo' => $ultima->id_periodo,
                    'numero' => $ultima->periodo?->numero,
                    'anio_escolar' => $ultima->anioEscolar,
                    'completada_en' => $ultima->completada_en,
                ] : null);
            });

            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Secciones ──────────────────────────────────────────────

    public function crearSeccion(int $idEvaluacion, array $datos): array
    {
        try {
            $evaluacion = Evaluacion::find($idEvaluacion);
            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            $sumaExistente = $evaluacion->secciones()->sum('porcentaje');
            if ($sumaExistente + ($datos['porcentaje'] ?? 0) > 100.01) {
                return ['error' => true, 'message' => 'La suma de los porcentajes de las secciones no puede superar el 100%', 'status' => 422];
            }

            $seccion = $evaluacion->secciones()->create([
                'titulo' => $datos['titulo'],
                'descripcion' => $datos['descripcion'] ?? null,
                'porcentaje' => $datos['porcentaje'] ?? 0,
                'permite_no_aplica' => $datos['permite_no_aplica'] ?? 0,
                'orden' => $datos['orden'] ?? $evaluacion->secciones()->count(),
                'activo' => $datos['activo'] ?? 1,
            ]);

            return ['error' => false, 'message' => 'Sección creada', 'data' => $seccion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function actualizarSeccion(int $idSeccion, array $datos): array
    {
        try {
            $seccion = EvaluacionSeccion::find($idSeccion);
            if (!$seccion) return ['error' => true, 'message' => 'Sección no encontrada', 'status' => 404];

            if (array_key_exists('porcentaje', $datos)) {
                $sumaOtras = EvaluacionSeccion::where('id_evaluacion', $seccion->id_evaluacion)
                    ->where('id', '!=', $idSeccion)
                    ->sum('porcentaje');
                if ($sumaOtras + $datos['porcentaje'] > 100.01) {
                    return ['error' => true, 'message' => 'La suma de los porcentajes de las secciones no puede superar el 100%', 'status' => 422];
                }
            }

            $seccion->update($datos);
            return ['error' => false, 'message' => 'Sección actualizada', 'data' => $seccion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function eliminarSeccion(int $idSeccion): array
    {
        try {
            $seccion = EvaluacionSeccion::find($idSeccion);
            if (!$seccion) return ['error' => true, 'message' => 'Sección no encontrada', 'status' => 404];

            $seccion->delete();
            return ['error' => false, 'message' => 'Sección eliminada'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Preguntas ─────────────────────────────────────────────

    public function crearPregunta(int $idSeccion, array $datos): array
    {
        try {
            $seccion = EvaluacionSeccion::find($idSeccion);
            if (!$seccion) return ['error' => true, 'message' => 'Sección no encontrada', 'status' => 404];

            $pregunta = $seccion->preguntas()->create([
                'id_tipo_pregunta' => $datos['id_tipo_pregunta'],
                'texto' => $datos['texto'],
                'obligatoria' => $datos['obligatoria'] ?? 1,
                'permite_comentario' => $datos['permite_comentario'] ?? 0,
                'permite_no_aplica' => $datos['permite_no_aplica'] ?? 0,
                'orden' => $datos['orden'] ?? $seccion->preguntas()->count(),
            ]);

            if (!empty($datos['opciones'])) {
                foreach ($datos['opciones'] as $idx => $optData) {
                    $pregunta->opciones()->create([
                        'texto' => $optData['texto'],
                        'valor' => $optData['valor'],
                        'orden' => $optData['orden'] ?? $idx,
                    ]);
                }
            }

            return ['error' => false, 'message' => 'Pregunta creada', 'data' => $pregunta->fresh(['tipo', 'opciones'])];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function actualizarPregunta(int $idPregunta, array $datos): array
    {
        try {
            $pregunta = EvaluacionPregunta::find($idPregunta);
            if (!$pregunta) return ['error' => true, 'message' => 'Pregunta no encontrada', 'status' => 404];

            $idTipo = (int) ($datos['id_tipo_pregunta'] ?? $pregunta->id_tipo_pregunta);
            $tipoCambia = $idTipo !== $pregunta->id_tipo_pregunta;
            if ($tipoCambia && $this->preguntaTieneRespuestas($idPregunta)) {
                return ['error' => true, 'message' => self::MENSAJE_PREGUNTA_RESPONDIDA, 'status' => 422];
            }

            $pregunta->update([
                'id_tipo_pregunta' => $idTipo,
                'texto' => $datos['texto'] ?? $pregunta->texto,
                'obligatoria' => $datos['obligatoria'] ?? $pregunta->obligatoria,
                'permite_comentario' => $datos['permite_comentario'] ?? $pregunta->permite_comentario,
                'permite_no_aplica' => $datos['permite_no_aplica'] ?? $pregunta->permite_no_aplica,
                'orden' => $datos['orden'] ?? $pregunta->orden,
            ]);

            // Con cambio de tipo, las opciones del tipo anterior se reemplazan por las por
            // defecto del nuevo aquí (antes lo hacía el frontend con un DELETE/POST por
            // opción). Sin transacción: preguntas/opciones son MyISAM, no la soportan.
            if ($tipoCambia) {
                $pregunta->opciones()->delete();
                $defaults = EvaluacionTipoPreguntaOpcion::where('id_tipo_pregunta', $idTipo)->orderBy('orden')->orderBy('id')->get();
                foreach ($defaults as $idx => $def) {
                    $pregunta->opciones()->create(['texto' => $def->texto, 'valor' => $def->valor, 'orden' => $idx]);
                }
            }

            return ['error' => false, 'message' => 'Pregunta actualizada', 'data' => $pregunta->fresh(['tipo', 'opciones'])];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function eliminarPregunta(int $idPregunta): array
    {
        try {
            $pregunta = EvaluacionPregunta::find($idPregunta);
            if (!$pregunta) return ['error' => true, 'message' => 'Pregunta no encontrada', 'status' => 404];

            $pregunta->delete();
            return ['error' => false, 'message' => 'Pregunta eliminada'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * `$secciones` = [['id' => idSeccion, 'preguntas' => [ids en el orden nuevo]], ...], solo
     * las que cambiaron. Las preguntas no cambian de sección (eso movería el puntaje
     * ponderado): cada lista debe traer exactamente las preguntas actuales de su sección.
     * `evaluaciones_preguntas` es MyISAM, la transacción no deshace nada: todo se valida
     * antes de la primera escritura.
     */
    public function reordenarPreguntas(int $idEvaluacion, array $secciones): array
    {
        try {
            foreach ($secciones as $sec) {
                $esDeLaEvaluacion = EvaluacionSeccion::where('id', $sec['id'])->where('id_evaluacion', $idEvaluacion)->exists();
                $actuales = EvaluacionPregunta::where('id_seccion', $sec['id'])->pluck('id')->all();
                if (!$esDeLaEvaluacion || count($sec['preguntas']) !== count($actuales) || array_diff($actuales, $sec['preguntas'])) {
                    return ['error' => true, 'message' => 'Las preguntas de la evaluación cambiaron. Recarga para reordenarlas.', 'status' => 422];
                }
            }

            foreach ($secciones as $sec) {
                foreach (array_values($sec['preguntas']) as $orden => $id) {
                    EvaluacionPregunta::where('id', $id)->update(['orden' => $orden]);
                }
            }

            return ['error' => false, 'message' => 'Orden guardado'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Opciones de pregunta ───────────────────────────────────

    // Una pregunta ya respondida tiene tipo y opciones inmutables: cambiarlos movería
    // los puntajes ya calculados (el máximo sale de las opciones), y borrar una opción
    // respondida deja la respuesta huérfana sin aviso: las tablas son MyISAM, la FK
    // de evaluaciones_respuestas_pregunta.id_opcion no existe en BD.
    private const MENSAJE_PREGUNTA_RESPONDIDA = 'Esta pregunta ya tiene respuestas registradas; no se pueden cambiar su tipo ni sus opciones. Usa «Añadir copia» para crear una versión nueva de la evaluación.';

    private function preguntaTieneRespuestas(int $idPregunta): bool
    {
        return EvaluacionRespuestaPregunta::where('id_pregunta', $idPregunta)->exists();
    }

    public function crearOpcion(int $idPregunta, array $datos): array
    {
        try {
            $pregunta = EvaluacionPregunta::find($idPregunta);
            if (!$pregunta) return ['error' => true, 'message' => 'Pregunta no encontrada', 'status' => 404];
            if ($this->preguntaTieneRespuestas($idPregunta)) {
                return ['error' => true, 'message' => self::MENSAJE_PREGUNTA_RESPONDIDA, 'status' => 422];
            }

            $opcion = $pregunta->opciones()->create([
                'texto' => $datos['texto'],
                'valor' => $datos['valor'],
                'orden' => $datos['orden'] ?? $pregunta->opciones()->count(),
            ]);

            return ['error' => false, 'message' => 'Opción creada', 'data' => $opcion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function actualizarOpcion(int $idOpcion, array $datos): array
    {
        try {
            $opcion = EvaluacionOpcionPregunta::find($idOpcion);
            if (!$opcion) return ['error' => true, 'message' => 'Opción no encontrada', 'status' => 404];
            if ($this->preguntaTieneRespuestas($opcion->id_pregunta)) {
                return ['error' => true, 'message' => self::MENSAJE_PREGUNTA_RESPONDIDA, 'status' => 422];
            }

            $opcion->update($datos);
            return ['error' => false, 'message' => 'Opción actualizada', 'data' => $opcion];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function eliminarOpcion(int $idOpcion): array
    {
        try {
            $opcion = EvaluacionOpcionPregunta::find($idOpcion);
            if (!$opcion) return ['error' => true, 'message' => 'Opción no encontrada', 'status' => 404];
            if ($this->preguntaTieneRespuestas($opcion->id_pregunta)) {
                return ['error' => true, 'message' => self::MENSAJE_PREGUNTA_RESPONDIDA, 'status' => 422];
            }

            $opcion->delete();
            return ['error' => false, 'message' => 'Opción eliminada'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ─── Respuestas ────────────────────────────────────────────

    public function enviarRespuesta(int $idEvaluacion, Usuario $solicitante, array $datos): array
    {
        try {
            // El periodo lo designa el propio evaluador (ver frontend Responder.tsx) — no se
            // toma un valor por defecto, así que se valida que sea uno de los periodos activos.
            $periodo = Periodo::find($datos['id_periodo'] ?? null);
            if (!$periodo || !$periodo->activo) {
                return ['error' => true, 'message' => 'Selecciona un periodo activo válido', 'status' => 422];
            }

            if ($error = $this->validarNoAplica($datos['respuestas'] ?? [])) {
                return ['error' => true, 'message' => $error, 'status' => 422];
            }

            // El año escolar de la respuesta es, por defecto, el vigente AHORA (tabla
            // `anio_escolar`, resuelto igual que el indicador que ve el evaluador en
            // Responder.tsx) — no el que traiga `periodo.id_anio`, que es un catálogo
            // legacy aparte y puede no coincidir (ver AGENTS.md, sección Evaluaciones).
            // El evaluador puede sobreescribirlo eligiendo otro año en el selector del
            // formulario (`id_anio_escolar` en el payload).
            $anioEscolar = !empty($datos['id_anio_escolar'])
                ? Anio::find($datos['id_anio_escolar'])
                : ($this->anioEscolarServices->obtenerUltimoAnioEscolar()['data'] ?? null);

            $resultado = DB::transaction(function () use ($idEvaluacion, $solicitante, $datos, $periodo, $anioEscolar) {
                $evaluacion = Evaluacion::with(['perfiles', 'niveles'])->find($idEvaluacion);
                if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];
                if (!$evaluacion->activo) return ['error' => true, 'message' => 'La evaluación no está activa', 'status' => 422];

                // Encuesta de satisfacción: no hay evaluador eligiendo a un tercero, el
                // usuario siempre autoresponde sobre sí mismo — se ignora cualquier
                // id_evaluado que venga en el payload.
                if ($evaluacion->es_satisfaccion) {
                    $datos['id_evaluado'] = $solicitante->id_user;
                }

                [$errorEvaluado, $evaluado] = $this->validarEvaluado($evaluacion, $solicitante, $datos);
                if ($errorEvaluado) return $errorEvaluado;

                // Los borradores (completada_en NULL) quedan ocultos por el global scope del modelo.
                $existente = EvaluacionRespuestaEvaluacion::withoutGlobalScopes()
                    ->where('id_evaluacion', $idEvaluacion)
                    ->where('id_evaluado', $datos['id_evaluado'] ?? null)
                    ->where('id_periodo', $periodo->id)
                    ->first();
                if ($existente && $existente->completada_en) {
                    return ['error' => true, 'message' => 'Ya se registró una evaluación a este usuario en el periodo actual', 'status' => 422];
                }

                $anonima = $datos['anonima'] ?? 0;

                $campos = [
                    'id_evaluacion' => $idEvaluacion,
                    'id_user' => $anonima ? null : $solicitante->id_user,
                    'id_evaluado' => $datos['id_evaluado'] ?? null,
                    // Usuarios de perfiles sin nivel real (proveedores) traen id_nivel en
                    // NULL/0 en `usuarios` — 0 no es un nivel válido y rompe la FK de esta
                    // columna, por eso el `?:` (no `??`) descarta también el 0.
                    'id_nivel' => $datos['id_nivel'] ?? ($evaluado?->id_nivel ?: null),
                    'id_periodo' => $periodo->id,
                    'id_anio_escolar' => $anioEscolar?->id,
                    'anonima' => $anonima,
                    'completada_en' => now(),
                ];

                // Si había un borrador de esta evaluación/evaluado/periodo, se finaliza ese mismo registro.
                if ($existente) {
                    $existente->update($campos);
                    $respuestaEval = $existente;
                } else {
                    $respuestaEval = EvaluacionRespuestaEvaluacion::create($campos);
                }

                $this->guardarRespuestasPreguntas($respuestaEval, $datos['respuestas'] ?? []);

                return ['error' => false, 'message' => 'Respuesta registrada', 'data' => $respuestaEval->fresh(['respuestasPreguntas.opcion'])];
            });

            if (!$resultado['error'] && !empty($resultado['data'])) {
                $this->enviarCorreoRespuesta($resultado['data']);
            }

            return $resultado;
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Valida el evaluado según perfiles/niveles de la evaluación. Devuelve [errorOnull, evaluadoOnull]. */
    private function validarEvaluado(Evaluacion $evaluacion, Usuario $solicitante, array &$datos): array
    {
        // Encuesta de satisfacción: el usuario siempre autoresponde sobre sí mismo.
        if ($evaluacion->es_satisfaccion) {
            $datos['id_evaluado'] = $solicitante->id_user;
        }

                $perfilesEvaluables = $evaluacion->perfiles->pluck('id_perfil');
                $evaluado = null;
                if ($perfilesEvaluables->isNotEmpty()) {
                    $evaluado = Usuario::find($datos['id_evaluado']);
                    if (!$evaluado) return [['error' => true, 'message' => 'Usuario a evaluar no encontrado', 'status' => 404], null];

                    if (!$perfilesEvaluables->contains((int) $evaluado->perfil)) {
                        return [['error' => true, 'message' => 'El usuario seleccionado no tiene un perfil evaluable en esta evaluación', 'status' => 422], null];
                    }

                    $evaluadoSinNivel = in_array((int) $evaluado->perfil, Perfil::idsDeTipo(...self::TIPOS_SIN_NIVEL), true);

                    $nivelesEvaluacion = $evaluacion->niveles->pluck('id');
                    if ($nivelesEvaluacion->isNotEmpty() && !$evaluadoSinNivel && !$nivelesEvaluacion->contains((int) $evaluado->id_nivel)) {
                        return [['error' => true, 'message' => 'El usuario seleccionado no pertenece a un nivel evaluable en esta evaluación', 'status' => 422], null];
                    }

                    if (!$evaluacion->es_satisfaccion && PermisosPerfil::perfilTiene($solicitante->perfil, Permiso::COORDINACION_NIVEL) && !$evaluadoSinNivel) {
                        if ((int) $evaluado->id_nivel !== (int) $solicitante->id_nivel) {
                            return [['error' => true, 'message' => 'Solo puedes evaluar usuarios de tu propio nivel', 'status' => 422], null];
                        }
                    }
                }

        return [null, $evaluado];
    }

    /** Guarda (upsert) las respuestas de UNA sección como borrador, sin finalizar la evaluación. */
    public function guardarBorradorSeccion(int $idEvaluacion, Usuario $solicitante, array $datos): array
    {
        try {
            $periodo = Periodo::find($datos['id_periodo'] ?? null);
            if (!$periodo || !$periodo->activo) {
                return ['error' => true, 'message' => 'Selecciona un periodo activo válido', 'status' => 422];
            }
            if ($error = $this->validarNoAplica($datos['respuestas'] ?? [])) {
                return ['error' => true, 'message' => $error, 'status' => 422];
            }
            $anioEscolar = !empty($datos['id_anio_escolar'])
                ? Anio::find($datos['id_anio_escolar'])
                : ($this->anioEscolarServices->obtenerUltimoAnioEscolar()['data'] ?? null);

            return DB::transaction(function () use ($idEvaluacion, $solicitante, $datos, $periodo, $anioEscolar) {
                $evaluacion = Evaluacion::with(['perfiles', 'niveles'])->find($idEvaluacion);
                if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];
                if (!$evaluacion->activo) return ['error' => true, 'message' => 'La evaluación no está activa', 'status' => 422];

                [$errorEvaluado, $evaluado] = $this->validarEvaluado($evaluacion, $solicitante, $datos);
                if ($errorEvaluado) return $errorEvaluado;

                $idsSeccion = EvaluacionPregunta::where('id_seccion', $datos['id_seccion'])
                    ->whereHas('seccion', fn ($q) => $q->where('id_evaluacion', $idEvaluacion))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();
                foreach ($datos['respuestas'] ?? [] as $r) {
                    if (!in_array((int) $r['id_pregunta'], $idsSeccion, true)) {
                        return ['error' => true, 'message' => 'Hay preguntas que no pertenecen a la sección', 'status' => 422];
                    }
                }

                $existente = EvaluacionRespuestaEvaluacion::withoutGlobalScopes()
                    ->where('id_evaluacion', $idEvaluacion)
                    ->where('id_evaluado', $datos['id_evaluado'] ?? null)
                    ->where('id_periodo', $periodo->id)
                    ->first();
                if ($existente && $existente->completada_en) {
                    return ['error' => true, 'message' => 'Ya se registró una evaluación a este usuario en el periodo actual', 'status' => 422];
                }
                if ($existente && !$this->puedeEditarRespuesta($solicitante, $existente)) {
                    return ['error' => true, 'message' => 'No tienes acceso a este borrador', 'status' => 403];
                }

                $anonima = $datos['anonima'] ?? 0;
                $borrador = $existente ?? EvaluacionRespuestaEvaluacion::create([
                    'id_evaluacion' => $idEvaluacion,
                    'id_user' => $anonima ? null : $solicitante->id_user,
                    'id_evaluado' => $datos['id_evaluado'] ?? null,
                    'id_nivel' => $datos['id_nivel'] ?? ($evaluado?->id_nivel ?: null),
                    'id_periodo' => $periodo->id,
                    'id_anio_escolar' => $anioEscolar?->id,
                    'anonima' => $anonima,
                    'completada_en' => null,
                ]);

                // Upsert solo de esta sección: se reemplazan sus filas, las demás secciones no se tocan.
                $borrador->respuestasPreguntas()->whereIn('id_pregunta', $idsSeccion)->delete();
                $this->crearRespuestasPreguntas($borrador, $datos['respuestas'] ?? []);

                return ['error' => false, 'message' => 'Progreso guardado'];
            });
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Respuestas guardadas como borrador para un evaluado/periodo (vacío si no hay). */
    public function obtenerBorrador(int $idEvaluacion, Usuario $solicitante, ?int $idEvaluado, int $idPeriodo): array
    {
        try {
            $borrador = EvaluacionRespuestaEvaluacion::withoutGlobalScopes()
                ->whereNull('completada_en')
                ->where('id_evaluacion', $idEvaluacion)
                ->where('id_evaluado', $idEvaluado)
                ->where('id_periodo', $idPeriodo)
                ->first();

            if ($borrador && !$this->puedeEditarRespuesta($solicitante, $borrador)) {
                $borrador = null;
            }

            return ['error' => false, 'data' => $borrador ? $borrador->respuestasPreguntas()->get() : []];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Reemplaza (delete + recreate) las respuestas por pregunta de una respuesta de evaluación. */
    private function guardarRespuestasPreguntas(EvaluacionRespuestaEvaluacion $respuestaEval, array $respuestas): void
    {
        $respuestaEval->respuestasPreguntas()->delete();
        $this->crearRespuestasPreguntas($respuestaEval, $respuestas);
    }

    private function crearRespuestasPreguntas(EvaluacionRespuestaEvaluacion $respuestaEval, array $respuestas): void
    {
        foreach ($respuestas as $respData) {
            $noAplica = !empty($respData['no_aplica']);
            $respuestaEval->respuestasPreguntas()->create([
                'id_pregunta' => $respData['id_pregunta'],
                // Una pregunta «No aplica» es una sola fila sin respuesta: no puntúa.
                'id_opcion' => $noAplica ? null : ($respData['id_opcion'] ?? null),
                'valor_texto' => $noAplica ? null : ($respData['valor_texto'] ?? null),
                'no_aplica' => $noAplica ? 1 : 0,
                'comentario' => $respData['comentario'] ?? null,
            ]);
        }
    }

    /**
     * Solo aceptan «No aplica» las preguntas con `permite_no_aplica` propio o de su sección
     * (que lo habilita para todas sus preguntas) — sin esto, un request directo podría sacar
     * del promedio cualquier pregunta. Se valida antes de escribir: las tablas son MyISAM
     * y la transacción no deshace nada.
     */
    private function validarNoAplica(array $respuestas): ?string
    {
        $ids = collect($respuestas)->filter(fn ($r) => !empty($r['no_aplica']))->pluck('id_pregunta')->unique();
        if ($ids->isEmpty()) return null;

        $noPermitidas = EvaluacionPregunta::whereIn('id', $ids)
            ->where('permite_no_aplica', 0)
            ->whereHas('seccion', fn ($q) => $q->where('permite_no_aplica', 0))
            ->count();
        return $noPermitidas > 0 ? 'Hay preguntas marcadas como «No aplica» que no lo permiten' : null;
    }

    /**
     * Genera el PDF de la respuesta y envía el correo con el resumen al evaluado. Se
     * llama fuera de la transacción de guardado — un fallo de correo/PDF no debe hacer
     * rollback de la respuesta ya guardada, solo queda en el log.
     */
    private function enviarCorreoRespuesta(EvaluacionRespuestaEvaluacion $respuestaEval): void
    {
        try {
            $respuestaEval->loadMissing([
                'evaluacion.servicio',
                'evaluado',
                'usuario',
                'nivel',
                'periodo.anioEscolar',
                'respuestasPreguntas.pregunta.tipo',
                'respuestasPreguntas.opcion',
            ]);

            $evaluado = $respuestaEval->evaluado;
            if (!$evaluado || empty($evaluado->correo)) {
                return;
            }

            $pdfBinario = $this->generarPdfRespuesta($respuestaEval);
            $nombrePdf = 'evaluacion-' . $respuestaEval->id . '.pdf';

            app(MailService::class)->send(
                $evaluado->correo,
                new EvaluacionRespuestaMail($respuestaEval, $pdfBinario, $nombrePdf),
                copiaGestor: true
            );
        } catch (\Throwable $e) {
            Log::error('No se pudo enviar el correo de la evaluación de desempeño', [
                'id_respuesta' => $respuestaEval->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Listado de usuarios evaluados de una evaluación, para la pantalla de Resultados. El
     * coordinador solo ve evaluados de su propio nivel (`id_nivel` de la respuesta); admin
     * pleno (Super Admin/Administrador) puede además filtrar libremente por perfil/nivel.
     */
    public function listarRespuestas(int $idEvaluacion, array $filtros, Usuario $solicitante): array
    {
        try {
            $evaluacion = Evaluacion::find($idEvaluacion);
            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            $query = EvaluacionRespuestaEvaluacion::with(['usuario', 'evaluado', 'nivel', 'periodo.anioEscolar', 'respuestasPreguntas.opcion'])
                ->where('id_evaluacion', $idEvaluacion);

            if (PermisosPerfil::perfilTiene($solicitante->perfil, Permiso::COORDINACION_NIVEL)) {
                $query->where('id_nivel', $solicitante->id_nivel);
            } elseif (!empty($filtros['id_nivel'])) {
                $query->where('id_nivel', $filtros['id_nivel']);
            }

            if (!empty($filtros['id_periodo'])) {
                $query->where('id_periodo', $filtros['id_periodo']);
            }

            if (!empty($filtros['id_anio_escolar'])) {
                $idAnio = $filtros['id_anio_escolar'];
                $query->whereHas('periodo', fn ($q) => $q->where('id_anio', $idAnio));
            }

            if (!empty($filtros['perfil'])) {
                $perfilBuscado = $filtros['perfil'];
                $query->whereHas('evaluado', fn ($q) => $q->where('perfil', $perfilBuscado));
            }

            if (!empty($filtros['s'])) {
                $busqueda = $filtros['s'];
                $query->whereHas('evaluado', function ($q) use ($busqueda) {
                    $q->where('nombre', 'like', "%{$busqueda}%")
                      ->orWhere('apellido', 'like', "%{$busqueda}%")
                      ->orWhere('documento', 'like', "%{$busqueda}%")
                      ->orWhere('id_user', 'like', "%{$busqueda}%");
                });
            }

            if (isset($filtros['anonima'])) {
                $query->where('anonima', $filtros['anonima']);
            }

            $query->orderBy('created_at', 'desc');

            $perPage = $filtros['per-page'] ?? 15;
            $data = $query->paginate($perPage);

            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * Evaluaciones recibidas por el propio usuario autenticado (donde es el evaluado), para
     * el autoservicio "Mis resultados" — sin necesidad de opciones 101/102, cualquier usuario
     * puede ver sus propios resultados. Filtrable por periodo/año escolar.
     */
    public function misResultados(Usuario $solicitante, array $filtros): array
    {
        try {
            $query = EvaluacionRespuestaEvaluacion::with(['evaluacion.servicio', 'periodo.anioEscolar'])
                ->where('id_evaluado', $solicitante->id_user);

            if (!empty($filtros['id_periodo'])) {
                $query->where('id_periodo', $filtros['id_periodo']);
            }

            if (!empty($filtros['id_anio_escolar'])) {
                $idAnio = $filtros['id_anio_escolar'];
                $query->whereHas('periodo', fn ($q) => $q->where('id_anio', $idAnio));
            }

            $data = $query->orderBy('created_at', 'desc')->get();

            return ['error' => false, 'message' => 'ok', 'data' => $data];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    public function obtenerRespuesta(int $idRespuesta, Usuario $solicitante): array
    {
        try {
            $respuesta = EvaluacionRespuestaEvaluacion::with([
                'evaluacion.servicio',
                // `.tipo` es indispensable aquí: el frontend (Ver.tsx) decide qué preguntas son
                // texto libre por `pregunta.tipo.slug` sobre esta misma estructura — sin esta
                // relación cargada, esas tarjetas nunca aparecen (quedaban en null/undefined).
                'evaluacion.secciones.preguntas.tipo',
                'evaluacion.secciones.preguntas.opciones',
                'usuario',
                'evaluado.perfilRelacion:id_perfil,nombre',
                'evaluado.nivelRelacion:id,nombre',
                'evaluado.fotoPerfil' => fn ($q) => $q->activas()->latest('id'),
                'nivel',
                'periodo.anioEscolar',
                'respuestasPreguntas.pregunta.tipo',
                'respuestasPreguntas.opcion',
            ])->find($idRespuesta);

            if (!$respuesta) return ['error' => true, 'message' => 'Respuesta no encontrada', 'status' => 404];

            if (!$this->puedeVerRespuesta($solicitante, $respuesta)) {
                return ['error' => true, 'message' => 'No tienes acceso a esta respuesta', 'status' => 403];
            }

            $this->adjuntarFotoUrl($respuesta->evaluado);
            $respuesta->setAttribute('resultado', $this->calcularPuntajeRespuesta($respuesta));

            return ['error' => false, 'message' => 'ok', 'data' => $respuesta];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Editar las respuestas ya guardadas — solo quien la creó, o Super Admin. */
    public function actualizarRespuesta(int $idRespuesta, Usuario $solicitante, array $datos): array
    {
        try {
            return DB::transaction(function () use ($idRespuesta, $solicitante, $datos) {
                $respuesta = EvaluacionRespuestaEvaluacion::find($idRespuesta);
                if (!$respuesta) return ['error' => true, 'message' => 'Respuesta no encontrada', 'status' => 404];

                if (!$this->puedeEditarRespuesta($solicitante, $respuesta)) {
                    return ['error' => true, 'message' => 'No tienes acceso a esta respuesta', 'status' => 403];
                }

                if ($error = $this->validarNoAplica($datos['respuestas'] ?? [])) {
                    return ['error' => true, 'message' => $error, 'status' => 422];
                }

                $this->guardarRespuestasPreguntas($respuesta, $datos['respuestas'] ?? []);

                return ['error' => false, 'message' => 'Respuesta actualizada', 'data' => $respuesta->fresh(['respuestasPreguntas.opcion'])];
            });
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Reenvía el correo con el PDF actual de la respuesta (regenerado desde el estado vigente). */
    public function reenviarCorreo(int $idRespuesta, Usuario $solicitante): array
    {
        try {
            $respuesta = EvaluacionRespuestaEvaluacion::find($idRespuesta);
            if (!$respuesta) return ['error' => true, 'message' => 'Respuesta no encontrada', 'status' => 404];

            if (!$this->puedeVerRespuesta($solicitante, $respuesta)) {
                return ['error' => true, 'message' => 'No tienes acceso a esta respuesta', 'status' => 403];
            }

            $respuesta->loadMissing('evaluado');
            if (!$respuesta->evaluado || empty($respuesta->evaluado->correo)) {
                return ['error' => true, 'message' => 'El usuario evaluado no tiene un correo registrado', 'status' => 422];
            }

            $this->enviarCorreoRespuesta($respuesta);

            return ['error' => false, 'message' => 'Correo reenviado'];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Binario del PDF de una respuesta, para descarga directa (no envía correo). */
    public function generarPdf(int $idRespuesta, Usuario $solicitante): array
    {
        try {
            $respuesta = EvaluacionRespuestaEvaluacion::with([
                'evaluacion.servicio',
                'evaluado',
                'usuario',
                'nivel',
                'periodo.anioEscolar',
                'respuestasPreguntas.pregunta.tipo',
                'respuestasPreguntas.opcion',
            ])->find($idRespuesta);

            if (!$respuesta) return ['error' => true, 'message' => 'Respuesta no encontrada', 'status' => 404];

            if (!$this->puedeVerRespuesta($solicitante, $respuesta)) {
                return ['error' => true, 'message' => 'No tienes acceso a esta respuesta', 'status' => 403];
            }

            $pdfBinario = $this->generarPdfRespuesta($respuesta);

            return ['error' => false, 'message' => 'ok', 'data' => [
                'contenido' => $pdfBinario,
                'nombre' => 'evaluacion-' . $respuesta->id . '.pdf',
            ]];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /**
     * PDF de una respuesta ya guardada (documento pdfmake `evaluacionRespuesta`). La marca
     * (logo y nombre) sale del correo del evaluado, igual que el correo que lo adjunta.
     */
    private function generarPdfRespuesta(EvaluacionRespuestaEvaluacion $respuesta): string
    {
        $respuesta->loadMissing([
            'evaluacion.servicio',
            'evaluacion.secciones.preguntas.opciones',
            'evaluado',
            'usuario',
            'nivel',
            'periodo.anioEscolar',
            'respuestasPreguntas.pregunta.tipo',
            'respuestasPreguntas.pregunta.seccion',
            'respuestasPreguntas.opcion',
        ]);

        $periodo = $respuesta->periodo;
        $anio = $periodo?->anioEscolar;
        $evaluado = $respuesta->evaluado;
        $nombre = fn ($u) => trim(($u?->nombre ?? '') . ' ' . ($u?->apellido ?? '')) ?: 'N/A';

        $resultado = $this->calcularPuntajeRespuesta($respuesta);
        [$textosLibres, $observaciones] = $this->extraerTextosLibresYObservaciones($respuesta);

        $datos = [
            'id' => $respuesta->id,
            'titulo' => $respuesta->evaluacion?->titulo ?? '',
            'servicio' => $respuesta->evaluacion?->servicio?->nombre ?? 'N/A',
            'evaluado' => $nombre($evaluado),
            'evaluador' => $respuesta->anonima ? 'Anónimo' : $nombre($respuesta->usuario),
            'periodo' => $periodo
                ? 'Periodo ' . $periodo->numero . ($anio ? " ({$anio->anio_inicio}/{$anio->anio_fin})" : '')
                : 'N/A',
            'nivel' => $respuesta->nivel?->nombre ?? 'N/A',
            'fecha' => optional($respuesta->completada_en)->format('d/m/Y h:i A') ?? 'N/A',
            'generado' => now()->format('d/m/Y h:i A'),
            'promedio_general' => (float) $resultado['promedio_general'],
            'secciones' => collect($resultado['por_seccion'])->map(fn ($s) => [
                'titulo' => $s['titulo'],
                'promedio' => (float) $s['promedio'],
                'ponderacion' => (float) $s['porcentaje_ponderacion'],
                'no_aplica' => !empty($s['no_aplica']),
            ])->values()->all(),
            'textos_libres' => $textosLibres,
            'observaciones' => $observaciones,
        ];

        return app(DocumentoPdfService::class)->generar('evaluacionRespuesta', $datos, $evaluado?->correo);
    }

    /**
     * Separa las respuestas de texto libre (siempre se muestran: no cuentan para la nota
     * pero son retroalimentación cualitativa) de las observaciones opcionales
     * (`comentario`) de cualquier otra pregunta, cada una con el título de su sección.
     * Misma lógica que `Ver.tsx` en el frontend.
     *
     * @return array{0: array<int, array{seccion: string, pregunta: string, texto: string}>, 1: array<int, array{seccion: string, pregunta: string, texto: string}>}
     */
    private function extraerTextosLibresYObservaciones(EvaluacionRespuestaEvaluacion $respuesta): array
    {
        $textosLibres = [];
        $observaciones = [];

        foreach ($respuesta->respuestasPreguntas->groupBy('id_pregunta') as $respuestasPregunta) {
            $rp = $respuestasPregunta->first();
            $pregunta = $rp?->pregunta;
            if (!$pregunta) {
                continue;
            }

            $seccionTitulo = $pregunta->seccion?->titulo ?? 'Sin sección';

            if ($pregunta->tipo?->slug === 'texto_libre') {
                if (!empty($rp->valor_texto)) {
                    $textosLibres[] = ['seccion' => $seccionTitulo, 'pregunta' => $pregunta->texto, 'texto' => $rp->valor_texto];
                }
                continue;
            }

            if (!empty($rp->comentario)) {
                $observaciones[] = ['seccion' => $seccionTitulo, 'pregunta' => $pregunta->texto, 'texto' => $rp->comentario];
            }
        }

        return [$textosLibres, $observaciones];
    }

    // ─── Resultados / Puntaje ──────────────────────────────────

    /**
     * Puntaje máximo posible para UNA pregunta. En `seleccion_multiple` el evaluador
     * puede marcar varias opciones a la vez, así que el máximo es la SUMA de todas sus
     * opciones — usar solo `max()` (como si fuera de única selección) deja el máximo por
     * debajo de lo que realmente se puede obtener y el promedio termina superando el
     * 100% (bug real, visto en producción: 105/60 = 175%). Para cualquier otro tipo
     * (única selección, escalas, sí/no) sigue siendo el valor de la opción más alta,
     * porque solo se puede elegir una.
     */
    private function maxPosiblePregunta(EvaluacionPregunta $pregunta): float
    {
        if ($pregunta->opciones->isEmpty()) {
            return 0;
        }

        return $pregunta->tipo?->slug === 'seleccion_multiple'
            ? (float) $pregunta->opciones->sum('valor')
            : (float) $pregunta->opciones->max('valor');
    }

    /**
     * Puntaje ponderado de UNA respuesta individual (no el agregado de todos los
     * evaluados de `calcularResultados`) — usado para la tarjeta de promedio en la
     * pantalla "Ver evaluación" de un evaluado puntual. Misma fórmula por sección
     * (puntaje obtenido / puntaje máximo posible * 100, ponderado por
     * `seccion.porcentaje`) pero contra las respuestas de una sola fila de
     * `evaluaciones_respuestas_evaluacion`.
     *
     * Público (no privado) porque el PDF de la respuesta (`generarPdfRespuesta`) también
     * lo necesita para pintar el mismo puntaje por sección — evita reimplementar la
     * fórmula una segunda vez.
     */
    public function calcularPuntajeRespuesta(EvaluacionRespuestaEvaluacion $respuesta): array
    {
        $noAplica = $this->preguntasNoAplica($respuesta);

        $porSeccion = ($respuesta->evaluacion->secciones ?? collect())->map(function ($seccion) use ($respuesta, $noAplica) {
            $preguntasIds = $seccion->preguntas->pluck('id')->toArray();

            $puntajeObtenido = 0;
            foreach ($respuesta->respuestasPreguntas as $rp) {
                if (in_array($rp->id_pregunta, $preguntasIds) && $rp->opcion) {
                    $puntajeObtenido += $rp->opcion->valor;
                }
            }

            [$maxPosible, $huboNoAplica] = $this->maxPosibleSeccion($seccion, $noAplica);

            return [
                'id_seccion' => $seccion->id,
                'titulo' => $seccion->titulo,
                'porcentaje_ponderacion' => $seccion->porcentaje,
                'puntaje_obtenido' => round($puntajeObtenido, 2),
                'puntaje_maximo' => round($maxPosible, 2),
                'promedio' => $maxPosible > 0 ? round(($puntajeObtenido / $maxPosible) * 100, 2) : 0,
                'no_aplica' => $maxPosible == 0 && $huboNoAplica,
            ];
        })->values();

        return [
            'promedio_general' => $this->promedioPonderado($porSeccion),
            'por_seccion' => $porSeccion,
        ];
    }

    /** Ids de las preguntas que esta respuesta marcó «No aplica». */
    private function preguntasNoAplica(EvaluacionRespuestaEvaluacion $respuesta): array
    {
        return $respuesta->respuestasPreguntas->where('no_aplica', 1)->pluck('id_pregunta')->all();
    }

    /**
     * Máximo posible de una sección sin las preguntas «No aplica», y si alguna pregunta
     * puntuable quedó fuera por eso. Máximo 0 + hubo N/A = la sección entera no aplica;
     * una sección en 0 solo por ser de texto libre sigue contando como antes.
     *
     * @return array{0: float, 1: bool}
     */
    private function maxPosibleSeccion($seccion, array $noAplica): array
    {
        $max = 0;
        $huboNoAplica = false;
        foreach ($seccion->preguntas as $pregunta) {
            $maxPregunta = $this->maxPosiblePregunta($pregunta);
            if (in_array($pregunta->id, $noAplica)) {
                $huboNoAplica = $huboNoAplica || $maxPregunta > 0;
                continue;
            }
            $max += $maxPregunta;
        }
        return [$max, $huboNoAplica];
    }

    /**
     * Promedio general ponderado por `porcentaje`. El % de las secciones «No aplica» se
     * reparte entre las demás en proporción a su peso: se escala por (Σ% de todas / Σ% de
     * las que aplican). Sin secciones N/A el factor es 1 y el resultado es el de siempre.
     */
    private function promedioPonderado($porSeccion): float
    {
        $pctTotal = $porSeccion->sum(fn ($s) => (float) $s['porcentaje_ponderacion']);
        $aplican = $porSeccion->where('no_aplica', false);
        $pctAplican = $aplican->sum(fn ($s) => (float) $s['porcentaje_ponderacion']);
        if ($pctAplican <= 0) return 0;

        $suma = $aplican->sum(fn ($s) => $s['promedio'] * ((float) $s['porcentaje_ponderacion'] / 100));
        return round($suma * ($pctTotal / $pctAplican), 2);
    }

    public function calcularResultados(int $idEvaluacion): array
    {
        try {
            $evaluacion = Evaluacion::with(['secciones.preguntas.tipo', 'secciones.preguntas.opciones'])->find($idEvaluacion);
            if (!$evaluacion) return ['error' => true, 'message' => 'Evaluación no encontrada', 'status' => 404];

            $respuestas = EvaluacionRespuestaEvaluacion::with(['respuestasPreguntas.opcion'])
                ->where('id_evaluacion', $idEvaluacion)
                ->get();

            if ($respuestas->isEmpty()) {
                return ['error' => false, 'message' => 'Sin respuestas registradas', 'data' => [
                    'total_respuestas' => 0,
                    'promedio_general' => 0,
                    'por_seccion' => [],
                    'distribucion_niveles' => ['Bajo' => 0, 'Medio' => 0, 'Eficiente' => 0, 'Alto' => 0],
                ]];
            }

            $totalRespuestas = $respuestas->count();

            $porSeccion = $evaluacion->secciones->map(function ($seccion) use ($respuestas) {
                $preguntasIds = $seccion->preguntas->pluck('id')->toArray();
                $totalPuntosSeccion = 0;
                $respuestasEnSeccion = 0;
                // El máximo se suma respuesta por respuesta: $totalPuntosSeccion suma los
                // puntos de TODAS, así que compararlo contra el máximo de una sola inflaba
                // el promedio sobre 100% (bug real, visto en producción). Por respuesta,
                // además, cada una descuenta sus propias preguntas «No aplica».
                $maxPosible = 0;
                $huboNoAplica = false;

                foreach ($respuestas as $respuesta) {
                    foreach ($respuesta->respuestasPreguntas as $rp) {
                        if (in_array($rp->id_pregunta, $preguntasIds) && $rp->opcion) {
                            $totalPuntosSeccion += $rp->opcion->valor;
                            $respuestasEnSeccion++;
                        }
                    }
                    [$max, $noAplica] = $this->maxPosibleSeccion($seccion, $this->preguntasNoAplica($respuesta));
                    $maxPosible += $max;
                    $huboNoAplica = $huboNoAplica || $noAplica;
                }

                return [
                    'id_seccion' => $seccion->id,
                    'titulo' => $seccion->titulo,
                    'porcentaje_ponderacion' => $seccion->porcentaje,
                    'total_respuestas' => $respuestasEnSeccion,
                    'puntaje_obtenido' => round($totalPuntosSeccion, 2),
                    'puntaje_maximo' => round($maxPosible, 2),
                    'promedio' => $maxPosible > 0 ? round(($totalPuntosSeccion / $maxPosible) * 100, 2) : 0,
                    // Solo si no le aplicó a ningún evaluado.
                    'no_aplica' => $maxPosible == 0 && $huboNoAplica,
                ];
            });

            // Distribución de niveles de desempeño entre TODOS los evaluados (no el
            // promedio agregado por sección de arriba, sino el promedio individual de
            // cada respuesta) — alimenta la gráfica de torta en Graficas.tsx. Reutiliza
            // `calcularPuntajeRespuesta` seteando a mano la relación `evaluacion` (ya
            // cargada una sola vez arriba con sus secciones/preguntas/opciones) en vez de
            // recargarla por cada respuesta.
            $distribucionNiveles = ['Bajo' => 0, 'Medio' => 0, 'Eficiente' => 0, 'Alto' => 0];
            foreach ($respuestas as $respuesta) {
                $respuesta->setRelation('evaluacion', $evaluacion);
                $individual = $this->calcularPuntajeRespuesta($respuesta);
                $distribucionNiveles[$this->nivelDesempeno($individual['promedio_general'])]++;
            }

            return ['error' => false, 'message' => 'ok', 'data' => [
                'id_evaluacion' => $evaluacion->id,
                'titulo' => $evaluacion->titulo,
                'total_respuestas' => $totalRespuestas,
                'promedio_general' => $this->promedioPonderado($porSeccion),
                'por_seccion' => $porSeccion,
                'distribucion_niveles' => $distribucionNiveles,
            ]];
        } catch (\Exception $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    /** Mismos umbrales que `nivelDesempeno` en Ver.tsx (frontend) y `nivelDe` en el documento `evaluacionRespuesta.ts` (frontend). */
    private function nivelDesempeno(float $promedio): string
    {
        if ($promedio < 60) return 'Bajo';
        if ($promedio < 80) return 'Medio';
        if ($promedio < 90) return 'Eficiente';
        return 'Alto';
    }
}
