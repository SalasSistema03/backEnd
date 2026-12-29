<?php

namespace App\Http\Controllers\proceso;

use App\Http\Controllers\Controller;
use App\Services\proceso\RenovacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Controlador del módulo de renovaciones de contrato.
 *
 * Expone el listado filtrado de repactados con condición `Renueva` y el
 * guardado versionado de la gestión de renovación. La lógica de negocio queda
 * en RenovacionService y el manejo de errores sigue el patrón de los endpoints
 * de repactado y rescisión.
 */
class RenovacionController extends Controller
{
    /**
     * Lista las renovaciones filtradas (GET /getRenovacionesFiltrado).
     *
     * @param Request $request Filtros del listado; se exige al menos uno.
     * @return \Illuminate\Http\JsonResponse Listado de renovaciones en formato camelCase.
     */
    public function getFiltrado(Request $request)
    {
        try {
            $filas = (new RenovacionService())->getRenovacionesFiltrado($request);

            return response()->json([
                'success' => true,
                'data' => $filas,
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error getRenovacionesFiltrado: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error al filtrar las renovaciones.',
                'error' => 'Ocurrió un error al filtrar las renovaciones.',
            ], 500);
        }
    }

    /**
     * Registra una nueva versión de la renovación (PUT /updateRenovacion).
     *
     * @param Request $request ID del repactado y datos editables de la renovación.
     * @return \Illuminate\Http\JsonResponse Estructura con success, message y data.
     */
    public function update(Request $request)
    {
        try {
            $resultado = (new RenovacionService())->updateRenovacion($request);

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
            Log::error('Error updateRenovacion: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error al actualizar la renovación.',
                'error' => 'Ocurrió un error al actualizar la renovación.',
            ], 500);
        }
    }
}
