<?php

use App\Models\At_cl\Propiedad;
use App\Models\Contable\Sellado\Registro_sellado;
use App\Models\proceso\Historial_estado_contrato;
use App\Models\proceso\Proceso_propiedad;
use App\Services\contrato\ProcesoContratoService;
use Illuminate\Http\Request;

$foliosPrueba = [999999001, 999999002, 999999003, 999999004];

afterEach(function () use ($foliosPrueba) {
    \App\Models\Contable\Sellado\Registro_sellado::whereIn('folio', $foliosPrueba)->delete();
    \App\Models\proceso\Proceso_propiedad::where('id_propiedad', \App\Models\At_cl\Propiedad::query()->value('id'))
        ->whereNotNull('id_historial_estado_contrato')
        ->delete();
    \App\Models\proceso\Historial_estado_contrato::where('id_estado', 6)->delete();
});

it('1 getSelladoPrecargado sin registro devuelve null', function () {
    $req = Request::create('/x', 'GET', ['folio' => 999999001, 'empresa' => 3]);
    $res = (new ProcesoContratoService())->getSelladoPrecargado($req);
    expect($res)->toBeNull();
});

it('2 getSelladoPrecargado encuentra registro mostrar=1 y devuelve su id', function () {
    $reg = \App\Models\Contable\Sellado\Registro_sellado::create([
        'folio' => 999999001, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 0,
    ]);
    $req = Request::create('/x', 'GET', ['folio' => 999999001, 'empresa' => 3]);
    $res = (new ProcesoContratoService())->getSelladoPrecargado($req);
    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($reg->id_registro_sellado);
});

it('4 getSelladoPrecargado ordena por mas reciente', function () {
    $a = \App\Models\Contable\Sellado\Registro_sellado::create(['folio' => 999999001, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0]);
    $b = \App\Models\Contable\Sellado\Registro_sellado::create(['folio' => 999999001, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0]);
    $req = Request::create('/x', 'GET', ['folio' => 999999001, 'empresa' => 3]);
    $res = (new ProcesoContratoService())->getSelladoPrecargado($req);
    expect($res->id_registro_sellado)->toBe($b->id_registro_sellado);
});

it('3 getSelladoPrecargado descarta proceso caido y respeta empresa', function () {
    $folio = 999999002; $empresa = 3;
    // fase invertida: primero sano, luego caido mas reciente
    $regSano = \App\Models\Contable\Sellado\Registro_sellado::create(['folio' => $folio, 'empresa' => $empresa, 'mostrar' => 0, 'finalizado' => 0]);
    $hist = \App\Models\proceso\Historial_estado_contrato::create(['id_estado' => 6]);
    $proc = \App\Models\proceso\Proceso_propiedad::create([
        'asesor' => 1, 'tipo_reserva' => 'EFECTIVO', 'moneda' => '$',
        'monto_reserva' => 0, 'monto_aceptado' => 0,
        'id_propiedad' => \App\Models\At_cl\Propiedad::query()->value('id'),
        'id_historial_estado_contrato' => $hist->id,
    ]);
    $regCaido = \App\Models\Contable\Sellado\Registro_sellado::create(['folio' => $folio, 'empresa' => $empresa, 'mostrar' => 0, 'finalizado' => 0]);
    $proc->update(['id_registro_sellado' => $regCaido->id_registro_sellado]);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => $empresa]);
    $res = (new ProcesoContratoService())->getSelladoPrecargado($req);
    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($regSano->id_registro_sellado);

    // solo caidos -> null
    $regSano->delete();
    $req2 = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => $empresa]);
    $res2 = (new ProcesoContratoService())->getSelladoPrecargado($req2);
    expect($res2)->toBeNull();

    // respeta empresa: mismo folio, empresa distinta -> null
    $req3 = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => 2]);
    $res3 = (new ProcesoContratoService())->getSelladoPrecargado($req3);
    expect($res3)->toBeNull();
});

