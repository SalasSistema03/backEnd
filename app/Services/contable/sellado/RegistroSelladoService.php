<?php

namespace App\Services\contable\sellado;

use App\Models\At_cl\Usuario;
use Illuminate\Support\Facades\DB;
use App\Models\Contable\Sellado\Registro_sellado;
use App\Services\contable\sellado\ValorGastoAdminitrativoService;
use App\Services\contable\sellado\ValorHojaService;
use App\Services\contable\sellado\ValorSelladoService;
use App\Services\contable\sellado\ValorDatosRegistralesService;
use App\Services\contrato\InquilinoContratoService;
use App\Models\contable\sellado\Valor_registro_extra;
use Illuminate\Support\Facades\Log;
use App\Models\Proceso\Proceso_propiedad;
use App\Models\At_cl\Empresas_propiedades;

/**
 * Calcula, guarda y precarga registros de sellado y centraliza los valores de
 * cálculo (gasto administrativo, hoja, sellado y datos registrales).
 */
class RegistroSelladoService
{

    /**
     * @param  InquilinoContratoService|null  $inquilinoContratoService  Resolver
     *                                                                    del nombre del inquilino por folio+empresa; opcional para no romper instanciaciones manuales (se resuelve por contenedor si es null).
     */
    public function __construct(
        protected ValorGastoAdminitrativoService $valorGastoAdminitrativo,
        protected ValorHojaService $valorHoja,
        protected ValorSelladoService $valorSellado,
        protected ValorDatosRegistralesService $valorDatosRegistrales,
        protected DatosCalculoService $datosCalculoService,
        protected ?InquilinoContratoService $inquilinoContratoService = null
    ) {}

    /**
     * Obtiene el resolver de inquilinos, instanciándolo por contenedor si no se inyectó.
     */
    private function inquilinoContratoService(): InquilinoContratoService
    {
        return $this->inquilinoContratoService ??= app(InquilinoContratoService::class);
    }


    //Este metodo a parte de todos lo registros de sellado - se encarga de mostrar los datos de calculo
    public function getRegistroSellado(): array
    {

        return [
            'registros' => $this->getRegistroSelladoOrenados(),
            'configuracion' => [
                'valores_datos_registrales' => $this->datosCalculoService->getAllValorDatosRegistrales(),
                'valores_gasto_administrativo' => $this->datosCalculoService->getAllValorGastoAdministrativo(),
                'valores_hoja' => $this->datosCalculoService->getAllValorHoja(),
                'valores_sellado' => $this->datosCalculoService->getAllValorSellado(),
                'valor_registro_extra' => $this->datosCalculoService->getValorRegistroExtra(),
            ]
        ];
    }

    protected function getRegistroSelladoOrenados(): array
    {
        // IMPORTANTE: El 'id' debe estar presente para que Laravel pueda unir las tablas
        return Registro_sellado::with('usuario')
            ->where('mostrar', 1)
            ->where('finalizado' ,'!=', '1') // Filtra solo los registros donde mostrar = 1
            ->orderBy('id_registro_sellado', 'desc')
            ->get()
            ->toArray();
    }


