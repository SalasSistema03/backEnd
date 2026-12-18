<?php

uses(Tests\TestCase::class);

// El PDF muestra la columna Mascota y el valor SI cuando la propiedad fue registrada con mascota.
test('it shows the Mascota column in the property PDF when it is selected', function () {
    $propiedad = new class {
        public $cod_alquiler = 'ALQ-001';
        public $mascota = 'SI';
        public $estadoVenta = null;
    };

    $html = view('pdfs.atcl.listadoPropiedad', [
        'propiedades' => collect([$propiedad]),
        'username' => 'test',
        'informacionMostrar' => ['cod_alquiler', 'mascota'],
        'pertenece' => 'listadoPropiedades',
        'sector' => 'Alquiler',
        'contadorPropiedades' => 1,
        'conteoPorTipoArray' => [],
    ])->render();

    expect($html)->toContain('<th>Mascota</th>');
    expect($html)->toContain('<td>SI</td>');
    expect($html)->toContain('ALQ-001');
});

// Un valor vacío o nulo se presenta como NO en el PDF.
test('it shows NO for a null or empty mascota in the property PDF', function ($valor) {
    $propiedad = new class {
        public $cod_alquiler = 'ALQ-002';
        public $mascota;
        public $estadoVenta = null;
    };
    $propiedad->mascota = $valor;

    $html = view('pdfs.atcl.listadoPropiedad', [
        'propiedades' => collect([$propiedad]),
        'username' => 'test',
        'informacionMostrar' => ['cod_alquiler', 'mascota'],
        'pertenece' => 'listadoPropiedades',
        'sector' => 'Alquiler',
        'contadorPropiedades' => 1,
        'conteoPorTipoArray' => [],
    ])->render();

    expect($html)->toContain('<td>NO</td>');
})->with(['', null]);

// Sin la casilla seleccionada, el PDF no debe incluir la columna Mascota.
test('it does not show the Mascota column when it is not selected', function () {
    $propiedad = new class {
        public $cod_alquiler = 'ALQ-003';
        public $mascota = 'SI';
        public $estadoVenta = null;
    };

    $html = view('pdfs.atcl.listadoPropiedad', [
        'propiedades' => collect([$propiedad]),
        'username' => 'test',
        'informacionMostrar' => ['cod_alquiler'],
        'pertenece' => 'listadoPropiedades',
        'sector' => 'Alquiler',
        'contadorPropiedades' => 1,
        'conteoPorTipoArray' => [],
    ])->render();

    expect($html)->not->toContain('<th>Mascota</th>');
    expect($html)->not->toContain('<td>SI</td>');
});