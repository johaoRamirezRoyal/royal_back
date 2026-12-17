<?php

namespace App\Services\Enfermeria;

use App\Models\Enfermeria\EnfermeriaAtencion;
use App\Models\Enfermeria\EnfermeriaCategoria;
use App\Models\Estudiantes\EstudiantesPadre;
use App\Services\MailService;
use App\Services\Service;
use Illuminate\Support\Facades\DB;

class EnfermeriaServices extends Service
{
    public function __construct(
        private MailService $mailService
    ) {}

    /*
    -------------------------------------------------
    |
    |             CATEGORÍAS
    |
    -------------------------------------------------
    */

    /**
     * Obtener todas las categorías de enfermería
     */
    public function obtenerCategorias(?string $search = null, ?int $perPage = 15): array
    {
        try {
            $categorias = EnfermeriaCategoria::query()
                ->when($search, fn($q) => $q->where('nombre', 'like', "%{$search}%"))
                ->orderByDesc('id')
                ->paginate($perPage);

            return [
                'error' => false,
                'message' => 'Categorías obtenidas correctamente',
                'data' => $categorias,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener las categorías de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener las categorías',
                'data' => [],
            ];
        }
    }

    /**
     * Crear una nueva categoría de enfermería
     */
    public function crearCategoria(array $datos): array
    {
        try {
            if (empty($datos)) {
                return [
                    'error' => true,
                    'message' => 'No llegaron datos al servidor',
                    'data' => [],
                ];
            }

            $categoria = EnfermeriaCategoria::create($datos);

            return [
                'error' => false,
                'message' => 'Categoría creada correctamente',
                'data' => $categoria->toArray(),
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al crear la categoría de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al crear la categoría',
                'data' => [],
            ];
        }
    }

    /**
     * Actualizar una categoría de enfermería
     */
    public function actualizarCategoria(array $datos, int $id): array
    {
        try {
            $categoria = EnfermeriaCategoria::find($id);

            if (!$categoria) {
                return [
                    'error' => true,
                    'message' => 'No se encontró la categoría con ID: ' . $id,
                    'data' => [],
                ];
            }

            $categoria->update($datos);

            return [
                'error' => false,
                'message' => 'Categoría actualizada correctamente',
                'data' => $categoria->refresh()->toArray(),
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al actualizar la categoría de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar la categoría',
                'data' => [],
            ];
        }
    }

    /**
     * Eliminar una categoría de enfermería
     */
    public function eliminarCategoria(int $id): array
    {
        try {
            $categoria = EnfermeriaCategoria::find($id);

            if (!$categoria) {
                return [
                    'error' => true,
                    'message' => 'No se encontró la categoría con ID: ' . $id,
                    'data' => [],
                ];
            }

            // Borrarla dejaría esas atenciones sin motivo (listado, recibo, Excel y Métricas).
            if (EnfermeriaAtencion::where('motivo', $id)->exists()) {
                return [
                    'error' => true,
                    'message' => 'Esta categoría tiene atenciones registradas y no se puede eliminar. Desactívala para que no se use más.',
                    'data' => [],
                ];
            }

            $categoria->delete();

            return [
                'error' => false,
                'message' => 'Categoría eliminada correctamente',
                'data' => [],
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al eliminar la categoría de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al eliminar la categoría',
                'data' => [],
            ];
        }
    }

    /**
     * Select de categorías activas: devuelve [{value, label}] listo para dropdowns
     */
    public function selectCategorias(): array
    {
        try {
            $categorias = EnfermeriaCategoria::where('activo', 1)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'tratamiento_sugerido']);

            $select = $categorias->map(fn($c) => [
                'value' => $c->id,
                'label' => $c->nombre,
                'tratamiento_sugerido' => $c->tratamiento_sugerido,
            ])->values();

