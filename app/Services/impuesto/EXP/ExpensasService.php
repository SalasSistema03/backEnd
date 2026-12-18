<?php

namespace App\Services\impuesto\EXP;

use App\Models\impuesto\Bancos;
use App\Models\impuesto\Exp_edificio;
use App\Models\impuesto\Exp_Unidades;
use App\Models\impuesto\Exp_unidades_sys;
use App\Models\impuesto\Exp_unidades_seguir_pagando;
use App\Models\impuesto\Exp_administrador_consorcio;
use App\Models\impuesto\Exp_broche;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Exception;
use Illuminate\Support\Facades\Log;

class ExpensasService
{
    public function getPadronUnidadesService(): array
    {
        $unidades = Exp_unidades_sys::all();
        $this->adjuntarSeguirPagando($unidades);

        // Normaliza los índices después del ordenamiento para serializar la colección como un arreglo JSON.
        $edificios = Exp_edificio::all()->sortBy('nombre_consorcio')->values();

        $unidadesPadron = Exp_Unidades::all();
        $administradores = Exp_administrador_consorcio::all();

        // Agrupamos por id_casa directamente en la colección
        $unidadesPadronByCasa = $unidadesPadron->groupBy('id_casa');

        return [
            'unidades'                  => $unidades,
            'edificios'                 => $edificios,
            'unidades_padron_by_casa'   => $unidadesPadronByCasa,
            'administradores'           => $administradores,
        ];
    }

    public function filtrarUnidadesCompleto(string $search, array $filtros): array
    {
        // Construye la consulta base para aplicar los filtros de forma condicional.
        $query = Exp_unidades_sys::query();

        // Aplica el estado solo cuando se selecciona una de las opciones de forma exclusiva.
        $activos = in_array('ACTIVO', $filtros, true);
        $inactivos = in_array('INACTIVO', $filtros, true);

        if ($activos && !$inactivos) {
            $query->where('estado', '=', 'Activo');
        } elseif (!$activos && $inactivos) {
            $query->where('estado', '=', 'Inactivo');
        }

        // Limita la consulta a los códigos de administración seleccionados.
        $adminFilters = array_values(array_intersect($filtros, ['L', 'P', 'I']));
        if (!empty($adminFilters)) {
            $query->whereIn('administra', $adminFilters);
        }

        // Busca el texto en los campos que identifican una unidad y su estado.
        if ($search !== '') {
            $needle = "%{$search}%";
            $query->where(function ($q) use ($needle) {
                $q->where('folio', 'like', $needle)
                    ->orWhere('casa', 'like', $needle)
                    ->orWhere('ubicacion', 'like', $needle)
                    ->orWhere('comision', 'like', $needle)
                    ->orWhere('administra', 'like', $needle)
                    ->orWhere('estado', 'like', $needle);
            });
        }

        // Ejecuta la consulta después de aplicar los filtros y ordena por folio.
        $unidades = $query->orderBy('folio')->get();
        $this->adjuntarSeguirPagando($unidades);

        // Carga los catálogos que el frontend necesita para mostrar filtros y relaciones.
        $edificios = Exp_edificio::orderBy('nombre_consorcio', 'ASC')->get();
        $administradores = Exp_administrador_consorcio::all();

        // Indexa los administradores por ID para facilitar su búsqueda en la respuesta.
        $adminsById = $administradores->keyBy('id');

        $unidadesPadron = Exp_Unidades::all();
        $unidadesPadronByCasa = $unidadesPadron->groupBy('id_casa');

        return [
            'unidades'                  => $unidades,
            'edificios'                 => $edificios,
            'administradores'           => $administradores,
            'admins_by_id'              => $adminsById,
            'unidades_padron_by_casa'   => $unidadesPadronByCasa,
        ];
    }


