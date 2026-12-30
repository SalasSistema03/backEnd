<?php

use App\Models\proceso\Historial_estado_rescicion;
use App\Services\proceso\RescicionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pruebas adversariales del servicio de rescisiones.
 *
 * Reproducen el desacople entre el motivo emitido por atributosCreacion y el
 * exigido por updateRescicion, y ejercitan casos borde de fechas, solapamiento,
 * vinculación de parámetros y listado sin filtro de motivo. Solo leen mysql2;
 * la prueba de actualización envuelve sus escrituras en una transacción que se
 * revierte sobre mysql10.
 */

it('ADVERSARIAL updateRescicion debe encontrar una rescisión creada con el motivo que emite atributosCreacion', function () {
    $service = new RescicionService();

    $crear = new ReflectionMethod($service, 'atributosCreacion');
    $crear->setAccessible(true);

    $atributos = $crear->invoke(
        $service,
        (object) ['rescicion' => '2026-06-10', 'finaliza' => '2026-12-31'],
        1,
        '1900-01',
        null,
        999999999
    );

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $fila = Historial_estado_rescicion::create(array_merge($atributos, [
            'quien_modifico' => 1,
        ]));

        $resultado = (new RescicionService())->updateRescicion(
            Request::create('/updateRescicion', 'PUT', [
                'id' => $fila->id,
                'fecha_verificacion' => '2026-12-01',
                'verificado' => null,
                'fecha_cierre' => '2026-12-15',
                'observacion' => 'ADVERSARIAL',
            ])
        );

        expect($resultado['success'])->toBeTrue();

        $idNueva = (int) $resultado['data']->id;

        expect($idNueva)->not->toBe((int) $fila->id);

        $original = Historial_estado_rescicion::find($fila->id);
        $nueva = Historial_estado_rescicion::find($idNueva);

        expect($original)->not->toBeNull()
            ->and($original->observacion)->toBeNull()
            ->and($nueva)->not->toBeNull()
            ->and($nueva->observacion)->toBe('ADVERSARIAL')
            ->and($nueva->motivo)->toBe($original->motivo)
            ->and($nueva->periodo_cargado)->toBe($original->periodo_cargado);
    } finally {
        $conexion->rollBack();
    }
});

it('ADVERSARIAL atributosCreacion deriva motivo y fecha efectiva en el cambio de año y con solapamiento en el mismo mes', function (string $rescicion, string $finaliza, string $motivoEsperado, string $fechaEsperada) {
    $service = new RescicionService();

    $method = new ReflectionMethod($service, 'atributosCreacion');
    $method->setAccessible(true);

    $atributos = $method->invoke(
        $service,
        (object) ['rescicion' => $rescicion, 'finaliza' => $finaliza],
        1,
        '202612',
        null,
        10
    );

    expect($atributos['motivo'])->toBe($motivoEsperado)
        ->and($atributos['vencimiento_contrato'])->toBe($fechaEsperada);
})->with([
    'rescisión en diciembre y vencimiento en enero siguiente' => ['2026-12-31', '2027-01-01', 'RESCICION', '2026-12-31'],
    'rescisión y vencimiento iguales en enero' => ['2027-01-01', '2027-01-01', 'VTO. CONTRATO', '2027-01-01'],
    'rescisión y vencimiento en el mismo mes, rescisión anticipada' => ['2026-12-01', '2026-12-31', 'RESCICION', '2026-12-01'],
]);

