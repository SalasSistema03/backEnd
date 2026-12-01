<?php

use App\Services\impuesto\IMPUESTO\CargaImpuestoService;
use App\Services\impuesto\IMPUESTO\PadronImpuestoService;

function invocarDedupePadron(string $metodo, ...$argumentos)
{
    $reflection = new ReflectionMethod(PadronImpuestoService::class, $metodo);

    return $reflection->invoke(new PadronImpuestoService(), ...$argumentos);
}

function invocarCompartidosCarga(string $metodo, ...$argumentos)
{
    $reflection = new ReflectionMethod(CargaImpuestoService::class, $metodo);

    return $reflection->invoke(new CargaImpuestoService(), ...$argumentos);
}

test('deduplica api por folio, empresa y partida conservando el contrato más reciente', function () {
    $padron = collect([
        (object) [
            'folio' => '189',
            'empresa' => 1,
            'partida' => '10110612762500235',
            'clave' => '87854418',
            'comienza' => '2024-04-01',
            'estado' => 'INACTIVO',
        ],
        (object) [
            'folio' => '189',
            'empresa' => 1,
            'partida' => '10110612762500235',
            'clave' => '87854418',
            'comienza' => '2026-12-01',
            'estado' => 'ACTIVO',
        ],
        (object) [
            'folio' => '189',
            'empresa' => 1,
            'partida' => '10110612762500244',
            'clave' => '87854418',
            'comienza' => '2026-10-01',
            'estado' => 'ACTIVO',
        ],
    ]);

    $resultado = invocarDedupePadron('deduplicarPadronFiltrado', $padron, 'api');

    expect($resultado)->toHaveCount(2);
    expect($resultado->first()->partida)->toBe('10110612762500235');
    expect($resultado->first()->comienzo)->toBe('2026-12-01');
    expect($resultado->last()->partida)->toBe('10110612762500244');
});

test('no mezcla claves distintas en tgi/agua/gas', function () {
    foreach (['tgi', 'agua', 'gas'] as $impuesto) {
        $padron = collect([
            (object) [
                'folio' => '469',
                'empresa' => 1,
                'partida' => '00155991',
                'clave' => '8964045',
                'comienza' => '2025-05-16',
            ],
            (object) [
                'folio' => '469',
                'empresa' => 1,
                'partida' => '00155991',
                'clave' => '8964046',
                'comienza' => '2026-11-16',
            ],
        ]);

        $resultado = invocarDedupePadron('deduplicarPadronFiltrado', $padron, $impuesto);

        expect($resultado)->toHaveCount(2);
        expect($resultado->pluck('clave')->all())->toBe(['8964045', '8964046']);
    }
});

test('mantiene el orden de primera aparición al deduplicar', function () {
    $padron = collect([
        (object) [
            'folio' => '100',
            'empresa' => 1,
            'partida' => '00000001',
            'clave' => '111',
            'comienza' => '2025-01-01',
        ],
        (object) [
            'folio' => '200',
            'empresa' => 1,
            'partida' => '00000002',
            'clave' => '222',
            'comienza' => '2025-02-01',
        ],
        (object) [
            'folio' => '100',
            'empresa' => 1,
            'partida' => '00000001',
            'clave' => '111',
            'comienza' => '2026-12-01',
        ],
    ]);

    $resultado = invocarDedupePadron('deduplicarPadronFiltrado', $padron, 'tgi');

    expect($resultado)->toHaveCount(2);
    expect($resultado->pluck('folio')->all())->toBe(['100', '200']);
    expect($resultado->first()->comienzo)->toBe('2026-12-01');
});

test('decodifica compartidos desde JSON, array e inválido', function () {
    $json = '[{"folio":189,"estado":"ACTIVO","empresa":1}]';
    $array = [
        ['folio' => 190, 'estado' => 'INACTIVO', 'empresa' => 1],
    ];

    expect(invocarCompartidosCarga('decodificarCompartidos', $json))
        ->toBe([['folio' => 189, 'estado' => 'ACTIVO', 'empresa' => 1]]);

    expect(invocarCompartidosCarga('decodificarCompartidos', $array))
        ->toBe($array);

    expect(invocarCompartidosCarga('decodificarCompartidos', 'no es json'))
        ->toBe([]);

    expect(invocarCompartidosCarga('decodificarCompartidos', null))
        ->toBe([]);
});

