<?php

use App\Models\At_cl\Propiedad;
use App\Models\usuarios_y_permisos\Usuario;
use App\Services\proceso\RepactadoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pruebas adversariales de la vinculación de repactado y rescisión con
 * proceso_propiedad por ciclo.
 *
 * Solo escribe en mysql10 dentro de una transacción revertida al finalizar.
 */
beforeEach(function () {
    DB::connection('mysql10')->beginTransaction();
});

afterEach(function () {
    DB::connection('mysql10')->rollBack();
});

if (!function_exists('propiedadAdvVinculacion')) {
    /**
     * Devuelve una propiedad real sin procesos asociados para las pruebas adversariales.
     *
     * @return int ID de la propiedad disponible.
     */
    function propiedadAdvVinculacion(): int
    {
        $ids = DB::connection('mysql10')->table('proceso_propiedad')->pluck('id_propiedad');

        return (int) Propiedad::query()->whereNotIn('id', $ids)->value('id');
    }
}

if (!function_exists('crearProcesoAdvVinculacion')) {
    /**
     * Crea un proceso adversarial con historiales de reserva, contrato e inventario
     * y los enlaza en ambos sentidos, devolviendo el ID del proceso.
     *
     * @param int $propiedadId Propiedad del proceso.
     * @param string $fechaReserva Fecha de reserva usada por el criterio de elegibilidad.
     * @param int $estadoReserva Estado del historial de reserva.
     * @param int $estadoContrato Estado del historial de contrato.
     * @param int|null $estadoDpto Estado del inventario, o null si no tiene.
     * @return int ID del proceso creado.
     */
    function crearProcesoAdvVinculacion(int $propiedadId, string $fechaReserva, int $estadoReserva, int $estadoContrato, ?int $estadoDpto = null): int
    {
        $conexion = DB::connection('mysql10');
        $usuarioId = (int) Usuario::query()->value('id') ?: 1;

        $idReserva = $conexion->table('historial_estado_reserva')->insertGetId([
            'id_estado' => $estadoReserva,
            'fecha_carga' => '2099-01-01 00:00:00',
            'quien_cargo' => $usuarioId,
        ]);
        $idContrato = $conexion->table('historial_estado_contrato')->insertGetId([
            'id_estado' => $estadoContrato,
            'fecha_carga' => '2099-01-01 00:00:00',
            'quien_cargo' => $usuarioId,
        ]);
        $idDpto = null;
        if ($estadoDpto !== null) {
            $idDpto = $conexion->table('historial_estado_dpto')->insertGetId([
                'id_estado' => $estadoDpto,
                'fecha_carga' => '2099-01-01 00:00:00',
                'quien_cargo' => $usuarioId,
            ]);
        }

        $idProceso = $conexion->table('proceso_propiedad')->insertGetId([
            'asesor' => $usuarioId,
            'fecha_reserva' => $fechaReserva,
            'id_propiedad' => $propiedadId,
            'tipo_reserva' => 'EFECTIVO',
            'moneda' => '$',
            'monto_reserva' => 0,
            'monto_aceptado' => 0,
            'id_historial_estado_reserva' => $idReserva,
            'id_historial_estado_contrato' => $idContrato,
            'id_historial_estado_dpto' => $idDpto,
        ]);

        $conexion->table('historial_estado_reserva')->where('id', $idReserva)->update(['id_proceso_propiedad' => $idProceso]);
        $conexion->table('historial_estado_contrato')->where('id', $idContrato)->update(['id_proceso_propiedad' => $idProceso]);
        if ($idDpto !== null) {
            $conexion->table('historial_estado_dpto')->where('id', $idDpto)->update(['id_proceso_propiedad' => $idProceso]);
        }

        return $idProceso;
    }
}

if (!function_exists('crearRepactadoAdvVinculacion')) {
    /**
     * Inserta un historial de repactado mínimo y devuelve su ID.
     *
     * @param int $propiedadId Propiedad del historial.
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param array $extra Columnas adicionales que sobrescriben los valores por defecto.
     * @return int ID del historial creado.
     */
    function crearRepactadoAdvVinculacion(int $propiedadId, string $periodo, array $extra = []): int
    {
        return DB::connection('mysql10')->table('historial_estado_repactado')->insertGetId(array_merge([
            'estado' => 1,
            'quien_guardo' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'monto_alquiler_viejo' => 1000,
            'monto_documento' => 0,
            'reconocimiento' => 0,
            'inicio_contrato' => '2099-01-01',
            'vencimiento_contrato' => '2099-12-31',
        ], $extra));
    }
}