    public function calcularSellado(array $data)
    {
        //Log::info('Datos recibidos para calcular sellado: ' . json_encode($data));
        // 1. Extraer valores con valores por defecto
        $monto_documento = $data['monto_documento'] ?? 0;
        $monto_contrato  = $data['monto_contrato'] ?? 0;
        $cantidad_meses  = $data['cantidad_meses'] ?? 0;
        $monto_alquiler  = $data['monto_alquiler'] ?? 0;

        // 2. Ejecutar cálculos internos
        $gasto_adm_calc = $this->calculateGastoAdministrativo(
            $monto_alquiler,
            $monto_documento,
            $data['tipo_contrato'],
            $cantidad_meses
        );

         $gasto_adm_calc2 = Registro_sellado::where('folio', $data['folio'])
            ->where('empresa', $data['empresa'])
            ->orderBy('id_registro_sellado', 'desc')
            ->get('gasto_administrativo')
            ->first();

        $prop_alq_calc = $this->proporcional_alquiler(
            $monto_alquiler,
            $monto_documento,
            $data['fecha_inicio']
        );

        $sellado_calc = $this->sellado(
            $cantidad_meses,
            $monto_alquiler,
            $data['tipo_contrato'],
            $data['hojas'],
            $data['inq_prop'],
            $monto_contrato
        );

        $inf_calc = $this->valor_informe(
            $data['informe'],
            $data['cantidad_informes'],
            $monto_alquiler,
            $monto_documento
        );

        $monto_tipo_calc = $this->montoAlquilerComercialVivienda(
            $data['tipo_contrato'],
            $monto_alquiler
        );

        // 3. Retornar el array de resultados
        return [
            'folio'             => $data['folio'] ?? '',
            'nombre'            => $data['nombre'] ?? '',
            'cantidad_meses'    => $cantidad_meses,
            'monto_alquiler'    => $monto_alquiler,
            'monto_documento'   => $monto_documento,
            'monto_contrato'    => $monto_contrato,
            'hojas'             => $data['hojas'] ?? 0,
            'informe'           => $data['informe'] ?? 0,
            'cantidad_informes' => $data['cantidad_informes'] ?? 0,
            'tipo_contrato'     => $data['tipo_contrato'],
            'inq_prop'          => $data['inq_prop'],
            'fecha_inicio'      => $data['fecha_inicio'],
            'gasto_administrativo' => $gasto_adm_calc['g_adm'] ?? 0,
            'prop_alquiler'     => $prop_alq_calc['monto_alquiler'] ?? 0,
            'sellado'           => $sellado_calc['total_sellado_con_hojas'] ?? 0,
            'valor_informe'     => $inf_calc,
            'iva_gasto_adm'     => $gasto_adm_calc['iva_g_adm_o'] ?? 0,
            'monto_alquiler_comercial' => $monto_tipo_calc['monto_alquiler_comercial'] ?? 0,
            'monto_alquiler_vivienda'  => $monto_tipo_calc['monto_alquiler_vivienda'] ?? 0,
            'prop_doc'          => $prop_alq_calc['monto_documento'] ?? 0,
            'total_contrato'    => $sellado_calc['total_alquiler'] ?? 0,
            'fecha_carga'       => now()->toDateString(),
            'gasto_adm_calc2' => $gasto_adm_calc2->gasto_administrativo ?? 0,
            
        ];
    }

