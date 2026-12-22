<?php

use App\Models\At_cl\Propiedad;
use App\Models\usuarios_y_permisos\Usuario;
use App\Services\proceso\RepactadoService;
use App\Services\proceso\RescicionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pruebas de integración de la vinculación entre proceso_propiedad y los
 * historiales de repactado y rescisión por ciclo.
 *
 * Todas las escrituras se ejecutan sobre mysql10 dentro de una transacción que
 * se revierte al finalizar cada prueba; las propiedades usadas son ficticias y
 * no requieren datos en mysql2.
 */
beforeEach(function () {
    DB::connection('mysql10')->beginTransaction();
});

afterEach(function () {
    DB::connection('mysql10')->rollBack();
});

if (!function_exists('crearProcesoVinculacionPrueba')) {
    /**
     * Crea un proceso de prueba con sus historiales de reserva, contrato e inventario
     * y devuelve el ID del proceso.
     *
     * Los historiales se crean primero y luego se enlazan al proceso en ambos
     * sentidos para que las pruebas ejerciten la vinculación por ciclo.
     *
     * @param int $propiedadId Propiedad del proceso.
     * @param string|null $fechaReserva Fecha de reserva usada por el criterio de elegibilidad.
     * @param int $estadoReserva Estado del historial de reserva (4 = caída).
     * @param int $estadoContrato Estado del historial de contrato (6 = caído).
     * @param int|null $estadoDpto Estado del inventario, o null si no tiene.
     * @param int|null $idHistorialRepactado Historial de repactado ya vinculado al proceso.
     * @param int|null $idHistorialRescicion Historial de rescisión ya vinculado al proceso.
     * @return int ID del proceso creado.
     */
    function crearProcesoVinculacionPrueba(
        int $propiedadId,
        ?string $fechaReserva = '2099-01-15 00:00:00',
        int $estadoReserva = 3,
        int $estadoContrato = 5,
        ?int $estadoDpto = null,
        ?int $idHistorialRepactado = null,
        ?int $idHistorialRescicion = null
    ): int {
        $conexion = DB::connection('mysql10');
        $usuarioId = (int) Usuario::query()->value('id');
        $usuarioId = $usuarioId ?: 1;

        $idReserva = $conexion->table('historial_estado_reserva')->insertGetId([
            'id_estado' => $estadoReserva,
            'observaciones' => 'Reserva de prueba',
            'fecha_carga' => '2099-01-10 10:00:00',
            'quien_cargo' => $usuarioId,
        ]);

        $idContrato = $conexion->table('historial_estado_contrato')->insertGetId([
            'id_estado' => $estadoContrato,
            'observaciones' => 'Contrato de prueba',
            'fecha_carga' => '2099-01-11 10:00:00',
            'quien_cargo' => $usuarioId,
        ]);

        $idDpto = null;

        if ($estadoDpto !== null) {
            $idDpto = $conexion->table('historial_estado_dpto')->insertGetId([
                'id_estado' => $estadoDpto,
                'observaciones' => 'Inventario de prueba',
                'fecha_carga' => '2099-01-12 10:00:00',
                'quien_cargo' => $usuarioId,
            ]);
        }

        $idProceso = $conexion->table('proceso_propiedad')->insertGetId([
            'asesor' => $usuarioId,
            'fecha_reserva' => $fechaReserva,
            'fecha_fin_reserva' => null,
            'id_propiedad' => $propiedadId,
            'tipo_reserva' => 'EFECTIVO',
            'moneda' => '$',
            'monto_reserva' => 0,
            'monto_aceptado' => 0,
            'id_historial_estado_reserva' => $idReserva,
            'id_historial_estado_contrato' => $idContrato,
            'id_historial_estado_dpto' => $idDpto,
            'id_historial_estado_repactado' => $idHistorialRepactado,
            'id_historial_estado_rescicion' => $idHistorialRescicion,
        ]);

        $conexion->table('historial_estado_reserva')
            ->where('id', $idReserva)
            ->update(['id_proceso_propiedad' => $idProceso]);

        $conexion->table('historial_estado_contrato')
            ->where('id', $idContrato)
            ->update(['id_proceso_propiedad' => $idProceso]);

        if ($idDpto !== null) {
            $conexion->table('historial_estado_dpto')
                ->where('id', $idDpto)
                ->update(['id_proceso_propiedad' => $idProceso]);
        }

        return $idProceso;
    }
}

