<?php

use App\Models\usuarios_y_permisos\Usuario;

/**
 * Contrato mínimo del andamiaje de resciciones del Departamento Técnico.
 *
 * La vista CargarRescicionesView.vue todavía no consume el endpoint, pero la
 * ruta debe quedar protegida por el guard auth:api y devolver el listado vacío.
 */
it('rechaza el historial de resciciones sin token', function () {
    $this->getJson('/api/v1/getHistorialResciciones')->assertUnauthorized();
});

it('devuelve un historial vacío para un usuario autenticado', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $response = $this->actingAs($usuario, 'api')->getJson('/api/v1/getHistorialResciciones');

    $response->assertOk()->assertJson([
        'success' => true,
        'resultado' => [],
    ]);
});
