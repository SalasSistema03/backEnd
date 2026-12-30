<?php

namespace App\Services\proceso;

use App\Models\At_cl\Empresas_propiedades;
use App\Models\At_cl\Propiedad;
use App\Models\proceso\Estado_repactado;
use App\Models\proceso\Historial_estado_contrato;
use App\Models\proceso\Historial_estado_dpto;
use App\Models\proceso\Historial_estado_repactado;
use App\Models\proceso\Historial_estado_renovacion;
use App\Models\proceso\Historial_estado_rescicion;
use App\Models\proceso\Historial_estado_reserva;
use App\Models\proceso\Proceso_propiedad;
use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Servicio de carga, listado y actualización de rescisiones y vencimientos de
 * contrato.
 *
 * Reutiliza la carga de RepactadoService y la aplica a la tabla
 * historial_estado_rescicion. El listado lee solo servidores locales
 * (mysql10, mysql y mysql4); la carga es la única lectura de mysql2 y solo
 * hace SELECT para detectar los contratos terminados en el período por
 * rescisión anticipada o por vencimiento.
 */
class RescicionService extends RepactadoService
{
    /**
     * Carga las rescisiones y los vencimientos de contrato del período y la
     * empresa indicados.
     *
     * @param Request $request Período y empresa de la carga (mes, anio, empresa).
     * @return array Estructura con success, message, data, insertados, omitidos y existentes.
     * @throws \RuntimeException Cuando ningún folio tiene propiedad asociada a la empresa.
     */
    public function getRescisionesDelMes(Request $request)
    {
        return $this->cargarDelMes($request);
    }