    /**
     * Guarda el sellado calculado, con dos vías de resolución del registro.
     *
     * Con `id_registro_sellado` (precargado) se actualiza exactamente ese
     * registro, previa validación: debe existir, coincidir en folio+empresa
     * con lo recibido y no ser un histórico (finalizado, o de un proceso en
     * "Reserva Caida"). Sin id se toma el elegible más reciente del
     * folio+empresa con el mismo criterio de histórico, o se crea uno
     * nuevo. Después, si el registro no tiene proceso dueño, se vincula a
     * un proceso de esa propiedad que todavía no tenga sellado.
     *
     * @param  array  $data  Datos del formulario: `folio`, `empresa` y los
     *                       campos para el cálculo; `resultado` (opcional)
     *                       pisa gasto_administrativo/iva_gasto_adm del
     *                       cálculo, e `id_registro_sellado` (opcional)
     *                       fuerza la actualización de ese registro.
     * @return Registro_sellado  Registro actualizado o creado.
     *
     * @throws \RuntimeException si faltan folio o empresa, si el id explícito
     *                            no existe, no coincide en folio+empresa o es
     *                            un histórico.
     */
    public function guardarSellado(array $data)
    {
        //Log::info('Datos recibidos para guardar sellado: ' . json_encode($data));
        //dd('hola');

        // Validación previa: sin folio o empresa el cálculo falla con error de
        // PHP; se responde con una excepción de negocio controlada.
        $folio = $data['folio'] ?? null;
        $empresa = $data['empresa'] ?? null;
        if ($folio === null || $folio === '' || $empresa === null || $empresa === '') {
            throw new \RuntimeException('Faltan datos obligatorios: folio y empresa.');
        }

        return DB::transaction(function () use ($data) {
            // Si viene el id precargado, se valida antes de calcular: debe ser
            // exactamente ese registro y con el mismo folio+empresa recibidos.
            $registroPorId = null;
            if (!empty($data['id_registro_sellado'])) {
                $registroPorId = Registro_sellado::find($data['id_registro_sellado']);

                if (!$registroPorId) {
                    throw new \RuntimeException(
                        "Registro de sellado no encontrado para id_registro_sellado {$data['id_registro_sellado']}."
                    );
                }

                if ((string) $registroPorId->folio !== (string) ($data['folio'] ?? '')
                    || (string) $registroPorId->empresa !== (string) ($data['empresa'] ?? '')) {
                    throw new \RuntimeException(
                        'El folio y/o la empresa del registro de sellado precargado no coinciden con los recibidos.'
                    );
                }

                // Regla de histórico: si el registro ya está finalizado, no se
                // altera (mismo criterio que procesarRegistroSellado). El usuario
                // debe volver a precargar el folio.
                if ((int) $registroPorId->finalizado === 1) {
                    throw new \RuntimeException(
                        'El registro de sellado ya está finalizado; vuelva a precargar el folio.'
                    );
                }

                // Descarte adicional: si el registro pertenece a un proceso cuyo
                // historial de estado de contrato está en "Reserva Caida"
                // (id_estado = 6), no se toca el histórico.
                $registroPorId->loadMissing('proceso.historialEstadoContrato');
                $historial = $registroPorId->proceso?->historialEstadoContrato;
                if ($historial !== null && (int) $historial->id_estado === 6) {
                    throw new \RuntimeException(
                        'El registro de sellado pertenece a un proceso en Reserva Caida; vuelva a precargar el folio.'
                    );
                }
            }

            // Primero obtenemos los resultados del cálculo para estar seguros de qué guardamos
            $resultados = $this->calcularSellado($data);

            // El nombre del inquilino se recalcula por folio+empresa al guardar;
            // si el resolver no encuentra valor se conserva el nombre recibido
            // en los datos (carga manual).
            $nombreResuelto = $this->inquilinoContratoService()
                ->resolverNombrePorFolioEmpresa($data['folio'] ?? null, $data['empresa'] ?? null);

            if ($nombreResuelto !== null && $nombreResuelto !== '') {
                $resultados['nombre'] = $nombreResuelto;
            }

            $gastoAdministrativo = $data['resultado']['gasto_administrativo']
                ?? $resultados['gasto_administrativo']
                ?? 0;

            //Llama el id del usuario actual
            $usuario_id = auth('api')->id();

            $datosGuardar = [
                'folio'                    => $resultados['folio'],
                'empresa'                  => $data['empresa'],
                'cantidad_informes'        => $resultados['cantidad_informes'],
                'cantidad_meses'           => $resultados['cantidad_meses'],
                'fecha_inicio'             => $resultados['fecha_inicio'],
                'gasto_administrativo'     => $gastoAdministrativo,
                'hojas'                    => $resultados['hojas'],
                'informe'                  => $resultados['informe'],
                'inq_prop'                 => $resultados['inq_prop'],
                'iva_gasto_adm'            => $data['resultado']['iva_gasto_adm']
                    ?? $resultados['iva_gasto_adm'],
                'monto_alquiler_comercial' => $resultados['monto_alquiler_comercial'],
                'monto_alquiler_vivienda'  => $resultados['monto_alquiler_vivienda'],
                'monto_contrato'           => $resultados['monto_contrato'],
                'monto_documento'          => $resultados['monto_documento'],
                'nombre'                   => $resultados['nombre'],
                'prop_alquiler'            => $resultados['prop_alquiler'],
                'prop_doc'                 => $resultados['prop_doc'],
                'sellado'                  => $resultados['sellado'],
                'tipo_contrato'            => $resultados['tipo_contrato'],
                'total_contrato'           => $resultados['total_contrato'],
                'valor_informe'            => $resultados['valor_informe'],
                'fecha_carga'              => $resultados['fecha_carga'],
                'usuario_id'               => $usuario_id,
                'mostrar'                  => 1,
                'finalizado'               => 0,
            ];

            if ($registroPorId) {
                // Precargado: se actualiza exactamente ese registro.
                $registroPorId->update($datosGuardar);
                $Registro_sellado = $registroPorId;
            } else {
                // Sin id: el elegible más reciente del folio+empresa, sin
                // pisar históricos finalizados ni registros de procesos en
                // "Reserva Caida" (historial_estado_contrato.id_estado = 6
                // del proceso vinculado). Sin elegible, se crea uno nuevo.
                $candidato = Registro_sellado::where('folio', $resultados['folio'])
                    ->where('empresa', $data['empresa'])
                    ->with('proceso.historialEstadoContrato')
                    ->orderByDesc('id_registro_sellado')
                    ->get()
                    ->first(function ($registro) {
                        if ($registro->finalizado == 1) {
                            return false;
                        }

                        $historial = $registro->proceso?->historialEstadoContrato;

                        return $historial?->id_estado != 6;
                    });

                if ($candidato) {
                    $candidato->update($datosGuardar);
                    $candidato->unsetRelation('proceso');
                    $Registro_sellado = $candidato;
                } else {
                    $Registro_sellado = Registro_sellado::create($datosGuardar);
                }
            }

            // El folio y la empresa viven en empresa_propiedad, no en proceso_propiedad.
            // Si el registro ya tiene un proceso dueño, la vinculación no se
            // reasigna a otro proceso.
            $procesoDueno = Proceso_propiedad::where(
                'id_registro_sellado',
                $Registro_sellado->id_registro_sellado
            )->first();

            if (!$procesoDueno) {
                $propiedadIds = Empresas_propiedades::where('folio', $resultados['folio'])
                    ->where('empresa_id', $data['empresa'])
                    ->pluck('propiedad_id');

                $procesoPropiedad = Proceso_propiedad::whereIn('id_propiedad', $propiedadIds)
                    ->where(function ($query) {
                        $query->whereNull('id_registro_sellado')
                            ->orWhere('id_registro_sellado', 0);
                    })
                    ->orderByDesc('id')
                    ->first();

                if ($procesoPropiedad) {
                    $procesoPropiedad->update([
                        'id_registro_sellado' => $Registro_sellado->id_registro_sellado,
                    ]);
                }
            }

            return $Registro_sellado;
        });
    }



