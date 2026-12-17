<?php

namespace App\Services\contrato;

use App\Models\At_cl\Propiedad;
use App\Models\At_cl\Empresas_propiedades;
use App\Models\Contable\Sellado\Registro_sellado;
use App\Models\proceso\Estado_contrato;
use App\Models\proceso\Historial_estado_contrato;
use App\Models\proceso\Historial_estado_dpto;
use App\Models\proceso\Proceso_propiedad;
use App\Models\proceso\Historial_estado_reserva;
use App\Models\usuarios_y_permisos\Usuario;
use App\Notifications\RecordatorioNotificacion;
use App\Services\contable\sellado\PermitirAccesoSelladoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Gestiona el ciclo de vida del contrato en el proceso de propiedad: historial
 * de estados, actualización de datos, sellado vinculado y notificaciones.
 */
class ProcesoContratoService
{
    /**
     * ID del estado "ALQUILADA" en la tabla estado_alquileres.
     * Se usa al guardar la fecha de entrega de llaves para cambiar el
     * estado de la propiedad a ALQUILADA (id = 3 según el seeder).
     */
    private const ESTADO_ALQUILADA = 3;

    /**
     * @param  InquilinoContratoService|null  $inquilinoContratoService  Resolver
     *                                                                    del nombre del inquilino por folio+empresa; si es null se resuelve por contenedor.
     */
    public function __construct(
        protected ?InquilinoContratoService $inquilinoContratoService = null
    ) {}

    /**
     * Obtiene el resolver de inquilinos, instanciándolo por contenedor si no se inyectó.
     */
    private function inquilinoContratoService(): InquilinoContratoService
    {
        return $this->inquilinoContratoService ??= app(InquilinoContratoService::class);
    }

    public function EstadosContrato()
    {
        return Estado_contrato::all();
    }