it('ADVERSARIAL consultaContratosDelMes vincula el período dos veces y devuelve contratos reales sin duplicados', function () {
    $service = new RescicionService();

    $method = new ReflectionMethod($service, 'consultaContratosDelMes');
    $method->setAccessible(true);

    $conexion = DB::connection('mysql2');
    $conexion->flushQueryLog();
    $conexion->enableQueryLog();

    try {
        $resultados = $method->invoke($service, '2026-12', 1);
    } finally {
        $conexion->disableQueryLog();
    }

    $consultas = collect($conexion->getQueryLog());

    expect($consultas)->toHaveCount(1);

    $consulta = $consultas->first();

    expect(strtolower(ltrim($consulta['query'])))->toStartWith('select')
        ->and($consulta['bindings'])->toBe(['2026-12', '2026-12', 1]);

    expect($resultados)->not->toBeEmpty();

    $ids = array_map(fn($fila) => (int) $fila->id_contrato_cabecera, $resultados);

    expect($ids)->toBe(array_values(array_unique($ids)));

    $conRescision = array_filter(
        $resultados,
        fn($fila) => $fila->rescicion !== '0000-00-00' && $fila->rescicion < $fila->finaliza
    );
    $porVencimiento = array_filter(
        $resultados,
        fn($fila) => $fila->rescicion === '0000-00-00' || $fila->rescicion >= $fila->finaliza
    );

    expect($conRescision)->not->toBeEmpty()
        ->and($porVencimiento)->not->toBeEmpty();

    foreach ($resultados as $fila) {
        $esRescisionDelPeriodo = $fila->rescicion !== '0000-00-00'
            && $fila->rescicion < $fila->finaliza
            && substr($fila->rescicion, 0, 7) === '2026-12';

        $esVencimientoDelPeriodo = ($fila->rescicion === '0000-00-00' || $fila->rescicion >= $fila->finaliza)
            && substr($fila->finaliza, 0, 7) === '2026-12';

        expect($esRescisionDelPeriodo || $esVencimientoDelPeriodo)->toBeTrue();
    }
});

it('ADVERSARIAL contrato con rescisión y vencimiento en el mismo período no se duplica y se clasifica como rescisión', function () {
    $contrato = DB::connection('mysql2')->selectOne(
        "
        SELECT DISTINCT cc.id_contrato_cabecera, cc.id_empresa, cc.rescicion, cc.finaliza
        FROM contratos_cabecera AS cc, contratos_detalle AS cd, view_propiedades AS vp
        WHERE cc.id_contrato_cabecera = cd.id_contrato_cabecera
          AND cc.id_casa = vp.id_casa
          AND cc.rescicion <> '0000-00-00'
          AND cc.rescicion < cc.finaliza
          AND LEFT(cc.rescicion, 7) = LEFT(cc.finaliza, 7)
          AND cc.documentos = 'N'
          AND cc.id_empresa IN (1, 2, 3)
        LIMIT 1
        "
    );

    expect($contrato)->not->toBeNull();

    $periodo = substr($contrato->rescicion, 0, 7);
    $empresa = (int) $contrato->id_empresa;

    $service = new RescicionService();

    $method = new ReflectionMethod($service, 'consultaContratosDelMes');
    $method->setAccessible(true);

    $resultados = $method->invoke($service, $periodo, $empresa);

    $coincidencias = array_values(array_filter(
        $resultados,
        fn($fila) => (int) $fila->id_contrato_cabecera === (int) $contrato->id_contrato_cabecera
    ));

    expect($coincidencias)->toHaveCount(1);

    $crear = new ReflectionMethod($service, 'atributosCreacion');
    $crear->setAccessible(true);

    $atributos = $crear->invoke($service, $coincidencias[0], $empresa, $periodo, null, 10);

    expect($atributos['motivo'])->toBe('RESCICION')
        ->and($atributos['vencimiento_contrato'])->toBe($contrato->rescicion);
});