    /**
     * Guarda las unidades del padrón y actualiza su estado en una única transacción.
     *
     * @param array $data Datos de la carga masiva, incluyendo casa, edificio, estado y unidades.
     * @return void
     * @throws \Throwable Si alguna operación falla y la transacción debe revertirse.
     */
    public function completarCargaUnidadesService(array $data): void
    {
        $repetir   = $data['repetir'];
        $idCasa    = $data['id'];
        $edificio  = $data['edificio'];
        $estadoSys = $data['estado'];

        DB::beginTransaction();

        try {
            foreach ($repetir as $rep) {
                $payload = [
                    'id_casa'       => $idCasa,
                    'id_edificio'   => $edificio,
                    'piso'          => $rep['piso'] ?? null,
                    'depto'         => $rep['depto'] ?? null,
                    'unidad'        => $rep['unidad'] ?? null,
                    'tipo'          => $rep['tipo'] ?? null,
                    'observaciones' => $rep['comentario'] ?? null,
                    'estado'        => $rep['estado'] ?? null,
                ];

                // Reutiliza el registro existente cuando llega su ID; si no, crea una nueva unidad.
                if (isset($rep['id']) && $rep['id']) {
                    Exp_unidades::where('id', $rep['id'])->update($payload);
                } else {
                    Exp_unidades::create($payload);
                }
            }
            // Sincroniza el estado en exp_unidades_sys para la misma casa.
            Exp_unidades_sys::where('casa', $idCasa)->update([
                'estado' => $estadoSys,
            ]);

            $seguirPagando = $estadoSys === 'Inactivo' && !empty($data['seguir_pagando']);
            // Persiste la continuidad de pago en tabla dedicada para que no se pierda al actualizar el padrón.
            Exp_unidades_seguir_pagando::updateOrCreate(
                ['id_casa' => $idCasa],
                [
                    'seguir_pagando'      => $seguirPagando,
                    'folio_seguir_pagando' => $seguirPagando ? ($data['folio_seguir_pagando'] ?? null) : null,
                ]
            );

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            // Propaga el error para que el controlador informe el fallo al cliente.
            throw $e;
        }
    }

    /**
     * Adjunta seguir_pagando y folio_seguir_pagando desde exp_unidades_seguir_pagando a cada unidad.
     *
     * @param \Illuminate\Support\Collection $unidades Colección de unidades de exp_unidades_sys.
     * @return void
     */
    private function adjuntarSeguirPagando($unidades): void
    {
        $seguirPagandoPorCasa = Exp_unidades_seguir_pagando::all()->keyBy('id_casa');
        $unidades->transform(function ($u) use ($seguirPagandoPorCasa) {
            $reg = $seguirPagandoPorCasa->get($u->casa);
            $u->seguir_pagando = $reg ? (bool) $reg->seguir_pagando : false;
            $u->folio_seguir_pagando = $reg ? $reg->folio_seguir_pagando : null;
            return $u;
        });
    }

    public function eliminarUnidadService(int $id)
    {
        Exp_unidades::where('id', $id)->delete();
    }

    /**
     * Busca un folio en exp_unidades_sys y devuelve sus coincidencias (casa, vencimiento y estado).
     *
     * @param string $folio Número de folio a consultar.
     * @return array{exists: bool, registros: \Illuminate\Support\Collection}
     */
    public function buscarFolioUnidadService(string $folio): array
    {
        $registros = Exp_unidades_sys::where('folio', trim($folio))
            ->get(['casa', 'vencimiento', 'estado']);

        return [
            'exists'    => $registros->isNotEmpty(),
            'registros' => $registros,
        ];
    }



