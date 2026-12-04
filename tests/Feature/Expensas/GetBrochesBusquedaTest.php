<?php

use App\Services\impuesto\EXP\ExpensasService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('mysql9')->beginTransaction();
});

afterEach(function () {
    DB::connection('mysql9')->rollBack();
});

/**
 * Inserta un conjunto mínimo de registros en mysql9 para probar getBrochesService.
 *
 * @return array{mes:int, anio:int, folio_a:string, folio_b:string, id_broche_a:int, id_broche_b:int, id_broche_otro_mes:int}
 */
function crearDatosPruebaBroches(): array
{
    $conn = DB::connection('mysql9');

    $idAdmin = $conn->table('exp_administrador_consorcio')->insertGetId([
        'nombre' => 'Admin Test Busqueda',
        'cuit' => '20-00000000-0',
    ]);

    $idEdificio = $conn->table('exp_edificios')->insertGetId([
        'id_administrador_consorcio' => $idAdmin,
        'direccion' => 'Calle Test',
        'altura' => '100',
        'nombre_consorcio' => 'Consorcio Test',
    ]);

    $casaA = 990001;
    $casaB = 990002;
    $folioA = '994917';
    $folioB = '998822';

    $conn->table('exp_unidades_sys')->insert([
        'casa' => $casaA,
        'folio' => $folioA,
    ]);

    $conn->table('exp_unidades_sys')->insert([
        'casa' => $casaB,
        'folio' => $folioB,
    ]);

    $idUnidadA = $conn->table('exp_unidades')->insertGetId([
        'id_edificio' => $idEdificio,
        'id_casa' => $casaA,
        'unidad' => '1A',
        'piso' => '1',
        'depto' => 'A',
        'tipo' => 'ORDINARIA',
    ]);

    $idUnidadB = $conn->table('exp_unidades')->insertGetId([
        'id_edificio' => $idEdificio,
        'id_casa' => $casaB,
        'unidad' => '2B',
        'piso' => '2',
        'depto' => 'B',
        'tipo' => 'EXTRAORDINARIA',
    ]);

    $mes = 11;
    $anio = 2099;

    $idBrocheA = $conn->table('exp_broche')->insertGetId([
        'unidad' => $idUnidadA,
        'administra' => $idAdmin,
        'vencimiento' => '2099-11-15',
        'periodo' => '11',
        'anio' => '2099',
        'extraordinaria' => 0,
        'ordinaria' => 1000,
        'redondeo' => 0,
        'total' => 1000,
    ]);

    $idBrocheB = $conn->table('exp_broche')->insertGetId([
        'unidad' => $idUnidadB,
        'administra' => $idAdmin,
        'vencimiento' => '2099-11-20',
        'periodo' => '11',
        'anio' => '2099',
        'extraordinaria' => 2000,
        'ordinaria' => 0,
        'redondeo' => 0,
        'total' => 2000,
    ]);

    // Registro fuera del período consultado para verificar que el filtro mes/año sigue aplicando.
    $idBrocheOtroMes = $conn->table('exp_broche')->insertGetId([
        'unidad' => $idUnidadA,
        'administra' => $idAdmin,
        'vencimiento' => '2099-10-15',
        'periodo' => '10',
        'anio' => '2099',
        'extraordinaria' => 0,
        'ordinaria' => 1500,
        'redondeo' => 0,
        'total' => 1500,
    ]);

    return [
        'mes' => $mes,
        'anio' => $anio,
        'folio_a' => $folioA,
        'folio_b' => $folioB,
        'id_broche_a' => $idBrocheA,
        'id_broche_b' => $idBrocheB,
        'id_broche_otro_mes' => $idBrocheOtroMes,
    ];
}

it('filtra broches por folio exacto y parcial dentro del mes y año indicados', function () {
    $datos = crearDatosPruebaBroches();
    $service = app(ExpensasService::class);

    // Búsqueda exacta por folio
    $resultadoExacto = $service->getBrochesService($datos['mes'], $datos['anio'], $datos['folio_a']);
    $idsExacto = collect($resultadoExacto['broches'])->pluck('id_broche')->all();

    expect($idsExacto)->toContain($datos['id_broche_a'])
        ->not->toContain($datos['id_broche_b'])
        ->not->toContain($datos['id_broche_otro_mes']);

    // Búsqueda parcial por folio
    $resultadoParcial = $service->getBrochesService($datos['mes'], $datos['anio'], '4917');
    $idsParcial = collect($resultadoParcial['broches'])->pluck('id_broche')->all();

    expect($idsParcial)->toContain($datos['id_broche_a'])
        ->not->toContain($datos['id_broche_b'])
        ->not->toContain($datos['id_broche_otro_mes']);
});

it('filtra broches por tipo dentro del mes y año indicados', function () {
    $datos = crearDatosPruebaBroches();
    $service = app(ExpensasService::class);

    $resultado = $service->getBrochesService($datos['mes'], $datos['anio'], 'ORDINARIA');
    $ids = collect($resultado['broches'])->pluck('id_broche')->all();

    // Nota: 'ORDINARIA' coincide con 'ORDINARIA' y también con 'EXTRAORDINARIA' por LIKE %ORDINARIA%.
    // Verificamos que al menos incluye el broche de la unidad ORDINARIA y excluye el de otro mes.
    expect($ids)->toContain($datos['id_broche_a'])
        ->not->toContain($datos['id_broche_otro_mes']);

    // Búsqueda específica que solo coincide con EXTRAORDINARIA
    $resultadoExtra = $service->getBrochesService($datos['mes'], $datos['anio'], 'EXTRAORDINARIA');
    $idsExtra = collect($resultadoExtra['broches'])->pluck('id_broche')->all();

    expect($idsExtra)->toContain($datos['id_broche_b'])
        ->not->toContain($datos['id_broche_a'])
        ->not->toContain($datos['id_broche_otro_mes']);
});

it('mantiene el comportamiento del período cuando busqueda es null o vacía', function () {
    $datos = crearDatosPruebaBroches();
    $service = app(ExpensasService::class);

    foreach ([null, '', '   '] as $busquedaVacia) {
        $resultado = $service->getBrochesService($datos['mes'], $datos['anio'], $busquedaVacia);
        $ids = collect($resultado['broches'])->pluck('id_broche')->all();

        expect($ids)->toContain($datos['id_broche_a'])
            ->toContain($datos['id_broche_b'])
            ->not->toContain($datos['id_broche_otro_mes'])
            ->and($resultado['periodo_actual'])->toBe([
                'mes' => $datos['mes'],
                'anio' => $datos['anio'],
            ]);
    }
});