it('ADVERSARIAL getRescisionesFiltrado devuelve todas las filas del período sin filtrar por motivo y situacion coincide con el motivo guardado', function () {
    $conexion = DB::connection('mysql10');

    $periodo = $conexion->table('historial_estado_rescicion')
        ->select('periodo_cargado')
        ->groupBy('periodo_cargado')
        ->havingRaw('COUNT(DISTINCT motivo) >= 2')
        ->orderByDesc('periodo_cargado')
        ->value('periodo_cargado');

    expect($periodo)->not->toBeNull();
    expect(preg_match('/^(\d{4})-(\d{2})$/', (string) $periodo, $partes))->toBe(1);

    $filasDb = $conexion->table('historial_estado_rescicion')
        ->where('periodo_cargado', $periodo)
        ->orderByDesc('id')
        ->get();

    $ultimasPorPropiedad = $filasDb
        ->groupBy('propiedad_id')
        ->map(fn($grupo) => $grupo->first());

    $propiedadesEmpresa = DB::connection('mysql')
        ->table('empresa_propiedad')
        ->pluck('propiedad_id')
        ->map(fn($id) => (int) $id)
        ->unique();

    $esperadas = $ultimasPorPropiedad
        ->filter(fn($fila) => $propiedadesEmpresa->contains((int) $fila->propiedad_id))
        ->values();

    $motivosEsperados = $esperadas->pluck('motivo')->unique()->values()->all();

    expect(count($motivosEsperados))->toBeGreaterThanOrEqual(2);

    $filas = (new RescicionService())->getRescisionesFiltrado(
        Request::create('/getRescisionesFiltrado', 'GET', [
            'anio' => (int) $partes[1],
            'mes' => (int) $partes[2],
        ])
    );

    expect(collect($filas)->pluck('id')->sort()->values()->all())
        ->toBe($esperadas->pluck('id')->sort()->values()->all());

    $motivosPorId = $conexion->table('historial_estado_rescicion')
        ->whereIn('id', collect($filas)->pluck('id')->all())
        ->pluck('motivo', 'id');

    foreach ($filas as $fila) {
        expect($fila['situacion'])->toBe($motivosPorId[$fila['id']]);
    }

    $motivosDevueltos = collect($filas)->pluck('situacion')->unique()->values()->all();

    sort($motivosDevueltos);
    sort($motivosEsperados);

    expect($motivosDevueltos)->toBe($motivosEsperados);
});

it('ADVERSARIAL getObservacionesRescicion rechaza un id inexistente', function () {
    $service = new RescicionService();

    expect(fn () => $service->getObservacionesRescicion(
        Request::create('/getObservacionesRescicion', 'GET', ['id' => 999999999])
    ))->toThrow(\RuntimeException::class, 'La rescisión seleccionada no existe.');
});

it('ADVERSARIAL getObservacionesRescicion incluye filas sin observación, ordena por id descendente y no mezcla otros períodos', function () {
    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $propiedadId = 999999992;
        $periodo = '2099-10';

        $idBase = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-10-31',
            'observacion' => null,
            'quien_modifico' => 1,
            'fecha_carga' => null,
        ]);

        $idMasNueva = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'VTO. CONTRATO',
            'vencimiento_contrato' => '2099-10-31',
            'observacion' => 'Comentario',
            'quien_modifico' => 1,
            'fecha_carga' => '2026-12-16 12:00:00',
        ]);

        $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => '2099-09',
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-09-30',
            'observacion' => 'No debe aparecer',
            'quien_modifico' => 1,
            'fecha_carga' => '2026-12-16 12:00:00',
        ]);

        $resultado = (new RescicionService())->getObservacionesRescicion(
            Request::create('/getObservacionesRescicion', 'GET', ['id' => $idBase])
        );

        $rescisiones = $resultado['data']['rescisiones'];

        expect($rescisiones)->toHaveCount(2)
            ->and($rescisiones[0]['id'])->toBe($idMasNueva)
            ->and($rescisiones[1]['id'])->toBe($idBase)
            ->and($rescisiones[0]['observacion'])->toBe('Comentario')
            ->and($rescisiones[1]['observacion'])->toBeNull()
            ->and($rescisiones[1]['fechaCarga'])->toBeNull()
            ->and(collect($rescisiones)->pluck('observacion')->all())->not->toContain('No debe aparecer');
    } finally {
        $conexion->rollBack();
    }
});

it('ADVERSARIAL updateRescicion registra fecha_carga aunque la observación quede vacía', function () {
    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $id = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => 999999993,
            'periodo_cargado' => '2099-10',
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-10-31',
            'observacion' => null,
            'quien_modifico' => 1,
            'fecha_carga' => null,
        ]);

        $resultado = (new RescicionService())->updateRescicion(
            Request::create('/updateRescicion', 'PUT', [
                'id' => $id,
                'fecha_verificacion' => null,
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => null,
            ])
        );

        $original = $conexion->table('historial_estado_rescicion')->where('id', $id)->first();
        $nueva = $conexion->table('historial_estado_rescicion')->where('id', $resultado['data']->id)->first();

        expect($original->fecha_carga)->toBeNull()
            ->and($nueva)->not->toBeNull()
            ->and((int) $nueva->id)->not->toBe((int) $id)
            ->and($nueva->fecha_carga)->not->toBeNull();
    } finally {
        $conexion->rollBack();
    }
});
