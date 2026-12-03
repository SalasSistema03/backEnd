<?php

namespace App\Http\Controllers\turnos;

use Illuminate\Http\Request;
use App\Services\accessService;
use App\Services\turno\NotificacionTurnoService;
use App\Services\turno\SectoresService;
use App\Services\turno\TurnoService;
use Exception;
use Illuminate\Support\Facades\Log;

class TurnoController
{


    public function getSectores()
    {
        try {
            $sectores = (new SectoresService())->getSectoresOrdenados();
            return response()->json($sectores);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }


    public function getTurnosPendientes()
    {
        try {
            $turnos = (new TurnoService())->getTurnosPendientes();
            return response()->json($turnos);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getTurnosLlamados()
    {
        try {
            $turnos = (new TurnoService())->getTurnosLlamados();
            return response()->json($turnos);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getTurnosCompletados()
    {
        try {
            $turnos = (new TurnoService())->getTurnosCompletados();
            return response()->json($turnos);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function postCargarTurnoController(Request $request)
    {
        try {
            $turno = (new TurnoService())->postCargarTurno($request->all());
            return response()->json(['message' => 'Turno creado exitosamente', 'data' => $turno]);
        }  catch (\InvalidArgumentException $e) {
        // Error de validación - status 422 con mensaje específico
        //Log::info($e->getMessage());
        return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function putLlamarTurno($id, Request $request)
    {
        try {
            $idUsuario = $request->input('id_usuario');
            $turno = (new TurnoService())->putLlamarTurno($id, $idUsuario);
            return response()->json($turno);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function finalizarturno($id)
    {
     
        try{
            $turno = (new TurnoService())->putFinalizarTurno($id);
            return response()->json($turno);
        }catch(Exception $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getNotificacionesPendientes()
    {
        try {
            $usuarioId = auth('api')->id();

            if (! $usuarioId) {
                return response()->json(['error' => 'Usuario no autenticado'], 401);
            }

            $turnos = (new NotificacionTurnoService())->getTurnosPendientes((int) $usuarioId);

            return response()->json($turnos);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getMisPermisosNotificacion()
    {
        try {
            $usuarioId = auth('api')->id();

            if (! $usuarioId) {
                return response()->json(['error' => 'Usuario no autenticado'], 401);
            }

            return response()->json(
                (new NotificacionTurnoService())->getConfiguracion((int) $usuarioId)
            );
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getSectoresNotificacionUsuario($usuarioId)
    {
        try {
            if (! $this->puedeGestionarNotificaciones((int) $usuarioId)) {
                return response()->json(['error' => 'No tiene permisos para ver esta configuración'], 403);
            }

            return response()->json(
                (new NotificacionTurnoService())->getConfiguracion((int) $usuarioId)
            );
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function guardarSectoresNotificacionUsuario(Request $request, $usuarioId)
    {
        $validated = $request->validate([
            'activo' => 'required|boolean',
            'sectores' => 'present|array',
            'sectores.*' => 'integer|min:1',
        ]);

        try {
            if (! $this->puedeGestionarNotificaciones((int) $usuarioId)) {
                return response()->json(['error' => 'No tiene permisos para modificar esta configuración'], 403);
            }

            $configuracion = (new NotificacionTurnoService())->guardarConfiguracion(
                (int) $usuarioId,
                (bool) $validated['activo'],
                $validated['sectores']
            );

            return response()->json([
                'message' => 'Configuración de notificaciones actualizada correctamente',
                ...$configuracion,
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Un usuario puede gestionar su propia configuracion; un admin, la de cualquiera.
     */
    private function puedeGestionarNotificaciones(int $usuarioId): bool
    {
        $usuario = auth('api')->user();

        if (! $usuario) {
            return false;
        }

        return (int) $usuario->id === $usuarioId || (int) $usuario->admin === 1;
    }

}