    // Operaciones de consulta, creación, actualización y eliminación de broches.
    /**
     * Obtiene los catálogos y broches de expensas para un período dado, con filtro opcional de búsqueda.
     *
     * @param int|null $mes Mes del vencimiento a consultar (por defecto el mes actual).
     * @param int|null $anio Año del vencimiento a consultar (por defecto el año actual).
     * @param string|null $busqueda Término opcional para filtrar por folio o tipo de unidad.
     * @return array Arreglo con edificios, empresas, broches y período actual.
     */
    public function getBrochesService(?int $mes = null, ?int $anio = null, ?string $busqueda = null): array
    {
        // Usa el período actual cuando la consulta no recibe mes o año.
        $mes = $mes ?? now()->month;
        $anio = $anio ?? now()->year;
        $terminoBusqueda = trim((string) $busqueda);

        $edificios = Exp_edificio::all();
        $empresas = Exp_administrador_consorcio::orderBy('nombre', 'asc')->get();

        // Consulta la conexión mysql9 con el período recibido o con el período actual.
        $query = DB::connection('mysql9')
            ->table('exp_broche')
            ->leftJoin('exp_unidades', 'exp_broche.unidad', '=', 'exp_unidades.id')
            ->leftJoin('exp_edificios', 'exp_unidades.id_edificio', '=', 'exp_edificios.id')
            // El administrador se toma del edificio para reflejar el actual y no el guardado en el broche.
            ->leftJoin('exp_administrador_consorcio', 'exp_edificios.id_administrador_consorcio', '=', 'exp_administrador_consorcio.id')
            ->leftJoin('exp_unidades_sys', 'exp_unidades.id_casa', '=', 'exp_unidades_sys.casa')
            ->select(
                'exp_broche.*',
                'exp_broche.id as id_broche',
                'exp_broche.vencimiento as vencimientobroche',
                'exp_unidades.*',
                'exp_unidades.id as id_unidad',
                'exp_administrador_consorcio.*',
                'exp_administrador_consorcio.id as id_administra',
                'exp_edificios.*',
                'exp_edificios.id as id_edificio',
                'exp_unidades_sys.*',
                'exp_unidades_sys.id as id_unidades_sys'
            )
            ->whereMonth('exp_broche.vencimiento', $mes)
            ->whereYear('exp_broche.vencimiento', $anio);

        // Aplica el filtro de búsqueda sobre folio o tipo de unidad solo cuando el término no es vacío.
        if ($terminoBusqueda !== '') {
            $like = '%' . $terminoBusqueda . '%';
            $query->where(function ($subQuery) use ($like) {
                $subQuery->where('exp_unidades_sys.folio', 'LIKE', $like)
                    ->orWhere('exp_unidades.tipo', 'LIKE', $like);
            });
        }

        $broches = $query->get();

        // Devuelve los catálogos, broches y período para que el controlador arme la respuesta.
        return [
            'edificios' => $edificios,
            'empresas'  => $empresas,
            'broches'   => $broches,
            'periodo_actual' => [
                'mes' => $mes,
                'anio' => $anio
            ]
        ];
    }