it('9a guardarSellado con id explicito actualiza solo ese registro', function () {
    $folio = 999999003; $empresa = 3;
    $r1 = \App\Models\Contable\Sellado\Registro_sellado::create(['folio'=>$folio,'empresa'=>$empresa,'mostrar'=>0,'finalizado'=>0,'nombre'=>'R1']);
    $r2 = \App\Models\Contable\Sellado\Registro_sellado::create(['folio'=>$folio,'empresa'=>$empresa,'mostrar'=>0,'finalizado'=>0,'nombre'=>'R2']);

    $gasto = \Mockery::mock(\App\Services\contable\sellado\ValorGastoAdminitrativoService::class);
    $gasto->shouldReceive('getAllValorGastoAdministrativo')->andReturn([(object)['valor'=>1000],(object)['valor'=>2000],(object)['valor'=>3000]]);
    $hoja = \Mockery::mock(\App\Services\contable\sellado\ValorHojaService::class);
    $hoja->shouldReceive('getAllValorHoja')->andReturn(100);
    $sellado = \Mockery::mock(\App\Services\contable\sellado\ValorSelladoService::class);
    $sellado->shouldReceive('getAllValorSellado')->andReturn([(object)['valor'=>1.5],(object)['valor'=>3]]);
    $datosReg = \Mockery::mock(\App\Services\contable\sellado\ValorDatosRegistralesService::class);
    $datosReg->shouldReceive('getAllValorDatosRegistrales')->andReturn([(object)['valor_limite'=>150000,'precio'=>8000],(object)['valor_limite'=>500000,'precio'=>8000],(object)['valor_limite'=>999999999,'precio'=>8000]]);
    $datosCalc = \Mockery::mock(\App\Services\contable\sellado\DatosCalculoService::class);

    $svc = new \App\Services\contable\sellado\RegistroSelladoService($gasto,$hoja,$sellado,$datosReg,$datosCalc);
    $res = $svc->guardarSellado([
        'folio'=>$folio,'empresa'=>$empresa,'nombre'=>'X','cantidad_meses'=>24,
        'monto_alquiler'=>100000,'monto_documento'=>0,'monto_contrato'=>2400000,
        'hojas'=>2,'informe'=>0,'cantidad_informes'=>0,'tipo_contrato'=>1,
        'inq_prop'=>'NO','fecha_inicio'=>'2026-01-15',
        'id_registro_sellado'=>$r1->id_registro_sellado,
    ]);
    expect($res->id_registro_sellado)->toBe($r1->id_registro_sellado);
    expect((int)$res->mostrar)->toBe(1);
    $r2r = \App\Models\Contable\Sellado\Registro_sellado::find($r2->id_registro_sellado);
    expect($r2r->nombre)->toBe('R2');
    expect((int)$r2r->mostrar)->toBe(0);
});

it('9b guardarSellado con id mismatch lanza RuntimeException', function () {
    $folio = 999999003; $empresa = 3;
    $regOtro = \App\Models\Contable\Sellado\Registro_sellado::create(['folio'=>999999004,'empresa'=>2,'mostrar'=>0,'finalizado'=>0,'nombre'=>'OTRO']);
    $regPropio = \App\Models\Contable\Sellado\Registro_sellado::create(['folio'=>$folio,'empresa'=>$empresa,'mostrar'=>0,'finalizado'=>0,'nombre'=>'PROPIO']);

    $gasto = \Mockery::mock(\App\Services\contable\sellado\ValorGastoAdminitrativoService::class);
    $hoja = \Mockery::mock(\App\Services\contable\sellado\ValorHojaService::class);
    $sellado = \Mockery::mock(\App\Services\contable\sellado\ValorSelladoService::class);
    $datosReg = \Mockery::mock(\App\Services\contable\sellado\ValorDatosRegistralesService::class);
    $datosCalc = \Mockery::mock(\App\Services\contable\sellado\DatosCalculoService::class);
    $svc = new \App\Services\contable\sellado\RegistroSelladoService($gasto,$hoja,$sellado,$datosReg,$datosCalc);

    expect(fn() => $svc->guardarSellado([
        'folio'=>$folio,'empresa'=>$empresa,'nombre'=>'X','cantidad_meses'=>24,
        'monto_alquiler'=>100000,'monto_documento'=>0,'monto_contrato'=>2400000,
        'hojas'=>2,'informe'=>0,'cantidad_informes'=>0,'tipo_contrato'=>1,
        'inq_prop'=>'NO','fecha_inicio'=>'2026-01-15',
        'id_registro_sellado'=>$regOtro->id_registro_sellado,
    ]))->toThrow(\RuntimeException::class);

    $rOtro = \App\Models\Contable\Sellado\Registro_sellado::find($regOtro->id_registro_sellado);
    $rPropio = \App\Models\Contable\Sellado\Registro_sellado::find($regPropio->id_registro_sellado);
    expect($rOtro->nombre)->toBe('OTRO');
    expect($rPropio->nombre)->toBe('PROPIO');
});
