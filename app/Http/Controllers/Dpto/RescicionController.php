<?php

namespace App\Http\Controllers\Dpto;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Controlador del dominio de resciciones del Departamento Técnico.
 *
 * Por ahora solo expone el andamiaje del endpoint que consumirá la vista
 * CargarRescicionesView.vue; el listado real se implementará cuando se
 * definan las reglas de negocio de las rescisiones.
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
}