            return [
                'error' => false,
                'message' => 'Select de categorías obtenido',
                'data' => $select,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener select de categorías');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener el select de categorías',
                'data' => [],
            ];
        }
    }

    /**
     * Verificar si ya existe una categoría con ese nombre (evita duplicados)
     */
    public function nombreExiste(string $nombre, ?int $ignorarId = null): array
    {
        try {
            $query = EnfermeriaCategoria::where('nombre', $nombre);

            if ($ignorarId) {
                $query->where('id', '!=', $ignorarId);
            }

            $existe = $query->exists();

            return [
                'error' => false,
                'message' => $existe ? 'El nombre ya está registrado' : 'El nombre está disponible',
                'data' => ['existe' => $existe],
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al verificar el nombre de la categoría');
            return [
                'error' => true,
                'message' => 'Error en el servidor al verificar el nombre',
                'data' => [],
            ];
        }
    }

    /**
     * Cambiar estado de múltiples categorías de una vez
     */
    public function cambiarEstadoMasivo(array $ids, int $estado): array
    {
        try {
            if (!in_array($estado, [0, 1])) {
                return [
                    'error' => true,
                    'message' => 'Estado inválido. Use 0 para inactivo o 1 para activo',
                    'data' => [],
                ];
            }

            // Se cuentan las que existen, no las que cambiaron: en MySQL update() devuelve 0 si ya
            // tenían ese estado, y eso no es un error.
            $actualizados = EnfermeriaCategoria::whereIn('id', $ids)->count();
            EnfermeriaCategoria::whereIn('id', $ids)->update(['activo' => $estado]);

            if ($actualizados < 1) {
                return [
                    'error' => true,
                    'message' => 'No se encontraron categorías para actualizar',
                    'data' => [],
                ];
            }

            return [
                'error' => false,
                'message' => "{$actualizados} categoría(s) actualizada(s) correctamente",
                'data' => ['actualizados' => $actualizados],
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al cambiar estado masivo de categorías');
            return [
                'error' => true,
                'message' => 'Error en el servidor al cambiar el estado masivo',
                'data' => [],
            ];
        }
    }

    /*
    -------------------------------------------------
    |
    |             ATENCIONES
    |
    -------------------------------------------------
    */

    /**
     * Registrar una nueva atención de enfermería.
     * Si envio=1, envía correo al acudiente del estudiante.
     * Si no se envía tratamiento, usa el tratamiento_sugerido de la categoría.
     */
    public function crearAtencion(array $datos): array
    {
        try {
            $categoria = EnfermeriaCategoria::find($datos['motivo']);

            if (!$categoria) {
                return [
                    'error' => true,
                    'message' => 'La categoría seleccionada no existe',
                    'data' => [],
                ];
            }

            if (empty($datos['tratamiento']) && $categoria->tratamiento_sugerido) {
                $datos['tratamiento'] = $categoria->tratamiento_sugerido;
            }

            $datos['envio'] = $datos['envio'] ?? 0;
            $datos['enviado'] = 0;
            $datos['fechareg'] = now();

            $atencion = EnfermeriaAtencion::create($datos);

            // El correo sale después de responder: la enfermera no espera al SMTP. Mientras
            // tanto `enviado` queda en 0, y enviarCorreoAcudiente lo pasa a 1 si sale.
            if ($atencion->envio == 1) {
                app()->terminating(fn () => $this->enviarCorreoAcudiente($atencion));
            }

            return [
                'error' => false,
                'message' => 'Atención registrada correctamente',
                'data' => $atencion->load([
                    'estudiante:id_user,nombre,apellido,documento',
                    'categoria:id,nombre,tratamiento_sugerido',
                    'registradoPor:id_user,nombre,apellido',
                ])->toArray(),
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al registrar la atención de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al registrar la atención',
                'data' => [],
            ];
        }
    }

    /**
     * Enviar correo al acudiente del estudiante.
     */
    private function enviarCorreoAcudiente(EnfermeriaAtencion $atencion): void
    {
        try {
            $acudientes = EstudiantesPadre::where('id_estudiante', $atencion->id_user)
                ->where('activo', 1)
                ->pluck('id_acudiente');

            if ($acudientes->isEmpty()) {
                $atencion->update(['enviado' => 0]);
                return;
            }

            $correos = \App\Models\Usuarios\Usuario::whereIn('id_user', $acudientes)
                ->whereNotNull('correo')
                ->pluck('correo')
                ->filter()
                ->values()
                ->toArray();

            if (empty($correos)) {
                $atencion->update(['enviado' => 0]);
                return;
            }

            $estudiante = $atencion->estudiante;
            $categoria = $atencion->categoria;

            $titulo = "Notificación Enfermería | Atención registrada";
            $contenido = "Se ha registrado una atención en enfermería para el estudiante:\n\n";
            $contenido .= "Estudiante: {$estudiante->nombre} {$estudiante->apellido}\n";
            $contenido .= "Documento: {$estudiante->documento}\n";
            $contenido .= "Motivo: {$categoria->nombre}\n";
            $contenido .= "Tratamiento: {$atencion->tratamiento}\n";
            $contenido .= "Fecha: " . ($atencion->fechareg ? $atencion->fechareg->format('d/m/Y h:i A') : now()->format('d/m/Y h:i A')) . "\n";

            $resultado = $this->mailService->sendGeneric($correos, $titulo, $contenido);

            $atencion->update(['enviado' => $resultado['error'] ? 0 : 1]);
        } catch (\Throwable $e) {
            // También corre después de responder (crearAtencion): nada debe escapar sin registro.
            \Illuminate\Support\Facades\Log::error('Error al enviar el correo de enfermería', ['id_atencion' => $atencion->id, 'error' => $e->getMessage()]);
            $atencion->update(['enviado' => 0]);
        }
    }

    /**
     * Reenviar correo de una atención ya registrada.
     */
    public function reenviarCorreo(int $idAtencion): array
    {
        try {
            $atencion = EnfermeriaAtencion::find($idAtencion);

            if (!$atencion) {
                return [
                    'error' => true,
                    'message' => 'No se encontró la atención con ID: ' . $idAtencion,
                    'data' => [],
                ];
            }

            $eraPrimerEnvio = (int) $atencion->envio === 0;

            $this->enviarCorreoAcudiente($atencion);

            $atencion->update(array_merge(
                ['envio' => 1],
                $eraPrimerEnvio ? ['envio_tardio' => 1] : []
            ));

            $atencion->refresh();

            return [
                'error' => false,
                'message' => $atencion->enviado
                    ? 'Correo enviado correctamente'
                    : 'No se pudo enviar el correo. Verifique que el estudiante tenga acudientes con correo registrado.',
                'data' => [
                    'enviado' => $atencion->enviado,
                    'envio' => $atencion->envio,
                    'envio_tardio' => $atencion->envio_tardio,
                ],
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al reenviar correo de atención');
            return [
                'error' => true,
                'message' => 'Error en el servidor al reenviar el correo',
                'data' => [],
            ];
        }
    }

    /**
     * Listado paginado de atenciones con filtros.
     */
    public function obtenerAtenciones(
        ?string $search = null,
        ?int $idEstudiante = null,
        ?int $idCategoria = null,
        ?string $fechaDesde = null,
        ?string $fechaHasta = null,
        ?int $perPage = 15,
        ?string $sort = null,
        string $dir = 'desc',
        bool $ultimaPorEstudiante = false
    ): array {
        try {
            $dir = strtolower($dir) === 'asc' ? 'asc' : 'desc';

            // Filtros por atención. Columnas sin tabla: en las subconsultas se resuelven contra
            // la tabla de la subconsulta.
            $filtros = fn($q) => $q
                ->when($idEstudiante, fn($q) => $q->where('id_user', $idEstudiante))
                ->when($idCategoria, fn($q) => $q->where('motivo', $idCategoria))
                ->when($fechaDesde, fn($q) => $q->whereDate('fechareg', '>=', $fechaDesde))
                ->when($fechaHasta, fn($q) => $q->whereDate('fechareg', '<=', $fechaHasta));

            $atenciones = EnfermeriaAtencion::query()
                ->with([
                    'estudiante:id_user,nombre,apellido,documento,correo,id_nivel,id_curso',
                    'estudiante.nivelRelacion:id,nombre',
                    'estudiante.cursoRelacion:id,nombre',
                    // Con el sugerido: el detalle lo muestra si la atención no tiene tratamiento propio.
                    'categoria:id,nombre,tratamiento_sugerido',
                    'registradoPor:id_user,nombre,apellido',
                ])
                // Busca en el estudiante y en el tratamiento (el historial busca "por tratamiento").
                // Agrupado: el OR no debe escapar de los demás filtros.
                ->when($search, fn($q) => $q->where(fn($w) => $w
                    ->whereHas('estudiante', fn($e) => $e
                        ->where('nombre', 'like', "%{$search}%")
                        ->orWhere('apellido', 'like', "%{$search}%")
                        ->orWhere('documento', 'like', "%{$search}%")
                        ->orWhere('id_user', 'like', "%{$search}%"))
                    ->orWhere('tratamiento', 'like', "%{$search}%")))
                ->where($filtros)
                // Listado de atenciones: una fila por estudiante, su atención más reciente dentro
                // de los filtros, con cuántas lleva en esos mismos filtros (total_atenciones).
                ->when($ultimaPorEstudiante, fn($q) => $q
                    ->whereIn('id', fn($sub) => $filtros($sub->from('enfermeria_atencion')->selectRaw('MAX(id)')->groupBy('id_user')))
                    ->select('enfermeria_atencion.*')
                    ->addSelect(['total_atenciones' => fn($c) => $filtros($c->from('enfermeria_atencion as t')
                        ->selectRaw('COUNT(*)')
                        ->whereColumn('t.id_user', 'enfermeria_atencion.id_user'))]))
                ->when($sort === 'fechareg', fn($q) => $q->orderBy('fechareg', $dir))
                ->when($sort !== 'fechareg', fn($q) => $q->orderByDesc('id'))
                ->paginate($perPage);

            return [
                'error' => false,
                'message' => 'Atenciones obtenidas correctamente',
                'data' => $atenciones,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener las atenciones de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener las atenciones',
                'data' => [],
            ];
        }
    }

    /**
     * Obtener una atención por ID.
     */
    public function obtenerAtencionPorId(int $id): array
    {
        try {
            $atencion = EnfermeriaAtencion::with([
                'estudiante:id_user,nombre,apellido,documento,correo',
                'categoria:id,nombre,tratamiento_sugerido',
                'registradoPor:id_user,nombre,apellido',
            ])->find($id);

            if (!$atencion) {
                return [
                    'error' => true,
                    'message' => 'No se encontró la atención con ID: ' . $id,
                    'data' => [],
                ];
            }

            return [
                'error' => false,
                'message' => 'Atención obtenida',
                'data' => $atencion,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener la atención de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener la atención',
                'data' => [],
            ];
        }
    }

    /**
     * Eliminar una atención.
     */
    public function eliminarAtencion(int $id): array
    {
        try {
            $atencion = EnfermeriaAtencion::find($id);

            if (!$atencion) {
                return [
                    'error' => true,
                    'message' => 'No se encontró la atención con ID: ' . $id,
                    'data' => [],
                ];
            }

            $atencion->delete();

            return [
                'error' => false,
                'message' => 'Atención eliminada correctamente',
                'data' => [],
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al eliminar la atención de enfermería');
            return [
                'error' => true,
                'message' => 'Error en el servidor al eliminar la atención',
                'data' => [],
            ];
        }
    }

    /**
     * Cursos con más atenciones médicas.
     */
    public function cursosConMasAtenciones(?string $fechaDesde = null, ?string $fechaHasta = null, ?int $limite = 10): array
    {
        try {
            // Una sola consulta: atenciones del rango agrupadas por el curso actual del paciente.
            $resultado = EnfermeriaAtencion::query()
                ->join('usuarios', 'usuarios.id_user', '=', 'enfermeria_atencion.id_user')
                ->join('curso', 'curso.id', '=', 'usuarios.id_curso')
                ->when($fechaDesde, fn($q) => $q->whereDate('enfermeria_atencion.fechareg', '>=', $fechaDesde))
                ->when($fechaHasta, fn($q) => $q->whereDate('enfermeria_atencion.fechareg', '<=', $fechaHasta))
                ->groupBy('curso.id', 'curso.nombre')
                ->orderByDesc('total_atenciones')
                ->limit((int) $limite)
                ->get([
                    'curso.id as curso_id',
                    'curso.nombre as curso_nombre',
                    DB::raw('COUNT(*) as total_atenciones'),
                    DB::raw('COUNT(DISTINCT enfermeria_atencion.id_user) as estudiantes_atendidos'),
                ])
                ->map(fn($fila) => [
                    'curso_id' => (int) $fila->curso_id,
                    'curso_nombre' => $fila->curso_nombre,
                    'total_atenciones' => (int) $fila->total_atenciones,
                    'estudiantes_atendidos' => (int) $fila->estudiantes_atendidos,
                ])
                ->all();

            return [
                'error' => false,
                'message' => 'Cursos con más atenciones obtenidos',
                'data' => $resultado,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener cursos con más atenciones');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener estadísticas por curso',
                'data' => [],
            ];
        }
    }

    /**
     * Estudiantes con más atenciones médicas.
     */
    public function estudiantesConMasAtenciones(?string $fechaDesde = null, ?string $fechaHasta = null, ?int $limite = 10): array
    {
        try {
            $resultado = EnfermeriaAtencion::select(
                'id_user',
                DB::raw('COUNT(*) as total_atenciones'),
                DB::raw('MAX(fechareg) as ultima_atencion')
            )
                ->with('estudiante:id_user,nombre,apellido,documento,id_curso')
                ->when($fechaDesde, fn($q) => $q->whereDate('fechareg', '>=', $fechaDesde))
                ->when($fechaHasta, fn($q) => $q->whereDate('fechareg', '<=', $fechaHasta))
                ->groupBy('id_user')
                ->orderByDesc('total_atenciones')
                ->limit($limite)
                ->get();

            return [
                'error' => false,
                'message' => 'Estudiantes con más atenciones obtenidos',
                'data' => $resultado,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener estudiantes con más atenciones');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener estadísticas por estudiante',
                'data' => [],
            ];
        }
    }

    /**
     * Categorías más registradas en atenciones médicas.
     */
    public function categoriasMasRegistradas(?string $fechaDesde = null, ?string $fechaHasta = null, ?int $limite = 10): array
    {
        try {
            $resultado = EnfermeriaAtencion::select(
                'motivo',
                DB::raw('COUNT(*) as total_registros')
            )
                ->with('categoria:id,nombre')
                ->when($fechaDesde, fn($q) => $q->whereDate('fechareg', '>=', $fechaDesde))
                ->when($fechaHasta, fn($q) => $q->whereDate('fechareg', '<=', $fechaHasta))
                ->groupBy('motivo')
                ->orderByDesc('total_registros')
                ->limit($limite)
                ->get();

            return [
                'error' => false,
                'message' => 'Categorías más registradas obtenidas',
                'data' => $resultado,
            ];
        } catch (\Exception $e) {
            $this->sendError($e, 'Error al obtener categorías más registradas');
            return [
                'error' => true,
                'message' => 'Error en el servidor al obtener estadísticas por categoría',
                'data' => [],
            ];
        }
    }
}
