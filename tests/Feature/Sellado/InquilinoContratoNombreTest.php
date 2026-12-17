<?php

/**
 * Pruebas del nombre del inquilino resuelto por folio+empresa en el flujo de
 * sellado (InquilinoContratoService, ProcesoContratoService y
 * RegistroSelladoService).
 *
 * Folios de prueba: 999999141-999999146 (verificados inexistentes en
 * registro_sellado; no se solapan con 999999001-004 ni con el rango adversarial
 * 999999101-130).
 *
 * `mysql2` es de solo lectura: nunca se escribe en esa conexión. Los casos que
 * necesitan un nombre resuelto usan un mock de InquilinoContratoService; los
 * casos contra la base real solo ejecutan SELECT.
 */

use App\Models\At_cl\Propiedad;
use App\Models\cliente\clientes;
use App\Models\Contable\Sellado\Registro_sellado;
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

$foliosInqNombre = [999999141, 999999142, 999999143, 999999144, 999999145, 999999146];

$GLOBALS['inqNombreProcesos'] = [];
$GLOBALS['inqNombreClientes'] = [];

/**
 * Crea un registro de sellado de prueba sobre la conexión mysql3.
 */
function inqNombreTestRegistro(array $attrs = []): Registro_sellado
{
    return Registro_sellado::create(array_merge([
        'folio' => 999999141,
        'empresa' => 3,
        'mostrar' => 0,
        'finalizado' => 0,
    ], $attrs));
}

/**
 * Crea un proceso de prueba sobre mysql10 y registra su id para limpieza.
 */
function inqNombreTestProceso(array $attrs = []): Proceso_propiedad
{
    $proceso = Proceso_propiedad::create(array_merge([
        'asesor' => 1,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 0,
        'monto_aceptado' => 0,
        'id_propiedad' => Propiedad::query()->value('id'),
    ], $attrs));

    $GLOBALS['inqNombreProcesos'][] = $proceso->id;

    return $proceso;
}

/**
 * Crea un cliente de prueba sobre mysql5 y registra su id para limpieza.
 */
function inqNombreTestCliente(string $nombre): clientes
{
    $cliente = clientes::create(['nombre' => $nombre]);
    $GLOBALS['inqNombreClientes'][] = $cliente->id_cliente;

    return $cliente;
}

/**
 * Mock de InquilinoContratoService que devuelve siempre el valor indicado.
 */
function inqNombreTestResolverMock(?string $retorno): InquilinoContratoService
{
    $resolver = M::mock(InquilinoContratoService::class);
    $resolver->shouldReceive('resolverNombrePorFolioEmpresa')
        ->andReturn($retorno);

    return $resolver;
}

/**
 * Instancia RegistroSelladoService con los 5 mocks de cálculo y el resolver
 * opcional (6º parámetro) indicado.
 */