    /**
     * Lista los procesos con contrato según los filtros recibidos.
     *
     * El sellado se resuelve por la vinculación del propio proceso
     * (`id_registro_sellado` / relación `registroSellado`), no por el último
     * registro del folio. Si el historial no tiene gastos administrativos,
     * se completa con el `gasto_administrativo` de ese registro vinculado.
     *
     * @param  array  $form  Filtros opcionales: `mes` y `anio` (sobre
     *                       `fecha_reserva`), `filtroEstado` (id_estado del
     *                       historial), `filtroAsesor` y `folio` (búsqueda
     *                       parcial con `like` sobre los folios de la propiedad).
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getHistorialContrato($form)
    {
        $query = Proceso_propiedad::with([
            'propiedad.folios',
            'cliente',
            'asesorUsuario',
            'historialEstadoReserva',
            'historialEstadoContrato.estado',
            'historialEstadoContrato.tirillaEntregadaPor',
            'historialEstadoContrato.tirillaControladaPor',
            'historialEstadoDpto.quien_cargo',
            'propiedad.calle',
            'registroSellado',
        ])->whereNotNull('id_historial_estado_contrato');

        // Filter by year and month
        if (!empty($form['mes']) && !empty($form['anio'])) {
            $query->whereYear('fecha_reserva', $form['anio'])
                ->whereMonth('fecha_reserva', $form['mes']);
        }

        // Filter by state (which is in historialEstadoContrato -> id_estado)
        if (!empty($form['filtroEstado'])) {
            $query->whereHas('historialEstadoContrato', function ($q) use ($form) {
                $q->where('id_estado', $form['filtroEstado']);
            });
        }

        // Filter by advisor
        if (!empty($form['filtroAsesor'])) {
            $query->where('asesor', $form['filtroAsesor']);
        }


        if (!empty($form['folio'])) {
            $propiedadIds = Propiedad::whereHas('folios', function ($q) use ($form) {
                $q->where('folio', 'like', '%' . $form['folio'] . '%');
            })->pluck('id');

            $query->whereIn('id_propiedad', $propiedadIds);
        }

        $res = $query->get();

        foreach ($res as $proceso) {
            $historialEstadoContrato = $proceso->historialEstadoContrato;
            // El sellado se resuelve por la vinculación del propio proceso
            // (`id_registro_sellado`), no por el último registro del folio.
            $registroSellado = $proceso->registroSellado;

            if ($historialEstadoContrato !== null
                && $historialEstadoContrato->gastos_administrativos === null
                && $registroSellado) {
                $historialEstadoContrato->gastos_administrativos = $registroSellado->gasto_administrativo;
            }
        }
        return $res;
    }
    /**
     * Busca el registro de sellado precargable para un folio y una empresa.
     *
     * Elegible: el más reciente (mayor `id_registro_sellado`) del
     * folio+empresa que no esté finalizado y que no esté vinculado a un
     * proceso en "Reserva Caida". No se filtra por `mostrar`, por lo que
     * una tirilla ya guardada con `mostrar = 1` también precarga. Al
     * retorno se adjunta `proceso_monto` (monto_reserva del proceso
     * vinculado) y se quita la relación `proceso` cargada para filtrar.
     *
     * @param  \Illuminate\Http\Request  $request  Debe traer `folio` y `empresa`.
     * @return \App\Models\Contable\Sellado\Registro_sellado|null
     */
    public function getSelladoPrecargado(Request $request)
    {
        // Elegibles: mismo folio y empresa, no finalizados y sin filtrar por
        // `mostrar` (una tirilla ya guardada con mostrar = 1 también precarga).
        // Se descartan los vinculados a un proceso en "Reserva Caida": ese
        // estado vive en historial_estado_contrato.id_estado (= 6) del proceso
        // vinculado (`proceso->historialEstadoContrato`), no en el registro.
        $data = Registro_sellado::where('folio', $request->folio)
            ->where('empresa', $request->empresa)
            ->with(['proceso.historialEstadoContrato', 'proceso.cliente'])
            ->orderByDesc('id_registro_sellado')
            ->get()
            ->first(function ($registro) {
                if ($registro->finalizado == 1) {
                    return false;
                }

                $historial = $registro->proceso?->historialEstadoContrato;

                return $historial?->id_estado != 6;
            });

        if (!$data) {
            return null;
        }

        // El nombre del inquilino se recalcula al vuelo por folio+empresa para
        // no devolver el valor congelado en el registro (solo en la respuesta,
        // sin persistirlo). Si el resolver no encuentra valor, se usa el cliente
        // del proceso o, en última instancia, el nombre ya almacenado.
        $nombreResuelto = $this->inquilinoContratoService()
            ->resolverNombrePorFolioEmpresa($request->folio, $request->empresa);

        if ($nombreResuelto !== null && $nombreResuelto !== '') {
            $data->nombre = $nombreResuelto;
        } else {
            $nombreCliente = $data->proceso?->cliente?->nombre;

            if ($nombreCliente !== null && $nombreCliente !== '') {
                $data->nombre = $nombreCliente;
            }
        }

        $data->proceso_monto = $data->proceso?->monto_reserva;
        $data->unsetRelation('proceso');

        return $data;
    }

    public function crearHistorialEstadoContrato(array $request)
    {
        $usuarioId =   auth('api')->id();
        $usuario = Usuario::find($usuarioId);

        $data = historial_estado_contrato::create([
            'id_estado' => $request['id_estado'] ?? null,
            'observaciones' => $request['observaciones'] ?? 'Modificacion General',
            'fecha_comercial_presenta_carpeta' => $request['fecha_comercial_presenta_carpeta'] ?? null,
            'fecha_preaprobada' => $request['fecha_preaprobada'] ?? null,
            'fecha_reserva' => $request['fecha_reserva'] ?? null,
            /* 'gastos_administrativos' => $request['gastos_administrativos'] ?? null, */
            'cuotas_ga' => $request['cuotas'] ?? null,
            'fecha_firma_contrato' => $request['fecha_firma_contrato'] ?? null,
            'fecha_autorizacion' => $request['fecha_autorizacion'] ?? null,
            'fecha_finalizacion_firma_cobro' => $request['fecha_finalizacion_firma_cobro'] ?? null,
            'quien_cargo' => $usuario->id ?? null,
            'fecha_carga' => now()->format('Y-m-d H:i:s'),
            'id_proceso_propiedad' => $request['id_proceso'] ?? null,
            
        ]);

        return $data;
    }

