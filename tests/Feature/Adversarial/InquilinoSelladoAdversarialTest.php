<?php

/**
 * Pruebas adversariales del nombre del inquilino resuelto por folio+empresa
 * y de su integración en la precarga y el guardado del sellado.
 *
 * Folios de prueba en mysql3/mysql5/mysql10: 999999161-999999190 (verificado
 * inexistente en registro_sellado; no se solapa con 999999001-004,
 * 999999101-130 ni 999999141-146).
 *
 * `mysql2` es de solo lectura: todos los accesos a esa conexión son SELECT.
 * Los datos reales usados (folios 2, 5, 10, 479, 828) solo se leen.
 */

use App\Models\At_cl\Propiedad;
use App\Models\cliente\clientes;
use App\Models\Contable\Sellado\Registro_sellado;
use App\Models\proceso\Historial_estado_contrato;
use App\Models\proceso\Proceso_propiedad;
use App\Services\contable\sellado\DatosCalculoService;
use App\Services\contable\sellado\RegistroSelladoService;
use App\Services\contable\sellado\ValorDatosRegistralesService;
use App\Services\contable\sellado\ValorGastoAdminitrativoService;
use App\Services\contable\sellado\ValorHojaService;
use App\Services\contable\sellado\ValorSelladoService;
use App\Services\contrato\InquilinoContratoService;
use App\Services\contrato\ProcesoContratoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery as M;

$GLOBALS['advInqProcesos'] = [];
$GLOBALS['advInqHistoriales'] = [];
$GLOBALS['advInqClientes'] = [];

/**
 * Crea un registro de sellado de prueba sobre la conexión mysql3.
 */
function advInqRegistro(array $attrs = []): Registro_sellado
{
    return Registro_sellado::create(array_merge([
        'folio' => 999999161,
        'empresa' => 3,
        'mostrar' => 0,
        'finalizado' => 0,
    ], $attrs));
}

/**
 * Crea un historial de estado de contrato sobre mysql10 y registra su id para limpieza.
 */
function advInqHistorial(int $idEstado = 1): Historial_estado_contrato
{
    $historial = Historial_estado_contrato::create(['id_estado' => $idEstado]);
    $GLOBALS['advInqHistoriales'][] = $historial->id;

    return $historial;
}

/**
 * Crea un proceso de prueba sobre mysql10 y registra su id para limpieza.
 */
function advInqProceso(array $attrs = []): Proceso_propiedad
{
    $proceso = Proceso_propiedad::create(array_merge([
        'asesor' => 1,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 0,
        'monto_aceptado' => 0,
        'id_propiedad' => Propiedad::query()->value('id'),
    ], $attrs));
    $GLOBALS['advInqProcesos'][] = $proceso->id;

    return $proceso;
}

/**
 * Crea un cliente de prueba sobre mysql5 y registra su id para limpieza.
 */
function advInqCliente(?string $nombre): clientes
{
    $cliente = clientes::create(['nombre' => $nombre]);
    $GLOBALS['advInqClientes'][] = $cliente->id_cliente;

    return $cliente;
}

/**
 * Mock de InquilinoContratoService: aísla la lógica de precarga y guardado del
 * estado real de mysql2 (que además es de solo lectura).
 */
function advInqResolver(?string $retorno): InquilinoContratoService
{
    $resolver = M::mock(InquilinoContratoService::class);
    $resolver->shouldReceive('resolverNombrePorFolioEmpresa')->andReturn($retorno);

    return $resolver;
}

/**
 * Instancia RegistroSelladoService con los 5 mocks de cálculo y el resolver
 * opcional (6º parámetro) indicado.
 */
