<?php

/**
 * Pruebas adversariales del flujo contrato <-> sellado.
 *
 * Folios de prueba: rango 999999101-999999130 (verificado inexistente en
 * registro_sellado antes de crear datos; distinto del rango 999999001-004
 * usado en tests/Feature/Sellado/ProcesoContratoSelladoTest.php).
 * `mysql2` nunca se escribe: solo interviene con SELECT dentro de
 * procesarRegistroSellado (Propiedades_sys / Contratos_cabecera_sys /
 * Padron_sys) sobre un folio imposible.
 */

use App\Models\At_cl\Propiedad;
use App\Models\Contable\Sellado\Registro_sellado;
use App\Models\proceso\Historial_estado_contrato;
use App\Models\proceso\Proceso_propiedad;
use App\Services\contrato\ProcesoContratoService;
use Illuminate\Http\Request;
use Mockery as M;

$GLOBALS['advSelladoProcesos'] = [];
$GLOBALS['advSelladoHistoriales'] = [];

function advSelladoRegistro(array $attrs = []): Registro_sellado
{
    return Registro_sellado::create(array_merge([
        'folio' => 999999101,
        'empresa' => 3,
        'mostrar' => 0,
        'finalizado' => 0,
    ], $attrs));
}

function advSelladoHistorial(int $idEstado = 1): Historial_estado_contrato
{
    $historial = Historial_estado_contrato::create(['id_estado' => $idEstado]);
    $GLOBALS['advSelladoHistoriales'][] = $historial->id;

    return $historial;
}

function advSelladoProceso(array $attrs = []): Proceso_propiedad
{
    $proceso = Proceso_propiedad::create(array_merge([
        'asesor' => 1,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 0,
        'monto_aceptado' => 0,
        'id_propiedad' => Propiedad::query()->value('id'),
    ], $attrs));
    $GLOBALS['advSelladoProcesos'][] = $proceso->id;

    return $proceso;
}

function advSelladoProcesoCaidoVinculado(Registro_sellado $registro): Proceso_propiedad
{
    $historial = advSelladoHistorial(6);
    $proceso = advSelladoProceso(['id_historial_estado_contrato' => $historial->id]);
    $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);
    $proceso->refresh();

    return $proceso;
}

function advSelladoServiceParaGuardar(): \App\Services\contable\sellado\RegistroSelladoService
{
    $gasto = M::mock(\App\Services\contable\sellado\ValorGastoAdminitrativoService::class);
    $gasto->shouldReceive('getAllValorGastoAdministrativo')->andReturn([
        (object) ['valor' => 1000], (object) ['valor' => 2000], (object) ['valor' => 3000],
    ]);
    $hoja = M::mock(\App\Services\contable\sellado\ValorHojaService::class);
    $hoja->shouldReceive('getAllValorHoja')->andReturn(100);
    $sellado = M::mock(\App\Services\contable\sellado\ValorSelladoService::class);
    $sellado->shouldReceive('getAllValorSellado')->andReturn([
        (object) ['valor' => 1.5, 'porcentaje' => null], (object) ['valor' => 3, 'porcentaje' => null],
    ]);
    $datosReg = M::mock(\App\Services\contable\sellado\ValorDatosRegistralesService::class);
    $datosReg->shouldReceive('getAllValorDatosRegistrales')->andReturn([
        (object) ['valor_limite' => 150000, 'precio' => 8000],
        (object) ['valor_limite' => 500000, 'precio' => 8000],
        (object) ['valor_limite' => 999999999, 'precio' => 8000],
    ]);
    $datosCalc = M::mock(\App\Services\contable\sellado\DatosCalculoService::class);

    return new \App\Services\contable\sellado\RegistroSelladoService($gasto, $hoja, $sellado, $datosReg, $datosCalc);
}

function advSelladoPayload(array $overrides = []): array
{
    return array_merge([
        'folio' => 999999101,
        'empresa' => 3,
        'nombre' => 'X',
        'cantidad_meses' => 24,
        'monto_alquiler' => 100000,
        'monto_documento' => 0,
        'monto_contrato' => 2400000,
        'hojas' => 2,
        'informe' => 0,
        'cantidad_informes' => 0,
        'tipo_contrato' => 1,
        'inq_prop' => 'NO',
        'fecha_inicio' => '2026-01-15',
    ], $overrides);
}