    //Este metodo es para eliminar registros de la tabla "registro_sellado" y consumir en vuejs
    public function eliminarRegistro()
    {
        try {
           /*  Registro_sellado::truncate(); */ // Elimina todos los registros de la tabla
           //Pasa a finalizadoo  1 todosl os registros de la tabla "registro_sellado"
            Registro_sellado::where('finalizado', 0)->update(['finalizado' => 1]);

            return response()->json([
                'status' => 'success',
                'message' => 'Registros eliminados correctamente',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error al eliminar registros: ' . $e->getMessage()
            ], 500);
        }
    }




    public function exportarRegistrosSelladoService()
    {
        // Mismo criterio que la tabla visual: los registros eliminados quedan con finalizado = 1.
        $registros = Registro_sellado::where('mostrar', 1)
            ->where('finalizado', '!=', '1')
            ->get();

        return $registros->map(function ($registro) {
            $monto_vivienda = $registro->monto_alquiler_vivienda * $registro->cantidad_meses;

            $monto_comercial = ($registro->inq_prop == 'SI')
                ? $registro->monto_alquiler_comercial * $registro->cantidad_meses
                : $registro->monto_alquiler_comercial * $registro->cantidad_meses * 1.21;

            return [
                'folio'         => $registro->folio,
                'nombre'        => $registro->nombre,
                'informe'       => $registro->informe,
                'fecha_Inicio'  => $registro->fecha_inicio,
                'tipo_Contrato' => $registro->tipo_contrato,
                'monto_Vivienda' => $monto_vivienda,
                'monto_Comercial' => $monto_comercial,
                'hojas'         => $registro->hojas,
                'fecha_Carga'   => $registro->fecha_carga,
                'inq_Prop'      => $registro->inq_prop,
            ];
        });
    }

    /* ------------------- */


    //En esta seccion se creara la logica para calcular el registro sellado
    public function calculateGastoAdministrativo($monto_alquiler, $monto_documento, $tipo_contrato, $meses)
    {
        $g_adm = 0;
        $valor_adm = $this->valorGastoAdminitrativo->getAllValorGastoAdministrativo();

        //dd(json_encode($valor_adm));

        if ($tipo_contrato == 3) {
            if ($meses <= 6) {
                $g_adm = $valor_adm[0]->valor;
            } else {
                $g_adm = $valor_adm[1]->valor;
            }
        } else {
            $valor_multiplicar = $meses / 12;
            $g_adm = $monto_alquiler * $valor_multiplicar + $monto_documento * $valor_multiplicar;
            if ($g_adm != 0 && $g_adm < $valor_adm[2]->valor) {
                $g_adm = $valor_adm[2]->valor;
            }
        };

        $iva_g_adm_o = $g_adm * 0.21;

        return [
            "g_adm" => $g_adm,
            "iva_g_adm_o" => $iva_g_adm_o
        ];
    }