    public function buscarUnidadesParaBroche(array $filtros)
    {
        $mes = $filtros['mes'] ?? null;
        $anio = $filtros['anio'] ?? null;

        $query = Exp_unidades_sys::join('exp_unidades', 'exp_unidades_sys.casa', '=', 'exp_unidades.id_casa')
            ->join('exp_edificios', 'exp_unidades.id_edificio', '=', 'exp_edificios.id')
            ->join('exp_administrador_consorcio', 'exp_edificios.id_administrador_consorcio', '=', 'exp_administrador_consorcio.id');

        $columnas = [
            'exp_unidades_sys.id as id_unidades_sys',
            'exp_unidades_sys.folio',
            // Se expone el estado para resaltar visualmente las unidades inactivas en la carga de broches.
            'exp_unidades_sys.estado as estado',
            'exp_unidades.id as id_unidad',
            'exp_unidades.unidad',
            'exp_unidades.piso',
            'exp_unidades.depto',
            'exp_edificios.id as id_edificio',
            'exp_edificios.direccion as direccion_edificio',
            'exp_edificios.altura as altura_edificio',
            'exp_edificios.nombre_consorcio',
            'exp_administrador_consorcio.id as id_administrador',
            'exp_administrador_consorcio.nombre',
        ];

            // Si llega mes y año, traemos el broche ya cargado para ese período (si existe).
            if ($mes && $anio) {
                $query->leftJoin('exp_broche', function ($join) use ($mes, $anio) {
                    $join->on('exp_broche.unidad', '=', 'exp_unidades.id')
                        ->whereMonth('exp_broche.vencimiento', $mes)
                        ->whereYear('exp_broche.vencimiento', $anio);
                });

                $columnas = array_merge($columnas, [
                    'exp_broche.id as broche_id',
                    'exp_broche.vencimiento as broche_vencimiento',
                    'exp_broche.periodo as broche_periodo',
                    'exp_broche.anio as broche_anio',
                    'exp_broche.extraordinaria as broche_extraordinaria',
                    'exp_broche.ordinaria as broche_ordinaria',
                    'exp_broche.redondeo as broche_redondeo',
                    'exp_broche.total as broche_total',
                ]);
            }

        $query->select($columnas);

        $query->when($filtros['empresa'] ?? null, function ($q, $empresa) {
            $q->where('exp_unidades_sys.id_empresa', $empresa);
        });

        $query->when($filtros['folio'] ?? null, function ($q, $folio) {
            $q->where('exp_unidades_sys.folio', $folio);
        });

        $query->when($filtros['edificio'] ?? null, function ($q, $edificio) {
            $q->where('exp_edificios.id', $edificio);
        });

        $query->when($filtros['administrador'] ?? null, function ($q, $administrador) {
            $q->where('exp_administrador_consorcio.id', $administrador);
        });

        return $query->get();
    }


    public function guardarBrocheExpensa(array $data)
    {
        // Carbon interpreta la fecha y expone sus componentes sin depender de separadores textuales.
        $fechaVencimiento = Carbon::parse($data['vencimiento']);
        $anioNuevo = $fechaVencimiento->year;
        $mesNuevo = $fechaVencimiento->month;

        // Comprueba la existencia de un broche para la misma unidad y período sin cargar registros completos.
        $existeDuplicado = Exp_broche::where('unidad', $data['id_unidad'])
            ->whereYear('vencimiento', $anioNuevo)
            ->whereMonth('vencimiento', $mesNuevo)
            ->exists();

        if ($existeDuplicado) {
            // El controlador puede traducir este conflicto de duplicidad a una respuesta HTTP 409.
            throw new Exception('Esta unidad ya se encuentra cargada para este mes y año.', 409);
        }

        // Persiste el broche solo después de comprobar que no existe otro para el período.
        return Exp_broche::create([
            'vencimiento'    => $data['vencimiento'],
            'extraordinaria' => $data['importe_extraordinaria'],
            'ordinaria'      => $data['importe_ordinaria'],
            'redondeo'       => $data['importe_redondeo'] ?? 0,
            'total'          => $data['total'],
            'periodo'        => $data['periodo'],
            'anio'           => $data['anio'],
            'unidad'         => $data['id_unidad'],
            'administra'     => $data['id_administrador'],
        ]);
    }


    public function eliminarBroche(int $id)
    {
        // Consulta mysql9 de forma explícita para localizar el broche solicitado.
        $broche = DB::connection('mysql9')->table('exp_broche')->where('id', $id)->first();

        if (!$broche) {
            throw new Exception('El broche no existe o ya fue eliminado.', 404);
        }

        // Elimina el registro únicamente después de confirmar que existe.
        return DB::connection('mysql9')->table('exp_broche')->where('id', $id)->delete();
    }