// Helpers exclusivos para deduplicarRegistrosPadron de CargaImpuestoService.
function invocarDedupeCargaPadron($registros, string $impuesto)
{
    $reflection = new ReflectionMethod(CargaImpuestoService::class, 'deduplicarRegistrosPadron');

    return $reflection->invoke(new CargaImpuestoService(), $registros, $impuesto);
}

test('deduplicarRegistrosPadron conserva dos partidas distintas del mismo folio', function () {
    $registros = collect([
        (object) [
            'id' => 10,
            'folio' => '500',
            'empresa' => 1,
            'partida' => '00012345',
            'clave' => '111',
            'comienza' => '2026-01-01',
            'estado' => 'ACTIVO',
        ],
        (object) [
            'id' => 11,
            'folio' => '500',
            'empresa' => 1,
            'partida' => '00067890',
            'clave' => '111',
            'comienza' => '2026-01-01',
            'estado' => 'ACTIVO',
        ],
    ]);

    $resultado = invocarDedupeCargaPadron($registros, 'agua');

    expect($resultado)->toHaveCount(2);
    expect($resultado->pluck('partida')->all())->toBe(['00012345', '00067890']);
});

test('deduplicarRegistrosPadron conserva el ACTIVO ante MODIFICADO con igual comienzo', function () {
    $registros = collect([
        (object) [
            'id' => 20,
            'folio' => '700',
            'empresa' => 1,
            'partida' => '00099999',
            'clave' => '222',
            'comienza' => '2026-03-01',
            'estado' => 'MODIFICADO',
        ],
        (object) [
            'id' => 21,
            'folio' => '700',
            'empresa' => 1,
            'partida' => '00099999',
            'clave' => '222',
            'comienza' => '2026-03-01',
            'estado' => 'ACTIVO',
        ],
    ]);

    $resultado = invocarDedupeCargaPadron($registros, 'tgi');

    expect($resultado)->toHaveCount(1);
    expect($resultado->first()->estado)->toBe('ACTIVO');
    expect($resultado->first()->id)->toBe(21);
});

test('deduplicarRegistrosPadron conserva el mayor comienzo entre dos ACTIVO', function () {
    $registros = collect([
        (object) [
            'id' => 30,
            'folio' => '800',
            'empresa' => 1,
            'partida' => '00011111',
            'clave' => '333',
            'comienza' => '2025-06-01',
            'estado' => 'ACTIVO',
        ],
        (object) [
            'id' => 31,
            'folio' => '800',
            'empresa' => 1,
            'partida' => '00011111',
            'clave' => '333',
            'comienza' => '2026-09-01',
            'estado' => 'ACTIVO',
        ],
    ]);

    $resultado = invocarDedupeCargaPadron($registros, 'gas');

    expect($resultado)->toHaveCount(1);
    expect($resultado->first()->id)->toBe(31);
    expect($resultado->first()->comienza)->toBe('2026-09-01');
});

test('deduplicarRegistrosPadron ignora la clave en api y deja un solo registro', function () {
    $registros = collect([
        (object) [
            'id' => 40,
            'folio' => '900',
            'empresa' => 1,
            'partida' => '00022222',
            'clave' => '444',
            'comienza' => '2026-02-01',
            'estado' => 'ACTIVO',
        ],
        (object) [
            'id' => 41,
            'folio' => '900',
            'empresa' => 1,
            'partida' => '00022222',
            'clave' => '555',
            'comienza' => '2026-02-01',
            'estado' => 'ACTIVO',
        ],
    ]);

    $resultado = invocarDedupeCargaPadron($registros, 'api');

    expect($resultado)->toHaveCount(1);
    // Ante igual estado, comienzo e id ausente de desempate por id menor: se conserva el de menor id.
    expect($resultado->first()->id)->toBe(40);
});

test('deduplicarRegistrosPadron no mezcla claves distintas en tgi/agua/gas', function () {
    foreach (['tgi', 'agua', 'gas'] as $impuesto) {
        $registros = collect([
            (object) [
                'id' => 50,
                'folio' => '950',
                'empresa' => 1,
                'partida' => '00033333',
                'clave' => '666',
                'comienza' => '2026-04-01',
                'estado' => 'ACTIVO',
            ],
            (object) [
                'id' => 51,
                'folio' => '950',
                'empresa' => 1,
                'partida' => '00033333',
                'clave' => '777',
                'comienza' => '2026-04-01',
                'estado' => 'ACTIVO',
            ],
        ]);

        $resultado = invocarDedupeCargaPadron($registros, $impuesto);

        expect($resultado)->toHaveCount(2);
        expect($resultado->pluck('clave')->all())->toBe(['666', '777']);
    }
});