if (!function_exists('crearHistorialRepactadoPrueba')) {
    /**
     * Inserta un historial de repactado mínimo del período y devuelve su ID.
     *
     * @param int $propiedadId Propiedad del historial.
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param array $extra Columnas adicionales que sobrescriben los valores por defecto.
     * @return int ID del historial creado.
     */
    function crearHistorialRepactadoPrueba(int $propiedadId, string $periodo, array $extra = []): int
    {
        return DB::connection('mysql10')->table('historial_estado_repactado')->insertGetId(array_merge([
            'estado' => 1,
            'cuenta_corriente' => 'Buena',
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

if (!function_exists('crearHistorialRescicionPrueba')) {
    /**
     * Inserta un historial de rescisión mínimo del período y devuelve su ID.
     *
     * @param int $propiedadId Propiedad del historial.
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param array $extra Columnas adicionales que sobrescriben los valores por defecto.
     * @return int ID del historial creado.
     */
    function crearHistorialRescicionPrueba(int $propiedadId, string $periodo, array $extra = []): int
    {
        return DB::connection('mysql10')->table('historial_estado_rescicion')->insertGetId(array_merge([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'VTO. CONTRATO',
            'vencimiento_contrato' => '2099-12-31',
            'quien_modifico' => 1,
        ], $extra));
    }
}

if (!function_exists('propiedadVinculacionPrueba')) {
    /**
     * Devuelve una propiedad real que todavía no participa en ningún proceso de prueba.
     *
     * @return int ID de la propiedad disponible.
     */
    function propiedadVinculacionPrueba(): int
    {
        $idsEnProceso = DB::connection('mysql10')->table('proceso_propiedad')->pluck('id_propiedad');

        return (int) Propiedad::query()->whereNotIn('id', $idsEnProceso)->value('id');
    }
}

it('vincula repactado y rescisión simultáneos al mismo proceso y descarta procesos caídos', function () {
    $propiedadId = propiedadVinculacionPrueba();
    $periodo = '2099-08';

    // Candidatos que no deben elegirse: reserva caída, contrato caído, inventario caído
    // y reserva posterior al mes de inicio del contrato.
    crearProcesoVinculacionPrueba($propiedadId, '2099-01-10 00:00:00', 4, 5, null);
    crearProcesoVinculacionPrueba($propiedadId, '2099-01-10 00:00:00', 3, 6, null);
    crearProcesoVinculacionPrueba($propiedadId, '2099-01-10 00:00:00', 3, 5, 4);
    crearProcesoVinculacionPrueba($propiedadId, '2099-02-01 00:00:00', 3, 5, null);

    $procesoElegible = crearProcesoVinculacionPrueba($propiedadId, '2099-01-31 00:00:00', 3, 5, 3);

    $idRepactado = crearHistorialRepactadoPrueba($propiedadId, $periodo, [
        'observaciones_estado' => 'Observación repactado',
    ]);
    $idRescicion = crearHistorialRescicionPrueba($propiedadId, $periodo, [
        'motivo' => 'RESCICION',
        'observacion' => 'Observación rescisión',
    ]);

    $servicioRepactado = new RepactadoService();
    $metodoRepactado = new ReflectionMethod($servicioRepactado, 'vincularProcesoPropiedad');
    $metodoRepactado->setAccessible(true);
    $historialRepactado = \App\Models\proceso\Historial_estado_repactado::findOrFail($idRepactado);
    $metodoRepactado->invoke($servicioRepactado, $propiedadId, $periodo, $historialRepactado, '2099-01-10');

    expect((int) $historialRepactado->fresh()->id_proceso_propiedad)->toBe($procesoElegible);

    $servicioRescicion = new RescicionService();
    $metodoRescicion = new ReflectionMethod($servicioRescicion, 'vincularProcesoPropiedad');
    $metodoRescicion->setAccessible(true);
    $historialRescicion = \App\Models\proceso\Historial_estado_rescicion::findOrFail($idRescicion);
    $metodoRescicion->invoke($servicioRescicion, $propiedadId, $periodo, $historialRescicion, '2099-01-10');

    $proceso = DB::connection('mysql10')->table('proceso_propiedad')->where('id', $procesoElegible)->first();

    expect((int) $proceso->id_historial_estado_repactado)->toBe($idRepactado)
        ->and((int) $proceso->id_historial_estado_rescicion)->toBe($idRescicion)
        ->and((int) $historialRescicion->fresh()->id_proceso_propiedad)->toBe($procesoElegible);
});

it('conserva id_proceso_propiedad al actualizar un repactado y mueve el proceso al nuevo historial', function () {
    $propiedadId = propiedadVinculacionPrueba();
    $periodo = '2099-09';

    $idRepactado = crearHistorialRepactadoPrueba($propiedadId, $periodo);
    $idProceso = crearProcesoVinculacionPrueba(
        $propiedadId,
        '2099-01-15 00:00:00',
        3,
        5,
        null,
        $idRepactado
    );

    DB::connection('mysql10')->table('historial_estado_repactado')
        ->where('id', $idRepactado)
        ->update(['id_proceso_propiedad' => $idProceso]);

    $resultado = (new RepactadoService())->updateRepactado(Request::create('/updateRepactado', 'PUT', [
        'id' => $idRepactado,
        'estado' => 2,
        'cuenta_corriente' => 'Buena',
        'observaciones_estado' => 'Versión actualizada',
        'monto_documento' => 0,
        'reconocimiento' => 0,
    ]));

    $nuevoHistorial = $resultado['data'];
    $proceso = DB::connection('mysql10')->table('proceso_propiedad')->where('id', $idProceso)->first();

    expect((int) $nuevoHistorial->id_proceso_propiedad)->toBe($idProceso)
        ->and((int) $proceso->id_historial_estado_repactado)->toBe((int) $nuevoHistorial->id)
        ->and((int) DB::connection('mysql10')->table('historial_estado_repactado')->where('id', $idRepactado)->value('id_proceso_propiedad'))->toBe($idProceso);
});

it('aisla las observaciones por proceso y no mezcla filas sin vínculo del mismo período', function () {
    $propiedadId = propiedadVinculacionPrueba();
    $periodo = '2099-10';
    $usuarioId = (int) Usuario::query()->value('id');

    $idRepactado = crearHistorialRepactadoPrueba($propiedadId, $periodo, [
        'observaciones_estado' => 'Repactado del ciclo',
    ]);
    $idRescicion = crearHistorialRescicionPrueba($propiedadId, $periodo, [
        'motivo' => 'RESCICION',
        'observacion' => 'Rescisión del ciclo',
    ]);

    $idProceso = crearProcesoVinculacionPrueba(
        $propiedadId,
        '2099-01-15 00:00:00',
        3,
        5,
        3,
        $idRepactado,
        $idRescicion
    );

    DB::connection('mysql10')->table('historial_estado_repactado')
        ->where('id', $idRepactado)->update(['id_proceso_propiedad' => $idProceso]);
    DB::connection('mysql10')->table('historial_estado_rescicion')
        ->where('id', $idRescicion)->update(['id_proceso_propiedad' => $idProceso]);

    $idRepactadoAjeno = crearHistorialRepactadoPrueba($propiedadId, $periodo, [
        'observaciones_estado' => 'Repactado de otro ciclo',
    ]);
    $idRescicionAjena = crearHistorialRescicionPrueba($propiedadId, $periodo, [
        'observacion' => 'Rescisión de otro ciclo',
    ]);
    $idProcesoAjeno = crearProcesoVinculacionPrueba($propiedadId, '2099-03-01 00:00:00', 3, 5, null);
    DB::connection('mysql10')->table('historial_estado_repactado')
        ->where('id', $idRepactadoAjeno)->update(['id_proceso_propiedad' => $idProcesoAjeno]);
    DB::connection('mysql10')->table('historial_estado_rescicion')
        ->where('id', $idRescicionAjena)->update(['id_proceso_propiedad' => $idProcesoAjeno]);

    // Registrar observaciones en reserva, contrato e inventario del proceso elegido.
    DB::connection('mysql10')->table('historial_estado_reserva')
        ->where('id_proceso_propiedad', $idProceso)
        ->update(['observaciones' => 'Reserva del ciclo']);
    DB::connection('mysql10')->table('historial_estado_contrato')
        ->where('id_proceso_propiedad', $idProceso)
        ->update(['observaciones' => 'Contrato del ciclo']);
    DB::connection('mysql10')->table('historial_estado_dpto')
        ->where('id_proceso_propiedad', $idProceso)
        ->update(['observaciones' => 'Inventario del ciclo']);

    $resultado = (new RescicionService())->getObservacionesRescicion(
        Request::create('/getObservacionesRescicion', 'GET', ['id' => $idRepactado, 'origen' => 'repactado'])
    );

    $data = $resultado['data'];

    expect($data['procesoPropiedadId'])->toBe($idProceso)
        ->and(collect($data['repactados'])->pluck('id')->all())->toBe([$idRepactado])
        ->and(collect($data['rescisiones'])->pluck('id')->all())->toBe([$idRescicion])
        ->and(collect($data['reservas'])->pluck('observacion')->all())->toBe(['Reserva del ciclo'])
        ->and(collect($data['contratos'])->pluck('observacion')->all())->toBe(['Contrato del ciclo'])
        ->and(collect($data['inventarios'])->pluck('observacion')->all())->toBe(['Inventario del ciclo']);
});

it('sin vínculo mantiene el fallback por período pero excluye filas asociadas a otro proceso', function () {
    $propiedadId = propiedadVinculacionPrueba();
    $periodo = '2099-11';

    $idBase = crearHistorialRescicionPrueba($propiedadId, $periodo, [
        'observacion' => 'Sin proceso',
    ]);
    $idRepactadoLibre = crearHistorialRepactadoPrueba($propiedadId, $periodo, [
        'observaciones_estado' => 'Repactado libre',
    ]);
    $idProcesoAjeno = crearProcesoVinculacionPrueba($propiedadId, '2099-01-15 00:00:00', 3, 5, null);
    $idRepactadoVinculado = crearHistorialRepactadoPrueba($propiedadId, $periodo, [
        'observaciones_estado' => 'Repactado vinculado',
        'id_proceso_propiedad' => $idProcesoAjeno,
    ]);

    $resultado = (new RescicionService())->getObservacionesRescicion(
        Request::create('/getObservacionesRescicion', 'GET', ['id' => $idBase])
    );

    $data = $resultado['data'];

    expect($data['procesoPropiedadId'])->toBeNull()
        ->and($data['reservas'])->toBe([])
        ->and($data['contratos'])->toBe([])
        ->and($data['inventarios'])->toBe([])
        ->and(collect($data['repactados'])->pluck('id')->all())->toBe([$idRepactadoLibre])
        ->and(collect($data['repactados'])->pluck('id')->all())->not->toContain($idRepactadoVinculado)
        ->and(collect($data['rescisiones'])->pluck('id')->all())->toBe([$idBase]);
});

it('getHistorialReservaAlquiler agrega los historiales de repactado y rescisión del proceso', function () {
    $usuario = Usuario::query()->firstOrFail();
    $propiedadId = propiedadVinculacionPrueba();
    $periodo = '2099-12';

    $idRepactado = crearHistorialRepactadoPrueba($propiedadId, $periodo, [
        'observaciones_estado' => 'Repactado endpoint',
        'quien_guardo' => $usuario->id,
        'fecha_carga' => '2099-12-01 09:00:00',
    ]);
    $idRescicion = crearHistorialRescicionPrueba($propiedadId, $periodo, [
        'observacion' => 'Rescisión endpoint',
        'quien_modifico' => $usuario->id,
        'fecha_carga' => '2099-12-02 09:00:00',
    ]);
    $idProceso = crearProcesoVinculacionPrueba(
        $propiedadId,
        '2099-01-15 00:00:00',
        3,
        5,
        null,
        $idRepactado,
        $idRescicion
    );
    DB::connection('mysql10')->table('historial_estado_repactado')
        ->where('id', $idRepactado)->update(['id_proceso_propiedad' => $idProceso]);
    DB::connection('mysql10')->table('historial_estado_rescicion')
        ->where('id', $idRescicion)->update(['id_proceso_propiedad' => $idProceso]);

    $response = $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getHistorialReservaAlquiler?id=' . $idProceso);

    $response->assertOk()->assertJsonPath('historialRepactados.0.id', $idRepactado)
        ->assertJsonPath('historialRepactados.0.observacion', 'Repactado endpoint')
        ->assertJsonPath('historialResciciones.0.id', $idRescicion)
        ->assertJsonPath('historialResciciones.0.observacion', 'Rescisión endpoint');

    $json = $response->json();
    expect(collect($json['historialRepactados'])->pluck('id')->all())->toBe([$idRepactado])
        ->and(collect($json['historialResciciones'])->pluck('id')->all())->toBe([$idRescicion]);
});
