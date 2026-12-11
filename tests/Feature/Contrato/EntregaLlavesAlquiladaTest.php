<?php

use App\Models\At_cl\Propiedad;
use App\Models\At_cl\Estado_alquiler;
use App\Models\proceso\Historial_estado_contrato;
use App\Models\proceso\Proceso_propiedad;
use App\Models\proceso\Estado_contrato;
use App\Services\contrato\ProcesoContratoService;

beforeEach(function () {
    // Limpiar procesos/historiales de pruebas previas
    $procesos = Proceso_propiedad::where('fecha_reserva', '2099-03-15')->pluck('id');
    Historial_estado_contrato::whereIn('id_proceso_propiedad', $procesos)->delete();
    Proceso_propiedad::where('fecha_reserva', '2099-03-15')->delete();
});

afterEach(function () {
    $procesos = Proceso_propiedad::where('fecha_reserva', '2099-03-15')->pluck('id');
    Historial_estado_contrato::whereIn('id_proceso_propiedad', $procesos)->delete();
    Proceso_propiedad::where('fecha_reserva', '2099-03-15')->delete();
});

it('entrega llaves: fecha presente cambia propiedad a ALQUILADA (id=3)', function () {
    // Estado inicial: propiedad en EN ALQUILER (id=1)
    $estadoInicial = Estado_alquiler::where('name', 'EN ALQUILER')->first()->id;
    $propiedad = Propiedad::create([
        'id_estado_alquiler' => $estadoInicial,
        'id_calle' => 1,
        'numero_calle' => 100,
        'id_estado_general' => 1,
        'id_inmueble' => 1,
        'id_localidad' => 1,
        'id_provincia' => 1,
        'id_zona' => 1,
        'id_barrio' => 1,
    ]);

    // Crear proceso con esa propiedad
    $historial = Historial_estado_contrato::create(['id_estado' => 3]); // estado neutro
    $proceso = Proceso_propiedad::create([
        'asesor' => 1,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 1,
        'monto_aceptado' => 1,
        'id_propiedad' => $propiedad->id,
        'id_historial_estado_contrato' => $historial->id,
        'fecha_reserva' => '2099-03-15',
    ]);

    $request = [
        'id_proceso' => $proceso->id,
        'id_estado' => 3, // estado neutro
        'fecha_finalizacion_firma_cobro' => '2026-12-15', // entrega de llaves
    ];

    $service = new ProcesoContratoService();
    $service->actualizarEstadoContrato($request, 1);

    $propiedad->refresh();
    expect($propiedad->id_estado_alquiler)->toBe(3); // ALQUILADA
});

it('entrega llaves: fecha vacía no cambia el estado de la propiedad', function () {
    $estadoInicial = Estado_alquiler::where('name', 'EN ALQUILER')->first()->id;
    $propiedad = Propiedad::create([
        'id_estado_alquiler' => $estadoInicial,
        'id_calle' => 1,
        'numero_calle' => 100,
        'id_estado_general' => 1,
        'id_inmueble' => 1,
        'id_localidad' => 1,
        'id_provincia' => 1,
        'id_zona' => 1,
        'id_barrio' => 1,
    ]);

    $historial = Historial_estado_contrato::create(['id_estado' => 3]);
    $proceso = Proceso_propiedad::create([
        'asesor' => 1,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 1,
        'monto_aceptado' => 1,
        'id_propiedad' => $propiedad->id,
        'id_historial_estado_contrato' => $historial->id,
        'fecha_reserva' => '2099-03-15',
    ]);

    $request = [
        'id_proceso' => $proceso->id,
        'id_estado' => 3,
        'fecha_finalizacion_firma_cobro' => null, // vacío
    ];

    $service = new ProcesoContratoService();
    $service->actualizarEstadoContrato($request, 1);

    $propiedad->refresh();
    expect($propiedad->id_estado_alquiler)->toBe($estadoInicial); // sin cambios
});

it('entrega llaves: propiedad ya en ALQUILADA no se pisa', function () {
    $estadoAlquilada = Estado_alquiler::where('name', 'ALQUILADA')->first()->id;
    $propiedad = Propiedad::create([
        'id_estado_alquiler' => $estadoAlquilada,
        'id_calle' => 1,
        'numero_calle' => 100,
        'id_estado_general' => 1,
        'id_inmueble' => 1,
        'id_localidad' => 1,
        'id_provincia' => 1,
        'id_zona' => 1,
        'id_barrio' => 1,
    ]);

    $historial = Historial_estado_contrato::create(['id_estado' => 3]);
    $proceso = Proceso_propiedad::create([
        'asesor' => 1,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 1,
        'monto_aceptado' => 1,
        'id_propiedad' => $propiedad->id,
        'id_historial_estado_contrato' => $historial->id,
        'fecha_reserva' => '2099-03-15',
    ]);

    $request = [
        'id_proceso' => $proceso->id,
        'id_estado' => 3,
        'fecha_finalizacion_firma_cobro' => '2026-12-15',
    ];

    $service = new ProcesoContratoService();
    $service->actualizarEstadoContrato($request, 1);

    $propiedad->refresh();
    expect($propiedad->id_estado_alquiler)->toBe($estadoAlquilada); // idempotente
});