function advInqSelladoService(?InquilinoContratoService $resolver): RegistroSelladoService
{
    $gasto = M::mock(ValorGastoAdminitrativoService::class);
    $gasto->shouldReceive('getAllValorGastoAdministrativo')->andReturn([
        (object) ['valor' => 1000],
        (object) ['valor' => 2000],
        (object) ['valor' => 3000],
    ]);
    $hoja = M::mock(ValorHojaService::class);
    $hoja->shouldReceive('getAllValorHoja')->andReturn(100);
    $sellado = M::mock(ValorSelladoService::class);
    $sellado->shouldReceive('getAllValorSellado')->andReturn([
        (object) ['valor' => 1.5],
        (object) ['valor' => 3],
    ]);
    $datosReg = M::mock(ValorDatosRegistralesService::class);
    $datosReg->shouldReceive('getAllValorDatosRegistrales')->andReturn([
        (object) ['valor_limite' => 150000, 'precio' => 8000],
        (object) ['valor_limite' => 500000, 'precio' => 8000],
        (object) ['valor_limite' => 999999999, 'precio' => 8000],
    ]);
    $datosCalc = M::mock(DatosCalculoService::class);

    return new RegistroSelladoService($gasto, $hoja, $sellado, $datosReg, $datosCalc, $resolver);
}

/**
 * Payload válido para guardarSellado.
 */