function inqNombreTestSelladoService(?InquilinoContratoService $resolver): RegistroSelladoService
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
function inqNombreTestPayload(array $overrides = []): array
{
    return array_merge([
        'folio' => 999999141,
        'empresa' => 3,
        'nombre' => 'MANUAL',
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
 * Elimina los datos creados por los tests (mysql3, mysql5 y mysql10).
 */
function inqNombreTestLimpiar(array $folios): void
{
    $procesoIds = $GLOBALS['inqNombreProcesos'] ?? [];
    if ($procesoIds !== []) {
        Proceso_propiedad::whereIn('id', $procesoIds)->delete();
    }

    $clienteIds = $GLOBALS['inqNombreClientes'] ?? [];
    if ($clienteIds !== []) {
        clientes::whereIn('id_cliente', $clienteIds)->delete();
    }

    Registro_sellado::whereIn('folio', $folios)->delete();

    $GLOBALS['inqNombreProcesos'] = [];
    $GLOBALS['inqNombreClientes'] = [];
}

afterEach(function () use ($foliosInqNombre) {
    inqNombreTestLimpiar($foliosInqNombre);
});

it('getSelladoPrecargado devuelve el nombre resuelto por el contrato y no el congelado en el registro', function () {
    $folio = 999999141;
    $empresa = 3;
    $registro = inqNombreTestRegistro([
        'folio' => $folio,
        'empresa' => $empresa,
        'mostrar' => 0,
        'finalizado' => 0,
        'nombre' => 'NOMBRE CONGELADO',
    ]);

    $resolver = M::mock(InquilinoContratoService::class);
    $resolver->shouldReceive('resolverNombrePorFolioEmpresa')
        ->once()
        ->withArgs(fn ($f, $e) => (string) $f === (string) $folio && (string) $e === (string) $empresa)
        ->andReturn('INQUILINO RESUELTO');

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => $empresa]);
    $res = (new ProcesoContratoService($resolver))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($registro->id_registro_sellado);
    expect($res->nombre)->toBe('INQUILINO RESUELTO');
    expect($res->proceso_monto)->toBeNull();

    // El recálculo es solo para la respuesta: no se persiste en mysql3.
    expect(Registro_sellado::find($registro->id_registro_sellado)->nombre)->toBe('NOMBRE CONGELADO');
});

it('getSelladoPrecargado usa cliente del proceso cuando el resolver devuelve null', function () {
    $folio = 999999142;
    $empresa = 3;
    $registro = inqNombreTestRegistro([
        'folio' => $folio,
        'empresa' => $empresa,
        'mostrar' => 0,
        'finalizado' => 0,
        'nombre' => 'NOMBRE CONGELADO',
    ]);
    $cliente = inqNombreTestCliente('CLIENTE PROCESO TEST 999999142');
    $proceso = inqNombreTestProceso(['id_cliente' => $cliente->id_cliente]);
    $proceso->update(['id_registro_sellado' => $registro->id_registro_sellado]);

    $resolver = inqNombreTestResolverMock(null);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => $empresa]);
    $res = (new ProcesoContratoService($resolver))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->id_registro_sellado)->toBe($registro->id_registro_sellado);
    expect($res->nombre)->toBe('CLIENTE PROCESO TEST 999999142');
});

it('getSelladoPrecargado conserva el nombre almacenado si resolver null y proceso sin cliente', function () {
    $folio = 999999143;
    $empresa = 3;
    inqNombreTestRegistro([
        'folio' => $folio,
        'empresa' => $empresa,
        'mostrar' => 0,
        'finalizado' => 0,
        'nombre' => 'NOMBRE GUARDADO',
    ]);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => $empresa]);
    $res = (new ProcesoContratoService(inqNombreTestResolverMock(null)))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->nombre)->toBe('NOMBRE GUARDADO');
});

it('getSelladoPrecargado conserva el nombre almacenado si resolver devuelve cadena vacia y proceso sin cliente', function () {
    $folio = 999999144;
    $empresa = 3;
    inqNombreTestRegistro([
        'folio' => $folio,
        'empresa' => $empresa,
        'mostrar' => 0,
        'finalizado' => 0,
        'nombre' => 'NOMBRE GUARDADO 2',
    ]);

    $req = Request::create('/x', 'GET', ['folio' => $folio, 'empresa' => $empresa]);
    $res = (new ProcesoContratoService(inqNombreTestResolverMock('')))->getSelladoPrecargado($req);

    expect($res)->not->toBeNull();
    expect($res->nombre)->toBe('NOMBRE GUARDADO 2');
});

it('guardarSellado pisa el nombre enviado con el resuelto por folio+empresa', function () {
    $folio = 999999145;
    $empresa = 3;
    $resolver = inqNombreTestResolverMock('INQUILINO REAL');

    $res = inqNombreTestSelladoService($resolver)->guardarSellado(inqNombreTestPayload([
        'folio' => $folio,
        'empresa' => $empresa,
        'nombre' => 'NOMBRE MANUAL ENVIADO',
    ]));

    expect($res->nombre)->toBe('INQUILINO REAL');
    expect(Registro_sellado::find($res->id_registro_sellado)->nombre)->toBe('INQUILINO REAL');
    expect((int) $res->mostrar)->toBe(1);
});

it('guardarSellado conserva el nombre enviado cuando el resolver devuelve null', function () {
    $folio = 999999146;
    $empresa = 3;
    $resolver = inqNombreTestResolverMock(null);

    $res = inqNombreTestSelladoService($resolver)->guardarSellado(inqNombreTestPayload([
        'folio' => $folio,
        'empresa' => $empresa,
        'nombre' => 'NOMBRE MANUAL CONSERVADO',
    ]));

    expect($res->nombre)->toBe('NOMBRE MANUAL CONSERVADO');
    expect(Registro_sellado::find($res->id_registro_sellado)->nombre)->toBe('NOMBRE MANUAL CONSERVADO');
});

