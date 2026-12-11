<?php

namespace App\Services\At_cl;

use App\Models\At_cl\Tasacion;
use App\Models\At_cl\Tasaciones;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class TasacionService
{
    /**
     * Obtiene la última tasación asociada a una propiedad.
     *
     * @param int|string $propiedadId  ID de la propiedad.
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function obtenerUltimaTasacion($propiedadId)
    {
        return Tasacion::where('propiedad_id', $propiedadId)->latest('created_at')->first();
    }

    /**
     * Crea una nueva tasación asociada a una propiedad.
     *
     * @param array $tasacionData  Datos validados de la tasación.
     * @return \App\Models\At_cl\Tasacion
     */
    public function crearTasacion(array $tasacionData)
    {
        $tasacionData['id_usuario'] = auth('api')->id();

        return Tasacion::create($tasacionData);
    }

    /**
     * Crea una tasación de venta a partir de los datos enviados en el request.
     *
     * Este método valida la existencia del valor de tasación, determina la moneda
     * seleccionada (pesos o dólares) y persiste el registro asociado a la propiedad.
     * Si no se envía información de tasación, no se genera ningún registro.
     *
     * @param  \Illuminate\Http\Request $request      request con los datos de la tasación
     * @param  int                      $propiedadId  ID de la propiedad asociada
     *
     * @return \App\Models\Tasacion|null instancia de la tasación creada o null si no aplica
     * @access public
     */
    public function crearDesdeRequest(Array $venta, int $propiedadId, Array $alquiler = []): ?Tasacion
    {
        if (!array_key_exists('tasacion_venta', $venta) && !array_key_exists('tasacion_alquiler', $alquiler)) {
            return null;
        }

        /* Datos base de la tasación */
        $data = [
            'fecha_tasacion' => $venta['fecha_tasacion_venta'] ?? null,
            'propiedad_id'   => $propiedadId,
            'id_usuario'     => auth('api')->id(),
        ];

        if (array_key_exists('tasacion_venta', $venta)) {
            /* Moneda: 1 = Pesos / otro valor = Dólar */
            if (($venta['moneda_venta'] ?? '1') == '1') {

                $data['tasacion_pesos_venta'] = $venta['tasacion_venta'];
                $data['tasacion_dolar_venta'] = null;
                $data['moneda'] = '0';
            } else {

                $data['tasacion_pesos_venta'] = null;
                $data['tasacion_dolar_venta'] = $venta['tasacion_venta'];
                $data['moneda'] = '1';
            }
        }
        if (!empty($alquiler['tasacion_alquiler'])) {
            $data['tasacion_pesos_alquiler'] = $alquiler['tasacion_alquiler'];
        }

        /* Crea y retorna el registro de tasación */
        return Tasacion::create($data);
    }

    public function precargaTasacion(Request $request): array
    {
         /* Log::info($request);
        dd('hola');  */
        DB::beginTransaction();

        try {
            $tasacion = Tasaciones::create([
                'tipo_inmueble' => $this->datoEnteroNotNull($request, 'inmuebleId'),
                'calle' => $this->datoEnteroNotNull($request, 'id_calle'),
                'numero_calle' => $this->datoEnteroNotNull($request, 'numeroCalle'),
                'propietario' => $this->datoEnteroNotNull($request, 'propietarioId'),
                'fecha' => $this->datoNullable($request, 'fecha'),
                'tasacion_venta' => $this->datoNullable($request, 'tasacionVenta'),
                'tipo_tasacion' => $request->tipoTasacion,
                'tasacion_alquiler' => $this->datoNullable($request, 'tasacionAlquiler'),
                'origen' => $request->ingreso,
                'tasador' => $this->datoNullable($request, 'tasadorId'),
                'costo_tasacion' => $this->datoNullable($request, 'costoTasacion'),
                'observaciones' => $request->observaciones,
                'folio' => $this->datoNullable($request, 'folio'),
                'm2_lote' => $this->datoNullable($request, 'm2Lote'),
                'm2_cub' => $this->datoNullable($request, 'm2Cub'),
                'tasacion_informada_prop' => $request->tasacionInformada,
                'piso' => $request->piso,
                'departamento' => $request->departamento,
                'id_localidad' => $this->datoNullable($request, 'localidadId'),
            ]);

            $this->procesarFotos($request, $tasacion);

            DB::commit();

            return [
                'success' => true,
                'data' => $tasacion->load('fotos'),
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function actualizarTasacion(int $id, Request $request): array
    {
        DB::beginTransaction();

        try {
            $tasacion = Tasaciones::findOrFail($id);

            $tasacion->update([
                'tipo_inmueble' => $this->datoEnteroNotNull($request, 'inmuebleId'),
                'calle' => $this->datoEnteroNotNull($request, 'id_calle'),
                'numero_calle' => $this->datoEnteroNotNull($request, 'numeroCalle'),
                'propietario' => $this->datoEnteroNotNull($request, 'propietarioId'),
                'tasacion_venta' => $this->datoNullable($request, 'tasacionVenta'),
                'tipo_tasacion' => $request->tipoTasacion,
                'tasacion_alquiler' => $this->datoNullable($request, 'tasacionAlquiler'),
                'origen' => $request->ingreso,
                'tasador' => $this->datoNullable($request, 'tasadorId'),
                'costo_tasacion' => $this->datoNullable($request, 'costoTasacion'),
                'observaciones' => $request->observaciones,
                'folio' => $this->datoNullable($request, 'folio'),
                'm2_lote' => $this->datoNullable($request, 'm2Lote'),
                'm2_cub' => $this->datoNullable($request, 'm2Cub'),
                'tasacion_informada_prop' => $request->tasacionInformada,
                'piso' => $request->piso,
                'departamento' => $request->departamento,
                'id_localidad' => $this->datoNullable($request, 'localidadId'),
            ]);

            $this->procesarFotos($request, $tasacion);

            DB::commit();

            return [
                'success' => true,
                'data' => $tasacion->load('fotos'),
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function eliminarTasacion(int $id): bool
    {
        $tasacion = Tasaciones::find($id);

        if (!$tasacion) {
            return false;
        }

        // Los archivos físicos no caen con el cascade de BD: se borran acá (best-effort).
        $fotosService = app(TasacionFotosService::class);
        foreach ($tasacion->fotos as $foto) {
            $fotosService->borrarArchivo($foto->url);
        }

        return $tasacion->delete();
    }

    /** '' (multipart) o null -> null; el resto queda como viene. Solo usar en columnas nullable. */
    private function datoNullable(Request $request, string $key)
    {
        $valor = $request->input($key);

        return $valor === '' ? null : $valor;
    }

    /** Columnas int NOT NULL (tipo_inmueble, calle, numero_calle, propietario): vacío -> 0, como hacía el '' de antes. */
    private function datoEnteroNotNull(Request $request, string $key): int
    {
        $valor = $request->input($key);

        return ($valor === null || $valor === '') ? 0 : (int) $valor;
    }

    /**
     * Aplica los cambios de fotos del alta/edición: elimina las indicadas,
     * actualiza comentarios de las existentes y guarda las nuevas (`fotos[]`
     * con `comentarios[]` en el mismo orden).
     */
    private function procesarFotos(Request $request, Tasaciones $tasacion): void
    {
        $fotosService = app(TasacionFotosService::class);

        $eliminadas = $request->input('fotos_eliminadas');
        if (is_string($eliminadas)) {
            $eliminadas = json_decode($eliminadas, true);
        }
        if (is_array($eliminadas) && $eliminadas) {
            $fotosService->eliminarPorIds($tasacion, array_map('intval', $eliminadas));
        }

        $modificadas = $request->input('fotos_modificadas');
        if (is_string($modificadas)) {
            $modificadas = json_decode($modificadas, true);
        }
        if (is_array($modificadas) && $modificadas) {
            $fotosService->aplicarModificadas($tasacion, $modificadas);
        }

        if ($request->hasFile('fotos')) {
            $fotosService->guardar(
                $tasacion,
                $request->file('fotos'),
                $request->input('comentarios', []),
                auth('api')->id()
            );
        }
    }
}
