<?php

use App\Services\At_cl\FiltrosPdfService;

uses(Tests\TestCase::class);

test('it filters properties that have a key', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'llave' => 's',
    ]);

    expect($query->toSql())->toContain('`llave` > ?')
        ->and($query->getBindings())->toContain(0);
});

test('it filters properties without a key including null key values', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
        'llave' => 'no',
    ]);

    expect($query->toSql())->toContain('`llave` is null or `llave` <= ?')
        ->and($query->getBindings())->toContain(0);
});

test('it does not filter properties by key when all are requested', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'llave' => '',
    ]);

    expect($query->toSql())->not->toContain('`llave`');
});

test('it filters sale properties with autorizacion SI', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'autorizacion' => 'SI',
    ]);

    expect($query->toSql())->toContain('`autorizacion_venta` = ?')
        ->and($query->toSql())->not->toContain('`autorizacion_alquiler`')
        ->and($query->getBindings())->toContain('SI');
});

test('it filters sale properties with autorizacion NO', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'autorizacion' => 'NO',
    ]);

    expect($query->toSql())->toContain('`autorizacion_venta` = ?')
        ->and($query->toSql())->not->toContain('`autorizacion_alquiler`')
        ->and($query->getBindings())->toContain('NO');
});

test('it does not filter by autorizacion when empty string is requested in Venta', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'autorizacion' => '',
    ]);

    expect($query->toSql())->not->toContain('`autorizacion_venta`')
        ->and($query->toSql())->not->toContain('`autorizacion_alquiler`');
});

test('it does not filter by autorizacion when the key is absent in Venta', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
    ]);

    expect($query->toSql())->not->toContain('`autorizacion_venta`')
        ->and($query->toSql())->not->toContain('`autorizacion_alquiler`');
});

test('it does not filter by autorizacion when null is requested in Venta', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'autorizacion' => null,
    ]);

    expect($query->toSql())->not->toContain('`autorizacion_venta`')
        ->and($query->toSql())->not->toContain('`autorizacion_alquiler`');
});

test('it filters rental properties with autorizacion SI using the rental column', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
        'autorizacion' => 'SI',
    ]);

    expect($query->toSql())->toContain('`autorizacion_alquiler` = ?')
        ->and($query->toSql())->not->toContain('`autorizacion_venta`')
        ->and($query->getBindings())->toContain('SI');
});

test('it does not filter by autorizacion when an invalid value is requested', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'autorizacion' => 'PENDIENTE',
    ]);

    expect($query->toSql())->not->toContain('`autorizacion_venta`')
        ->and($query->toSql())->not->toContain('`autorizacion_alquiler`')
        ->and($query->getBindings())->not->toContain('PENDIENTE');
});

test('it filters rental properties with mascota SI', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
        'mascota' => 'SI',
    ]);

    expect($query->toSql())->toContain('`mascota` = ?')
        ->and($query->getBindings())->toContain('SI')
        ->and($query->getBindings())->not->toContain('si');
});

test('it filters rental properties with mascota NO including null and empty values', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
        'mascota' => 'NO',
    ]);

    expect($query->toSql())->toContain('`mascota` = ?')
        ->and($query->toSql())->toContain('`mascota` is null')
        ->and($query->getBindings())->toContain('NO')
        ->and($query->getBindings())->toContain('');
});

test('it does not filter by mascota when all are requested in Alquiler', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
        'mascota' => '',
    ]);

    expect($query->toSql())->not->toContain('`mascota`');
});

test('it does not filter by mascota when the key is absent in Alquiler', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
    ]);

    expect($query->toSql())->not->toContain('`mascota`');
});

test('it normalizes mascota value with spaces and lowercase before filtering', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Alquiler',
        'mascota' => ' no ',
    ]);

    expect($query->toSql())->toContain('`mascota` is null')
        ->and($query->getBindings())->toContain('NO')
        ->and($query->getBindings())->not->toContain(' no ');
});

test('it does not filter by mascota in Venta', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'mascota' => 'SI',
    ]);

    expect($query->toSql())->not->toContain('`mascota`');
});

test('it normalizes autorizacion value with spaces and lowercase before filtering', function () {
    $query = (new FiltrosPdfService())->aplicarFiltrosUnificados([
        'sector' => 'Venta',
        'autorizacion' => ' si ',
    ]);

    expect($query->toSql())->toContain('`autorizacion_venta` = ?')
        ->and($query->getBindings())->toContain('SI')
        ->and($query->getBindings())->not->toContain(' si ');
});
