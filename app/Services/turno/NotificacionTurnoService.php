<?php

namespace App\Services\turno;

use App\Models\turnos\Turno;
use App\Models\turnos\UsuarioNotificacionTurno;
use App\Models\turnos\UsuarioSectorNotificacion;
use Illuminate\Support\Collection;

class NotificacionTurnoService
{
    /**
     * Devuelve la configuracion de notificaciones de un usuario.
     *
     * @return array{activo: bool, sectores: array<int, int>}
     */
    public function getConfiguracion(int $usuarioId): array
    {
        $config = UsuarioNotificacionTurno::where('usuario_id', $usuarioId)->first();

        $sectores = UsuarioSectorNotificacion::where('usuario_id', $usuarioId)
            ->where('activo', 1)
            ->orderBy('sector_id')
            ->pluck('sector_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return [
            'activo' => (bool) ($config?->activo),
            'sectores' => $sectores,
        ];
    }

    /**
     * Guarda la configuracion general y los sectores habilitados.
     *
     * @param  array<int, int|string>  $sectores
     * @return array{activo: bool, sectores: array<int, int>}
     */
    public function guardarConfiguracion(int $usuarioId, bool $activo, array $sectores): array
    {
        UsuarioNotificacionTurno::updateOrCreate(
            ['usuario_id' => $usuarioId],
            ['activo' => $activo]
        );

        $sectores = collect($sectores)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        UsuarioSectorNotificacion::where('usuario_id', $usuarioId)
            ->when(
                count($sectores) > 0,
                fn ($query) => $query->whereNotIn('sector_id', $sectores),
                fn ($query) => $query
            )
            ->update(['activo' => 0]);

        foreach ($sectores as $sectorId) {
            UsuarioSectorNotificacion::updateOrCreate(
                ['usuario_id' => $usuarioId, 'sector_id' => $sectorId],
                ['activo' => 1]
            );
        }

        return $this->getConfiguracion($usuarioId);
    }

    /**
     * Turnos pendientes que debe notificar el usuario segun su configuracion.
     */
    public function getTurnosPendientes(int $usuarioId): Collection
    {
        $config = UsuarioNotificacionTurno::where('usuario_id', $usuarioId)->first();

        if (! $config || ! $config->activo) {
            return collect();
        }

        $sectoresIds = UsuarioSectorNotificacion::where('usuario_id', $usuarioId)
            ->where('activo', 1)
            ->pluck('sector_id');

        if ($sectoresIds->isEmpty()) {
            return collect();
        }

        return Turno::where('activo', 1)
            ->whereDate('fecha_carga', now()->toDateString())
            ->whereIn('sector', $sectoresIds)
            ->with('sector:id,nombre')
            ->select('id', 'numero_identificador', 'tipo_identificador', 'sector', 'fecha_carga')
            ->orderBy('fecha_carga', 'desc')
            ->get();
    }
}
