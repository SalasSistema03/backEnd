<?php

namespace App\Services\impuesto\IMPUESTO;


use App\Models\impuesto\Tgi_padron;
use App\Models\impuesto\Tgi_carga;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\impuesto\AGUA\PadronAguaService;
use App\Services\impuesto\TGI\PadronTgiService;
use App\Models\impuesto\Agua_padron;
use App\Models\impuesto\Agua_carga;
use App\Models\impuesto\Api_carga;
use App\Models\impuesto\Api_padron;
use App\Models\impuesto\Gas_carga;
use App\Models\impuesto\Gas_padron;
use Carbon\Carbon;

class CargaImpuestoService
{

    public function obtenerRegistros($impuesto)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        return $modelo::with('padron')->latest('id');
    }

    public function PadronCarga(Request $request)
    {
        // Recuperamos los filtros desde sesión si no vienen en el request
        $anio = $request->input('anio');
        $mes = $request->input('mes');
        $folio = $request->input('folio');
        $estado = $request->input('estado');
        $bajado = $request->input('bajado');
        $busqueda = $request->input('busqueda');
        $dia = $request->input('dia');

        // Obtenemos la consulta base según el tipo de impuesto
        $query = $this->obtenerRegistros($request->impuesto);

        // Verificamos si se envió un día válido
        $diaPresente = !is_null($dia) && $dia !== '';

        // Filtro especial para el impuesto gas que permite filtrar por día exacto
        if (($request->impuesto === 'gas' || $request->impuesto === 'api') && $diaPresente) {
            // Validamos que año y mes sean obligatorios cuando se filtra por día
            if (!$anio || !$mes) {
                return response()->json([
                    'error' => 'Para filtrar por día en gas, los campos anio y mes son obligatorios.'
                ], 422);
            }

            // Construimos la fecha completa usando Carbon
            $fechaFiltro = Carbon::createFromDate((int) $anio, (int) $mes, (int) $dia)->format('Y-m-d');
            // Filtramos por fecha exacta de vencimiento
            $query->whereDate('fecha_vencimiento', $fechaFiltro);
        } else {
            // Filtro estándar por año y mes (sin día específico)
            if ($anio) {
                $query->where('periodo_anio', $anio);
            }

            if ($mes) {
                $query->where('periodo_mes', $mes);
            }
        }

        // Filtro por folio (busca tanto en relación padron como en JSON embebido)
        if ($folio) {
            $query->where(function ($q) use ($folio) {
                // Buscar en padron
                $q->whereHas('padron', function ($sub) use ($folio) {
                    $sub->where('folio', $folio);
                });

                // Buscar dentro del JSON embebido en 'compartidos'
                $q->orWhere('compartidos', 'like', '%"folio":' . (int)$folio . '%');
            });
        }

        // Filtro por estado del padrón
        if ($estado) {
            $query->whereHas('padron', function ($sub) use ($estado) {
                $sub->where('estado', $estado);
            });
        }

        // Filtro por registros dados de baja o no
        if ($bajado) {
            // Si es 'N' traemos los que no están dados de baja (incluye NULL)
            if ($bajado === 'N') {
                $query->where(function ($q) {
                    $q->whereNull('bajado')
                        ->orWhere('bajado', '=', 'N');
                });
            } else {
                // Si es 'S' traemos solo los dados de baja
                $query->where(function ($q) {
                    $q->where('bajado', '=', 'S');
                });
            }
        }

        // Búsqueda general por partida o clave
        if ($busqueda) {
            $query->where(function ($q) use ($busqueda) {
                // Buscar en la relación padron por partida o clave
                $q->whereHas('padron', function ($sub) use ($busqueda) {
                    $sub->where('partida', 'like', "%{$busqueda}%")
                        ->orWhere('clave', 'like', "%{$busqueda}%");
                });

                // Si el campo compartidos es texto plano con JSON embebido
                $q->orWhere('compartidos', 'like', '%"partida":' . (int)$busqueda . '%');
            });
        }

        // Ejecutamos la consulta y obtenemos todos los registros
        $registros = $query->get()
            // Ordenamos por número de broche (manejando valores nulos)
            ->sortBy(function ($item) {
                return $item->num_broche ?? 0;
            })
            // Reindexamos la colección después del ordenamiento
            ->values();

        // Normalizamos los folios compartidos solo para la respuesta: no se persiste.
        $registros = $this->normalizarCompartidosConEstadoPadron($registros, $request->impuesto);

        // Retornamos los resultados en formato JSON
        return json_encode($registros);
    }

    /**
     * Deja una sola entrada por folio en el campo compartidos y actualiza su estado
     * con el del contrato más reciente del padrón del impuesto.
     * Si compartidos viene vacío, lo reconstruye desde la relación padron para que la
     * fila conserve folio y estado. El cambio se aplica solo en memoria: no modifica la base de datos.
     */
    private function normalizarCompartidosConEstadoPadron($registros, $impuesto)
    {
        $modeloPadron = $this->obtenerModeloPadronPorImpuesto($impuesto);

        $folios = $registros
            ->flatMap(function ($registro) {
                return collect($this->decodificarCompartidos($registro->compartidos))
                    ->pluck('folio')
                    ->filter();
            })
            ->unique()
            ->values()
            ->all();

        // Una única consulta por request para resolver el estado vigente de cada folio.
        $estadosPorFolio = [];
        if (!empty($folios)) {
            $padronesPorFolio = $modeloPadron::whereIn('folio', $folios)
                ->get(['folio', 'estado', 'comienza', 'rescicion'])
                ->groupBy(fn($padron) => (string) $padron->folio);
            $vigenteDesde = $impuesto === 'agua' ? Carbon::today()->startOfMonth() : null;

            foreach ($folios as $folio) {
                if (!$padronesPorFolio->has((string) $folio)) {
                    continue;
                }

                $padronSeleccionado = $this->seleccionarFoliosCompartidos(
                    $padronesPorFolio->get((string) $folio),
                    $vigenteDesde
                )->first();

                $estadosPorFolio[(string) $folio] = $padronSeleccionado?->estado;
            }
        }

        return $registros->map(function ($registro) use ($estadosPorFolio, $impuesto) {
            $compartidos = $this->decodificarCompartidos($registro->compartidos);

            // Sin compartidos válidos, se reconstruye un único elemento desde el padrón
            // para que la fila conserve folio y estado. Solo afecta la respuesta HTTP.
            if (empty($compartidos)) {
                $padron = $registro->padron;

                if ($padron) {
                    $registro->compartidos = json_encode([[
                        'folio'    => $padron->folio,
                        'estado'   => $registro->estado ?? $padron->estado,
                        'empresa'  => $padron->empresa,
                        'comienzo' => $padron->comienza,
                    ]]);
                }

                return $registro;
            }

            // El estado propio del registro de carga tiene prioridad sobre el del padrón.
            $estadoPropio = $registro->estado ?? null;

            $deduplicados = collect($compartidos)
                ->groupBy(fn($item) => (string) ($item['folio'] ?? ''))
                ->map(fn($folios) => $folios->sortByDesc(fn($item) => $item['comienzo'] ?? null)->first())
                ->values()
                ->map(function ($item) use ($estadosPorFolio, $estadoPropio) {
                    $folio = (string) ($item['folio'] ?? '');

                    if ($estadoPropio !== null) {
                        $item['estado'] = $estadoPropio;
                    } elseif (array_key_exists($folio, $estadosPorFolio)) {
                        $item['estado'] = $estadosPorFolio[$folio];
                    }

                    return $item;
                })
                ->filter()
                ->values()
                ->all();

            $registro->compartidos = json_encode($deduplicados);

            return $registro;
        });
    }

    /**
     * Devuelve el campo compartidos como array, admitiendo JSON o array ya decodificado.
     */
    private function decodificarCompartidos($compartidos): array
    {
        if (is_array($compartidos)) {
            return $compartidos;
        }

        $decodificado = json_decode((string) $compartidos, true);

        return is_array($decodificado) ? $decodificado : [];
    }


    //Este metodo obtiene el registro de la tabla tgi_padron filtrado por folio y empresa
    public function obtenerRegistroPadronManual($folio, $empresa, $impuesto)
    {
        $modelo = $this->obtenerModeloPadronPorImpuesto($impuesto);
        $resultado = $modelo::where('folio', $folio)
            ->where('empresa', $empresa)
            ->get();

        return $this->deduplicarRegistrosPadron($resultado, $impuesto);
    }

    /**
     * Deduplica en memoria registros de padrón repetidos por contrato.
     *
     * Agrupa por folio | empresa | partida normalizada | clave (la clave se omite
     * para el impuesto 'api', igual que PadronImpuestoService::deduplicarPadronFiltrado).
     * De cada grupo conserva primero los ACTIVO, luego el mayor 'comienza' y, como
     * desempate estable, el menor 'id'. Mantiene el orden de primera aparición.
     */
    private function deduplicarRegistrosPadron($registros, $impuesto)
    {
        return collect($registros)
            ->groupBy(function ($item) use ($impuesto) {
                $identidad = [
                    (string) ($item->folio ?? ''),
                    (string) ($item->empresa ?? ''),
                    ltrim(trim((string) ($item->partida ?? '')), '0'),
                ];

                if ($impuesto !== 'api') {
                    $identidad[] = (string) ($item->clave ?? '');
                }

                return implode('|', $identidad);
            })
            ->map(function ($grupo) {
                return $grupo->sort(function ($a, $b) {
                    // Prioridad absoluta para el estado ACTIVO.
                    $aActivo = ($a->estado ?? null) === 'ACTIVO';
                    $bActivo = ($b->estado ?? null) === 'ACTIVO';
                    if ($aActivo !== $bActivo) {
                        return $aActivo ? -1 : 1;
                    }

                    // Mayor 'comienza' primero (fechas Y-m-d comparables como texto).
                    $comparacionComienzo = strcmp(
                        (string) ($b->comienza ?? ''),
                        (string) ($a->comienza ?? '')
                    );
                    if ($comparacionComienzo !== 0) {
                        return $comparacionComienzo;
                    }

                    // Desempate estable: menor 'id'.
                    return (int) ($a->id ?? PHP_INT_MAX) <=> (int) ($b->id ?? PHP_INT_MAX);
                })->first();
            })
            ->values();
    }


    public function buscarImpuestoPorPartida($partida, $impuesto)
    {
        try {
            // Buscar en la tabla tgi_padron por el campo 'partida'
            $partida = trim($partida); // elimina espacios

            $modelo = $this->obtenerModeloPadronPorImpuesto($impuesto);
            $tgiPadron = $modelo::where('partida', $partida)->get();

            // Retorna el registro según el criterio común o null si no existe
            return self::seleccionarRegistroPadron($tgiPadron);
        } catch (\Exception $e) {
            throw $e;
        }
    }


    //Esta funcion detecta los FOLIOS compartidos por partida, y clave
    public function detectarFoliosCompartidos($partida, $clave, $impuesto)
    {
        $modelo = (new PadronImpuestoService)->obtenerModeloPorImpuesto($impuesto);
        $registros = $modelo::where('partida', $partida)
            ->where('clave', $clave)
            ->get(['folio', 'estado', 'empresa', 'comienza', 'rescicion']);

        $vigenteDesde = $impuesto === 'agua' ? Carbon::today()->startOfMonth() : null;
        $registros = $this->seleccionarFoliosCompartidos($registros, $vigenteDesde);

        return $registros
            ->map(function ($item) {
                return [
                    'folio' => $item->folio,
                    'estado' => $item->estado,
                    'empresa' => $item->empresa,
                    'comienzo' => $item->comienza,
                ];
            })
            ->toArray();
    }

    /**
     * Deja una entrada por folio, priorizando ACTIVO y luego el mayor comienza.
     *
     * Cuando se recibe una fecha de vigencia (caso de agua), se filtra primero el
     * conjunto completo: se consideran solo los folios no rescindidos antes del primer
     * día de ese mes. Si ningún registro del conjunto resulta vigente, se conserva el
     * conjunto completo como respaldo global para no perder el folio ni su estado en
     * cargas manuales o por código de barras.
     */
    public function seleccionarFoliosCompartidos($registros, ?Carbon $vigenteDesde = null)
    {
        $registros = collect($registros);

        if ($vigenteDesde !== null) {
            $vigentes = $registros->filter(function ($folio) use ($vigenteDesde) {
                if (empty($folio->rescicion)) {
                    return false;
                }

                return Carbon::parse($folio->rescicion)
                    ->startOfMonth()
                    ->greaterThanOrEqualTo($vigenteDesde);
            });

            // Respaldo global: sin folios vigentes se conserva el conjunto original.
            if ($vigentes->isNotEmpty()) {
                $registros = $vigentes;
            }
        }

        return $registros
            ->groupBy(fn($item) => (string) $item->folio)
            ->map(function ($folios) {
                $activos = $folios->where('estado', 'ACTIVO');
                $candidatos = $activos->isNotEmpty() ? $activos : $folios;

                return $candidatos->sortByDesc('comienza')->first();
            })
            ->filter()
            ->values();
    }

    // Se conserva como alias del selector común por compatibilidad con las pruebas existentes.
    private function seleccionarFoliosTgi($registros)
    {
        return $this->seleccionarFoliosCompartidos($registros);
    }

    /**
     * Elige el registro de padrón que corresponde cargar: el ACTIVO con mayor comienza
     * y, si no hay ACTIVO, el de mayor comienza.
     */
    public static function seleccionarRegistroPadron($registros)
    {
        $registros = collect($registros);

        return $registros->where('estado', 'ACTIVO')->sortByDesc('comienza')->first()
            ?? $registros->sortByDesc('comienza')->first();
    }

    //Esta función busca si ya se ha cargado un registro con el mismo padrón, mes y año (dentro de la tabla tgi_carga)
    public function yaFueCargado($lista, int $idPadron, int $mes, int $anio, string $impuesto, ?string $codigoBarra = null): bool
    {
        if ($lista->isEmpty()) {
            return false; // no hay nada, no hace nada
        }

        if ($impuesto === 'tgi') {
            $registroExistente = $lista->first(function ($item) use ($idPadron, $mes, $anio, $codigoBarra) {
                return ($item->id_tgiPadron == $idPadron ||
                    ($codigoBarra !== null && $item->codigo_barra == $codigoBarra)) &&
                    $item->periodo_mes == $mes &&
                    $item->periodo_anio == $anio;
            });
        }

        if ($impuesto === 'agua') {
            $registroExistente = $lista->first(function ($item) use ($idPadron, $mes, $anio, $codigoBarra) {
                return ($item->id_aguaPadron == $idPadron ||
                    ($codigoBarra !== null && $item->codigo_barra == $codigoBarra)) &&
                    $item->periodo_mes == $mes &&
                    $item->periodo_anio == $anio;
            });
        }
        if ($impuesto === 'gas') {
            $registroExistente = $lista->first(function ($item) use ($idPadron, $mes, $anio, $codigoBarra) {
                return ($item->id_gasPadron == $idPadron ||
                    ($codigoBarra !== null && $item->codigo_barra == $codigoBarra)) &&
                    $item->periodo_mes == $mes &&
                    $item->periodo_anio == $anio;
            });
        }

        if ($impuesto === 'api') {
            $registroExistente = $lista->first(function ($item) use ($idPadron, $mes, $anio, $codigoBarra) {
                return ($item->id_apiPadron == $idPadron ||
                    ($codigoBarra !== null && $item->codigo_barra == $codigoBarra)) &&
                    $item->periodo_mes == $mes &&
                    $item->periodo_anio == $anio;
            });
        }

        return !is_null($registroExistente);
    }

    // Esta función obtiene la fecha de vencimiento de los contratos  para un folio y empresa dados
    public function consultaVencimientoContratos($folio, $id_empresa, $impuesto)
    {
        $modelo = (new PadronImpuestoService)->obtenerModeloPorImpuesto($impuesto);
        return $modelo::where('folio', $folio)
            ->where('empresa', $id_empresa)
            ->select('comienza', 'rescicion', 'estado')
            ->get();
    }

    //Normaliza y valida el motivo de una carga manual
    private function normalizarOrigenCarga($origen): ?string
    {
        if ($origen === null || $origen === '') {
            return null;
        }

        $origen = strtoupper(trim((string) $origen));

        if (!in_array($origen, ['NORMAL', 'VENCIDA', 'FUERA_BROCHE'], true)) {
            throw new \Exception('Motivo de carga no válido.');
        }

        return $origen;
    }

    //Excluye de los flujos normales los registros que van a broches especiales
    private function aplicarFiltroOrigenComun($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('origen_carga')
                ->orWhereNotIn('origen_carga', ['VENCIDA', 'FUERA_BROCHE']);
        });
    }

    /**
     * Indica si un folio pertenece al rango de Salas (50000 a 59999).
     *
     * @param mixed $folio Folio a evaluar.
     * @return bool
     */
    public static function esFolioSalas($folio): bool
    {
        if ($folio === null || $folio === '') {
            return false;
        }

        $valor = trim((string) $folio);

        if (!preg_match('/^\d+$/', $valor)) {
            return false;
        }

        $numero = (int) $valor;

        return $numero >= 50000 && $numero <= 59999;
    }

    /**
     * Indica si un registro de carga está ACTIVO y puede entrar a un broche.
     *
     * Usa el estado propio del registro cuando existe; si no, considera activo
     * cuando alguno de sus compartidos está ACTIVO. Un registro INACTIVO no
     * debe armar broche, aunque comparta un folio de Salas.
     *
     * @param mixed $registro Registro de carga.
     * @return bool
     */
    public static function esRegistroActivoParaBroche($registro): bool
    {
        $estadoPropio = strtoupper(trim((string) ($registro->estado ?? '')));

        if ($estadoPropio !== '') {
            return $estadoPropio === 'ACTIVO';
        }

        $compartidos = $registro->compartidos;

        if (is_string($compartidos)) {
            $compartidos = json_decode($compartidos, true);
        }

        if (!is_array($compartidos)) {
            return false;
        }

        foreach ($compartidos as $comp) {
            if (strtoupper(trim((string) ($comp['estado'] ?? ''))) === 'ACTIVO') {
                return true;
            }
        }

        return false;
    }

    //Indica si una etiqueta de num_broche pertenece a un broche especial
    private function esBrocheEspecial($numeroBroche): bool
    {
        return is_string($numeroBroche) &&
            (str_starts_with($numeroBroche, 'VENCIDAS') || str_starts_with($numeroBroche, 'FUERA BROCHE'));
    }

    //Este metodo carga un nuevo registro de la tabla tgi_carga manual
    public function cargarNuevoImpuestoManual(Request $request)
    {

        try {
            $origenCarga = $this->normalizarOrigenCarga($request->origen_carga);
            $listaCargaCompleta = $this->obtenerRegistros($request->impuesto)->get();
            $padron = $this->buscarImpuestoPorPartida($request->partida, $request->impuesto);
            $fecha = Carbon::parse($request->fecha_vencimiento);
            $fecha2 = Carbon::parse($request->fecha_vencimiento2);

            if (empty($request->importe) || $request->importe <= 0 || empty($request->fecha_vencimiento)) {
                throw new \Exception("Los campos importe y fecha de vencimiento son obligatorios y deben ser válidos.");
            }

            // Validación: ¿Existe el registro en ña tabla tgi_padrón para la partida dada?
            if (!$padron) {
                throw new \Exception('No existe un registro del padrón para el código de barras proporcionado.');
            }

            //valida si el folio es compartido
            $foliosCompartidos = $this->detectarFoliosCompartidos($padron->partida, $padron->clave, $request->impuesto);

            if ($this->yaFueCargado($listaCargaCompleta, $padron->id, $fecha->month, $fecha->year, $request->impuesto)) {
                throw new \Exception("Ya existe un registro cargado para esta partida en el periodo {$fecha->month}/{$fecha->year}.");
            }

            if ($padron->administra == "I" || $padron->administra == "P") {
                throw new \Exception("No se puede cargar un registro de tipo INQUILINO o PROPIETARIO.");
            }

            $vencimientoContratos = $this->consultaVencimientoContratos($padron->folio, $padron->empresa, $request->impuesto);
            // Usar las fechas del registro ACTIVO del folio (no del MODIFICADO)
            $contratoActivo = $vencimientoContratos->firstWhere('estado', 'ACTIVO') ?? $vencimientoContratos->first();

            if ($request->impuesto === 'tgi') {
                $registro = [
                    'codigo_barra' => null,
                    'importe' => $request->importe,
                    'compartidos' => json_encode($foliosCompartidos),
                    'fecha_vencimiento' => $request->fecha_vencimiento,
                    'periodo_anio' => $fecha->year,
                    'periodo_mes' => $fecha->month,
                    'num_broche' => null,
                    'origen_carga' => $origenCarga,
                    'bajado' => 'N',
                    'comienza' => $contratoActivo->comienza,
                    'rescicion' => $contratoActivo->rescicion,
                    'id_tgiPadron' => $padron->id,
                ];
                $nuevoRegistro = Tgi_carga::create($registro);
            }
            if ($request->impuesto === 'gas') {
                try {
                    $registro = [
                        'codigo_barra' => null,
                        'importe' => $request->importe,
                        'compartidos' => json_encode($foliosCompartidos),
                        'fecha_vencimiento' => $request->fecha_vencimiento,
                        'periodo_anio' => $fecha->year,
                        'periodo_mes' => $fecha->month,
                        'num_broche' => null,
                        'origen_carga' => $origenCarga,
                        'bajado' => 'N',
                        'comienza' => $contratoActivo->comienza,
                        'rescicion' => $contratoActivo->rescicion,
                        'id_gasPadron' => $padron->id,
                    ];
                    $nuevoRegistro = Gas_carga::create($registro);
                } catch (\Exception $e) {
                    throw $e;
                    Log::error('Error al crear el registro de gas: ' . $e->getMessage());
                }
            }
            if ($request->impuesto === 'agua') {
                if ($request->fecha_vencimiento == null || $request->importe == null || $request->importe2 == null || $request->fecha_vencimiento2 == null) {
                    throw new \Exception('Todos los campos son obligatorios');
                }
                $registro = [
                    'codigo_barra' => null,
                    'importe' => $request->importe,
                    'compartidos' => json_encode($foliosCompartidos),
                    'fecha_vencimiento' => $request->fecha_vencimiento,
                    'periodo_anio' => $fecha->year,
                    'periodo_mes' => $fecha->month,
                    'num_broche' => null,
                    'origen_carga' => $origenCarga,
                    'bajado' => 'N',
                    'comienza' => $contratoActivo->comienza,
                    'rescicion' => $contratoActivo->rescicion,
                    'id_aguaPadron' => $padron->id,
                ];
                $nuevoRegistro = Agua_carga::create($registro);

                $registro2 = [
                    'codigo_barra' => null,
                    'importe' => $request->importe2,
                    'compartidos' => json_encode($foliosCompartidos),
                    'fecha_vencimiento' => $request->fecha_vencimiento2,
                    'periodo_anio' => $fecha2->year,
                    'periodo_mes' => $fecha2->month,
                    'num_broche' => null,
                    'origen_carga' => $origenCarga,
                    'bajado' => 'N',
                    'comienza' => $contratoActivo->comienza,
                    'rescicion' => $contratoActivo->rescicion,
                    'id_aguaPadron' => $padron->id,
                ];
                $nuevoRegistro = Agua_carga::create($registro2);
            }
            if ($request->impuesto === 'api') {
                $registro = [
                    'codigo_barra' => null,
                    'importe' => $request->importe,
                    'compartidos' => json_encode($foliosCompartidos),
                    'fecha_vencimiento' => $request->fecha_vencimiento,
                    'periodo_anio' => $fecha->year,
                    'periodo_mes' => $fecha->month,
                    'num_broche' => null,
                    'origen_carga' => $origenCarga,
                    'bajado' => 'N',
                    'comienza' => $contratoActivo->comienza,
                    'rescicion' => $contratoActivo->rescicion,
                    'id_apiPadron' => $padron->id,
                ];
                $nuevoRegistro = Api_carga::create($registro);
            }



            if (!$nuevoRegistro) {
                throw new \Exception("Error al guardar el registro TGI");
            }
            return $nuevoRegistro;
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        }
    }

    //Obtiene SOLO LOS FOLIOS cargados en tgi_carga para un mes y año determinados
    private function obtenerFoliosCargados($anio, $mes, $impuesto)
    {
        if ($impuesto === 'tgi') {
            $jsonFolios = Tgi_carga::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                ->pluck('id_tgiPadron')
                ->toArray();

            //ahora tengo que conectar con la tabla tgi_padron mediante el id_tgiPadron para obtener los folios, clave y partida
            $padrones = Tgi_padron::whereIn('id', $jsonFolios)->get();
        }

        if ($impuesto === 'agua') {
            $jsonFolios = Agua_carga::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                ->pluck('id_aguaPadron')
                ->toArray();

            //ahora tengo que conectar con la tabla agua_padron mediante el id_aguaPadron para obtener los folios, clave y partida
            $padrones = Agua_padron::whereIn('id', $jsonFolios)->get();
        }

        if ($impuesto === 'gas') {
            $jsonFolios = Gas_carga::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                ->pluck('id_gasPadron')
                ->toArray();

            $padrones = Gas_padron::whereIn('id', $jsonFolios)->get();
        }

        if ($impuesto === 'api') {
            //Log::info('entro al if');
            $jsonFolios = Api_carga::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                ->pluck('id_apiPadron')
                ->toArray();

            $padrones = Api_padron::whereIn('id', $jsonFolios)->get();
        }



        return $padrones;
    }

    public function exportarFaltantesService($anio, $mes, $impuesto)
    {
        if (!is_numeric($anio) || !is_numeric($mes)) {
            throw new \Exception('Año y mes deben ser numéricos.');
        }

        // 1️⃣ Obtener registros cargados
        $foliosCargados = $this->obtenerFoliosCargados($anio, $mes, $impuesto); // array de objetos con folio, partida, clave

        // 2️⃣ Obtener todos los registros activos que administra L
        if ($impuesto === 'tgi') {
            $padrones = Tgi_padron::where(function ($query) {
                $query
                    // 1) ACTIVO + administra L (sin condición de seguir_pagando)
                    ->orWhere(function ($q) {
                        $q->where('estado', 'ACTIVO')
                            ->where('administra', 'L');
                    })
                    // 2) INACTIVO + administra L + seguir_pagando = S
                    ->orWhere(function ($q) {
                        $q->where('estado', 'INACTIVO')
                            ->where('administra', 'L')
                            ->where('seguir_pagando', 'S');
                    });
            })->get();
        }
        if ($impuesto === 'agua') {
            $padrones = Agua_padron::where(function ($query) {
                $query
                    // 1) (ACTIVO o PENDIENTE) + administra L, sin condición de seguir_pagando
                    ->orWhere(function ($q) {
                        $q->whereIn('estado', ['ACTIVO', 'PENDIENTE'])
                            ->where('administra', 'L');
                    })
                    // 2) INACTIVO + administra L + seguir_pagando = S
                    ->orWhere(function ($q) {
                        $q->where('estado', 'INACTIVO')
                            ->where('administra', 'L')
                            ->where('seguir_pagando', 'S');
                    });
            })->get();
        }
        if ($impuesto === 'gas') {
            $padrones = Gas_padron::where(function ($query) {
                $query
                    // 1) (ACTIVO o PENDIENTE) + administra L, sin condición de seguir_pagando
                    ->orWhere(function ($q) {
                        $q->whereIn('estado', ['ACTIVO', 'PENDIENTE'])
                            ->where('administra', 'L');
                    })
                    // 2) INACTIVO + administra L + seguir_pagando = S
                    ->orWhere(function ($q) {
                        $q->where('estado', 'INACTIVO')
                            ->where('administra', 'L')
                            ->where('seguir_pagando', 'S');
                    });
            })->get();
        }
        if ($impuesto === 'api') {
            $padrones = Api_padron::where(function ($query) {
                $query
                    // 1) (ACTIVO o PENDIENTE) + administra L, sin condición de seguir_pagando
                    ->orWhere(function ($q) {
                        $q->whereIn('estado', ['ACTIVO', 'PENDIENTE'])
                            ->where('administra', 'L');
                    })
                    // 2) INACTIVO + administra L + seguir_pagando = S
                    ->orWhere(function ($q) {
                        $q->where('estado', 'INACTIVO')
                            ->where('administra', 'L')
                            ->where('seguir_pagando', 'S');
                    });
            })->get();
        }



        if ($impuesto === 'api') {
            $faltantes = $padrones->filter(function ($padron) use ($foliosCargados) {
                foreach ($foliosCargados as $cargado) {

                    if ($padron->partida == $cargado->partida) {
                        //Log::info([$padron->partida], [$cargado->partida]);
                        return false; // ya está cargado
                    }
                }
                return true; // no está cargado
            });
        } else {
            // 3️⃣ Filtrar los que NO están en foliosCargados por folio + partida + clave.
            $faltantes = $padrones->filter(function ($padron) use ($foliosCargados) {
                foreach ($foliosCargados as $cargado) {
                    if (

                        $padron->partida == $cargado->partida &&
                        $padron->clave == $cargado->clave
                    ) {
                        return false; // ya está cargado
                    }
                }
                return true; // no está cargado
            });
        }

        return $faltantes; // limpia los índices
    }

    //Funcion que permite sumar montos por dia
    public function sumarMontosDiasService($anio, $mes, $dia, $impuesto)
    {
        //normalizamos la fecha
        $fechaFiltro = Carbon::createFromDate((int) $anio, (int) $mes, (int) $dia)->format('Y-m-d');
        //obtenemos el modelo
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        //traemos los datos que coinciden con la fecha (sin los broches especiales)
        $registros = $this->aplicarFiltroOrigenComun(
            $modelo::whereDate('fecha_vencimiento', $fechaFiltro)
        )->get();

        // Filtrar registros que:
        // - NO tengan folios 50xxx
        // - NO tengan todos los folios INACTIVOS
        // - Si baja esta en "S", NO se incluye
        $registrosFiltrados = $registros->filter(function ($registro) {
            $compartidos = json_decode($registro->compartidos, true);

            // Si no se puede decodificar, lo conservamos
            if (!is_array($compartidos)) return true;

            // Si tiene folio de Salas, lo descartamos
            foreach ($compartidos as $comp) {
                if (isset($comp['folio']) && self::esFolioSalas($comp['folio'])) {
                    return false;
                }
            }

            // Si el registro está bajado en "S", lo descartamos
            if (isset($registro->bajado) && $registro->bajado === 'S') {
                return false;
            }

            // Si todos los folios están INACTIVOS, lo descartamos
            $hayActivo = collect($compartidos)->contains(function ($c) {
                return strtoupper($c['estado']) === 'ACTIVO';
            });

            return $hayActivo;
        });

        // Calcular total sobre registros filtrados
        $total = round(
            $registrosFiltrados->sum(function ($r) {
                return (float) str_replace(',', '.', $r->importe);
            }),
            2 // cantidad de decimales
        );

        // Retornar objeto con total y registros filtrados
        return (object)[
            'total' => $total,
            'registros' => $registrosFiltrados
        ];
    }
    public function sumarMontosService($anio, $mes, $impuesto)
    {

        // Obtener registros del período (sin los broches especiales)
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $registros = $this->aplicarFiltroOrigenComun(
            $modelo::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                //->where('num_broche', null)
                ->where('bajado', 'N')
        )->get();



        // Filtrar registros que:
        // - NO tengan folios 50xxx
        // - NO tengan todos los folios INACTIVOS
        // - Si baja esta en "S", NO se incluye
        $registrosFiltrados = $registros->filter(function ($registro) {
            $compartidos = json_decode($registro->compartidos, true);

            // Si no se puede decodificar, lo conservamos
            if (!is_array($compartidos)) return true;

            // Si tiene folio de Salas, lo descartamos
            foreach ($compartidos as $comp) {
                if (isset($comp['folio']) && self::esFolioSalas($comp['folio'])) {
                    return false;
                }
            }

            // Si el registro está bajado en "S", lo descartamos
            if (isset($registro->bajado) && $registro->bajado === 'S') {
                return false;
            }

            // Si todos los folios están INACTIVOS, lo descartamos
            $hayActivo = collect($compartidos)->contains(function ($c) {
                return strtoupper($c['estado']) === 'ACTIVO';
            });

            return $hayActivo;
        });

        // Calcular total sobre registros filtrados
        /*  $total = $registrosFiltrados->sum(function ($r) {
            return (float) str_replace(',', '.', $r->importe);
        }); */

        $total = round(
            $registrosFiltrados->sum(function ($r) {
                return (float) str_replace(',', '.', $r->importe);
            }),
            2 // cantidad de decimales
        );

        // Retornar objeto con total y registros filtrados
        return (object)[
            'total' => $total,
            'registros' => $registrosFiltrados
        ];
    }


    public function sumarMontosSalasService($anio, $mes, $impuesto)
    {

        // Obtener registros del período (sin los broches especiales)
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $registros = $this->aplicarFiltroOrigenComun(
            $modelo::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
        )->get();


        $total = $registros->filter(function ($registro) {
            // Si el registro está bajado en "S", lo descartamos
            if (strtoupper(trim((string) ($registro->bajado ?? ''))) === 'S') {
                return false;
            }

            // Los registros INACTIVOS no van al broche de Salas
            if (!self::esRegistroActivoParaBroche($registro)) {
                return false;
            }

            $compartidos = json_decode($registro->compartidos, true);

            if (!is_array($compartidos)) return false;

            foreach ($compartidos as $comp) {
                // Incluir si comparte algún folio de Salas
                if (isset($comp['folio']) && self::esFolioSalas($comp['folio'])) {
                    return true;
                }
            }

            return false; // Excluir si no cumple condiciones
        })->sum(function ($r) {
            return (float) $r->importe;
        });


        return round($total, 2);
    }

    public function sumarMontosSeguirPagandoService($anio, $mes, $impuesto)
    {
        // Obtener registros del período (sin los broches especiales)
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $registros = $this->aplicarFiltroOrigenComun(
            $modelo::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                //->where('num_broche', null)
                ->where('bajado', 'N')
        )->get();

        // Filtrar registros que:
        // - NO tengan folios 50xxx
        // - Sean folios Inactivos que administre L y tengan seguir pagando = S (modelo agua_padron/tgi_padron, etc)
        $modeloPadron = $this->obtenerModeloPadronPorImpuesto($impuesto);

        $registrosFiltrados = $registros->filter(function ($registro) use ($modeloPadron) {
            $compartidos = json_decode($registro->compartidos, true);

            if (!is_array($compartidos)) {
                return false;
            }

            // Si tiene algún folio 50xxx, lo descartamos
            /* foreach ($compartidos as $comp) {
                if (isset($comp['folio']) && preg_match('/^50\d{3}$/', (string)$comp['folio'])) {
                    return false;
                }
            } */

            // Obtener los folios del registro
            $folios = collect($compartidos)->pluck('folio')->filter()->unique()->values()->all();
            if (empty($folios)) {
                return false;
            }

            // Verificar si cumple con: Inactivo + administra L + seguir_pagando = S en el padrón
            return $modeloPadron::whereIn('folio', $folios)
                ->where('estado', 'INACTIVO')
                ->where('administra', 'L')
                ->where('seguir_pagando', 'S')
                ->exists();
        });

        $total = $registrosFiltrados->sum(function ($r) {
            return (float) str_replace(',', '.', $r->importe);
        });

        //Log::info('Total Seguir Pagando: ' . $total);

        return round($total, 2);
    }

    //Funcion que genera la distribucion de broche por dias tanto de gas como de api
    public function generarDistribucionDiaBroches($anio, $mes, $dia, $cantidadBroches, $impuesto)
    {
        //Calculamos el monto del dia
        $totalMontoBroche = $this->sumarMontosDiasService($anio, $mes, $dia, $impuesto);

        $registros = $totalMontoBroche->registros;

        $topePorBroche = $totalMontoBroche->total / $cantidadBroches;


        //Filtrar registros del año y mes indicados
        $registrosFiltrados = [];

        foreach ($registros as $r) {
            // Convertimos la fecha a un timestamp para extraer sus partes
            $timestamp = strtotime($r->fecha_vencimiento);

            $vencimientoAnio = (int)date('Y', $timestamp);
            $vencimientoMes = (int)date('n', $timestamp); // 'n' devuelve el mes sin ceros iniciales (1-12)

            if ($vencimientoAnio === (int)$anio && $vencimientoMes === (int)$mes) {
                $registrosFiltrados[] = $r;
            }
        }

        // Paso 1: Agrupar por folio mínimo ACTIVO
        $gruposPorFolio = [];

        foreach ($registrosFiltrados as $registro) {
            $folios = json_decode($registro->compartidos, true);


            $foliosActivos = [];
            foreach ($folios as $f) {
                // Validar que exista estado y folio
                if (isset($f['estado'], $f['folio']) && strtoupper($f['estado']) === 'ACTIVO') {
                    $foliosActivos[] = (int)$f['folio'];
                }
            }

            // Si no hay folios activos, podés decidir qué hacer:
            if (empty($foliosActivos)) {
                continue; // lo excluyo
            }

            // Tomar el folio activo más chico
            $folioMinimo = min($foliosActivos);

            if (!isset($gruposPorFolio[$folioMinimo])) {
                $gruposPorFolio[$folioMinimo] = [];
            }

            $gruposPorFolio[$folioMinimo][] = $registro;
        }

        // Paso 2: Armar grupos con suma de importes
        $grupos = [];
        foreach ($gruposPorFolio as $folio => $items) {

            $importeGrupo = 0;

            foreach ($items as $r) {
                $importeGrupo += (float) str_replace(',', '.', $r->importe);
            }

            $grupos[] = [
                'folio'  => $folio,
                'importe' => $importeGrupo,
                'items'   => $items
            ];
        }

        // Paso 3: Ordenar por folio ascendente
        usort($grupos, function ($a, $b) {
            return $a['folio'] <=> $b['folio'];
        });

        // Antes del Paso 4: Determinar el offset de broche basado en broches ya bajados
        $offsetBroche = 0;

        // Buscar el último num_broche con bajado = 'S' para este período/día
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);

        $ultimoBrocheAsignado = $modelo::whereYear('fecha_vencimiento', $anio)
            ->whereMonth('fecha_vencimiento', $mes)
            ->whereDay('fecha_vencimiento', $dia)
            ->where('bajado', 'S')
            ->whereNotNull('num_broche')
            ->where('num_broche', 'not like', 'VENCIDAS%')
            ->where('num_broche', 'not like', 'FUERA BROCHE%')
            ->orderByRaw("CAST(SUBSTRING_INDEX(num_broche, '°', -1) AS UNSIGNED) DESC")
            ->value('num_broche');

        if ($ultimoBrocheAsignado) {
            // Extraer el número del string "Dia X - Broche N°Y"
            preg_match('/N°(\d+)/', $ultimoBrocheAsignado, $matches);
            if (!empty($matches[1])) {
                $offsetBroche = (int)$matches[1]; // Si el último fue N°1, offset = 1
            }
        }

        // Paso 4: Asignar secuencialmente a broches (con offset)
        $broches = [];
        for ($i = 0; $i < $cantidadBroches; $i++) {
            $broches[$i] = [
                'importe' => 0,
                'items'   => []
            ];
        }

        $brocheActual = 0;
        $importeAcumulado = 0;

        foreach ($grupos as $grupo) {
            $importeGrupo = $grupo['importe'];

            if ($brocheActual < $cantidadBroches - 1  && $importeAcumulado >= $topePorBroche) {
                $brocheActual++;
                $importeAcumulado = 0;
            }

            foreach ($grupo['items'] as $registro) {
                // Aplicar el offset al número de broche
                $numeroBroche = $brocheActual + 1 + $offsetBroche;
                $registro->num_broche = 'Dia ' . $dia . ' - Broche N°' . $numeroBroche;

                $importe = (float) str_replace(',', '.', $registro->importe);
                $broches[$brocheActual]['importe'] += $importe;
                $broches[$brocheActual]['items'][] = $registro;
            }

            $importeAcumulado += $importeGrupo;
        }


        // Paso 5: Verificar resumen por broche
        $totalFinal = 0;
        foreach ($broches as $i => $broche) {
            $numero = $i + 1;
            $importeTotal = number_format($broche['importe'], 2, ',', '.');
            $totalFinal += $broche['importe'];
        }

        // Paso 6: Verificar duplicados
        $idsAsignados = [];
        foreach ($broches as $broche) {
            foreach ($broche['items'] as $r) {
                if (in_array($r->id, $idsAsignados)) {
                    Log::warning("Registro duplicado: ID {$r->id}");
                }
                $idsAsignados[] = $r->id;
            }
        }

        // Log::info('broches', ['broches' => $broches]);
        //Log::info('registrosFiltrados', ['registrosFiltrados' => $registrosFiltrados]);
        //Log::info('total', ['total' => $totalFinal]);
        return [
            'broches' => $broches,
            'registrosFiltrados' => $registrosFiltrados,
            'total' => $totalFinal
        ];
    }
    /* //Este servicio sirve para enviar en formato JSON la info de los broches, y que sea consumia por el front JS
    public function generarDistribucionBroches($anio, $mes, $cantidadBroches, $impuesto)
    {
        // Log::info('entro a distribucion');
        // Paso 0: Calcular totales
        $totalMontoBroche = $this->sumarMontosService($anio, $mes, $impuesto);
        $registros = $totalMontoBroche->registros;
        $topePorBroche = $totalMontoBroche->total / $cantidadBroches;

        // Filtrar registros del año y mes indicados
        $registrosFiltrados = [];
        foreach ($registros as $r) {
            if ((int)$r->periodo_anio === (int)$anio && (int)$r->periodo_mes === (int)$mes) {
                $registrosFiltrados[] = $r;
            }
        }

        // Paso 1: Agrupar por folio mínimo ACTIVO
        $gruposPorFolio = [];

        foreach ($registrosFiltrados as $registro) {
            $folios = json_decode($registro->compartidos, true);


            $foliosActivos = [];
            foreach ($folios as $f) {
                // Validar que exista estado y folio
                if (isset($f['estado'], $f['folio']) && strtoupper($f['estado']) === 'ACTIVO') {
                    $foliosActivos[] = (int)$f['folio'];
                }
            }

            // Si no hay folios activos, podés decidir qué hacer:
            if (empty($foliosActivos)) {
                continue; // lo excluyo, pero podés cambiar la lógica
            }

            // Tomar el folio activo más chico
            $folioMinimo = min($foliosActivos);

            if (!isset($gruposPorFolio[$folioMinimo])) {
                $gruposPorFolio[$folioMinimo] = [];
            }

            $gruposPorFolio[$folioMinimo][] = $registro;
        }

        // Paso 2: Armar grupos con suma de importes
        $grupos = [];
        foreach ($gruposPorFolio as $folio => $items) {

            $importeGrupo = 0;

            foreach ($items as $r) {
                $importeGrupo += (float) str_replace(',', '.', $r->importe);
            }

            $grupos[] = [
                'folio'  => $folio,
                'importe' => $importeGrupo,
                'items'   => $items
            ];
        }

        // Paso 3: Ordenar por folio ascendente
        usort($grupos, function ($a, $b) {
            return $a['folio'] <=> $b['folio'];
        });

        // Paso 4: Asignar secuencialmente a broches

        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);

        $brocheOcupados  = $modelo::whereYear('fecha_vencimiento', $anio)
            ->whereMonth('fecha_vencimiento', $mes)
            ->whereNotNull('num_broche')
            ->pluck('num_broche')
            ->unique()
            ->toArray();

        // Paso 4: Asignar secuencialmente a broches, saltando ocupados
        $broches = [];
        for ($i = 0; $i < $cantidadBroches; $i++) {
            $broches[$i] = [
                'importe' => 0,
                'items'   => []
            ];
        }

        $brocheActual = 0;
        $importeAcumulado = 0;

        // Encontrar el primer num_broche disponible
        $proximoNumero = 1;
        while (in_array($proximoNumero, $brocheOcupados)) {
            $proximoNumero++;
        }

        foreach ($grupos as $grupo) {
            $importeGrupo = $grupo['importe'];

            if ($brocheActual < $cantidadBroches - 1 && $importeAcumulado >= $topePorBroche) {
                $brocheActual++;
                $importeAcumulado = 0;

                // Buscar el próximo número disponible
                $proximoNumero++;
                while (in_array($proximoNumero, $brocheOcupados)) {
                    $proximoNumero++;
                }
            }

            foreach ($grupo['items'] as $registro) {
                $registro->num_broche = $proximoNumero; // 👈 usa el número libre
                $importe = (float) str_replace(',', '.', $registro->importe);
                $broches[$brocheActual]['importe'] += $importe;
                $broches[$brocheActual]['items'][] = $registro;
            }

            $importeAcumulado += $importeGrupo;
        }

        // Paso 5: Verificar resumen por broche
        $totalFinal = 0;
        foreach ($broches as $i => $broche) {
            $numero = $i + 1;
            $importeTotal = number_format($broche['importe'], 2, ',', '.');
            $totalFinal += $broche['importe'];
        }

        // Paso 6: Verificar duplicados
        $idsAsignados = [];
        foreach ($broches as $broche) {
            foreach ($broche['items'] as $r) {
                if (in_array($r->id, $idsAsignados)) {
                    Log::warning("Registro duplicado: ID {$r->id}");
                }
                $idsAsignados[] = $r->id;
            }
        }

        return [
            'broches' => $broches,
            'registrosFiltrados' => $registrosFiltrados,
            'total' => $totalFinal
        ];
    } */

    // Este servicio sirve para enviar en formato JSON la info de los broches, y que sea consumido por el front JS
    public function generarDistribucionBroches($anio, $mes, $cantidadBroches, $impuesto)
    {
        // Paso 0: Calcular totales
        $totalMontoBroche = $this->sumarMontosService($anio, $mes, $impuesto);
        $registros = $totalMontoBroche->registros;
        $topePorBroche = $totalMontoBroche->total / $cantidadBroches;

        // Filtrar registros del año y mes indicados, SOLO los no bajados (bajado = 'n')
        $registrosFiltrados = [];
        foreach ($registros as $r) {
            if (
                (int)$r->periodo_anio === (int)$anio &&
                (int)$r->periodo_mes === (int)$mes &&
                strtolower((string)$r->bajado) === 'n'
            ) {
                $registrosFiltrados[] = $r;
            }
        }

        // Paso 1: Agrupar por folio mínimo ACTIVO
        $gruposPorFolio = [];

        foreach ($registrosFiltrados as $registro) {
            $folios = json_decode($registro->compartidos, true) ?: [];

            $foliosActivos = [];
            foreach ($folios as $f) {
                if (isset($f['estado'], $f['folio']) && strtoupper($f['estado']) === 'ACTIVO') {
                    $foliosActivos[] = (int)$f['folio'];
                }
            }

            // Sin folios activos: se excluye y se limpia el num_broche viejo
            if (empty($foliosActivos)) {
                $registro->num_broche = null;
                continue;
            }

            $folioMinimo = min($foliosActivos);

            if (!isset($gruposPorFolio[$folioMinimo])) {
                $gruposPorFolio[$folioMinimo] = [];
            }

            $gruposPorFolio[$folioMinimo][] = $registro;
        }

        // Paso 2: Armar grupos con suma de importes
        $grupos = [];
        foreach ($gruposPorFolio as $folio => $items) {
            $importeGrupo = 0;

            foreach ($items as $r) {
                $importeGrupo += (float) str_replace(',', '.', $r->importe);
            }

            $grupos[] = [
                'folio'   => $folio,
                'importe' => $importeGrupo,
                'items'   => $items
            ];
        }

        // Paso 3: Ordenar por folio ascendente
        usort($grupos, function ($a, $b) {
            return $a['folio'] <=> $b['folio'];
        });

        // Paso 4: Obtener broches ocupados (SOLO los ya bajados, bajado = 's')
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);

        $brocheOcupados = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->whereIn('bajado', ['s', 'S'])
            ->whereNotNull('num_broche')
            ->pluck('num_broche')
            ->unique()
            ->map(fn($n) => (int)$n)
            ->toArray();

        // Pre-calcular los números libres para cada broche (saltando los ocupados)
        $numerosLibres = [];
        $candidato = 1;
        while (count($numerosLibres) < $cantidadBroches) {
            if (!in_array($candidato, $brocheOcupados, true)) {
                $numerosLibres[] = $candidato;
            }
            $candidato++;
        }

        // Inicializar broches
        $broches = [];
        for ($i = 0; $i < $cantidadBroches; $i++) {
            $broches[$i] = [
                'numero'  => $numerosLibres[$i],
                'importe' => 0,
                'items'   => []
            ];
        }

        // Asignar secuencialmente
        $brocheActual = 0;
        $importeAcumulado = 0;

        foreach ($grupos as $grupo) {
            if ($brocheActual < $cantidadBroches - 1 && $importeAcumulado >= $topePorBroche) {
                $brocheActual++;
                $importeAcumulado = 0;
            }

            foreach ($grupo['items'] as $registro) {
                $registro->num_broche = $broches[$brocheActual]['numero'];
                $importe = (float) str_replace(',', '.', $registro->importe);
                $broches[$brocheActual]['importe'] += $importe;
                $broches[$brocheActual]['items'][] = $registro;
            }

            $importeAcumulado += $grupo['importe'];
        }

        // Paso 5: Total final
        $totalFinal = 0;
        foreach ($broches as $broche) {
            $totalFinal += $broche['importe'];
        }

        // Paso 6: Verificar duplicados
        $idsAsignados = [];
        foreach ($broches as $broche) {
            foreach ($broche['items'] as $r) {
                if (in_array($r->id, $idsAsignados)) {
                    Log::warning("Registro duplicado: ID {$r->id}");
                }
                $idsAsignados[] = $r->id;
            }
        }

        return [
            'broches'            => $broches,
            'registrosFiltrados' => $registrosFiltrados,
            'total'              => $totalFinal
        ];
    }



    public function guardarDistribucionBrochess($registrosFiltrados, $impuesto)
    {
        $usuarioId = auth('api')->id();
        try {
            foreach ($registrosFiltrados as $registro) {
                $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
                $modelo::query()
                    ->where('id', $registro->id)
                    ->update(['num_broche' => $registro->num_broche, 'armado' => $usuarioId]);
            }
        } catch (\Exception $e) {
            throw $e; // Propaga el error al controlador
        }
    }

    //Arma un broche especial (VENCIDA o FUERA_BROCHE) por período.
    //No divide por importe: todas las boletas del motivo y período van al mismo broche.
    public function armarBrocheEspecial($anio, $mes, $impuesto, $motivo)
    {
        $motivo = strtoupper(trim((string) $motivo));

        if (!in_array($motivo, ['VENCIDA', 'FUERA_BROCHE'], true)) {
            throw new \Exception('Motivo de broche especial no válido.');
        }

        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);

        $registros = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->where('origen_carga', $motivo)
            ->where(function ($q) {
                $q->whereNull('bajado')->orWhere('bajado', '!=', 'S');
            })
            ->get();

        if ($registros->isEmpty()) {
            return [
                'status' => 'success',
                'num_broche' => null,
                'cantidad' => 0,
                'total' => 0,
                'message' => 'No hay boletas para armar con ese motivo.',
            ];
        }

        $prefijo = $motivo === 'VENCIDA' ? 'VENCIDAS' : 'FUERA BROCHE';

        // Si ya existe un broche especial no bajado para el período, se reutiliza su etiqueta.
        $etiquetaExistente = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->where('origen_carga', $motivo)
            ->whereNotNull('num_broche')
            ->where(function ($q) {
                $q->whereNull('bajado')->orWhere('bajado', '!=', 'S');
            })
            ->value('num_broche');

        if ($etiquetaExistente) {
            $etiqueta = $etiquetaExistente;
        } else {
            // Numerar a partir de los broches especiales ya bajados.
            $etiquetasBajadas = $modelo::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                ->where('origen_carga', $motivo)
                ->where('bajado', 'S')
                ->whereNotNull('num_broche')
                ->pluck('num_broche');

            $maximo = 0;
            foreach ($etiquetasBajadas as $etiquetaBajada) {
                if (preg_match('/N°(\d+)/', $etiquetaBajada, $coincidencias)) {
                    $maximo = max($maximo, (int) $coincidencias[1]);
                }
            }

            $etiqueta = $prefijo . ' - N°' . ($maximo + 1);
        }

        $usuarioId = auth('api')->id();

        foreach ($registros as $registro) {
            $modelo::where('id', $registro->id)->update([
                'num_broche' => $etiqueta,
                'armado' => $usuarioId,
            ]);
        }

        $total = round($registros->sum(function ($registro) {
            return (float) str_replace(',', '.', $registro->importe);
        }), 2);

        return [
            'status' => 'success',
            'num_broche' => $etiqueta,
            'cantidad' => $registros->count(),
            'total' => $total,
        ];
    }

    //Este servicio guarda el valor "salas" en la columna num_broche de tgi_carga
    // SOLO PARA REGISTROS QUE TENGAN FOLIOS 50000 EN ADELANTE
    //Si el registro está bajado en "S", lo descartamos
    public function guardarDistribucionBrocheSALAS($anio, $mes, $impuesto)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);

        $registros = $this->aplicarFiltroOrigenComun(
            $modelo::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
        )->get();

        $registrosFiltrados = $registros->filter(function ($registro) {
            $compartidos = json_decode($registro->compartidos, true);

            if (!is_array($compartidos)) return false;

            if (strtoupper(trim((string) ($registro->bajado ?? ''))) === 'S') {
                return false;
            }

            // Los registros INACTIVOS no van al broche de Salas
            if (!self::esRegistroActivoParaBroche($registro)) {
                return false;
            }

            foreach ($compartidos as $item) {
                // Incluir si comparte algún folio de Salas
                if (isset($item['folio']) && self::esFolioSalas($item['folio'])) {
                    return true;
                }
            }

            return false;
        });

        try {
            $usuarioId = auth('api')->id();
            foreach ($registrosFiltrados as $registro) {
                $modelo::where('id', $registro->id)
                    ->update(['num_broche' => 'salas', 'controlado' => $usuarioId]);
            }
        } catch (\Exception $e) {
            Log::error('Error al actualizar num_broche: ' . $e->getMessage());
            throw $e;
        }

        return true;
    }

    public function guardarDistribucionBrocheSeguirPagando($anio, $mes, $impuesto)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);

        $registros = $this->aplicarFiltroOrigenComun(
            $modelo::where('periodo_anio', $anio)
                ->where('periodo_mes', $mes)
                ->with('padron')
        )->get();

        $registrosFiltrados = $registros->filter(function ($registro) {
            // Descartar si ya fue bajado
            if (isset($registro->bajado) && $registro->bajado === 'S') {
                return false;
            }

            $padron = $registro->padron;
            if (!$padron) {
                return false;
            }

            return strtoupper($padron->estado ?? '') === 'INACTIVO'
                && strtoupper($padron->administra ?? '') === 'L'
                && strtoupper($padron->seguir_pagando ?? '') === 'S';
        });
        //Log::info('estos son los registros', [$registrosFiltrados]);
        //dd('hola');

        try {
            $usuarioId = auth('api')->id();
            foreach ($registrosFiltrados as $registro) {
                $modelo::where('id', $registro->id)
                    ->update(['num_broche' => 'SP', 'controlado' => $usuarioId]);
            }
        } catch (\Exception $e) {
            Log::error('Error al actualizar num_broche seguir pagando: ' . $e->getMessage());
            throw $e;
        }

        return true;
    }

    /* //Funcion que modifcia el bajado eN "S" de todos los registros de tgi_carga que tengan num_broche tenga un numero asignado y por anio y mes dados. Devueve men
    public function modificarBajadoService($anio, $mes, $impuesto)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $registros = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->whereNotNull('num_broche')
            ->get();


        foreach ($registros as $registro) {
            $registro->bajado = "S";
            $registro->save();
        }
    } */

    //Este servicio modifica el estado (actvio/inactivo) de un registro en tgi_carga
    //Si se pasa a inactivo, se elimina el num_broche asignado
    //Si se pasa a activo, se debe GENERAR NUEVAMENTE EL BROCHE
    public function modificarEstado($id, $estado, $impuesto)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $registro = $modelo::findOrFail($id);

        $compartidos = json_decode($registro->compartidos ?? '[]', true);

        //Si el estado es INACTIVO, eliminar num_broche
        if ($estado === 'INACTIVO') {
            $registro->num_broche = null;
        }

        // Persistir el estado en el campo propio del registro de carga
        $registro->estado = $estado;

        if (is_array($compartidos)) {
            foreach ($compartidos as &$item) {
                if (isset($item['folio'])) {
                    $item['estado'] = $estado;
                }
            }

            $registro->compartidos = json_encode($compartidos);
        }

        $registro->save();
    }

    public function eliminarRegistro($id, $impuesto)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $registro = $modelo::find($id);
        $registro->delete();
    }

    public function obtenerModeloCargaPorImpuesto($impuesto)
    {
        $map = [
            'tgi'  => Tgi_carga::class,
            'agua' => Agua_carga::class,
            'gas'  => Gas_carga::class,
            'api'  => Api_carga::class,
        ];

        if (!isset($map[$impuesto])) {
            throw new \Exception("Impuesto no válido");
        }

        return $map[$impuesto];
    }

    /**
     * Aplica el filtro de período (año y mes) cuando ambos valores están disponibles.
     */
    private function aplicarFiltroPeriodo($query, $anio, $mes)
    {
        if ($anio !== null && $anio !== '' && $mes !== null && $mes !== '') {
            $query->where('periodo_anio', $anio)
                ->where('periodo_mes', $mes);
        }

        return $query;
    }

    /**
     * Obtiene los broches pendientes de control para el impuesto y período indicados.
     */
    public function SinControlar($impuesto, $anio = null, $mes = null)
    {
        // Log::info($impuesto);
        $modelo = $this->obtenerModeloCargaPorImpuesto($impuesto);
        $query = $modelo::select('num_broche', 'fecha_vencimiento')
            ->where('bajado', 'N');

        $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);

        return $query->distinct()->get();
    }

    public function obtenerModeloPadronPorImpuesto($impuesto)
    {
        $map = [
            'tgi'  => Tgi_padron::class,
            'agua' => Agua_padron::class,
            'gas'  => Gas_padron::class,
            'api'  => Api_padron::class,
        ];

        if (!isset($map[$impuesto])) {
            throw new \Exception("Impuesto no válido");
        }

        return $map[$impuesto];
    }



    /**
     * Rechaza un broche del impuesto indicado.
     * Si se informan año y mes, la actualización se limita a ese período; de lo contrario
     * se conserva el criterio anterior por fecha (agua) o por mes de vencimiento (tgi).
     */
    public function gasRechazar($datos)
    {
        //Log::info($datos);
        //dd('hola');
        $modelo = $this->obtenerModeloCargaPorImpuesto($datos['impuesto']);
        $anio = $datos['anio'] ?? null;
        $mes = $datos['mes'] ?? null;
        // El período distingue broches con el mismo número en distintos meses.
        $tienePeriodo = $anio !== null && $anio !== '' && $mes !== null && $mes !== '';

        if ($this->esBrocheEspecial($datos['numero_broche'] ?? null)) {
            $query = $modelo::where('num_broche', $datos['numero_broche']);
            $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);

            $query->update(['num_broche' => null]);
            return response()->json(['message' => 'Broche especial rechazado correctamente'], 200);
        }

        if ($datos['impuesto'] === 'api' || $datos['impuesto'] === 'gas') {
            $query = $modelo::where('fecha_vencimiento', $datos['fecha_vencimiento']);
            $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);

            $query->update(['num_broche' => null]);
            return response()->json(['message' => 'Gas rechazado correctamente'], 200);
        } elseif ($datos['impuesto'] === 'agua') {
            $query = $modelo::where('num_broche', $datos['numero_broche']);

            if ($tienePeriodo) {
                $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);
            } else {
                // Compatibilidad: sin período se conserva el criterio anterior por fecha.
                $query->where('fecha_vencimiento', $datos['fecha_vencimiento']);
            }

            $query->update(['num_broche' => null]);
            return response()->json(['message' => 'Gas rechazado correctamente'], 200);
        } elseif ($datos['impuesto'] === 'tgi') {
            $query = $modelo::where('num_broche', $datos['numero_broche']);

            if ($tienePeriodo) {
                $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);
            } else {
                // Compatibilidad: sin período se conserva el criterio anterior por mes de vencimiento.
                $fecha = Carbon::parse($datos['fecha_vencimiento']);
                $query->whereBetween('fecha_vencimiento', [
                    $fecha->copy()->startOfMonth(),
                    $fecha->copy()->endOfMonth(),
                ]);
            }

            $query->update(['num_broche' => null]);
            return response()->json(['message' => 'Rechazado correctamente'], 200);
        }
    }

    /**
     * Marca como bajado un broche del impuesto y registra el usuario que lo controló.
     * Si se informan año y mes, la actualización se limita a ese período para no afectar
     * broches con el mismo número pertenecientes a otros meses.
     */
    public function gasBajado($datos)
    {
        $modelo = $this->obtenerModeloCargaPorImpuesto($datos['impuesto']);
        $usuarioId = auth('api')->id();
        $anio = $datos['anio'] ?? null;
        $mes = $datos['mes'] ?? null;
        // El período distingue broches con el mismo número en distintos meses.
        $tienePeriodo = $anio !== null && $anio !== '' && $mes !== null && $mes !== '';

        if ($this->esBrocheEspecial($datos['numero_broche'] ?? null)) {
            $query = $modelo::where('num_broche', $datos['numero_broche']);
            $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);

            $query->update(['bajado' => 'S', 'controlado' => $usuarioId]);
            return response()->json(['message' => 'Broche especial bajado correctamente'], 200);
        }

        if ($datos['impuesto'] === 'api' || $datos['impuesto'] === 'gas') {
            $query = $modelo::where('fecha_vencimiento', $datos['fecha_vencimiento'])
                ->where('num_broche', '!=', null);
            $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);

            $query->update(['bajado' => 'S', 'controlado' => $usuarioId]);
            return response()->json(['message' => 'Gas bajado correctamente'], 200);
        } elseif ($datos['impuesto'] === 'agua' || $datos['impuesto'] === 'tgi') {
            $query = $modelo::where('num_broche', '!=', null)
                ->where('num_broche', $datos['numero_broche']);

            if ($tienePeriodo) {
                $query = $this->aplicarFiltroPeriodo($query, $anio, $mes);
            } else {
                // Compatibilidad: sin período se conserva el criterio anterior por mes de vencimiento.
                $fecha = Carbon::parse($datos['fecha_vencimiento']);
                $query->whereBetween('fecha_vencimiento', [
                    $fecha->copy()->startOfMonth(),
                    $fecha->copy()->endOfMonth(),
                ]);
            }

            $query->update(['bajado' => 'S', 'controlado' => $usuarioId]);
            return response()->json(['message' => 'Gas bajado correctamente'], 200);
        }
    }
}