it('InquilinoContratoService devuelve null con parametros vacios o folio inexistente', function () {
    $svc = new InquilinoContratoService();

    expect($svc->resolverNombrePorFolioEmpresa(null, 1))->toBeNull();
    expect($svc->resolverNombrePorFolioEmpresa('', 1))->toBeNull();
    expect($svc->resolverNombrePorFolioEmpresa('828', null))->toBeNull();
    expect($svc->resolverNombrePorFolioEmpresa('828', ''))->toBeNull();
    // Folio numérico imposible (verificado inexistente en mysql2; solo SELECT).
    expect($svc->resolverNombrePorFolioEmpresa(999999999, 1))->toBeNull();
    // Empresa inexistente sobre un folio real => sin contrato para esa empresa.
    expect($svc->resolverNombrePorFolioEmpresa('828', 99999999))->toBeNull();
});

it('InquilinoContratoService real devuelve el inquilino del contrato con comienza mas reciente en mysql2', function () {
    $db = DB::connection('mysql2');

    // Busca un caso real donde el contrato con mayor id NO sea el de comienza
    // más reciente, para distinguir el criterio por `comienza`.
    $candidatos = $db->select("
        SELECT p.carpeta, c.id_empresa
        FROM contratos_cabecera c
        JOIN propiedades p ON p.id_casa = c.id_casa
        WHERE c.id_contrato_cabecera = (
            SELECT MAX(c3.id_contrato_cabecera) FROM contratos_cabecera c3
            WHERE c3.id_casa = c.id_casa AND c3.id_empresa = c.id_empresa
        )
        AND EXISTS (
            SELECT 1 FROM contratos_cabecera c2
            WHERE c2.id_casa = c.id_casa AND c2.id_empresa = c.id_empresa
              AND c2.comienza > c.comienza
        )
        LIMIT 50
    ");

    $caso = null;
    foreach ($candidatos as $cand) {
        $porComienza = $db->selectOne(
            "SELECT c.id_inquilino, pad.razon_social
             FROM propiedades p
             JOIN contratos_cabecera c ON c.id_casa = p.id_casa
             LEFT JOIN padron pad ON pad.id_inquilino = c.id_inquilino
             WHERE p.carpeta = ? AND c.id_empresa = ?
             ORDER BY c.comienza DESC, c.id_contrato_cabecera DESC
             LIMIT 1",
            [$cand->carpeta, $cand->id_empresa]
        );
        $porId = $db->selectOne(
            "SELECT c.id_inquilino, pad.razon_social
             FROM propiedades p
             JOIN contratos_cabecera c ON c.id_casa = p.id_casa
             LEFT JOIN padron pad ON pad.id_inquilino = c.id_inquilino
             WHERE p.carpeta = ? AND c.id_empresa = ?
             ORDER BY c.id_contrato_cabecera DESC
             LIMIT 1",
            [$cand->carpeta, $cand->id_empresa]
        );

        $nombreComienza = trim((string) ($porComienza->razon_social ?? ''));
        $nombreId = trim((string) ($porId->razon_social ?? ''));

        if ($nombreComienza !== '' && $nombreId !== '' && $nombreComienza !== $nombreId) {
            $caso = [
                'carpeta' => $cand->carpeta,
                'empresa' => $cand->id_empresa,
                'esperado' => $nombreComienza,
                'porId' => $nombreId,
            ];
            break;
        }
    }

    if ($caso === null) {
        test()->markTestSkipped('No hay datos reales en mysql2 que distingan comienza del id.');
    }

    $svc = new InquilinoContratoService();
    $resultado = $svc->resolverNombrePorFolioEmpresa($caso['carpeta'], $caso['empresa']);

    expect($resultado)->toBe($caso['esperado']);
    expect($resultado)->not->toBe($caso['porId']);
});

it('InquilinoContratoService rechaza folio o empresa no numericos con null', function () {
    $db = DB::connection('mysql2');
    // Precondiciones: existen datos que MySQL podría matchear si convirtiera.
    expect($db->table('propiedades')->where('carpeta', 0)->count())->toBeGreaterThan(0);
    expect($db->table('propiedades')->where('carpeta', 828)->count())->toBeGreaterThan(0);
    $tieneEmpresa1 = $db->table('contratos_cabecera')->where('id_empresa', 1)->count();
    expect($tieneEmpresa1)->toBeGreaterThan(0);

    $svc = new InquilinoContratoService();

    // 'abc' se convertiría a 0 y matchearía carpeta=0; '828abc' a 828.
    expect($svc->resolverNombrePorFolioEmpresa('abc', 1))->toBeNull();
    expect($svc->resolverNombrePorFolioEmpresa('828abc', 1))->toBeNull();
    // '1abc' se convertiría a 1 y matchearía los contratos de la empresa 1.
    expect($svc->resolverNombrePorFolioEmpresa(828, '1abc'))->toBeNull();
    expect($svc->resolverNombrePorFolioEmpresa(828, 'abc'))->toBeNull();
});

it('InquilinoContratoService resuelve carpeta duplicada segun la empresa pedida (folio 2, empresa 3)', function () {
    $db = DB::connection('mysql2');

    // Precondición: la carpeta 2 existe en más de una propiedad.
    expect($db->table('propiedades')->where('carpeta', 2)->count())->toBeGreaterThan(1);

    $esperado = $db->selectOne(
        "SELECT pad.razon_social
         FROM propiedades p
         JOIN contratos_cabecera c ON c.id_casa = p.id_casa
         JOIN padron pad ON pad.id_inquilino = c.id_inquilino
         WHERE p.carpeta = 2 AND c.id_empresa = 3
         ORDER BY c.comienza DESC, c.id_contrato_cabecera DESC
         LIMIT 1"
    );
    expect($esperado?->razon_social)->not->toBeEmpty();

    $svc = new InquilinoContratoService();
    $resultado = $svc->resolverNombrePorFolioEmpresa(2, 3);

    expect($resultado)->toBe($esperado->razon_social);
});

it('InquilinoContratoService resuelve carpeta duplicada segun la empresa pedida (folio 10, empresa 1)', function () {
    $db = DB::connection('mysql2');

    // Precondición: la carpeta 10 existe en más de una propiedad.
    expect($db->table('propiedades')->where('carpeta', 10)->count())->toBeGreaterThan(1);

    $esperado = $db->selectOne(
        "SELECT pad.razon_social
         FROM propiedades p
         JOIN contratos_cabecera c ON c.id_casa = p.id_casa
         JOIN padron pad ON pad.id_inquilino = c.id_inquilino
         WHERE p.carpeta = 10 AND c.id_empresa = 1
         ORDER BY c.comienza DESC, c.id_contrato_cabecera DESC
         LIMIT 1"
    );
    expect($esperado?->razon_social)->not->toBeEmpty();

    $svc = new InquilinoContratoService();
    $resultado = $svc->resolverNombrePorFolioEmpresa(10, 1);

    expect($resultado)->not->toBeNull();
    expect($resultado)->toBe($esperado->razon_social);
});

it('guardarSellado sin folio lanza RuntimeException controlada y no crea registros', function () {
    $folio = 999999143;
    $antes = Registro_sellado::whereIn('folio', [999999141, 999999142, 999999143, 999999144, 999999145, 999999146])->count();

    $payload = inqNombreTestPayload(['folio' => $folio, 'empresa' => 3]);
    unset($payload['folio']);

    expect(fn () => inqNombreTestSelladoService(inqNombreTestResolverMock(null))->guardarSellado($payload))
        ->toThrow(\RuntimeException::class);

    $despues = Registro_sellado::whereIn('folio', [999999141, 999999142, 999999143, 999999144, 999999145, 999999146])->count();
    expect($despues)->toBe($antes);
});

it('guardarSellado sin empresa lanza RuntimeException controlada y no crea registros', function () {
    $folio = 999999144;
    $antes = Registro_sellado::whereIn('folio', [999999141, 999999142, 999999143, 999999144, 999999145, 999999146])->count();

    $payload = inqNombreTestPayload(['folio' => $folio, 'empresa' => 3]);
    unset($payload['empresa']);

    expect(fn () => inqNombreTestSelladoService(inqNombreTestResolverMock(null))->guardarSellado($payload))
        ->toThrow(\RuntimeException::class);

    $despues = Registro_sellado::whereIn('folio', [999999141, 999999142, 999999143, 999999144, 999999145, 999999146])->count();
    expect($despues)->toBe($antes);
});
