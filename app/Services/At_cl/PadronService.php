<?php

namespace App\Services\At_cl;

use App\Models\At_cl\Padron;
use App\Models\At_cl\Propiedades_padron;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class PadronService
{
    /**
     * Buscar personas en el padrón según apellido o DNI.
     *
     * @param string|null $apellido  Apellido a buscar.
     * @param string|null $dni       DNI a buscar.
     * @return \Illuminate\Support\Collection
     */
    public function BuscarPadron(Request $request)
    {
        $apellido = $request->query('apellido');
        $dni = $request->query('dni');

        if (!$apellido && !$dni) {
            return response()->json([]);
        }

        $personas = Padron::with('telefonos')
            ->when($apellido, function ($q) use ($apellido) {
                $q->where('apellido', 'like', "%{$apellido}%")
                ->orWhere('nombre', 'like', "%{$apellido}%");
            })
            ->when($dni, function ($q) use ($dni) {
                $q->where('documento', 'like', "%{$dni}%");
            })
            ->get();


        foreach ($personas as $persona) {
            $persona->fecha_nacimiento = Carbon::parse($persona->fecha_nacimiento)->format('d/m/Y');
        }
        return response()->json($personas);
    }

    public function CargarPadron($padron)
    {
        $padronCreado = Padron::create([
            'nombre' => strtoupper($padron->nombre),
            'apellido' => strtoupper($padron->apellido),
            'documento' => $padron->documento ?? $padron->dni,
            'fecha_nacimiento' => $padron->fecha_nacimiento,
            'calle' => strtoupper($padron->calle),
            'numero_calle' => $padron->numero_calle,
            'piso_departamento' => $padron->piso,
            'ciudad' => strtoupper($padron->ciudad),
            'provincia' => strtoupper($padron->ciudad),
            'notes' => $this->normalizarComentarios($padron),
            'last_modified_by' => $padron->usuario_id,

        ]);

        $padronTelefonosService = new PadronTelefonosService();
        $padronTelefonosService->CargarTelefonos($padron, $padronCreado->id);
    }

    public function editaPadron($padron)
    {
        try {
            // Buscar el registro existente
            $padronExistente = Padron::find($padron->id);

            if (!$padronExistente) {
                Log::error("Padrón no encontrado con ID: {$padron->id}");
                return response()->json([
                    'success' => false,
                    'message' => 'Padrón no encontrado'
                ], 404);
            }

            // Actualizar datos principales
            $padronExistente->update([
                'nombre' => strtoupper($padron->nombre),
                'apellido' => strtoupper($padron->apellido),
                'documento' => $padron->documento ?? $padron->dni,
                'fecha_nacimiento' => $padron->fecha_nacimiento,
                'calle' => strtoupper($padron->calle),
                'numero_calle' => $padron->numero_calle,
                'piso_departamento' => $padron->piso,
                'ciudad' => strtoupper($padron->ciudad),
                'provincia' => strtoupper($padron->provincia), // Corregido: usar provincia en lugar de ciudad
                'notes' => $this->normalizarComentarios($padron),
                'last_modified_by' => $padron->usuario_id,
            ]);

            // Procesar teléfonos si existen
            if (!empty($padron->telefonos)) {
                $telefonos = json_decode($padron->telefonos, true);
                if ($telefonos) {
                    $padronTelefonosService = new PadronTelefonosService();
                    $padronTelefonosService->actualizarTelefonos($telefonos, $padron->id);
                }
            }

            //Log::info("Padrón actualizado correctamente: ID {$padron->id}");

            return response()->json([
                'success' => true,
                'message' => 'Padrón actualizado correctamente'
            ]);

        } catch (\Exception $e) {
            Log::error("Error al actualizar padrón: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el padrón'
            ], 500);
        }
    }

    /**
     * Obtener el comentario del padrón enviado por el frontend.
     *
     * El frontend envía el campo `notes` (nombre real de la columna), mientras que
     * otros consumidores históricos envían `comentarios`. Se respeta el valor tal
     * cual llega cuando es una cadena vacía, para permitir borrar el comentario.
     *
     * @param \Illuminate\Http\Request $padron  Datos recibidos en la petición.
     * @return string|null Comentario en mayúsculas, cadena vacía o null si no se envió.
     */
    private function normalizarComentarios($padron)
    {
        $comentario = $padron->notes ?? $padron->comentarios;

        return $comentario !== null ? strtoupper($comentario) : null;
    }

    public function padronActivoAlquiler(){
        $padron = Propiedades_padron::where('baja', 'no')
        ->join('padron', 'propiedades_padron.padron_id', '=', 'padron.id')
        ->select('padron.*')
        ->get();
        return $padron;
    }
}