    /**
     * Lista los historiales de cierre cargados (rescisiones y vencimientos de
     * contrato) con uno o más filtros opcionales.
     *
     * Consulta historial_estado_rescicion en mysql10 y enriquece cada fila con
     * el folio, el domicilio, la cochera, el propietario y el username del
     * verificador. Una fila por propiedad y período; se muestra la de mayor ID.
     * La situación de cada fila refleja el motivo guardado en el historial.
     *
     * @param Request $request Filtros opcionales de período, empresa, folio y domicilio.
     * @return array Listado de filas en formato camelCase.
     * @throws ValidationException Cuando no se informa ningún filtro.
     */
    public function getRescisionesFiltrado(Request $request)
    {
        $datos = $request->validate([
            'mes' => ['nullable', 'integer', 'between:1,12'],
            'anio' => ['nullable', 'integer', 'digits:4'],
            'empresa' => ['nullable', 'integer', 'in:1,2,3'],
            'folio' => ['nullable', 'integer', 'between:0,100000'],
            'domicilio' => ['nullable', 'string', 'max:255'],
        ]);

        $mes = isset($datos['mes']) ? (int) $datos['mes'] : null;
        $anio = isset($datos['anio']) ? (int) $datos['anio'] : null;
        $empresa = isset($datos['empresa']) ? (int) $datos['empresa'] : null;
        $folioBuscado = isset($datos['folio']) ? (int) $datos['folio'] : null;
        $domicilioBuscado = isset($datos['domicilio']) && trim($datos['domicilio']) !== ''
            ? trim($datos['domicilio'])
            : null;

        $hayFiltros = collect([$mes, $anio, $empresa, $folioBuscado, $domicilioBuscado])
            ->contains(fn($filtro) => $filtro !== null);

        if (!$hayFiltros) {
            throw ValidationException::withMessages([
                'filtros' => ['Ingresá al menos un filtro para buscar.'],
            ]);
        }

        $empresaPropiedadesQuery = Empresas_propiedades::query()->orderBy('id');

        if ($empresa !== null) {
            $empresaPropiedadesQuery->where('empresa_id', $empresa);
        }

        if ($folioBuscado !== null) {
            $empresaPropiedadesQuery->where('folio', $folioBuscado);
        }

        $empresaPropiedades = $empresaPropiedadesQuery
            ->get(['id', 'folio', 'propiedad_id', 'empresa_id']);
        $folios = $empresaPropiedades->unique('propiedad_id')->pluck('folio', 'propiedad_id');

        if ($folios->isEmpty()) {
            return [];
        }

        $historialesQuery = Historial_estado_rescicion::query()
            ->whereIn('propiedad_id', $folios->keys()->all());

        if ($anio !== null && $mes !== null) {
            $historialesQuery->where('periodo_cargado', sprintf('%04d-%02d', $anio, $mes));
        } elseif ($anio !== null) {
            $historialesQuery->where('periodo_cargado', 'like', sprintf('%04d-%%', $anio));
        } elseif ($mes !== null) {
            $historialesQuery->where('periodo_cargado', 'like', '%-' . sprintf('%02d', $mes));
        }

        $historiales = $historialesQuery->orderByDesc('id')->get();

        if ($historiales->isEmpty()) {
            return [];
        }

        $historiales = $historiales
            ->groupBy('propiedad_id')
            ->map(fn($versiones) => $versiones->first())
            ->values();

        $vtoContratos = $historiales->where('motivo', 'VTO. CONTRATO');
        $estadosRepactado = collect();

        if ($vtoContratos->isNotEmpty()) {
            $repactados = Historial_estado_repactado::query()
                ->leftJoin('estado_repactado', 'historial_estado_repactado.estado', '=', 'estado_repactado.id')
                ->whereIn('historial_estado_repactado.propiedad_id', $vtoContratos->pluck('propiedad_id')->unique()->all())
                ->whereIn('historial_estado_repactado.periodo_cargado', $vtoContratos->pluck('periodo_cargado')->filter()->unique()->all())
                ->orderByDesc('historial_estado_repactado.id')
                ->get([
                    'historial_estado_repactado.propiedad_id',
                    'historial_estado_repactado.periodo_cargado',
                    'estado_repactado.estado as estado_nombre',
                ]);

            $estadosRepactado = $repactados
                ->groupBy(fn($item) => $item->propiedad_id . '|' . $item->periodo_cargado)
                ->map(fn($grupo) => $grupo->first()?->estado_nombre);
        }

        // La propiedad, su calle y sus propietarios activos viven en sistema_atcl.
        $propiedades = Propiedad::with(['calle', 'propietarios'])
            ->whereIn('id', $historiales->pluck('propiedad_id'))
            ->get()
            ->keyBy('id');

        $idsVerificados = $historiales->pluck('verificado')->filter()->unique()->values();
        $usuariosVerificadores = $idsVerificados->isEmpty()
            ? collect()
            : Usuario::query()
                ->whereIn('id', $idsVerificados)
                ->get(['id', 'username'])
                ->keyBy('id');

        $filas = $historiales->map(function ($historial) use ($folios, $propiedades, $usuariosVerificadores, $estadosRepactado) {
            $propiedad = $propiedades->get($historial->propiedad_id);
            $folio = $folios->get($historial->propiedad_id);

            // Se toma el propietario activo; si no hay ninguno marcado como activo,
            // se recurre al primero registrado.
            $propietario = $propiedad
                ? ($propiedad->propietarios->firstWhere('pivot.baja', 'no') ?? $propiedad->propietarios->first())
                : null;

            $direccion = null;

            if ($propiedad) {
                $partes = array_filter(
                    [$propiedad->calle->name ?? null, $propiedad->numero_calle],
                    fn($parte) => $parte !== null && $parte !== ''
                );

                if ($propiedad->piso !== null && $propiedad->piso !== '') {
                    $partes[] = 'Piso ' . $propiedad->piso;
                }

                if ($propiedad->departamento !== null && $propiedad->departamento !== '') {
                    $partes[] = 'Depto ' . $propiedad->departamento;
                }

                $direccion = $partes !== [] ? implode(' ', $partes) : null;
            }

            $verificador = $historial->verificado !== null
                ? $usuariosVerificadores->get($historial->verificado)
                : null;

            $situacion = $historial->motivo;
            if ($historial->motivo === 'VTO. CONTRATO') {
                $claveRepactado = $historial->propiedad_id . '|' . $historial->periodo_cargado;
                $estadoRepactado = $estadosRepactado->get($claveRepactado);
                if ($estadoRepactado !== null && $estadoRepactado !== '') {
                    $situacion = $estadoRepactado;
                }
            }

            return [
                'id' => $historial->id,
                'propiedadId' => (int) $historial->propiedad_id,
                'folio' => $folio !== null ? (int) $folio : null,
                'vencimientoContrato' => $historial->vencimiento_contrato,
                'direccion' => $direccion,
                'cochera' => $propiedad?->cochera,
                'situacion' => $situacion,
                'propietario' => $propietario
                    ? trim($propietario->apellido . ' ' . $propietario->nombre)
                    : null,
                'fechaVerificacion' => $historial->fecha_verificacion,
                'verificadoId' => $historial->verificado !== null ? (int) $historial->verificado : null,
                'verificado' => $verificador?->username,
                'fechaCierre' => $historial->fecha_cierre,
                'observacion' => $historial->observacion,
            ];
        });

        if ($domicilioBuscado !== null) {
            $domicilioNormalizado = $this->normalizarDomicilio($domicilioBuscado);

            $filas = $filas
                ->filter(function ($fila) use ($domicilioNormalizado) {
                    if ($fila['direccion'] === null || $fila['direccion'] === '') {
                        return false;
                    }

                    return str_contains(
                        $this->normalizarDomicilio($fila['direccion']),
                        $domicilioNormalizado
                    );
                })
                ->values();
        }

        [$rescisiones, $resto] = $filas->partition(fn($fila) => $fila['situacion'] === 'RESCICION');

        return $rescisiones->concat($resto)->values()->all();
    }

