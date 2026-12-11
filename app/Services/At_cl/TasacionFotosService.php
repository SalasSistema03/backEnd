<?php

namespace App\Services\At_cl;

use App\Models\At_cl\Foto_tasacion;
use App\Models\At_cl\Tasaciones;
use App\Services\Dpto_Tecnico\InventarioRutas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Fotos de las tasaciones precargadas (`tasaciones`), mismo patrón que el
 * inventario: archivos en un recurso compartido (\\10.10.10.156) y registro
 * en BD con la URL relativa que sirve Apache.
 *
 * Carpeta física: {ruta}\tasacion_{id}\{archivo}
 * URL guardada:   /tasaciones/tasacion_{id}/{archivo}
 */
class TasacionFotosService
{
    public function carpeta(Tasaciones $tasacion): string
    {
        return config('tasaciones.fotos_ruta_fisica').'\\tasacion_'.$tasacion->id;
    }

    public function url(Tasaciones $tasacion, string $archivo): string
    {
        return config('tasaciones.fotos_url_base')."/tasacion_{$tasacion->id}/".rawurlencode($archivo);
    }

    /** Convierte la URL pública guardada en la ruta física dentro del recurso compartido. */
    public function rutaFisicaDesdeUrl(string $url): string
    {
        $base = config('tasaciones.fotos_url_base');
        $relativa = str_replace('/', '\\', rawurldecode(substr($url, strlen($base))));

        return config('tasaciones.fotos_ruta_fisica').$relativa;
    }

    /**
     * Guarda cada archivo en la carpeta de la tasación y crea su registro.
     *
     * @param  UploadedFile[]  $archivos
     * @param  string[]  $comentarios  mismo orden que $archivos
     */
    public function guardar(Tasaciones $tasacion, array $archivos, array $comentarios, ?int $userId): array
    {
        $carpeta = $this->carpeta($tasacion);

        if (! File::exists($carpeta)) {
            File::makeDirectory($carpeta, 0777, true);
        }

        // Cantidad de fotos ya cargadas para continuar la correlatividad
        $contadorActual = Foto_tasacion::where('tasacion_id', $tasacion->id)->count();

        $creadas = [];
        $destinosCreados = [];

        try {
            foreach ($archivos as $index => $file) {
                $extension = strtolower($file->getClientOriginalExtension() ?: 'jpg');
                $nombreBase = "tasacion_{$tasacion->id}_".($contadorActual + $index).".{$extension}";

                $nombre = InventarioRutas::nombreDisponible($carpeta, $nombreBase);
                $destino = $carpeta.'\\'.$nombre;

                if (! copy($file->getPathname(), $destino)) {
                    throw new \RuntimeException("No se pudo guardar la foto en {$destino}");
                }
                $destinosCreados[] = $destino;

                $creadas[] = Foto_tasacion::create([
                    'tasacion_id' => $tasacion->id,
                    'url' => $this->url($tasacion, $nombre),
                    'notes' => $comentarios[$index] ?? null,
                    'quien_cargo' => $userId,
                ]);
            }
        } catch (\Throwable $e) {
            // La transacción de BD se revierte: también se quitan los archivos de este lote.
            foreach ($destinosCreados as $destino) {
                if (File::exists($destino)) {
                    File::delete($destino);
                }
            }
            throw $e;
        }

        return $creadas;
    }

    /**
     * Actualiza comentario (notes) de fotos existentes de la tasación.
     *
     * @param  array<int, array{id:mixed, notes?:mixed}>  $modificadas
     */
    public function aplicarModificadas(Tasaciones $tasacion, array $modificadas): void
    {
        foreach ($modificadas as $modificada) {
            if (! isset($modificada['id']) || ! array_key_exists('notes', $modificada)) {
                continue;
            }

            Foto_tasacion::where('tasacion_id', $tasacion->id)
                ->where('id', (int) $modificada['id'])
                ->update(['notes' => $modificada['notes']]);
        }
    }

    /**
     * Elimina las fotos indicadas (archivo físico + registro), acotado a la tasación.
     *
     * @param  int[]  $ids
     */
    public function eliminarPorIds(Tasaciones $tasacion, array $ids): void
    {
        if (! $ids) {
            return;
        }

        $fotos = Foto_tasacion::where('tasacion_id', $tasacion->id)
            ->whereIn('id', $ids)
            ->get();

        foreach ($fotos as $foto) {
            $this->eliminar($foto);
        }
    }

    /**
     * Borra el archivo físico y después el registro. Si el archivo no se puede
     * borrar, lanza excepción y el registro queda para reintentar.
     */
    public function eliminar(Foto_tasacion $foto): void
    {
        $fisica = $this->rutaFisicaDesdeUrl($foto->url);

        if (File::exists($fisica) && ! File::delete($fisica)) {
            throw new \RuntimeException("No se pudo borrar el archivo {$fisica}");
        }

        $foto->delete();
    }

    /** Solo archivo físico, sin tocar la BD (al borrar la tasación, las filas caen por cascade). */
    public function borrarArchivo(string $url): void
    {
        try {
            $fisica = $this->rutaFisicaDesdeUrl($url);

            if (File::exists($fisica) && ! File::delete($fisica)) {
                Log::warning('TasacionFotosService: no se pudo borrar el archivo al eliminar la tasación', ['ruta' => $fisica]);
            }
        } catch (\Throwable $e) {
            Log::warning('TasacionFotosService: error al borrar archivo de tasación', ['url' => $url, 'error' => $e->getMessage()]);
        }
    }
}