if (!function_exists('crearRescicionAdvVinculacion')) {
    /**
     * Inserta un historial de rescisión mínimo y devuelve su ID.
     *
     * @param int $propiedadId Propiedad del historial.
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param array $extra Columnas adicionales que sobrescriben los valores por defecto.
     * @return int ID del historial creado.
     */
    function crearRescicionAdvVinculacion(int $propiedadId, string $periodo, array $extra = []): int
    {
        return DB::connection('mysql10')->table('historial_estado_rescicion')->insertGetId(array_merge([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-12-31',
            'quien_modifico' => 1,
        ], $extra));
    }
}

it('ADVERSARIAL elige como máximo la fecha de reserva dentro del mes de inicio y descarta caídos', function () {
    $propiedadId = propiedadAdvVinculacion();
    $periodo = '2099-05';

    crearProcesoAdvVinculacion($propiedadId, '2099-01-31 23:59:59', 4, 5, null);
    crearProcesoAdvVinculacion($propiedadId, '2099-01-31 23:59:59', 3, 6, null);
    crearProcesoAdvVinculacion($propiedadId, '2099-01-31 23:59:59', 3, 5, 4);
    crearProcesoAdvVinculacion($propiedadId, '2099-02-01 00:00:00', 3, 5, null);
    $elegible = crearProcesoAdvVinculacion($propiedadId, '2099-01-31 23:59:59', 3, 5, 1);

    $idRepactado = crearRepactadoAdvVinculacion($propiedadId, $periodo);
    $service = new RepactadoService();
    $metodo = new ReflectionMethod($service, 'vincularProcesoPropiedad');
    $metodo->setAccessible(true);
    $metodo->invoke($service, $propiedadId, $periodo, \App\Models\proceso\Historial_estado_repactado::findOrFail($idRepactado), '2099-01-15');

    expect((int) DB::connection('mysql10')->table('historial_estado_repactado')->where('id', $idRepactado)->value('id_proceso_propiedad'))
        ->toBe($elegible);
});

it('ADVERSARIAL no reutiliza un proceso si la contraparte ya tiene su propia columna ocupada por otro ciclo', function () {
    $propiedadId = propiedadAdvVinculacion();
    $periodo = '2099-06';

    $otroProceso = crearProcesoAdvVinculacion($propiedadId, '2099-01-10 00:00:00', 3, 5, null);
    $repactadoViejo = crearRepactadoAdvVinculacion($propiedadId, '2099-05');
    DB::connection('mysql10')->table('proceso_propiedad')->where('id', $otroProceso)->update([
        'id_historial_estado_repactado' => $repactadoViejo,
    ]);

    $rescicionContraparte = crearRescicionAdvVinculacion($propiedadId, $periodo, [
        'id_proceso_propiedad' => $otroProceso,
    ]);
    $repactadoNuevo = crearRepactadoAdvVinculacion($propiedadId, $periodo);

    $service = new RepactadoService();
    $metodo = new ReflectionMethod($service, 'vincularProcesoPropiedad');
    $metodo->setAccessible(true);
    $metodo->invoke($service, $propiedadId, $periodo, \App\Models\proceso\Historial_estado_repactado::findOrFail($repactadoNuevo), '2099-01-10');

    $proceso = DB::connection('mysql10')->table('proceso_propiedad')->where('id', $otroProceso)->first();
    $historial = DB::connection('mysql10')->table('historial_estado_repactado')->where('id', $repactadoNuevo)->first();

    expect((int) $proceso->id_historial_estado_repactado)->toBe($repactadoViejo)
        ->and($historial->id_proceso_propiedad)->toBeNull();
});

it('ADVERSARIAL el fallback sin vínculo excluye filas que ya pertenecen a un proceso por la clave foránea del proceso', function () {
    $propiedadId = propiedadAdvVinculacion();
    $periodo = '2099-07';

    $idBase = crearRescicionAdvVinculacion($propiedadId, $periodo, ['observacion' => 'Base']);
    $idLegacy = crearRescicionAdvVinculacion($propiedadId, $periodo, ['observacion' => 'Legacy de otro ciclo']);

    $otroProceso = crearProcesoAdvVinculacion($propiedadId, '2099-01-10 00:00:00', 3, 5, null);
    DB::connection('mysql10')->table('proceso_propiedad')->where('id', $otroProceso)->update([
        'id_historial_estado_rescicion' => $idLegacy,
    ]);

    $resultado = (new \App\Services\proceso\RescicionService())->getObservacionesRescicion(
        Request::create('/getObservacionesRescicion', 'GET', ['id' => $idBase])
    );

    $ids = collect($resultado['data']['rescisiones'])->pluck('id')->all();

    expect($ids)->toBe([$idBase])
        ->and($ids)->not->toContain($idLegacy);
});