function advSelladoActualizarEstado(int $idProceso, int $folio, array $overrides = []): Proceso_propiedad
{
    $request = array_merge([
        'id_proceso' => $idProceso,
        'id_estado' => 1,
        'folio' => [['folio' => $folio, 'empresa_id' => 3]],
        'cant_meses' => 24,
        'precio_alquiler' => 100000,
        'monto' => 5000,
        'chojas' => 2,
        'informe' => 0,
        'CantInforme' => 0,
        'tipo_contrato' => 1,
        'inquilino_propietario' => 'NO',
        'fecha_inicio_contrato' => '2026-01-15',
        'gastos_administrativos' => 555,
    ], $overrides);

    return (new ProcesoContratoService())->actualizarEstadoContrato($request, null);
}

function advSelladoLimpiar(): void
{
    $registroIds = Registro_sellado::whereBetween('folio', [999999101, 999999130])
        ->pluck('id_registro_sellado')->all();

    $procesos = Proceso_propiedad::whereIn('id_registro_sellado', $registroIds)
        ->orWhereIn('id', $GLOBALS['advSelladoProcesos'] ?? [])
        ->get();

    $procesoIds = $procesos->pluck('id')->all();
    if ($procesoIds !== []) {
        Historial_estado_contrato::whereIn('id_proceso_propiedad', $procesoIds)->delete();
    }

    foreach ($procesos as $proceso) {
        if ($proceso->id_historial_estado_contrato) {
            Historial_estado_contrato::whereKey($proceso->id_historial_estado_contrato)->delete();
        }
        $proceso->delete();
    }

    foreach ($GLOBALS['advSelladoHistoriales'] ?? [] as $historialId) {
        Historial_estado_contrato::whereKey($historialId)->delete();
    }

    Registro_sellado::whereBetween('folio', [999999101, 999999130])->delete();

    $GLOBALS['advSelladoProcesos'] = [];
    $GLOBALS['advSelladoHistoriales'] = [];
}

beforeEach(function () {
    advSelladoLimpiar();
    expect(Registro_sellado::whereBetween('folio', [999999101, 999999130])->count())->toBe(0);
});

afterEach(function () {
    advSelladoLimpiar();
});

it('A1 ADVERSARIAL precargado: el mas reciente es de proceso caido y el sano anterior sin dueno debe ganar', function () {
    $folio = 999999101;
    $sano = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'SANO']);
    $caido = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'CAIDO']);
    advSelladoProcesoCaidoVinculado($caido);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => 3]);
    $res = (new ProcesoContratoService())->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($sano->id_registro_sellado);
    expect($res->nombre)->toBe('SANO');
    expect($res->proceso_monto)->toBeNull();
});

it('A2a ADVERSARIAL precargado: registro solo en empresa 2 consultado en empresa 3 devuelve null', function () {
    advSelladoRegistro(['folio' => 999999102, 'empresa' => 2, 'mostrar' => 0, 'finalizado' => 0]);

    $req = Request::create('/x', 'GET', ['folio' => 999999102, 'empresa' => 3]);
    expect((new ProcesoContratoService())->getSelladoPrecargado($req))->toBeNull();
});

it('A2b ADVERSARIAL precargado: registro solo en empresa 3 consultado en empresa 2 devuelve null', function () {
    advSelladoRegistro(['folio' => 999999102, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0]);

    $req = Request::create('/x', 'GET', ['folio' => 999999102, 'empresa' => 2]);
    expect((new ProcesoContratoService())->getSelladoPrecargado($req))->toBeNull();
});

it('A3 ADVERSARIAL precargado: finalizado mas reciente no tapa al no finalizado anterior, y solo finalizado devuelve null', function () {
    $folio = 999999103;
    $vigente = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 0, 'nombre' => 'VIGENTE']);
    advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 1, 'nombre' => 'HISTORICO']);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => 3]);
    $res = (new ProcesoContratoService())->getSelladoPrecargado($req);
    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($vigente->id_registro_sellado);

    $vigente->delete();
    $req2 = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => 3]);
    expect((new ProcesoContratoService())->getSelladoPrecargado($req2))->toBeNull();
});

