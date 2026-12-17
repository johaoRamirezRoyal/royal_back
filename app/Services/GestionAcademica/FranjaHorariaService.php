<?php

namespace App\Services\GestionAcademica;

use App\Models\Areas\Cursos;
use App\Models\GestionAcademica\CargaAcademica;
use App\Models\GestionAcademica\EsquemaHorario;
use App\Models\GestionAcademica\FranjaHoraria;
use App\Models\GestionAcademica\HorarioClase;
use App\Services\Service;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FranjaHorariaService extends Service
{
    /**
     * Dos franjas se cruzan solo si sus rangos se superponen de verdad — que una termine
     * exactamente cuando la otra empieza (ej. 07:30-08:20 seguida de 08:20-09:10) NO es un
     * cruce, es el caso normal de una grilla sin huecos. La comparación anterior usaba
     * BETWEEN (inclusivo en ambos extremos), así que ese borde compartido se detectaba
     * como cruce y bloqueaba crear/editar cualquier franja pegada a otra.
     */
    private function existeCruceHorario($query, string $horaInicio, string $horaFin): bool
    {
        return $query
            ->where('hora_inicio', '<', $horaFin)
            ->where('hora_fin', '>', $horaInicio)
            ->exists();
    }

    /**
     * Resuelve el id_esquema a consultar: directo si se envía, o derivado del nivel del
     * curso + año escolar (usado por la página de autoservicio del docente y por la
     * pestaña "Horario", que solo conocen el curso, no el esquema).
     */
    private function resolverIdEsquema(?int $id_esquema, ?int $id_curso, ?int $id_anio_escolar): ?int
    {
        if ($id_esquema) {
            return $id_esquema;
        }

        if (! $id_curso || ! $id_anio_escolar) {
            return null;
        }

        $curso = Cursos::find($id_curso);

        if (! $curso || ! $curso->id_nivel) {
            return null;
        }

        return EsquemaHorario::where('id_nivel', $curso->id_nivel)
            ->where('id_anio_escolar', $id_anio_escolar)
            ->value('id');
    }

    /**
     * Deja solo las franjas donde se puede ubicar una clase. Las no asignables (receso, almuerzo)
     * nunca lo son.
     *
     * Una franja con un bloque general (reunión, planeación...) está reservada para todo el esquema.
     *
     * Con curso y/o docente (de la carga, si ya existe, o sueltos: el autoservicio del docente la
     * crea recién al confirmar, ver DocenteHorarioService::reservar) excluye las franjas donde ese
     * CURSO o ese DOCENTE ya tiene clase: ninguno puede estar en dos a la vez. La ocupada por otro
     * curso con otro docente sigue libre. Sin ninguno de los dos, excluye las ocupadas por
     * cualquier clase ("libre para todo el colegio").
     */
    private function soloLibres(Builder $query, int $idEsquema, ?int $idCurso, ?int $idCargaAcademica, ?int $idDocente): void
    {
        $query->where('asignable', true);

        $carga = $idCargaAcademica ? CargaAcademica::with('docenteAsignatura')->find($idCargaAcademica) : null;
        $idCurso = $carga?->id_curso ?? $idCurso;
        $idDocente = $carga?->id_docente_efectivo ?? $idDocente;

        if ($idCurso === null && $idDocente === null) {
            $query->whereDoesntHave('horarioClase', fn ($q) => $q->queOcupa());

            return;
        }

        $query->whereDoesntHave('bloqueGeneral');

        // Las cargas se resuelven antes: así la subconsulta de cruces entra por el índice de
        // id_carga_academica y no recorre todos los horarios del colegio por cada franja.
        // Solo las activas: un bloque de una carga desactivada no ocupa su franja (HorarioClase::queOcupa).
        $idsCarga = CargaAcademica::where('activo', 1)
            ->where(fn ($activas) => $activas
                ->when($idCurso !== null, fn ($q) => $q->orWhere('id_curso', $idCurso))
                ->when($idDocente !== null, fn ($q) => $q->orWhere(fn ($w) => $w->deDocente($idDocente))))
            ->pluck('id');

        $this->sinCruceConCargas($query, $idsCarga, EsquemaHorario::whereKey($idEsquema)->value('id_anio_escolar'));
    }

    /**
     * Excluye las franjas que se cruzan con una clase de esas cargas, por HORA REAL y no por franja
     * exacta: mismo criterio que HorarioClaseService::franjaDisponibleParaCarga al guardar. Un
     * docente puede dictar en esquemas distintos (Primaria/Bachillerato) con franjas de otras horas.
     * Solo cuentan las clases del mismo año escolar: los horarios de años anteriores no se borran.
     */
    private function sinCruceConCargas(Builder $query, Collection $idsCarga, ?int $idAnioEscolar): void
    {
        $query->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('academico_horario_clase as hc')
            ->whereNull('hc.deleted_at')
            ->join('academico_franja_horaria as fo', 'fo.id', '=', 'hc.id_franja_horaria')
            ->join('academico_esquema_horario as eo', 'eo.id', '=', 'fo.id_esquema')
            ->where('eo.id_anio_escolar', $idAnioEscolar)
            ->whereIn('hc.id_carga_academica', $idsCarga)
            ->whereColumn('fo.id_dia_semana', 'academico_franja_horaria.id_dia_semana')
            ->whereColumn('fo.hora_inicio', '<', 'academico_franja_horaria.hora_fin')
            ->whereColumn('fo.hora_fin', '>', 'academico_franja_horaria.hora_inicio'));
    }

    public function verFranjasHorarias(
        ?int $id_esquema,
        ?int $id_curso = null,
        ?int $id_anio_escolar = null,
        ?int $id_dia_semana = null,
        ?bool $disponible = null,
        ?int $id_carga_academica = null,
        ?int $id_docente = null
    ) {
        try {
            $idEsquemaResuelto = $this->resolverIdEsquema($id_esquema, $id_curso, $id_anio_escolar);

            if (! $idEsquemaResuelto) {
                return [
                    'error' => true,
                    'message' => 'No se encontró ninguna franja horaria',
                    'data' => [],
                ];
            }

            $franjaHoraria = FranjaHoraria::query()
                ->join(
                    'dias_semana',
                    'dias_semana.id',
                    '=',
                    'academico_franja_horaria.id_dia_semana'
                )
                ->select(
                    'dias_semana.nombre',
                    'dias_semana.abreviatura',
                    'dias_semana.orden as orden_dia',
                    'academico_franja_horaria.*',
                )->where('id_esquema', $idEsquemaResuelto)
                ->when($id_dia_semana, fn ($query) => $query->where('id_dia_semana', $id_dia_semana))
                ->when($disponible, fn ($query) => $this->soloLibres($query, $idEsquemaResuelto, $id_curso, $id_carga_academica, $id_docente))
                // Para ver y quitar los bloques generales al ubicar (pestaña Horario).
                ->when(! $disponible, fn ($query) => $query->with('bloqueGeneral:id,id_franja_horaria,tipo'))
                ->orderBy('dias_semana.orden')
                ->orderBy('academico_franja_horaria.hora_inicio')
                ->get();

            if ($franjaHoraria->isEmpty()) {
                return [
                    'error' => true,
                    'message' => 'No se encontró ninguna franja horaria',
                    'data' => [],
                ];
            }

            return [
                'error' => false,
                'message' => 'Se encontraron las franjas horarias',
                'data' => $franjaHoraria->toArray(),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al obtener las franjas horarias');

            return [
                'error' => true,
                'message' => 'Error en el servidor para las franjas horarias',
                'data' => [],
            ];
        }
    }

    /**
     * Método para añadir una franja horaria.
     *
     * El array recibe:
     * - id_esquema
     * - id_dia_semana
     * - hora_inicio
     * - hora_fin
     * - orden
     *
     * Validaciones:
     * - La hora de fin debe ser mayor que la de inicio.
     * - No puede existir otra franja con el mismo orden para el mismo esquema y día.
     * - No puede solaparse con otra franja del mismo día.
     */
    public function añadirFranjaHoraria(array $data): array
    {
        try {

            $esquema = EsquemaHorario::find($data['id_esquema']);

            if (! $esquema) {
                return [
                    'error' => true,
                    'message' => 'El esquema de horario no existe.',
                    'data' => [],
                ];
            }

            // id_anio_escolar queda deprecado (ver 2026_08_21_130100_add_id_esquema_...)
            // pero la columna sigue siendo NOT NULL en la tabla real — se deriva del
            // esquema para no requerir una migración destructiva sobre esa columna.
            $data['id_anio_escolar'] = $esquema->id_anio_escolar;

            // Validar horas
            if (strtotime($data['hora_fin']) <= strtotime($data['hora_inicio'])) {
                return [
                    'error' => true,
                    'message' => 'La hora de fin debe ser mayor que la hora de inicio.',
                    'data' => [],
                ];
            }

            // Validar orden
            $existeOrden = FranjaHoraria::where('id_esquema', $data['id_esquema'])
                ->where('id_dia_semana', $data['id_dia_semana'])
                ->where('orden', $data['orden'])
                ->exists();

            if ($existeOrden) {
                return [
                    'error' => true,
                    'message' => 'Ya existe una franja con ese orden para el día seleccionado.',
                    'data' => [],
                ];
            }

            // Validar solapamiento de horarios
            $hayCruce = $this->existeCruceHorario(
                FranjaHoraria::where('id_esquema', $data['id_esquema'])->where('id_dia_semana', $data['id_dia_semana']),
                $data['hora_inicio'],
                $data['hora_fin']
            );

            if ($hayCruce) {
                return [
                    'error' => true,
                    'message' => 'La franja horaria se cruza con otra ya existente.',
                    'data' => [],
                ];
            }

            $franjaNueva = FranjaHoraria::create($data);

            return [
                'error' => false,
                'message' => 'Franja horaria creada correctamente.',
                'data' => $franjaNueva->toArray(),
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al crear la franja horaria');

            return [
                'error' => true,
                'message' => 'Error en el servidor al crear la franja horaria.',
                'data' => [],
            ];
        }
    }

    /**
     * Crea varias franjas de una sola vez, partiendo [hora_inicio, hora_fin) en bloques
     * consecutivos de duracion_min minutos (descarta el sobrante final si no completa un
     * bloque) — reemplaza el loop de POSTs individuales que hacía el frontend para "varios
     * horarios por rango". Valida el rango completo contra lo ya existente ese día antes de
     * crear nada, para no dejar el día a medio poblar si un bloque intermedio choca.
     *
     * El array recibe:
     * - id_esquema, id_dia_semana, hora_inicio, hora_fin (rango), duracion_min
     * - asignable, color, etiqueta (opcionales, iguales para todos los bloques creados)
     */
    public function añadirFranjasHorariasEnLote(array $data): array
    {
        try {
            $esquema = EsquemaHorario::find($data['id_esquema']);

            if (! $esquema) {
                return [
                    'error' => true,
                    'message' => 'El esquema de horario no existe.',
                    'data' => [],
                ];
            }

            $duracionMin = (int) ($data['duracion_min'] ?? 0);

            if ($duracionMin <= 0) {
                return [
                    'error' => true,
                    'message' => 'La duración de cada bloque debe ser mayor a 0.',
                    'data' => [],
                ];
            }

            $inicio = strtotime($data['hora_inicio']);
            $fin = strtotime($data['hora_fin']);

            if ($fin <= $inicio) {
                return [
                    'error' => true,
                    'message' => 'La hora de fin debe ser mayor que la hora de inicio.',
                    'data' => [],
                ];
            }

            $bloques = [];
            $cursor = $inicio;

            while ($cursor + $duracionMin * 60 <= $fin) {
                $bloques[] = [date('H:i:s', $cursor), date('H:i:s', $cursor + $duracionMin * 60)];
                $cursor += $duracionMin * 60;
            }

            if (empty($bloques)) {
                return [
                    'error' => true,
                    'message' => 'El rango no alcanza para ningún bloque de esa duración.',
                    'data' => [],
                ];
            }

            $hayCruce = $this->existeCruceHorario(
                FranjaHoraria::where('id_esquema', $data['id_esquema'])->where('id_dia_semana', $data['id_dia_semana']),
                $bloques[0][0],
                end($bloques)[1]
            );

            if ($hayCruce) {
                return [
                    'error' => true,
                    'message' => 'El rango se cruza con una franja ya existente ese día.',
                    'data' => [],
                ];
            }

            $ordenBase = (int) (FranjaHoraria::where('id_esquema', $data['id_esquema'])
                ->where('id_dia_semana', $data['id_dia_semana'])
                ->max('orden') ?? 0);

            $creadas = [];

            DB::transaction(function () use (&$creadas, $bloques, $data, $esquema, $ordenBase) {
                $orden = $ordenBase;

                foreach ($bloques as [$horaInicio, $horaFin]) {
                    $orden++;

                    $creadas[] = FranjaHoraria::create([
                        'id_anio_escolar' => $esquema->id_anio_escolar,
                        'id_esquema' => $data['id_esquema'],
                        'id_dia_semana' => $data['id_dia_semana'],
                        'hora_inicio' => $horaInicio,
                        'hora_fin' => $horaFin,
                        'orden' => $orden,
                        'asignable' => $data['asignable'] ?? true,
                        'color' => $data['color'] ?? null,
                        'etiqueta' => $data['etiqueta'] ?? null,
                    ])->toArray();
                }
            });

            return [
                'error' => false,
                'message' => count($creadas).' franja(s) horaria(s) creada(s).',
                'data' => $creadas,
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al crear las franjas horarias en lote');

            return [
                'error' => true,
                'message' => 'Error en el servidor al crear las franjas horarias.',
                'data' => [],
            ];
        }
    }

    /**
     * Copia todas las franjas de un día a otro(s) día(s) del mismo esquema, en una sola
     * transacción. Nunca reemplaza: un día destino con franjas ya existentes se omite (no se
     * borra nada) — hay que eliminarlas primero desde el propio módulo. Las no-asignables
     * copiadas quedan como dependientes del mismo pivote que la original (o de la original
     * misma si esta es el pivote) — "Quitar de los otros días" y el agrupado de "Horarios no
     * asignables" ya las reconocen como parte del grupo, sin volver a marcar "aplicar a
     * todos los días" a mano.
     */
    public function copiarFranjasDeDia(int $idEsquema, int $idDiaOrigen, array $idsDiasDestino): array
    {
        try {
            $origen = FranjaHoraria::where('id_esquema', $idEsquema)
                ->where('id_dia_semana', $idDiaOrigen)
                ->orderBy('orden')
                ->get();

            if ($origen->isEmpty()) {
                return [
                    'error' => true,
                    'message' => 'El día de origen no tiene franjas para copiar.',
                    'data' => [],
                ];
            }

            $ocupados = FranjaHoraria::where('id_esquema', $idEsquema)
                ->whereIn('id_dia_semana', $idsDiasDestino)
                ->distinct()
                ->pluck('id_dia_semana');

            $destinosValidos = collect($idsDiasDestino)->diff($ocupados)->values();

            if ($destinosValidos->isEmpty()) {
                return [
                    'error' => true,
                    'message' => 'Los días seleccionados ya tienen horarios; elimínalos primero.',
                    'data' => [],
                ];
            }

            DB::transaction(function () use ($origen, $destinosValidos, $idEsquema) {
                foreach ($destinosValidos as $idDestino) {
                    $orden = 1;

                    foreach ($origen as $f) {
                        // La copia de una franja no asignable queda como dependiente del
                        // mismo pivote que la original (o de la original misma si esta es el
                        // pivote): así "Quitar de los otros días" y el agrupado de "Horarios
                        // no asignables" ya la reconocen como parte del grupo, sin que el
                        // usuario tenga que volver a marcar "aplicar a todos los días" a mano.
                        $idPivote = $f->asignable ? null : ($f->id_franja_pivote ?? $f->id);

                        FranjaHoraria::create([
                            'id_anio_escolar' => $f->id_anio_escolar,
                            'id_esquema' => $idEsquema,
                            'id_dia_semana' => $idDestino,
                            'hora_inicio' => $f->hora_inicio,
                            'hora_fin' => $f->hora_fin,
                            'orden' => $orden++,
                            'asignable' => $f->asignable,
                            'color' => $f->color,
                            'etiqueta' => $f->etiqueta,
                            'id_franja_pivote' => $idPivote,
                        ]);
                    }
                }
            });

            $omitidos = $ocupados->intersect($idsDiasDestino)->values();

            $mensaje = "Horarios copiados a {$destinosValidos->count()} día(s).";

            if ($omitidos->isNotEmpty()) {
                $mensaje .= " Se omitieron {$omitidos->count()} día(s) que ya tenían horarios.";
            }

            return [
                'error' => false,
                'message' => $mensaje,
                'data' => [],
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al copiar las franjas horarias');

            return [
                'error' => true,
                'message' => 'Error en el servidor al copiar los horarios.',
                'data' => [],
            ];
        }
    }

    /**
     * Método para actualizar las franjas horarias.
     *
     * Permite actualizar:
     * - Esquema de horario.
     */
    public function actualizarFranjaHoraria(
        array $ids,
        ?int $id_esquema
    ): array {
        try {

            if (empty($ids)) {
                return [
                    'error' => true,
                    'message' => 'Debe enviar al menos una franja horaria.',
                    'data' => [],
                ];
            }

            if ($id_esquema === null) {
                return [
                    'error' => true,
                    'message' => 'Debe enviar al menos un campo para actualizar.',
                    'data' => [],
                ];
            }

            $dataActualizar = [
                'id_esquema' => $id_esquema,
            ];

            $actualizados = FranjaHoraria::whereIn('id', $ids)
                ->update($dataActualizar);

            if ($actualizados === 0) {
                return [
                    'error' => true,
                    'message' => 'No se encontró ninguna franja horaria para actualizar.',
                    'data' => [],
                ];
            }

            return [
                'error' => false,
                'message' => "Se actualizaron {$actualizados} franja(s) horaria(s).",
                'data' => [],
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al actualizar la franja horaria');

            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar la franja horaria.',
                'data' => [],
            ];
        }
    }

    /**
     * Actualiza el orden de las franjas horarias.
     * El array de $franjas debe ser -> [['id' => ?, 'orden' => ?], ['id' => ?, 'orden' => ?]]
     */
    public function actualizarOrdenFranjasHorarias(array $franjas): array
    {
        try {

            if (empty($franjas)) {
                return [
                    'error' => true,
                    'message' => 'No se recibieron franjas para actualizar.',
                    'data' => [],
                ];
            }

            foreach ($franjas as $franja) {
                if (! isset($franja['id']) || ! isset($franja['orden'])) {
                    return [
                        'error' => true,
                        'message' => 'Cada franja debe contener id y orden.',
                        'data' => [],
                    ];
                }
            }

            DB::beginTransaction();

            // Dos pasadas: primero a valores temporales negativos (únicos por id) para
            // no chocar con el uq_franja_horaria (id_anio_escolar, id_dia_semana, orden)
            // mientras otras filas del mismo grupo aún tienen su orden viejo.
            foreach ($franjas as $franja) {
                FranjaHoraria::where('id', $franja['id'])
                    ->update(['orden' => -$franja['id']]);
            }

            foreach ($franjas as $franja) {
                FranjaHoraria::where('id', $franja['id'])
                    ->update(['orden' => $franja['orden']]);
            }

            DB::commit();

            return [
                'error' => false,
                'message' => 'Orden de las franjas actualizado correctamente.',
                'data' => [],
            ];
        } catch (Exception $e) {

            DB::rollBack();

            $this->sendError($e, 'Error al actualizar el orden de las franjas horarias');

            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar el orden.',
                'data' => [],
            ];
        }
    }

    /**
     * Mueve una franja a otro día del mismo esquema (arrastrar entre columnas de día en el
     * frontend), conservando su hora_inicio/hora_fin. Se agrega al final del día destino
     * (max(orden)+1) — la posición exacta dentro de ese día se ajusta después con
     * actualizarOrdenFranjasHorarias(), igual que al crear una franja nueva.
     */
    public function moverFranjaADia(int $id, int $idDiaDestino): array
    {
        try {
            $franja = FranjaHoraria::find($id);

            if (! $franja) {
                return [
                    'error' => true,
                    'message' => 'La franja horaria no existe.',
                    'data' => [],
                ];
            }

            if ($franja->id_dia_semana === $idDiaDestino) {
                return [
                    'error' => false,
                    'message' => 'La franja ya está en ese día.',
                    'data' => $franja->toArray(),
                ];
            }

            // Igual que al marcar una franja como no asignable: moverla a otro día dejaría
            // huérfana la clase ya asignada en el día viejo — hay que eliminarla o
            // reprogramarla desde Horario de clase antes de poder arrastrarla.
            if ($franja->horarioClase()->exists()) {
                return [
                    'error' => true,
                    'message' => 'Esta franja ya tiene una clase asignada; elimínala o reprográmala antes de moverla a otro día.',
                    'data' => [],
                ];
            }

            // Las clases retiradas conservan su asistencia: moverla le cambiaría el día.
            if ($franja->horarioClase()->withTrashed()->exists()) {
                return [
                    'error' => true,
                    'message' => 'Esta franja tiene asistencia registrada y no se puede mover a otro día.',
                    'data' => [],
                ];
            }

            $scopeDestino = fn () => FranjaHoraria::where('id_dia_semana', $idDiaDestino)
                ->when(
                    $franja->id_esquema !== null,
                    fn ($q) => $q->where('id_esquema', $franja->id_esquema),
                    fn ($q) => $q->where('id_anio_escolar', $franja->id_anio_escolar)
                );

            $hayCruce = $this->existeCruceHorario($scopeDestino(), $franja->hora_inicio, $franja->hora_fin);

            if ($hayCruce) {
                return [
                    'error' => true,
                    'message' => 'Ese horario ya se cruza con una franja existente en el día de destino.',
                    'data' => [],
                ];
            }

            $ordenNueva = (int) ($scopeDestino()->max('orden') ?? 0) + 1;

            $franja->update(['id_dia_semana' => $idDiaDestino, 'orden' => $ordenNueva]);

            return [
                'error' => false,
                'message' => 'Franja movida correctamente.',
                'data' => $franja->fresh(),
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al mover la franja horaria');

            return [
                'error' => true,
                'message' => 'Error en el servidor al mover la franja horaria.',
                'data' => [],
            ];
        }
    }

    public function eliminarFranjaHoraria(array $ids): array
    {
        try {

            if (empty($ids)) {
                return [
                    'error' => true,
                    'message' => 'Debe enviar al menos una franja para eliminar.',
                    'data' => [],
                ];
            }

            $bloques = HorarioClase::withTrashed()->whereIn('id_franja_horaria', $ids);

            if ((clone $bloques)->whereNull('deleted_at')->exists()) {
                return [
                    'error' => true,
                    'message' => 'Hay clases ubicadas en esta franja. Quítalas primero en Horario (si su carga académica está desactivada, actívala antes).',
                    'data' => [],
                ];
            }

            if ($bloques->exists()) {
                return [
                    'error' => true,
                    'message' => 'Esta franja tiene asistencia registrada y no se puede eliminar.',
                    'data' => [],
                ];
            }

            $eliminadas = FranjaHoraria::whereIn('id', $ids)->delete();

            if ($eliminadas === 0) {
                return [
                    'error' => true,
                    'message' => 'No se encontraron franjas para eliminar.',
                    'data' => [],
                ];
            }

            return [
                'error' => false,
                'message' => "Se eliminaron {$eliminadas} franja(s) horaria(s).",
                'data' => [],
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al eliminar las franjas horarias');

            return [
                'error' => true,
                'message' => 'Error en el servidor al eliminar las franjas horarias.',
                'data' => [],
            ];
        }
    }

    /**
     * Actualiza la hora de inicio y/o fin de una franja horaria, y/o si es asignable, y/o
     * su color/etiqueta de identificación — estos dos últimos son atributos genéricos,
     * independientes de `asignable` (ver migración
     * add_asignable_color_to_academico_franja_horaria_table): cualquier franja puede
     * tener etiqueta/color, sea o no asignable.
     *
     * @param  string|null  $hora_inicio  Formato H:i:s
     * @param  string|null  $hora_fin  Formato H:i:s
     * @param  bool|null  $aplicarTodosDias  Si es true, replica asignable/color/etiqueta (no
     *                                       la hora) en toda franja de OTRO día del mismo esquema cuyo hora_inicio/hora_fin
     *                                       coincida exactamente con el de esta franja (ej. marcar el receso de las 10:00-10:15
     *                                       una sola vez y aplicarlo a todos los días que tengan esa misma franja).
     */
    public function actualizarHorarioFranja(
        int $id,
        ?string $hora_inicio,
        ?string $hora_fin,
        ?bool $asignable = null,
        ?string $color = null,
        ?string $etiqueta = null,
        ?bool $aplicarTodosDias = null
    ): array {
        try {

            if ($hora_inicio === null && $hora_fin === null && $asignable === null && $color === null && $etiqueta === null) {
                return [
                    'error' => true,
                    'message' => 'Debe indicar al menos un campo para actualizar.',
                    'data' => [],
                ];
            }

            $franja = FranjaHoraria::find($id);

            if (! $franja) {
                return [
                    'error' => true,
                    'message' => 'La franja horaria no existe.',
                    'data' => [],
                ];
            }

            // Deshabilitar manualmente una franja "no asignable" (receso, almuerzo, etc.)
            // se desmarca (vuelve a un bloque normal reservable) en vez de eliminarse — ver
            // desmarcarFranjaNoAsignable(). $color/$etiqueta del mismo request sí se
            // aplican (p. ej. cambiar la etiqueta en el mismo guardado en que se destilda
            // "no asignable"), no se pierden por tomar esta rama.
            if ($franja->asignable === false && $asignable === true) {
                $resultado = $this->desmarcarFranjaNoAsignable($franja, $color, $etiqueta);

                // Con "aplicar a todos los días" también se revierten las franjas
                // dependientes de esta (id_franja_pivote = $franja->id) — si no, quedaban
                // marcadas "no asignable" para siempre en los demás días aunque el admin
                // haya marcado la casilla, porque esta rama retornaba antes de llegar al
                // bloque de replicación de más abajo (ese solo corre para el resto de
                // cambios, no para "desmarcar"). Bug real: un docente no podía reservar un
                // horario que el admin ya había "hecho asignable" porque el resto de los
                // días de esa misma franja seguían bloqueados.
                if (! $resultado['error'] && $aplicarTodosDias === true) {
                    $this->quitarNoAsignableDeOtrosDias($franja->id);
                }

                return $resultado;
            }

            $nuevaHoraInicio = $hora_inicio ?? $franja->hora_inicio;
            $nuevaHoraFin = $hora_fin ?? $franja->hora_fin;

            // Validar rango horario
            if (strtotime($nuevaHoraFin) <= strtotime($nuevaHoraInicio)) {
                return [
                    'error' => true,
                    'message' => 'La hora de fin debe ser mayor que la hora de inicio.',
                    'data' => [],
                ];
            }

            // Validar solapamiento con otras franjas del mismo esquema — no basta con
            // id_anio_escolar: dos esquemas distintos (ej. Primaria y Bachillerato) pueden
            // compartir año escolar y sus horarios se solapan en el reloj sin ser la misma
            // grilla, lo que disparaba "cruce" falsos entre franjas de esquemas distintos.
            // Franjas legacy sin id_esquema (creadas antes de esa columna) siguen
            // comparándose por id_anio_escolar, como antes.
            $hayCruce = $this->existeCruceHorario(
                FranjaHoraria::where('id_dia_semana', $franja->id_dia_semana)
                    ->where('id', '<>', $franja->id)
                    ->when(
                        $franja->id_esquema !== null,
                        fn ($q) => $q->where('id_esquema', $franja->id_esquema),
                        fn ($q) => $q->where('id_anio_escolar', $franja->id_anio_escolar)
                    ),
                $nuevaHoraInicio,
                $nuevaHoraFin
            );

            if ($hayCruce) {
                return [
                    'error' => true,
                    'message' => 'El horario se cruza con otra franja horaria.',
                    'data' => [],
                ];
            }

            // No se puede marcar como no asignable una franja que ya tiene una clase (o
            // receso/almuerzo previamente asignado vía HorarioClase) — eso dejaría esa
            // asignación "huérfana": visible en el horario de un docente/curso pero
            // imposible de reasignar o gestionar desde franjas horarias.
            if ($asignable === false && $franja->horarioClase()->exists()) {
                return [
                    'error' => true,
                    'message' => 'Esta franja ya tiene una clase asignada; elimínala o reprográmala antes de marcarla como no asignable.',
                    'data' => [],
                ];
            }

            // Una franja que ya depende de un pivote (id_franja_pivote no nulo) no es un
            // pivote independiente — no puede usarse para "aplicar a todos los días" otra
            // vez, porque eso la convertiría en el origen de una nueva marcación mientras
            // sigue heredando la del pivote original. Hay que eliminarla (nullOnDelete
            // libera a cualquier dependiente que tuviera) y agregar la franja deseada aparte.
            if ($aplicarTodosDias === true && $franja->id_franja_pivote !== null) {
                return [
                    'error' => true,
                    'message' => 'Esta franja depende de otro horario pivote; no se puede usar como pivote para aplicar a todos los días. Elimínala y agrega la franja deseada por separado.',
                    'data' => [],
                ];
            }

            $dataActualizar = [
                'hora_inicio' => $nuevaHoraInicio,
                'hora_fin' => $nuevaHoraFin,
            ];

            if ($asignable !== null) {
                $dataActualizar['asignable'] = $asignable;
            }
            if ($color !== null) {
                $dataActualizar['color'] = $color;
            }
            if ($etiqueta !== null) {
                $dataActualizar['etiqueta'] = $etiqueta;
            }

            $franja->update($dataActualizar);

            $replicadas = 0;
            $omitidasPorClase = 0;
            $omitidasPorPivote = 0;

            if ($aplicarTodosDias === true) {
                $camposReplicar = array_diff_key($dataActualizar, ['hora_inicio' => null, 'hora_fin' => null]);

                if (! empty($camposReplicar)) {
                    $marcandoNoAsignable = ($camposReplicar['asignable'] ?? null) === false;

                    // Marcar como no asignable vía "aplicar a todos los días" deja a $franja
                    // como el pivote del que dependen las demás — así una franja que ya
                    // depende de OTRO pivote no se puede pisar silenciosamente (ver el guard
                    // más arriba para cuando la propia $franja es la dependiente).
                    if ($marcandoNoAsignable) {
                        $camposReplicar['id_franja_pivote'] = $franja->id;
                    }

                    $candidatas = FranjaHoraria::where('hora_inicio', $nuevaHoraInicio)
                        ->where('hora_fin', $nuevaHoraFin)
                        ->where('id', '<>', $franja->id)
                        ->when(
                            $franja->id_esquema !== null,
                            fn ($q) => $q->where('id_esquema', $franja->id_esquema),
                            fn ($q) => $q->where('id_anio_escolar', $franja->id_anio_escolar)
                        )
                        ->get();

                    // Igual que con la franja principal: no se replica "no asignable" sobre
                    // una franja que ya tiene clase, ni sobre una que ya depende de OTRO
                    // pivote (no de este mismo, eso sí se re-aplica sin problema) — ambas se
                    // omiten y se reportan, en vez de dejar una huérfana o pisar la
                    // dependencia de otro pivote sin avisar.
                    $conClaseAsignada = $marcandoNoAsignable
                        ? $candidatas->filter(fn (FranjaHoraria $f) => $f->horarioClase()->exists())
                        : collect();
                    $conOtroPivote = $marcandoNoAsignable
                        ? $candidatas->filter(fn (FranjaHoraria $f) => $f->id_franja_pivote !== null && $f->id_franja_pivote !== $franja->id)
                        : collect();
                    $omitidasPorClase = $conClaseAsignada->count();
                    $omitidasPorPivote = $conOtroPivote->count();
                    $idsOmitidas = $conClaseAsignada->pluck('id')->merge($conOtroPivote->pluck('id'));

                    $idsAReplicar = $candidatas->pluck('id')->diff($idsOmitidas);

                    if ($idsAReplicar->isNotEmpty()) {
                        FranjaHoraria::whereIn('id', $idsAReplicar)->update($camposReplicar);
                        // No se usa el valor de retorno de update(): MySQL cuenta "filas
                        // afectadas" como filas cuyo valor realmente cambió, no filas que
                        // coincidieron con el WHERE — si un día ya tenía exactamente estos
                        // mismos asignable/color/etiqueta (ej. se está reaplicando "Receso"
                        // tras revertir uno de los días a mano), esa fila no se contaba,
                        // aunque sí quedó actualizada. $idsAReplicar ya es el conteo real de
                        // filas que la operación tocó.
                        $replicadas = $idsAReplicar->count();
                    }

                    // Un día puede quedar sin ninguna franja con esta hora si esa franja se
                    // eliminó de verdad (botón "Eliminar", no el toggle "No asignable" — ese
                    // ahora solo desmarca, ver desmarcarFranjaNoAsignable) y por eso nunca
                    // aparecería en $candidatas. Sin este paso, "aplicar a todos los días" no
                    // podría recuperar un día así. Se crea una franja nueva para cada día que
                    // ya tiene grilla en este esquema (mismo criterio que "no toca otros
                    // días": si el esquema no opera ese día, tampoco se inventa una franja
                    // ahí) pero le falta esta hora puntual.
                    if ($marcandoNoAsignable) {
                        $diasDelEsquema = FranjaHoraria::where('id', '<>', $franja->id)
                            ->when(
                                $franja->id_esquema !== null,
                                fn ($q) => $q->where('id_esquema', $franja->id_esquema),
                                fn ($q) => $q->where('id_anio_escolar', $franja->id_anio_escolar)
                            )
                            ->distinct()
                            ->pluck('id_dia_semana');

                        $diasFaltantes = $diasDelEsquema
                            ->diff($candidatas->pluck('id_dia_semana'))
                            ->diff([$franja->id_dia_semana]);

                        foreach ($diasFaltantes as $dia) {
                            $franjasDelDia = FranjaHoraria::where('id_dia_semana', $dia)
                                ->when(
                                    $franja->id_esquema !== null,
                                    fn ($q) => $q->where('id_esquema', $franja->id_esquema),
                                    fn ($q) => $q->where('id_anio_escolar', $franja->id_anio_escolar)
                                )
                                ->orderBy('orden')
                                ->get();

                            $hayCruceDia = $this->existeCruceHorario(
                                FranjaHoraria::whereIn('id', $franjasDelDia->pluck('id')),
                                $nuevaHoraInicio,
                                $nuevaHoraFin
                            );

                            if ($hayCruceDia) {
                                continue;
                            }

                            // orden refleja el orden CRONOLÓGICO del día, no "lo último que
                            // se agregó" — insertar siempre al final (max+1) descolocaba una
                            // franja recreada a mitad del día (ej. un receso al mediodía)
                            // hasta después de las franjas de la tarde. La nueva posición es
                            // el orden de la última franja anterior a esta hora, +1 (no un
                            // conteo de cuántas franjas hay antes: eso rompe si el orden del
                            // día tiene huecos). Se recorren +1 las que quedan después, para
                            // abrirle campo sin chocar con uq_franja_horaria_esquema
                            // (id_esquema/id_dia_semana/orden).
                            $ordenAnterior = (int) ($franjasDelDia->filter(fn (FranjaHoraria $f) => $f->hora_inicio < $nuevaHoraInicio)->max('orden') ?? 0);
                            $ordenNueva = $ordenAnterior + 1;
                            $aCorrer = $franjasDelDia->filter(fn (FranjaHoraria $f) => $f->orden >= $ordenNueva);

                            if ($aCorrer->isNotEmpty()) {
                                // Dos pasadas a valores temporales negativos, mismo motivo
                                // que actualizarOrdenFranjasHorarias(): no se puede pisar el
                                // índice único mientras otras filas del grupo aún tienen su
                                // orden viejo.
                                foreach ($aCorrer as $f) {
                                    FranjaHoraria::where('id', $f->id)->update(['orden' => -$f->id]);
                                }
                                foreach ($aCorrer as $f) {
                                    FranjaHoraria::where('id', $f->id)->update(['orden' => $f->orden + 1]);
                                }
                            }

                            $ordenSiguiente = $ordenNueva;

                            FranjaHoraria::create([
                                'id_anio_escolar' => $franja->id_anio_escolar,
                                'id_esquema' => $franja->id_esquema,
                                'id_dia_semana' => $dia,
                                'hora_inicio' => $nuevaHoraInicio,
                                'hora_fin' => $nuevaHoraFin,
                                'orden' => $ordenSiguiente,
                                'asignable' => false,
                                'color' => $camposReplicar['color'] ?? $franja->color,
                                'etiqueta' => $camposReplicar['etiqueta'] ?? $franja->etiqueta,
                                'id_franja_pivote' => $franja->id,
                            ]);

                            $replicadas++;
                        }
                    }
                }
            }

            $mensaje = 'Horario de la franja actualizado correctamente.';
            if ($replicadas > 0) {
                $mensaje .= " Se aplicó también a {$replicadas} franja(s) de otros días con esa misma hora.";
            }
            if ($omitidasPorClase > 0) {
                $mensaje .= " Se omitió en {$omitidasPorClase} franja(s) que ya tienen una clase asignada.";
            }
            if ($omitidasPorPivote > 0) {
                $mensaje .= " Se omitió en {$omitidasPorPivote} franja(s) que ya dependen de otro horario pivote.";
            }

            return [
                'error' => false,
                'message' => $mensaje,
                'data' => $franja->fresh(),
            ];
        } catch (Exception $e) {
            $this->sendError($e, 'Error al actualizar el horario de la franja');

            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar el horario.',
                'data' => [],
            ];
        }
    }

    /**
     * Desmarca una franja "no asignable": vuelve asignable=true y limpia id_franja_pivote
     * (deja de pertenecer al grupo de réplica de "aplicar a todos los días"), pero
     * conserva la franja (hora_inicio/hora_fin intactos) como un bloque normal — no la
     * elimina. color/etiqueta se conservan tal cual: son atributos genéricos de la franja,
     * no exclusivos de "no asignable" (ver migración add_asignable_color_to_academico_franja_horaria_table),
     * así que un bloque que vuelve a ser asignable puede seguir mostrando su etiqueta/color
     * si el usuario los quiere mantener. No se puede desmarcar si ya tiene una clase
     * asignada (no debería pasar en una franja no asignable, pero puede ocurrir con datos
     * de antes de esa validación).
     */
    private function desmarcarFranjaNoAsignable(FranjaHoraria $franja, ?string $color = null, ?string $etiqueta = null): array
    {
        if ($franja->horarioClase()->exists()) {
            return [
                'error' => true,
                'message' => 'Esta franja ya tiene una clase asignada; elimínala o reprográmala antes de deshabilitar el receso/almuerzo.',
                'data' => [],
            ];
        }

        $dataActualizar = ['asignable' => true, 'id_franja_pivote' => null];
        if ($color !== null) {
            $dataActualizar['color'] = $color;
        }
        if ($etiqueta !== null) {
            $dataActualizar['etiqueta'] = $etiqueta;
        }

        $franja->update($dataActualizar);

        return [
            'error' => false,
            'message' => 'Franja desmarcada como no asignable.',
            'data' => $franja->fresh(),
        ];
    }

    /**
     * Inverso de aplicarTodosDias en actualizarHorarioFranja(): desmarca (no elimina — ver
     * desmarcarFranjaNoAsignable) todas las franjas que dependen de $id como pivote
     * (id_franja_pivote = $id) — la franja $id (la principal) no se toca, queda tal como está.
     */
    public function quitarNoAsignableDeOtrosDias(int $id): array
    {
        try {
            $franja = FranjaHoraria::find($id);

            if (! $franja) {
                return [
                    'error' => true,
                    'message' => 'La franja horaria no existe.',
                    'data' => [],
                ];
            }

            $candidatas = $franja->dependientes()->get();

            $conClaseAsignada = $candidatas->filter(fn (FranjaHoraria $f) => $f->horarioClase()->exists());
            $omitidasPorClase = $conClaseAsignada->count();
            $idsConClase = $conClaseAsignada->pluck('id');

            $idsARevertir = $candidatas->pluck('id')->diff($idsConClase);
            $revertidas = $idsARevertir->count();

            if ($idsARevertir->isNotEmpty()) {
                // color/etiqueta se conservan — ver desmarcarFranjaNoAsignable(), mismo
                // criterio: son atributos genéricos de la franja, no exclusivos de "no
                // asignable".
                FranjaHoraria::whereIn('id', $idsARevertir)->update(['asignable' => true, 'id_franja_pivote' => null]);
            }

            $mensaje = $revertidas > 0
                ? "Se volvieron a marcar como asignables {$revertidas} franja(s) de otros días. \"{$franja->etiqueta}\" se mantuvo en esta franja."
                : 'No había otras franjas no asignables con esa misma hora para revertir.';

            if ($omitidasPorClase > 0) {
                $mensaje .= " Se omitió en {$omitidasPorClase} franja(s) que ya tienen una clase asignada.";
            }

            return [
                'error' => false,
                'message' => $mensaje,
                'data' => ['revertidas' => $revertidas],
            ];
        } catch (Exception $e) {

            $this->sendError($e, 'Error al actualizar el horario de la franja');

            return [
                'error' => true,
                'message' => 'Error en el servidor al actualizar el horario.',
                'data' => [],
            ];
        }
    }
}