    protected function proporcional_alquiler($monto_a, $monto_d, $fecha_i)
    {
        $dia_i = date('j', strtotime($fecha_i)); // Obtiene el día del mes

        if ($dia_i > 30) {
            $dia_i = 1;
        }

        $monto_alquiler = $monto_a / 30 * (31 - $dia_i);
        $monto_documento = $monto_d / 30 * (31 - $dia_i);

        //dd(json_encode($monto_alquiler));

        return [
            "monto_alquiler" => $monto_alquiler,
            "monto_documento" => $monto_documento
        ];
    }

    public function sellado($meses, $monto_a, $tipo_c, $hojas, $inq_prop, $monto_c)
    {
        $valor_hojas = $this->valorHoja->getAllValorHoja();
        $valor_tipos = $this->valorSellado->getAllValorSellado();


        $valor = 0;
        $total_alquiler = 0;
        $iva_total = $this->iva($inq_prop, $tipo_c, $monto_a);

        if ($tipo_c == 1 || $tipo_c == "Vivienda") {
            $valor = $valor_tipos[0]->valor;
        } else {
            $valor = $valor_tipos[1]->valor;
        }

        if ($monto_c <= 0) {
            $total_alquiler = $meses * $monto_a * $iva_total;
        } else {
            $total_alquiler = $monto_c * $iva_total;
        }


        $total_sellado = $total_alquiler * $valor / 100;
        $total_sellado_con_hojas = number_format($total_sellado + ($hojas * $valor_hojas), 2, '.', '');

        return [
            "total_sellado_con_hojas" => $total_sellado_con_hojas,
            "total_alquiler" => $total_alquiler
        ];
    }

    protected function iva($inq_prop, $tipo_c, $monto_a)
    {
        if ($monto_a <= 1500 || $inq_prop == "SI" || $tipo_c == 1) {
            return 1;
        }
        return 1.21;
    }



    protected function valor_informe($informe, $cantidad_informe, $monto_a, $monto_d)
    {
        // Trae los límites y precios configurados
        $valor_registral = $this->valorDatosRegistrales->getAllValorDatosRegistrales();

        $monto_informe = 0;
        $a_sumar = 0;

        // Costo del informe adicional excedente
        //$valor_registro_extra = Valor_registro_extra::all()->first()->valor_extra;

        if ($informe > 0) {
            // Calculamos el monto total del contrato base
            $monto = floatval($monto_a) + floatval($monto_d);

            // EVALUACIÓN DE ESCALONES (Cambiado a <= para incluir los topes exactos)
            if ($monto <= floatval($valor_registral[0]->valor_limite)) {
                // Tramo 1: Hasta $150.000 -> Cobra $8.000
                $monto_informe = $valor_registral[0]->precio * $cantidad_informe; // Multiplicamos por la cantidad de informes
            } else if ($monto <= floatval($valor_registral[1]->valor_limite)) {
                // Tramo 2: De $150.001 hasta $500.000 -> Cobra $8.500
                $monto_informe = $valor_registral[1]->precio * $cantidad_informe; // Multiplicamos por la cantidad de informes
            } else {
                // Tramo 3: Más de $500.000 -> Cobra $10.000
                $monto_informe = $valor_registral[2]->precio * $cantidad_informe; // Multiplicamos por la cantidad de informes
            }

            // CÁLCULO DE EXCEDENTES (A partir del 3er informe se cobra extra)
            /*  if ($cantidad_informe >= 3) {
            $a_sumar = $valor_registro_extra * ($cantidad_informe - 2);
        } */

            // Total final
            $informe_total = floatval($monto_informe) + $a_sumar;

            return number_format($informe_total, 2, '.', '');
        } else {
            // Si no se solicitó informe, devuelve 0.00
            return number_format($monto_informe, 2, '.', '');
        }
    }


    public function montoAlquilerComercialVivienda($tipo_c, $monto_alquiler)
    {
        $monto_alquiler_comercial = 0;
        $monto_alquiler_vivienda = 0;
        if ($tipo_c == 1) {
            $monto_alquiler_vivienda = $monto_alquiler;
        } else {
            $monto_alquiler_comercial = $monto_alquiler;
        }

        return [
            "monto_alquiler_vivienda" => $monto_alquiler_vivienda,
            "monto_alquiler_comercial" => $monto_alquiler_comercial
        ];
    }
}