it('A4 ADVERSARIAL guardarSellado: un id finalizado no debe revivir el historico (invariante: sigue finalizado y sin tocar, o se crea otro)', function () {
    $folio = 999999104;
    $historico = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 1, 'nombre' => 'HISTORICO']);

    $res = null;
    $lanzo = false;
    try {
        $res = advSelladoServiceParaGuardar()->guardarSellado(advSelladoPayload([
            'folio' => $folio, 'empresa' => 3, 'nombre' => 'NUEVO',
            'id_registro_sellado' => $historico->id_registro_sellado,
        ]));
    } catch (\Throwable $e) {
        $lanzo = true;
    }

    $recien = Registro_sellado::find($historico->id_registro_sellado);
    expect($recien)->not->toBeNull();
    expect((int) $recien->finalizado)->toBe(1);
    expect($recien->nombre)->toBe('HISTORICO');
    if (!$lanzo) {
        expect($res->id_registro_sellado)->not->toBe($historico->id_registro_sellado);
    }
});

it('A5 ADVERSARIAL guardarSellado sin id: unico registro vinculado a proceso caido no se pisa, se crea uno nuevo', function () {
    $folio = 999999105;
    $caido = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'CAIDO']);
    $procesoCaido = advSelladoProcesoCaidoVinculado($caido);

    $res = advSelladoServiceParaGuardar()->guardarSellado(advSelladoPayload([
        'folio' => $folio, 'empresa' => 3, 'nombre' => 'NUEVO',
    ]));

    expect($res->id_registro_sellado)->not->toBe($caido->id_registro_sellado);
    expect((int) $res->mostrar)->toBe(1);
    expect((int) $res->finalizado)->toBe(0);

    $caidoRecien = Registro_sellado::find($caido->id_registro_sellado);
    expect($caidoRecien->nombre)->toBe('CAIDO');
    expect((int) $caidoRecien->mostrar)->toBe(0);
    expect($procesoCaido->fresh()->id_registro_sellado)->toBe($caido->id_registro_sellado);
    expect(Registro_sellado::where('folio', $folio)->where('empresa', 3)->count())->toBe(2);
});

it('A5b ADVERSARIAL guardarSellado sin id: caido mas reciente y sano anterior sin dueno actualiza el sano y no toca el caido', function () {
    $folio = 999999115;
    $sano = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'SANO']);
    $caido = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'CAIDO']);
    advSelladoProcesoCaidoVinculado($caido);

    $res = advSelladoServiceParaGuardar()->guardarSellado(advSelladoPayload([
        'folio' => $folio, 'empresa' => 3, 'nombre' => 'ACTUALIZADO',
    ]));

    expect($res->id_registro_sellado)->toBe($sano->id_registro_sellado);
    expect($res->nombre)->toBe('ACTUALIZADO');
    expect(Registro_sellado::find($caido->id_registro_sellado)->nombre)->toBe('CAIDO');
    expect(Registro_sellado::where('folio', $folio)->where('empresa', 3)->count())->toBe(2);
});

it('A6 ADVERSARIAL guardarSellado: swap de folio con id valido ajeno lanza excepcion y no toca ninguno de los dos registros', function () {
    $r1 = advSelladoRegistro(['folio' => 999999106, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'R1']);
    $r2 = advSelladoRegistro(['folio' => 999999107, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'R2']);

    $lanzo = false;
    try {
        advSelladoServiceParaGuardar()->guardarSellado(advSelladoPayload([
            'folio' => 999999107, 'empresa' => 3, 'nombre' => 'SWAP',
            'id_registro_sellado' => $r1->id_registro_sellado,
        ]));
    } catch (\RuntimeException $e) {
        $lanzo = true;
    }

    expect($lanzo)->toBeTrue();
    $r1r = Registro_sellado::find($r1->id_registro_sellado);
    $r2r = Registro_sellado::find($r2->id_registro_sellado);
    expect($r1r->nombre)->toBe('R1');
    expect((int) $r1r->mostrar)->toBe(0);
    expect($r2r->nombre)->toBe('R2');
    expect((int) $r2r->mostrar)->toBe(0);
    expect(Registro_sellado::where('folio', 999999107)->where('empresa', 3)->count())->toBe(1);
});