    /**
     * Obtiene los datos de broches de expensas para generar el PDF, filtrando por período y opcionalmente por administrador o consorcio.
     *
     * @param  int|string       $mes            Mes de vencimiento a consultar.
     * @param  int|string       $anio           Año de vencimiento a consultar.
     * @param  int|string|null  $administrador  ID del administrador de consorcio (opcional).
     * @param  int|string|null  $consorcio      ID del edificio/consorcio (opcional).
     * @return \Illuminate\Support\Collection Broches enriquecidos con los datos asociados para el PDF.
     */
    public function obtenerDatosBrochePdf($mes, $anio, $administrador = null, $consorcio = null)
    {
        return DB::connection('mysql9')->table('exp_broche')
            ->leftJoin('exp_unidades', 'exp_broche.unidad', '=', 'exp_unidades.id')
            ->leftJoin('exp_edificios', 'exp_unidades.id_edificio', '=', 'exp_edificios.id')
            // El administrador se toma del edificio para reflejar el actual y no el guardado en el broche.
            ->leftJoin('exp_administrador_consorcio', 'exp_edificios.id_administrador_consorcio', '=', 'exp_administrador_consorcio.id')
            ->leftJoin('exp_unidades_sys', 'exp_unidades.id_casa', '=', 'exp_unidades_sys.casa')
            ->leftJoin('exp_unidades_seguir_pagando', 'exp_unidades.id_casa', '=', 'exp_unidades_seguir_pagando.id_casa')
            ->select(
                'exp_unidades_sys.folio',
                'exp_unidades_sys.comision',
                'exp_unidades_sys.estado as estado_unidad',
                'exp_unidades_seguir_pagando.seguir_pagando',
                'exp_unidades_seguir_pagando.folio_seguir_pagando',
                'exp_broche.*',
                'exp_administrador_consorcio.*',
                'exp_edificios.*',
                'exp_edificios.id as id_edificio',
                'exp_edificios.direccion as direccion_edificio',
                'exp_edificios.altura as altura_edificio',
                'exp_administrador_consorcio.direccion as direccion_administra',
                'exp_administrador_consorcio.altura as altura_administra',
                // Alias explícitos para evitar colisión de CUIT entre administrador y edificio.
                'exp_administrador_consorcio.cuit as administrador_cuit',
                'exp_edificios.cuit as edificio_cuit',
                'exp_edificios.titular as edificio_titular',
                // Alias consumido por la plantilla del PDF para distinguir el dato del edificio.
                'exp_edificios.tipo_cuenta as edificio_tipo_cuenta',
                'exp_unidades.piso',
                'exp_unidades.depto',
                'exp_unidades.observaciones',
                // Se selecciona al final para que este alias prevalezca ante cualquier columna homónima de los wildcards anteriores.
                'exp_unidades.id_casa'
            )
            ->whereMonth('exp_broche.vencimiento', $mes)
            ->whereYear('exp_broche.vencimiento', $anio)
            // Agrega el filtro del administrador solo cuando se recibe un valor.
            ->when($administrador, function ($query) use ($administrador) {
                return $query->where('exp_administrador_consorcio.id', $administrador);
            })
            // Agrega el filtro del consorcio (edificio) solo cuando se recibe un valor.
            ->when($consorcio, function ($query) use ($consorcio) {
                return $query->where('exp_edificios.id', $consorcio);
            })
            ->orderBy('exp_administrador_consorcio.id')
            ->orderBy('exp_edificios.id')
            ->orderBy('exp_unidades_sys.folio')
            ->get();
    }



    public function actualizarBroche($id, array $datos)
    {
        // Confirma que el broche exista antes de intentar actualizarlo.
        $broche = DB::connection('mysql9')->table('exp_broche')->where('id', $id)->first();

        if (!$broche) {
            throw new \Exception("El broche con ID {$id} no fue encontrado.");
        }

        // Traduce los nombres del payload del frontend a las columnas persistidas del broche.
        DB::connection('mysql9')->table('exp_broche')
            ->where('id', $id)
            ->update([
                'vencimiento' => $datos['vencimiento'],
                'periodo'     => $datos['periodo'],
                'anio'        => $datos['anio'],
                'extraordinaria' => $datos['importe_extraordinaria'],
                'ordinaria'      => $datos['importe_ordinaria'],
                'redondeo'       => $datos['importe_redondeo'] ?? $broche->redondeo,
                'total'          => $datos['total']
            ]);

        return true;
    }

    public function obtenerBancosService()
    {
        $bancos = Bancos::all();
        return $bancos;
    }
}