function advInqPayload(array $overrides = []): array
{
    return array_merge([
        'folio' => 999999161,
        'empresa' => 3,
        'nombre' => 'HACK',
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

/**
 * Elimina los datos de prueba creados (mysql3, mysql5 y mysql10) respetando el
 * orden de dependencias entre historial, proceso y registro de sellado.
 */
function advInqLimpiar(): void
{
    $registroIds = Registro_sellado::whereBetween('folio', [999999161, 999999190])
        ->pluck('id_registro_sellado')->all();

    $procesos = Proceso_propiedad::whereIn('id_registro_sellado', $registroIds)
        ->orWhereIn('id', $GLOBALS['advInqProcesos'] ?? [])
        ->get();
    $procesoIds = $procesos->pluck('id')->all();

    $historialIds = array_merge(
        $GLOBALS['advInqHistoriales'] ?? [],
        $procesos->pluck('id_historial_estado_contrato')->filter()->all()
    );

    // Primero el historial (FK hacia proceso_propiedad), luego el proceso.
    if ($procesoIds !== []) {
        Historial_estado_contrato::whereIn('id_proceso_propiedad', $procesoIds)->delete();
    }
    if ($historialIds !== []) {
        Historial_estado_contrato::whereIn('id', $historialIds)->delete();
    }
    if ($procesoIds !== []) {
        Proceso_propiedad::whereIn('id', $procesoIds)->delete();
    }

    $clienteIds = $GLOBALS['advInqClientes'] ?? [];
    if ($clienteIds !== []) {
        clientes::whereIn('id_cliente', $clienteIds)->delete();
    }

    Registro_sellado::whereBetween('folio', [999999161, 999999190])->delete();

    $GLOBALS['advInqProcesos'] = [];
    $GLOBALS['advInqHistoriales'] = [];
    $GLOBALS['advInqClientes'] = [];
}

beforeEach(function () {
    advInqLimpiar();
    expect(Registro_sellado::whereBetween('folio', [999999161, 999999190])->count())->toBe(0);
});

afterEach(function () {
    advInqLimpiar();
});

/* --------------------------------------------------------------------------
 * Resolver contra mysql2 real (solo SELECT)
 * ------------------------------------------------------------------------ */

it('ADVERSARIAL resolver: folio "abc" no debe resolver el inquilino de la carpeta 0', function () {
    $db = DB::connection('mysql2');

    // Precondición: existe una propiedad con carpeta = 0 y contrato de empresa 1.
    $pre = $db->selectOne(
        "SELECT c.id_inquilino, pad.razon_social
         FROM propiedades p
         JOIN contratos_cabecera c ON c.id_casa = p.id_casa
         LEFT JOIN padron pad ON pad.id_inquilino = c.id_inquilino
         WHERE p.carpeta = 0 AND c.id_empresa = 1
         ORDER BY c.comienza DESC, c.id_contrato_cabecera DESC LIMIT 1"
    );
    expect($pre)->not->toBeNull();

    $svc = new InquilinoContratoService();
    // 'abc' no es un folio válido: MySQL lo convierte a 0 y matchea carpeta = 0.
    expect($svc->resolverNombrePorFolioEmpresa('abc', 1))->toBeNull();
});

it('ADVERSARIAL resolver: folio "828abc" no debe resolver el contrato de la carpeta 828', function () {
    $db = DB::connection('mysql2');
    expect($db->table('propiedades')->where('carpeta', 828)->count())->toBeGreaterThan(0);

    $svc = new InquilinoContratoService();
    expect($svc->resolverNombrePorFolioEmpresa('828abc', 1))->toBeNull();
});

it('ADVERSARIAL resolver: folio con carpeta duplicada en otra empresa no debe quedar indefinido', function () {
    $db = DB::connection('mysql2');

    // Precondición: carpeta 2 pertenece a más de una propiedad y la empresa 3
    // tiene contrato en una de ellas (id_casa 1716, inquilino PEGASSANO).
    expect($db->table('propiedades')->where('carpeta', 2)->count())->toBeGreaterThan(1);
    $esperado = $db->selectOne(
        "SELECT pad.razon_social
         FROM propiedades p
         JOIN contratos_cabecera c ON c.id_casa = p.id_casa
         JOIN padron pad ON pad.id_inquilino = c.id_inquilino
         WHERE p.carpeta = 2 AND c.id_empresa = 3
         ORDER BY c.comienza DESC, c.id_contrato_cabecera DESC LIMIT 1"
    );
    expect($esperado?->razon_social)->toBe('PEGASSANO, IGNACIO');

    $svc = new InquilinoContratoService();
    expect($svc->resolverNombrePorFolioEmpresa(2, 3))->toBe('PEGASSANO, IGNACIO');
});

it('ADVERSARIAL resolver: folio con carpeta duplicada debe respetar la empresa pedida (carpeta 10, empresa 1)', function () {
    $db = DB::connection('mysql2');

    expect($db->table('propiedades')->where('carpeta', 10)->count())->toBeGreaterThan(1);
    $esperado = $db->selectOne(
        "SELECT pad.razon_social
         FROM propiedades p
         JOIN contratos_cabecera c ON c.id_casa = p.id_casa
         JOIN padron pad ON pad.id_inquilino = c.id_inquilino
         WHERE p.carpeta = 10 AND c.id_empresa = 1
         ORDER BY c.comienza DESC, c.id_contrato_cabecera DESC LIMIT 1"
    );
    expect($esperado?->razon_social)->toBe('SCHNEIDER, GERMAN GABRIEL');

    $svc = new InquilinoContratoService();
    expect($svc->resolverNombrePorFolioEmpresa(10, 1))->toBe('SCHNEIDER, GERMAN GABRIEL');
});

it('ADVERSARIAL resolver: ante empate de comienza gana el contrato con mayor id_contrato_cabecera', function () {
    $db = DB::connection('mysql2');

    // Folio 479, empresa 1: dos contratos con comienza 2023-04-28 e inquilinos
    // distintos; el de mayor id (5303) es DEBARBORA, el de menor (5203) SIMEZ.
    $par = $db->select(
        "SELECT c.id_contrato_cabecera, pad.razon_social
         FROM contratos_cabecera c
         JOIN propiedades p ON p.id_casa = c.id_casa
         LEFT JOIN padron pad ON pad.id_inquilino = c.id_inquilino
         WHERE p.carpeta = 479 AND c.id_empresa = 1
           AND c.comienza = (SELECT MAX(c2.comienza) FROM contratos_cabecera c2 WHERE c2.id_casa = c.id_casa AND c2.id_empresa = c.id_empresa)"
    );
    expect(count($par))->toBeGreaterThan(1);

    $porId = collect($par)->sortByDesc('id_contrato_cabecera')->first();
    expect($porId->razon_social)->toBe('DEBARBORA PAMELA CARINA');

    $svc = new InquilinoContratoService();
    expect($svc->resolverNombrePorFolioEmpresa(479, 1))->toBe($porId->razon_social);
});

it('ADVERSARIAL resolver: folio negativo inexistente devuelve null sin error', function () {
    $svc = new InquilinoContratoService();
    expect($svc->resolverNombrePorFolioEmpresa('-999999', 1))->toBeNull();
    expect($svc->resolverNombrePorFolioEmpresa(-999999, 1))->toBeNull();
});

it('ADVERSARIAL resolver: empresa no numerica "abc" devuelve null sin error de SQL', function () {
    $svc = new InquilinoContratoService();
    expect($svc->resolverNombrePorFolioEmpresa(828, 'abc'))->toBeNull();
});

it('ADVERSARIAL resolver: empresa "1abc" no debe matchear los contratos de la empresa 1', function () {
    $db = DB::connection('mysql2');
    expect($db->table('propiedades')->where('carpeta', 828)->count())->toBeGreaterThan(0);

    $svc = new InquilinoContratoService();
    // '1abc' se convierte a 1 en MySQL y trae el contrato de la empresa 1.
    expect($svc->resolverNombrePorFolioEmpresa(828, '1abc'))->toBeNull();
});

/* --------------------------------------------------------------------------
 * getSelladoPrecargado
 * ------------------------------------------------------------------------ */

it('ADVERSARIAL precargado: fallback al cliente del proceso no persiste el nombre en el registro', function () {
    $folio = 999999161;
    $registro = advInqRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0,
        'nombre' => 'NOMBRE GUARDADO',
    ]);
    $cliente = advInqCliente('CLIENTE PROCESO');
    $proceso = advInqProceso(['id_cliente' => $cliente->id_cliente, 'monto_reserva' => 12345]);
    $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);

    $req = Request::create('/x', 'GET', ['folio' => (string) $folio, 'empresa' => '3']);
    $res = (new ProcesoContratoService(advInqResolver(null)))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->nombre)->toBe('CLIENTE PROCESO');
    expect((float) $res->proceso_monto)->toBe(12345.0);
    expect(Registro_sellado::find($registro->id_registro_sellado)->nombre)->toBe('NOMBRE GUARDADO');
});