it('A7a ADVERSARIAL guardarSellado: id_registro_sellado=0 cae en resolucion sin id (actualiza el elegible mas reciente, sin excepcion)', function () {
    $folio = 999999108;
    $elegible = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'ORIGINAL']);

    $res = advSelladoServiceParaGuardar()->guardarSellado(advSelladoPayload([
        'folio' => $folio, 'empresa' => 3, 'nombre' => 'DESDE_CERO',
        'id_registro_sellado' => 0,
    ]));

    expect($res->id_registro_sellado)->toBe($elegible->id_registro_sellado);
    expect($res->nombre)->toBe('DESDE_CERO');
    expect((int) $res->mostrar)->toBe(1);
});

it('A7b ADVERSARIAL guardarSellado: id_registro_sellado string vacio cae en resolucion sin id (actualiza el elegible, sin excepcion)', function () {
    $folio = 999999109;
    $elegible = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0, 'nombre' => 'ORIGINAL']);

    $res = advSelladoServiceParaGuardar()->guardarSellado(advSelladoPayload([
        'folio' => $folio, 'empresa' => 3, 'nombre' => 'DESDE_VACIO',
        'id_registro_sellado' => '',
    ]));

    expect($res->id_registro_sellado)->toBe($elegible->id_registro_sellado);
    expect($res->nombre)->toBe('DESDE_VACIO');
    expect((int) $res->mostrar)->toBe(1);
});

it('A8 ADVERSARIAL reproceso publico: actualizarEstadoContrato dos veces no pisa calculados ni flags del registro ya calculado', function () {
    $folio = 999999110;
    $historial = advSelladoHistorial(1);
    $proceso = advSelladoProceso(['id_historial_estado_contrato' => $historial->id]);

    $registro = advSelladoRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 0,
        'nombre' => 'ORIGINAL', 'monto_contrato' => 999,
        'sellado' => 777001, 'total_contrato' => 888002,
        'prop_alquiler' => 111003, 'prop_doc' => 222004, 'valor_informe' => 333005,
        'monto_alquiler_comercial' => 12345, 'gasto_administrativo' => 444,
    ]);
    $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);

    advSelladoActualizarEstado($proceso->id, $folio, [
        'precio_alquiler' => 100000, 'cant_meses' => 24, 'gastos_administrativos' => 555,
    ]);
    $trasPrimera = Registro_sellado::find($registro->id_registro_sellado);
    expect((float) $trasPrimera->sellado)->toBe(777001.0);
    expect((float) $trasPrimera->total_contrato)->toBe(888002.0);
    expect((float) $trasPrimera->prop_alquiler)->toBe(111003.0);
    expect((float) $trasPrimera->prop_doc)->toBe(222004.0);
    expect((float) $trasPrimera->valor_informe)->toBe(333005.0);
    expect((int) $trasPrimera->mostrar)->toBe(1);
    expect((float) $trasPrimera->monto_contrato)->toBe(2400000.0);
    expect((float) $trasPrimera->monto_alquiler_comercial)->toBe(12345.0);

    advSelladoActualizarEstado($proceso->id, $folio, [
        'precio_alquiler' => 150000, 'cant_meses' => 12, 'gastos_administrativos' => 666,
    ]);
    $trasSegunda = Registro_sellado::find($registro->id_registro_sellado);
    expect((float) $trasSegunda->sellado)->toBe(777001.0);
    expect((float) $trasSegunda->total_contrato)->toBe(888002.0);
    expect((float) $trasSegunda->monto_contrato)->toBe(1800000.0);
    expect((int) $trasSegunda->mostrar)->toBe(1);
    expect($proceso->fresh()->id_registro_sellado)->toBe($registro->id_registro_sellado);
    expect(Registro_sellado::where('folio', $folio)->where('empresa', 3)->count())->toBe(1);
});

