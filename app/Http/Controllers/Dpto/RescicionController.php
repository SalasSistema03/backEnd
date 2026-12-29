<?php

namespace App\Http\Controllers\Dpto;

use App\Http\Controllers\Controller;
use App\Services\proceso\RescicionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Controlador del dominio de resciciones del Departamento Técnico.
 *
 * Expone la carga, el listado filtrado, la actualización y el catálogo de
 * estados de rescisiones. La lógica de negocio queda en RescicionService y el
 * manejo de errores sigue el patrón de los endpoints de repactado.
 */
class RescicionController extends Controller
{
    /**
     * Devuelve el historial de resciciones.
     *
     * Etapa actual: no recibe filtros ni consulta la base; responde una lista
     * vacía con el contrato que espera la vista (success + resultado).
     *
     * @return JsonResponse Respuesta con `success` en true y `resultado` como arreglo vacío.
     */
    public function getHistorial(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'resultado' => [],
        ]);
    }

    /**
     * Carga las rescisiones del período (GET /getRescicionesDelMes).
     *
     * @param Request $request Período y empresa (mes, anio, empresa).
     * @return JsonResponse Resultado de la carga con insertados, omitidos y existentes.
     */
    public function getDelMes(Request $request)
    {
        try {
            $resultado = (new RescicionService())->getRescisionesDelMes($request);

            return response()->json($resultado);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            Log::error('Error getRescicionesDelMes: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error al cargar las rescisiones.',
                'error' => 'Ocurrió un error al cargar las rescisiones.',
            ], 500);
        }
    }

    /**
     * Lista las rescisiones filtradas (GET /getRescicionesFiltrado).
     *
     * @param Request $request Filtros opcionales; se exige al menos uno.
     * @return JsonResponse Listado de rescisiones en formato camelCase.
     */
    public function getFiltrado(Request $request)
    {
        try {
            $filas = (new RescicionService())->getRescisionesFiltrado($request);

            return response()->json([
                'success' => true,
                'data' => $filas,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error getRescicionesFiltrado: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error al filtrar las rescisiones.',
                'error' => 'Ocurrió un error al filtrar las rescisiones.',
            ], 500);
        }
    }

    /**
     * Devuelve las observaciones de rescisión y repactado del período de una fila
     * (GET /getObservacionesRescicion).
     *
     * @param Request $request ID de la fila y origen opcional (`rescicion`, `repactado` o `renovacion`).
     * @return JsonResponse Estructura con success y data (rescisiones, repactados y renovaciones).
     */
    public function getObservaciones(Request $request)
    {
        try {
            $resultado = (new RescicionService())->getObservacionesRescicion($request);

            return response()->json($resultado);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error getObservacionesRescicion: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error al obtener las observaciones.',
                'error' => 'Ocurrió un error al obtener las observaciones.',
            ], 500);
        }
    }

    /**
     * Actualiza una rescisión (PUT /updateRescicion).
     *
     * @param Request $request Datos editables de la rescisión.
     * @return JsonResponse Estructura con success, message y data.
     */
    public function update(Request $request)
    {
        try {
            $resultado = (new RescicionService())->updateRescicion($request);

            return response()->json($resultado);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            Log::error('Error updateRescicion: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error al actualizar la rescisión.',
                'error' => 'Ocurrió un error al actualizar la rescisión.',
            ], 500);
        }
    }

}