it('ADVERSARIAL precargado: cliente con nombre vacio no pisa el nombre guardado', function () {
    $folio = 999999162;
    $registro = advInqRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0,
        'nombre' => 'NOMBRE GUARDADO',
    ]);
    $cliente = advInqCliente('');
    $proceso = advInqProceso(['id_cliente' => $cliente->id_cliente]);
    $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => 3]);
    $res = (new ProcesoContratoService(advInqResolver(null)))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->nombre)->toBe('NOMBRE GUARDADO');
});

it('ADVERSARIAL precargado: finalizado mas reciente con nombre viejo no tapa al vigente ni se modifica', function () {
    $folio = 999999163;
    $vigente = advInqRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0,
        'nombre' => 'NOMBRE VIEJO VIGENTE',
    ]);
    $historico = advInqRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 1,
        'nombre' => 'NOMBRE VIEJO FINALIZADO',
    ]);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => 3]);
    $res = (new ProcesoContratoService(advInqResolver('INQUILINO RESUELTO')))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($vigente->id_registro_sellado);
    expect($res->nombre)->toBe('INQUILINO RESUELTO');
    expect(Registro_sellado::find($vigente->id_registro_sellado)->nombre)->toBe('NOMBRE VIEJO VIGENTE');
    expect(Registro_sellado::find($historico->id_registro_sellado)->nombre)->toBe('NOMBRE VIEJO FINALIZADO');
});

/* --------------------------------------------------------------------------
 * guardarSellado
 * ------------------------------------------------------------------------ */

it('ADVERSARIAL guardarSellado: intento de inyectar nombre desde el front con contrato existente no gana', function () {
    $folio = 999999164;
    $existente = advInqRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 1, 'finalizado' => 0,
        'nombre' => 'VIEJO',
    ]);

    $res = advInqSelladoService(advInqResolver('INQUILINO REAL'))->guardarSellado(advInqPayload([
        'folio' => $folio, 'empresa' => 3, 'nombre' => 'NOMBRE INYECTADO POR FRONT',
        'id_registro_sellado' => $existente->id_registro_sellado,
    ]));

    expect($res->id_registro_sellado)->toBe($existente->id_registro_sellado);
    expect($res->nombre)->toBe('INQUILINO REAL');
    expect(Registro_sellado::find($existente->id_registro_sellado)->nombre)->toBe('INQUILINO REAL');
});