    /**
     * Registra una nueva versión de los cuatro campos manuales de una rescisión.
     *
     * La edición crea una fila nueva en `historial_estado_rescicion` (tanto para
     * `RESCICION` como para `VTO. CONTRATO`) copiando los datos de origen de la
     * fila seleccionada, conserva la fila original sin modificarla, registra al
     * usuario autenticado en `quien_modifico` y guarda en `fecha_carga` la fecha
     * y hora del comentario. El listado muestra la versión de mayor ID.
     *
     * @param Request $request ID de la fila y campos editables.
     * @return array Estructura con success, message y data (fila nueva).
     * @throws ValidationException Cuando el usuario verificador no existe.
     * @throws \RuntimeException Cuando la fila solicitada no existe.
     */
    public function updateRescicion(Request $request)
    {
        $datos = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'fecha_verificacion' => ['nullable', 'date'],
            'verificado' => ['nullable', 'integer', 'min:1'],
            'fecha_cierre' => ['nullable', 'date'],
            'observacion' => ['nullable', 'string'],
        ]);

        if (!empty($datos['verificado']) && !Usuario::whereKey($datos['verificado'])->exists()) {
            throw ValidationException::withMessages([
                'verificado' => ['El usuario seleccionado no existe.'],
            ]);
        }

        $historial = DB::connection('mysql10')->transaction(function () use ($datos) {
            $original = Historial_estado_rescicion::query()
                ->lockForUpdate()
                ->find($datos['id']);

            if (!$original) {
                throw new \RuntimeException($this->mensajeNoExiste());
            }

            // La edición versiona el historial: se crea una fila nueva con los
            // datos de origen y los campos editados, sin tocar la original.
            $nuevaVersion = new Historial_estado_rescicion();
            $nuevaVersion->fill([
                'empresa_id' => $original->empresa_id,
                'propiedad_id' => $original->propiedad_id,
                'id_proceso_propiedad' => $original->id_proceso_propiedad,
                'periodo_cargado' => $original->periodo_cargado,
                'motivo' => $original->motivo,
                'vencimiento_contrato' => $original->vencimiento_contrato,
                'fecha_verificacion' => $datos['fecha_verificacion'] ?? null,
                'verificado' => $datos['verificado'] ?? null,
                'fecha_cierre' => $datos['fecha_cierre'] ?? null,
                'observacion' => $datos['observacion'] ?? null,
                'fecha_carga' => now(),
                'quien_modifico' => auth('api')->id() ?? $original->quien_modifico,
            ]);
            $nuevaVersion->save();

            return $nuevaVersion;
        });

        return [
            'success' => true,
            'message' => $this->mensajeActualizado(),
            'data' => $historial,
        ];
    }

    /**
     * Devuelve las observaciones del ciclo completo asociado a una fila de rescisión, repactado o renovación.
     *
     * Si la fila base está vinculada a un `proceso_propiedad` (mediante `id_proceso_propiedad`
     * o la clave foránea del proceso), devuelve únicamente las observaciones de ese ciclo en
     * reserva, contrato, inventario, repactado, rescisión y renovación. Si no tiene proceso
     * vinculado, mantiene el agrupamiento por `(propiedad_id, periodo_cargado)` excluyendo
     * filas ya vinculadas a otros procesos para evitar mezclar ciclos distintos en el mismo
     * período. Para `origen=renovacion` la base es el repactado y su ID es el del repactado.
     *
     * @param Request $request ID y origen de la fila seleccionada (`rescicion`, `repactado` o `renovacion`).
     * @return array Estructura con success y data (procesoPropiedadId, reservas, contratos, inventarios, rescisiones, repactados y renovaciones).
     * @throws ValidationException Cuando faltan datos o el origen no es válido.
     * @throws \RuntimeException Cuando la fila seleccionada no existe.
     */
    public function getObservacionesRescicion(Request $request): array
    {
        $datos = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'origen' => ['sometimes', 'string', 'in:rescicion,repactado,renovacion'],
        ]);

        $origen = $datos['origen'] ?? 'rescicion';
        // `renovacion` usa como base el repactado (su ID es el del repactado).
        $esBaseRepactado = in_array($origen, ['repactado', 'renovacion'], true);
        $base = $esBaseRepactado
            ? Historial_estado_repactado::query()->find($datos['id'])
            : Historial_estado_rescicion::query()->find($datos['id']);

        if (!$base) {
            throw new \RuntimeException(
                $esBaseRepactado
                    ? 'El repactado seleccionado no existe.'
                    : $this->mensajeNoExiste()
            );
        }

        $columnaBase = $esBaseRepactado
            ? 'id_historial_estado_repactado'
            : 'id_historial_estado_rescicion';

        $procesoPropiedadId = $base->id_proceso_propiedad
            ?: Proceso_propiedad::where($columnaBase, $base->id)->value('id');

        if ($procesoPropiedadId) {
            $procesoPropiedadId = (int) $procesoPropiedadId;
            $cierre = $this->obtenerObservacionesPorProceso($procesoPropiedadId);

            // Respaldo defensivo cuando el proceso apunta a la fila base pero esta
            // aún no tiene persistida la referencia inversa `id_proceso_propiedad`.
            if ($base->id_proceso_propiedad === null) {
                $claveOrigen = $esBaseRepactado ? 'repactados' : 'rescisiones';
                $idsExistentes = collect($cierre[$claveOrigen])->pluck('id')->all();

                if (!in_array((int) $base->id, $idsExistentes, true)) {
                    $extras = $this->formatearObservacionesRepactadoRescicion(
                        $origen === 'rescicion' ? collect([$base]) : collect(),
                        $esBaseRepactado ? collect([$base]) : collect()
                    );
                    $cierre[$claveOrigen] = collect($cierre[$claveOrigen])
                        ->concat($extras[$claveOrigen])
                        ->sortByDesc('id')
                        ->values()
                        ->all();
                }
            }

            $reservas = Historial_estado_reserva::with('estado')
                ->where('id_proceso_propiedad', $procesoPropiedadId)
                ->orderByDesc('id')
                ->get();

            $contratos = Historial_estado_contrato::with('estado')
                ->where('id_proceso_propiedad', $procesoPropiedadId)
                ->orderByDesc('id')
                ->get();

            $inventarios = Historial_estado_dpto::with('estado')
                ->where('id_proceso_propiedad', $procesoPropiedadId)
                ->orderByDesc('id')
                ->get();

            $idsUsuariosProceso = $reservas->pluck('quien_cargo')
                ->merge($contratos->pluck('quien_cargo'))
                ->merge($inventarios->pluck('quien_cargo'))
                ->filter()
                ->unique()
                ->values();

            $usuariosProceso = $idsUsuariosProceso->isEmpty()
                ? collect()
                : Usuario::query()
                    ->whereIn('id', $idsUsuariosProceso)
                    ->get(['id', 'username'])
                    ->keyBy('id');

            return [
                'success' => true,
                'data' => [
                    'procesoPropiedadId' => $procesoPropiedadId,
                    'reservas' => $this->formatearObservacionesEtapa($reservas, $usuariosProceso),
                    'contratos' => $this->formatearObservacionesEtapa($contratos, $usuariosProceso),
                    'inventarios' => $this->formatearObservacionesEtapa($inventarios, $usuariosProceso),
                    'rescisiones' => $cierre['rescisiones'],
                    'repactados' => $cierre['repactados'],
                    'renovaciones' => $cierre['renovaciones'] ?? [],
                ],
            ];
        }

        $propiedadId = $base->propiedad_id;
        $periodo = $base->periodo_cargado;

        // Excluye también las filas heredadas cuyo proceso las referencia por su
        // clave foránea aunque todavía no tengan la referencia inversa persistida.
        $rescisiones = Historial_estado_rescicion::query()
            ->where('propiedad_id', $propiedadId)
            ->where('periodo_cargado', $periodo)
            ->whereNull('id_proceso_propiedad')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('proceso_propiedad')
                    ->whereColumn('proceso_propiedad.id_historial_estado_rescicion', 'historial_estado_rescicion.id');
            })
            ->orderByDesc('id')
            ->get();

        // Misma exclusión del lado repactado para no mezclar ciclos ya vinculados.
        $repactados = Historial_estado_repactado::query()
            ->where('propiedad_id', $propiedadId)
            ->where('periodo_cargado', $periodo)
            ->whereNull('id_proceso_propiedad')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('proceso_propiedad')
                    ->whereColumn('proceso_propiedad.id_historial_estado_repactado', 'historial_estado_repactado.id');
            })
            ->orderByDesc('id')
            ->get();

        // Las renovaciones del fallback se limitan a las vinculadas a los
        // repactados libres del mismo período y sin proceso asignado.
        $idsRepactadosLibres = $repactados->pluck('id')->all();
        $renovaciones = empty($idsRepactadosLibres)
            ? collect()
            : Historial_estado_renovacion::query()
                ->where('propiedad_id', $propiedadId)
                ->whereNull('id_proceso_propiedad')
                ->whereIn('id_historial_estado_repactado', $idsRepactadosLibres)
                ->orderByDesc('id')
                ->get();

        $cierre = $this->formatearObservacionesRepactadoRescicion($rescisiones, $repactados, $renovaciones);

        return [
            'success' => true,
            'data' => [
                'procesoPropiedadId' => null,
                'reservas' => [],
                'contratos' => [],
                'inventarios' => [],
                'rescisiones' => $cierre['rescisiones'],
                'repactados' => $cierre['repactados'],
                'renovaciones' => $cierre['renovaciones'],
            ],
        ];
    }

    /**
     * Obtiene las observaciones de rescisión, repactado y renovación pertenecientes
     * exclusivamente a un `proceso_propiedad`.
     *
     * @param int $idProceso Identificador del proceso de propiedad.
     * @return array Arreglo con claves `rescisiones`, `repactados` y `renovaciones`.
     */
    public function obtenerObservacionesPorProceso(int $idProceso): array
    {
        $rescisiones = Historial_estado_rescicion::query()
            ->where('id_proceso_propiedad', $idProceso)
            ->orderByDesc('id')
            ->get();

        $repactados = Historial_estado_repactado::query()
            ->where('id_proceso_propiedad', $idProceso)
            ->orderByDesc('id')
            ->get();

        $idsRepactados = $repactados->pluck('id')->all();
        $renovaciones = Historial_estado_renovacion::query()
            ->where(function ($query) use ($idProceso, $idsRepactados) {
                $query->where('id_proceso_propiedad', $idProceso);

                if (!empty($idsRepactados)) {
                    $query->orWhereIn('id_historial_estado_repactado', $idsRepactados);
                }
            })
            ->orderByDesc('id')
            ->get();

        return $this->formatearObservacionesRepactadoRescicion($rescisiones, $repactados, $renovaciones);
    }

    /**
     * Formatea colecciones de rescisión, repactado y renovación al contrato común
     * de observaciones, resolviendo los nombres de usuario y estados en consultas únicas.
     *
     * @param \Illuminate\Support\Collection $rescisiones Filas de `historial_estado_rescicion`.
     * @param \Illuminate\Support\Collection $repactados Filas de `historial_estado_repactado`.
     * @param \Illuminate\Support\Collection|null $renovaciones Filas de `historial_estado_renovacion`.
     * @return array Arreglo con claves `rescisiones`, `repactados` y `renovaciones`.
     */
    private function formatearObservacionesRepactadoRescicion($rescisiones, $repactados, $renovaciones = null): array
    {
        $renovaciones = $renovaciones ?? collect();

        $idsUsuarios = $rescisiones->pluck('quien_modifico')
            ->merge($repactados->pluck('quien_guardo'))
            ->merge($renovaciones->pluck('quien_guardo'))
            ->filter()
            ->unique()
            ->values();

        $usuarios = $idsUsuarios->isEmpty()
            ? collect()
            : Usuario::query()
                ->whereIn('id', $idsUsuarios)
                ->get(['id', 'username'])
                ->keyBy('id');

        $estados = $repactados->isEmpty()
            ? collect()
            : Estado_repactado::pluck('estado', 'id');

        return [
            'rescisiones' => $rescisiones->map(function ($fila) use ($usuarios) {
                return [
                    'id' => $fila->id,
                    'fechaCarga' => $fila->fecha_carga,
                    'estado' => $fila->motivo,
                    'observacion' => $fila->observacion,
                    'cargadoPor' => $usuarios->get($fila->quien_modifico)?->username,
                ];
            })->values()->all(),
            'repactados' => $repactados->map(function ($fila) use ($usuarios, $estados) {
                return [
                    'id' => $fila->id,
                    'fechaCarga' => $fila->fecha_carga,
                    'estado' => $estados[$fila->estado] ?? null,
                    'observacion' => $fila->observaciones_estado,
                    'cargadoPor' => $usuarios->get($fila->quien_guardo)?->username,
                ];
            })->values()->all(),
            'renovaciones' => $renovaciones->map(function ($fila) use ($usuarios) {
                return [
                    'id' => $fila->id,
                    'fechaCarga' => $fila->fecha_carga,
                    'estado' => $fila->estado_carpeta,
                    'observacion' => $fila->observaciones,
                    'cargadoPor' => $usuarios->get($fila->quien_guardo)?->username,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Formatea los historiales de reserva, contrato o inventario al contrato común
     * de observaciones del modal.
     *
     * @param \Illuminate\Support\Collection $filas Registros de historial con relación `estado` cargada.
     * @param \Illuminate\Support\Collection $usuarios Usuarios indexados por `id`.
     * @return array Listado de observaciones normalizadas.
     */
    private function formatearObservacionesEtapa($filas, $usuarios): array
    {
        return $filas->map(function ($fila) use ($usuarios) {
            return [
                'id' => $fila->id,
                'fechaCarga' => $fila->fecha_carga,
                'estado' => $fila->estado?->estado,
                'observacion' => $fila->observaciones,
                'cargadoPor' => $usuarios->get($fila->quien_cargo)?->username,
            ];
        })->values()->all();
    }

    /**
     * Normaliza un texto de domicilio para comparar sin mayúsculas ni acentos.
     *
     * @param string $texto Texto original.
     * @return string Texto en minúsculas, sin acentos y con espacios colapsados.
     */
    protected function normalizarDomicilio(string $texto): string
    {
        $sinAcentos = Str::ascii($texto);
        $enMinusculas = mb_strtolower($sinAcentos, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $enMinusculas));
    }

    /**
     * Usa el modelo de historial de rescisiones.
     *
     * @return class-string
     */
    protected function modeloHistorial(): string
    {
        return Historial_estado_rescicion::class;
    }

    /**
     * Modelo de historial complementario (repactado) para reutilizar el mismo ciclo.
     *
     * @return class-string
     */
    protected function modeloHistorialContraparte(): string
    {
        return Historial_estado_repactado::class;
    }

    /**
     * Nombre de la columna FK en `proceso_propiedad` para rescisiones.
     *
     * @return string
     */
    protected function columnaProcesoPropiedad(): string
    {
        return 'id_historial_estado_rescicion';
    }

    /**
     * Arma las columnas propias de un cierre al cargarlo en el historial.
     *
     * Deriva en PHP el motivo (`RESCICION` o `VTO. CONTRATO`) y guarda en
     * `vencimiento_contrato` la fecha efectiva de cierre: la rescisión cuando
     * es anticipada, o el vencimiento en caso contrario. La consulta no
     * devuelve esos valores calculados, por eso se resuelven aquí a partir de
     * `rescicion` y `finaliza`.
     *
     * @param object $resultado Fila del contrato consultado, con rescicion y finaliza.
     * @param int $empresa Empresa seleccionada.
     * @param string $periodo Período AAAAMM.
     * @param Usuario|null $usuario Usuario autenticado.
     * @param int $propiedadId Propiedad asociada al folio.
     * @return array Atributos de creación del historial.
     */
    protected function atributosCreacion($resultado, int $empresa, string $periodo, ?Usuario $usuario, int $propiedadId): array
    {
        // La rescisión es anticipada solo si existe una fecha válida anterior al vencimiento.
        $esRescision = $resultado->rescicion !== '0000-00-00'
            && $resultado->rescicion < $resultado->finaliza;

        return [
            'empresa_id' => $empresa,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => $esRescision ? 'RESCICION' : 'VTO. CONTRATO',
            // La fecha efectiva de cierre es la rescisión si es anticipada; si no, el vencimiento.
            'vencimiento_contrato' => $esRescision ? $resultado->rescicion : $resultado->finaliza,
            'quien_modifico' => $usuario->id ?? null,
        ];
    }

    /**
     * Consulta los contratos terminados en el período por rescisión anticipada
     * o por vencimiento.
     *
     * Solo lee contratos_cabecera, contratos_detalle y view_propiedades de
     * mysql2. Un contrato se incluye si su rescisión anticipada cae en el
     * período, o si su vencimiento cae en el período sin rescisión previa.
     * El motivo y la fecha efectiva de cierre se derivan en PHP al crear el
     * historial.
     *
     * @param string $periodo Período AAAAMM.
     * @param int $empresa Empresa seleccionada.
     * @return array Filas de contratos candidatos con rescicion y finaliza.
     */
    protected function consultaContratosDelMes(string $periodo, int $empresa): array
    {
        return DB::connection('mysql2')->select(
            "
            SELECT DISTINCT cc.id_contrato_cabecera, vp.carpeta AS folio, cc.comienza,
                            cc.rescicion AS rescicion, cc.finaliza AS finaliza,
                            cc.id_inquilino, cc.id_casa, vp.direccion,
                            MAX(cd.monto_alquiler) AS monto_alquiler
            FROM contratos_cabecera AS cc, contratos_detalle AS cd, view_propiedades AS vp
            WHERE
                cc.id_contrato_cabecera = cd.id_contrato_cabecera
                AND cc.id_casa = vp.id_casa
                AND (
                    (cc.rescicion <> '0000-00-00'
                     AND cc.rescicion < cc.finaliza
                     AND LEFT(cc.rescicion, 7) = ?)
                    OR
                    (LEFT(cc.finaliza, 7) = ?
                     AND (cc.rescicion = '0000-00-00' OR cc.rescicion >= cc.finaliza))
                )
                AND cc.id_empresa = ?
                AND cc.documentos = 'N'
            GROUP BY
                cc.id_contrato_cabecera,
                cc.id_casa
            ",
            [$periodo, $periodo, $empresa]
        );
    }

    /**
     * Mensaje cuando la carga de rescisiones no encuentra contratos en el período.
     *
     * @return string
     */
    protected function mensajeSinRepactados(): string
    {
        return 'No se encontraron rescisiones para el período seleccionado.';
    }

    /**
     * Mensaje cuando la carga de rescisiones termina correctamente.
     *
     * @return string
     */
    protected function mensajeCargaCorrecta(): string
    {
        return 'Rescisiones cargadas correctamente.';
    }

    /**
     * Mensaje cuando no hay propiedades asociadas a la empresa.
     *
     * @return string
     */
    protected function mensajeCargaSinPropiedades(): string
    {
        return 'No se pudieron cargar rescisiones: no hay propiedades asociadas a la empresa seleccionada.';
    }

    /**
     * Mensaje cuando la rescisión a actualizar no existe o no es una rescisión
     * anticipada editable.
     *
     * @return string
     */
    protected function mensajeNoExiste(): string
    {
        return 'La rescisión seleccionada no existe.';
    }

    /**
     * Mensaje cuando la rescisión se actualiza correctamente.
     *
     * @return string
     */
    protected function mensajeActualizado(): string
    {
        return 'Rescisión actualizada correctamente.';
    }
}