it('A9 ADVERSARIAL historial: dos procesos de la misma propiedad devuelven cada uno su propio registro, no el ultimo por folio', function () {
    $folio = 999999111;
    $propiedadId = Propiedad::query()->value('id');

    $regA = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'nombre' => 'REG_A', 'gasto_administrativo' => 111, 'finalizado' => 0]);
    $regB = advSelladoRegistro(['folio' => $folio, 'empresa' => 3, 'nombre' => 'REG_B', 'gasto_administrativo' => 222, 'finalizado' => 0]);

    $histA = advSelladoHistorial(1);
    $histB = advSelladoHistorial(1);
    $procA = advSelladoProceso([
        'id_propiedad' => $propiedadId, 'id_historial_estado_contrato' => $histA->id,
        'fecha_reserva' => '2099-03-15',
    ]);
    $procB = advSelladoProceso([
        'id_propiedad' => $propiedadId, 'id_historial_estado_contrato' => $histB->id,
        'fecha_reserva' => '2099-03-15',
    ]);
    $procA->update(['id_registro_sellado' => $regA->id_registro_sellado]);
    $procB->update(['id_registro_sellado' => $regB->id_registro_sellado]);

    $res = (new ProcesoContratoService())->getHistorialContrato(['mes' => 3, 'anio' => 2099]);
    $encontradoA = $res->firstWhere('id', $procA->id);
    $encontradoB = $res->firstWhere('id', $procB->id);

    expect($encontradoA)->not->toBeNull();
    expect($encontradoB)->not->toBeNull();
    expect($encontradoA->registroSellado)->not->toBeNull();
    expect($encontradoB->registroSellado)->not->toBeNull();
    expect($encontradoA->registroSellado->id_registro_sellado)->toBe($regA->id_registro_sellado);
    expect($encontradoB->registroSellado->id_registro_sellado)->toBe($regB->id_registro_sellado);
    expect((float) $encontradoA->historialEstadoContrato->gastos_administrativos)->toBe(111.0);
    expect((float) $encontradoB->historialEstadoContrato->gastos_administrativos)->toBe(222.0);
});

it('A10a ADVERSARIAL reproceso: monto_contrato=0 explicito calcula precio por meses en vez de guardar 0', function () {
    $folio = 999999112;
    $historial = advSelladoHistorial(1);
    $proceso = advSelladoProceso(['id_historial_estado_contrato' => $historial->id]);

    advSelladoActualizarEstado($proceso->id, $folio, [
        'monto_contrato' => 0, 'precio_alquiler' => 100000, 'cant_meses' => 24,
    ]);

    $registro = Registro_sellado::where('folio', $folio)->where('empresa', 3)->first();
    expect($registro)->not->toBeNull();
    expect((float) $registro->monto_contrato)->toBe(2400000.0);
    expect($proceso->fresh()->id_registro_sellado)->toBe($registro->id_registro_sellado);
});

it('A10b ADVERSARIAL reproceso: precio=0 y meses=0 no crashea y crea el registro con monto_contrato en 0', function () {
    $folio = 999999113;
    $historial = advSelladoHistorial(1);
    $proceso = advSelladoProceso(['id_historial_estado_contrato' => $historial->id]);

    advSelladoActualizarEstado($proceso->id, $folio, [
        'monto_contrato' => 0, 'precio_alquiler' => 0, 'cant_meses' => 0,
    ]);

    $registro = Registro_sellado::where('folio', $folio)->where('empresa', 3)->first();
    expect($registro)->not->toBeNull();
    expect((float) $registro->monto_contrato)->toBe(0.0);
    expect((int) $registro->mostrar)->toBe(0);
    expect((int) $registro->finalizado)->toBe(0);
});

it('A10c ADVERSARIAL reproceso: monto_contrato explicito mayor a 0 gana sobre el producto precio por meses', function () {
    $folio = 999999114;
    $historial = advSelladoHistorial(1);
    $proceso = advSelladoProceso(['id_historial_estado_contrato' => $historial->id]);

    advSelladoActualizarEstado($proceso->id, $folio, [
        'monto_contrato' => 12345, 'precio_alquiler' => 100000, 'cant_meses' => 24,
    ]);

    $registro = Registro_sellado::where('folio', $folio)->where('empresa', 3)->first();
    expect($registro)->not->toBeNull();
    expect((float) $registro->monto_contrato)->toBe(12345.0);
});