it('ADVERSARIAL guardarSellado: id explicito de proceso en Reserva Caida lanza excepcion y no modifica el registro', function () {
    $folio = 999999165;
    $registro = advInqRegistro([
        'folio' => $folio, 'empresa' => 3, 'mostrar' => 0, 'finalizado' => 0,
        'nombre' => 'CAIDO ORIGINAL',
    ]);
    $historial = advInqHistorial(6);
    $proceso = advInqProceso(['id_historial_estado_contrato' => $historial->id]);
    $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);

    $lanzo = false;
    try {
        advInqSelladoService(advInqResolver('INQUILINO REAL'))->guardarSellado(advInqPayload([
            'folio' => $folio, 'empresa' => 3, 'nombre' => 'NUEVO',
            'id_registro_sellado' => $registro->id_registro_sellado,
        ]));
    } catch (\RuntimeException $e) {
        $lanzo = true;
    }

    expect($lanzo)->toBeTrue();
    $guardado = Registro_sellado::find($registro->id_registro_sellado);
    expect($guardado->nombre)->toBe('CAIDO ORIGINAL');
    expect((int) $guardado->mostrar)->toBe(0);
});

it('ADVERSARIAL guardarSellado: sin folio debe fallar con excepcion controlada y no crear registros', function () {
    $antes = Registro_sellado::whereBetween('folio', [999999161, 999999190])->count();

    $payload = advInqPayload(['folio' => 999999166]);
    unset($payload['folio']);

    expect(fn () => advInqSelladoService(advInqResolver(null))->guardarSellado($payload))
        ->toThrow(\RuntimeException::class);

    expect(Registro_sellado::whereBetween('folio', [999999161, 999999190])->count())->toBe($antes);
});

it('ADVERSARIAL guardarSellado: sin empresa debe fallar con excepcion controlada y no crear registros', function () {
    $antes = Registro_sellado::whereBetween('folio', [999999161, 999999190])->count();

    $payload = advInqPayload(['folio' => 999999167]);
    unset($payload['empresa']);

    expect(fn () => advInqSelladoService(advInqResolver(null))->guardarSellado($payload))
        ->toThrow(\RuntimeException::class);

    expect(Registro_sellado::whereBetween('folio', [999999161, 999999190])->count())->toBe($antes);
});

/* --------------------------------------------------------------------------
 * procesarRegistroSellado vía actualizarEstadoContrato
 * ------------------------------------------------------------------------ */

it('ADVERSARIAL reproceso: el nombre resuelto por contrato gana sobre cliente viejo y sobre nombre enviado en el request', function () {
    $folio = 999999168;
    $cliente = advInqCliente('CLIENTE VIEJO');
    $historial = advInqHistorial(1);
    $proceso = advInqProceso([
        'id_cliente' => $cliente->id_cliente,
        'id_historial_estado_contrato' => $historial->id,
    ]);

    $request = [
        'id_proceso' => $proceso->id,
        'id_estado' => 1,
        'folio' => [['folio' => $folio, 'empresa_id' => 3]],
        'nombre' => 'NOMBRE INYECTADO POR FRONT',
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
    ];

    (new ProcesoContratoService(advInqResolver('INQUILINO VIGENTE')))->actualizarEstadoContrato($request, null);

    $registro = Registro_sellado::where('folio', $folio)->where('empresa', 3)->first();
    expect($registro)->not->toBeNull();
    expect($registro->nombre)->toBe('INQUILINO VIGENTE');
});

it('ADVERSARIAL reproceso: si el resolver falla usa el cliente del proceso como fallback', function () {
    $folio = 999999169;
    $cliente = advInqCliente('CLIENTE FALLBACK PROCESO');
    $historial = advInqHistorial(1);
    $proceso = advInqProceso([
        'id_cliente' => $cliente->id_cliente,
        'id_historial_estado_contrato' => $historial->id,
    ]);

    $request = [
        'id_proceso' => $proceso->id,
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
    ];

    (new ProcesoContratoService(advInqResolver(null)))->actualizarEstadoContrato($request, null);

    $registro = Registro_sellado::where('folio', $folio)->where('empresa', 3)->first();
    expect($registro)->not->toBeNull();
    expect($registro->nombre)->toBe('CLIENTE FALLBACK PROCESO');
});