    public function getObservacionesContratoNuevo($idProceso)
    {
        $observaciones = Historial_estado_contrato::where('id_proceso_propiedad', $idProceso)->get(['observaciones', 'fecha_carga', 'quien_cargo', 'id_estado']);
        foreach ($observaciones as $observacion) {
            $usuario = Usuario::find($observacion->quien_cargo);
            $observacion->nombre_usuario = $usuario ? $usuario->username : 'Usuario no encontrado';
            $estado = Estado_contrato::find($observacion->id_estado);
            $observacion->nombre_estado = $estado ? $estado->estado : 'Estado no encontrado';
        }
        return $observaciones;
    }

    /**
     * Orquesta la actualización completa del estado del contrato:
     * crea el historial, actualiza el proceso, gestiona el sellado
     * y dispara la notificación/estado de reserva correspondiente.
     *
     * Todo ocurre dentro de una transacción. El sellado solo se procesa
     * (vía procesarRegistroSellado) si el request trae folio y al menos
     * uno de los campos de sellado que valida requiereProcesarSellado().
     *
     * @param  array  $request  Datos del contrato y, si corresponde, del sellado.
     * @param  mixed  $usuarioId  Identificador del usuario que realiza el cambio.
     * @return Proceso_propiedad  Proceso actualizado (`fresh()` dentro de la transacción).
     *
     * @throws \RuntimeException si el proceso no existe.
     */
    public function actualizarEstadoContrato(array $request, $usuarioId)
    {
         /* Log::info([$request]);
        dd('hola');   */
        return DB::transaction(function () use ($request, $usuarioId) {

            $historialEstadoContrato = $this->crearHistorialEstadoContrato($request);

            $proceso = Proceso_propiedad::find($request['id_proceso'] ?? null);
            if (!$proceso) {
                throw new \RuntimeException('Proceso no encontrado.');
            }

            $this->actualizarDatosProceso($proceso, $request, $historialEstadoContrato->id);

            // Si se informa la fecha de entrega de llaves, la propiedad pasa a
            // estado ALQUILADA (id = 3) salvo que ya lo esté.
            $fechaEntregaLlaves = $request['fecha_finalizacion_firma_cobro'] ?? null;
            if (!empty($fechaEntregaLlaves)) {
                $propiedad = $proceso->propiedad;
                if ($propiedad && $propiedad->id_estado_alquiler != self::ESTADO_ALQUILADA) {
                    $propiedad->update(['id_estado_alquiler' => self::ESTADO_ALQUILADA]);
                }
            }

            $usuario = Usuario::find($usuarioId);
            $folio = $this->obtenerFolioPropiedad($proceso->id_propiedad);

            if ($this->requiereProcesarSellado($request)) {
                $this->procesarRegistroSellado($request, $proceso, $usuario);
            }  

            $this->actualizarEstadoReservaYNotificar($request, $proceso, $usuario, $folio);

            if($request['id_estado'] == 6){
                $propiedad = Propiedad::find($request['folio'][0]['propiedad_id']);
                if($propiedad){
                    $propiedad->update([
                        'id_estado_alquiler' => $proceso->estado_alquiler_inicial,
                    ]);
                }
                if($proceso){
                    //busca el historial de estado dpto con el id mas grande
                    $historialEstadoDpto = Historial_estado_dpto::where('id_proceso_propiedad', $proceso->id)->orderByDesc('id')->first();
                    if($historialEstadoDpto){
                        $historialEstadoDpto->update([ 'id_estado' => '4']);
                    }
                }
            }

            return $proceso->fresh();
        });
    }

    /**
     * Actualiza los campos del proceso_propiedad afectados por el cambio de estado del contrato.
     */
    private function actualizarDatosProceso(Proceso_propiedad $proceso, array $request, $idHistorialEstadoContrato): void
    {
        $datosActualizar = ['id_historial_estado_contrato' => $idHistorialEstadoContrato];

        if (!empty($request['cant_meses'])) {
            $datosActualizar['meses_contrato'] = $request['cant_meses'];
        }

        if (($request['precio_alquiler'] ?? null) !== null) {
            $datosActualizar['precio_alquiler'] = $request['precio_alquiler'];
        }

        $proceso->update($datosActualizar);
    }

    /**
     * Obtiene el folio de la propiedad asociada al proceso (o 'N/D' si no existe).
     */
    private function obtenerFolioPropiedad($idPropiedad): string
    {
        $propiedad = Propiedad::where('id', $idPropiedad)->first();

        if (!$propiedad) {
            return 'N/D';
        }

        $empresaPropiedad = Empresas_propiedades::where('propiedad_id', $propiedad->id)->first();

        return $empresaPropiedad->folio ?? 'N/D';
    }

    /**
     * Determina si el request trae información suficiente para procesar el registro de sellado.
     */
    private function requiereProcesarSellado(array $request): bool
    {
        if (empty($request['folio'])) {
            return false;
        }

        //$campos = ['monto', 'chojas', 'informe', 'CantInforme', 'contrato', 'inquilino_propietario', 'precio_alquiler'];
        $campos = ['gastos_administrativos','cant_meses','precio_alquiler','monto','chojas','informe','tipo_contrato','inquilino_propietario','fecha_inicio_contrato'];

        foreach ($campos as $campo) {
            if (($request[$campo] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Crea o actualiza el registro de sellado anclado al proceso recibido.
     *
     * La resolución nunca usa el "último por folio+empresa" genérico: si el
     * proceso ya tiene un registro vinculado no finalizado, se actualiza
     * ese; si está finalizado (histórico), se crea uno nuevo sin alterar
     * el anterior; si no tiene vínculo, se adopta el pendiente del mismo
     * folio+empresa que no tenga proceso dueño o se crea uno nuevo. Al
     * finalizar, el proceso siempre queda revinculado al registro
     * resultante. Al actualizar solo se escriben los campos no
     * nulos/no vacíos (el 0 se conserva) y nunca `mostrar`/`finalizado`;
     * al crear, el monto de alquiler del tipo no usado queda en 0.
     *
     * @param  array  $request  Debe traer `folio[0].folio` y `folio[0].empresa_id`.
     * @param  Proceso_propiedad  $proceso  Proceso del contrato a actualizar.
     * @param  Usuario|null  $usuario  Usuario actual, si está autenticado.
     */
    private function procesarRegistroSellado(array $request, Proceso_propiedad $proceso, ?Usuario $usuario): void
    {
        $folioSolicitado = $request['folio'][0]['folio'];
        $idEmpresa = $request['folio'][0]['empresa_id'];

        // Nombre del inquilino vigente según el último contrato por `comienza`;
        // si no se resuelve, se conserva el cliente del proceso como fallback.
        $nombreInquilino = $this->inquilinoContratoService()
            ->resolverNombrePorFolioEmpresa($folioSolicitado, $idEmpresa);

        if ($nombreInquilino === null || $nombreInquilino === '') {
            $nombreInquilino = $proceso->cliente?->nombre ?? '';
        }

        $tipoContrato = $request['tipo_contrato'] ?? null;
        // Vivienda llega como 1 o como el string "Vivienda"; el resto
        // (2, 3, "Comercio", "Cochera", etc.) va al monto comercial.
        $esVivienda = $tipoContrato == 1 || $tipoContrato == 'Vivienda';
        $precioAlquiler = $request['precio_alquiler'] ?? null;
        $cantMeses = $request['cant_meses'] ?? null;

        $montoContratoSolicitado = $request['monto_contrato'] ?? null;
        if ($montoContratoSolicitado !== null && $montoContratoSolicitado !== '' && (float) $montoContratoSolicitado > 0) {
            $montoContrato = $montoContratoSolicitado;
        } elseif ($precioAlquiler !== null && $precioAlquiler !== '' && $cantMeses !== null && $cantMeses !== '') {
            $montoContrato = $precioAlquiler * $cantMeses;
        } else {
            $montoContrato = null;
        }

        $datosSellado = [
            'mostrar'                  => 0,
            'finalizado'               => 0,
            'folio'                    => $folioSolicitado,
            'empresa'                  => $idEmpresa,
            'nombre'                   => $nombreInquilino ?? '',
            'cantidad_meses'           => $cantMeses,
            'monto_alquiler_comercial' => $esVivienda ? null : $precioAlquiler,
            'monto_alquiler_vivienda'  => $esVivienda ? $precioAlquiler : null,
            'monto_contrato'           => $montoContrato,
            'monto_documento'          => $request['monto'] ?? null,
            'hojas'                    => $request['chojas'] ?? null,
            'informe'                  => $request['informe'] ?? null,
            'cantidad_informes'        => $request['CantInforme'] ?? null,
            'tipo_contrato'            => $tipoContrato,
            'inq_prop'                 => $request['inquilino_propietario'] ?? null,
            'fecha_inicio'             => $request['fecha_inicio_contrato'] ?? null,
            'usuario_id'               => $usuario->id ?? null,
            'gasto_administrativo'     => $request['gastos_administrativos'] ?? null,

        ];

        // Se filtra null/'' (el 0 se conserva) y se excluyen mostrar/finalizado
        // para no pisar esos flags ni los importes ya calculados de un registro
        // existente (sellado, total_contrato, prop_* , valor_informe, etc.).
        $datosActualizar = array_filter(
            $datosSellado,
            fn ($valor, $campo) => !in_array($campo, ['mostrar', 'finalizado'], true)
                && $valor !== null
                && $valor !== '',
            ARRAY_FILTER_USE_BOTH
        );

        // Al crear, el monto del tipo no usado queda en 0 (mismo criterio que
        // montoAlquilerComercialVivienda); al actualizar ese lado va filtrado
        // por null y no se pisa.
        $datosCrear = $datosSellado;
        $datosCrear[$esVivienda ? 'monto_alquiler_comercial' : 'monto_alquiler_vivienda'] = 0;

        // Ancla por proceso: nunca se actualiza el "último por folio+empresa"
        // genérico ni un registro vinculado a otro proceso distinto.
        $registroDelProceso = $proceso->registroSellado;

        if ($registroDelProceso && $registroDelProceso->finalizado != 1) {
            $registroDelProceso->update($datosActualizar);
            $registro = $registroDelProceso;
        } elseif ($registroDelProceso) {
            // El registro vinculado está finalizado (histórico): no se altera,
            // se crea uno nuevo y el proceso se revincula al final.
            $registro = Registro_sellado::create($datosCrear);
        } else {
            // Sin registro vinculado: se adopta un pendiente del mismo
            // folio+empresa que no tenga dueño; si no hay, se crea uno nuevo.
            $pendienteSinDueno = Registro_sellado::where('folio', $folioSolicitado)
                ->where('empresa', $idEmpresa)
                ->with('proceso')
                ->orderByDesc('id_registro_sellado')
                ->get()
                ->first(fn ($candidato) => $candidato->finalizado != 1 && $candidato->proceso === null);

            if ($pendienteSinDueno) {
                $pendienteSinDueno->update($datosActualizar);
                $registro = $pendienteSinDueno;
            } else {
                $registro = Registro_sellado::create($datosCrear);
            }
        }

        $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);
     
    }

    /**
     * Actualiza el estado de la reserva asociada (según id_estado)
     * y dispara la notificación correspondiente al asesor.
     */
    private function actualizarEstadoReservaYNotificar(array $request, Proceso_propiedad $proceso, ?Usuario $usuario, string $folio): void
    {
        $mapaEstados = [
            8 => 2, // reserva -> cancelada/anulada
            9 => 1, // reserva -> reactivada
        ];

        $idEstado = $request['id_estado'] ?? null;

        if (!isset($mapaEstados[$idEstado])) {
            return;
        }

        Historial_estado_reserva::where('id', $proceso->id_historial_estado_reserva)
            ->update(['id_estado' => $mapaEstados[$idEstado]]);

        if (!$usuario) {
            return;
        }

        $mensaje = [
            'descripcion'       => "El folio {$folio} a cambiado de estado",
            'fecha'             => now()->isoFormat('DD/MM/YYYY'),
            'hora'              => now()->isoFormat('HH:mm'),
            'activo'            => 1,
            'usuarioNotificar'  => $proceso->asesor,
            'cliente_id'        => null,
            'id_criterio_venta' => null,
            'pertenece'         => 'reserva',
            'folio'             => $folio,
        ];

        $usuario->notify(new RecordatorioNotificacion($mensaje));
    }
}
