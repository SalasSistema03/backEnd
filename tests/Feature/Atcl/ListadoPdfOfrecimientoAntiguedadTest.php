<?php

use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;

/**
 * Regresión del listado de ofrecimiento (pertenece = tiempoOfrecimiento).
 *
 * El controlador arma la antigüedad con la fecha de ofrecimiento (o la del
 * último historial de alquiler como respaldo) y la pasa a la vista del PDF.
 * Antes se sobrescribía siempre con created_at, por eso el listado mostraba
 * la antigüedad del alta del registro y no la del ofrecimiento.
 *
 * La vista se intercepta para capturar los datos antes de que el controlador
 * intente generar el PDF con Browsershot, que no está disponible en los tests.
 */
it('usa la fecha de ofrecimiento para la antigüedad del listado de ofrecimiento', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $datosVista = null;

    // El helper view() exige una instancia del contrato View.
    $vistaSimulada = Mockery::mock(\Illuminate\Contracts\View\View::class);
    $vistaSimulada->shouldReceive('render')->andReturn('');

    // Captura los datos que el controlador entrega a la vista del listado.
    View::shouldReceive('make')
        ->andReturnUsing(function ($nombre, $datos = []) use (&$datosVista, $vistaSimulada) {
            if ($nombre === 'pdfs.atcl.listadoPropiedad') {
                $datosVista = $datos;
            }

            return $vistaSimulada;
        });

    $response = $this->actingAs($usuario, 'api')->post('/api/v1/broches/pdf/listadoPropiedad', [
        'pertenece' => 'tiempoOfrecimiento',
        'sector' => 'Alquiler',
        'estado_id' => 1,
    ]);

    $response->assertStatus(200);

    expect($datosVista)->not->toBeNull();
    $propiedades = collect($datosVista['propiedades']);
    expect($propiedades)->not->toBeEmpty();

    // Cada propiedad toma la antigüedad de la fecha de ofrecimiento; si falta,
    // del último historial de alquiler y, por último, del alta del registro.
    foreach ($propiedades as $propiedad) {
        $fechaEsperada = $propiedad->fecha_ofrecimiento
            ?: optional($propiedad->historialEstadosAlquiler)->fecha_alquiler
            ?: $propiedad->created_at;

        expect($propiedad->fecha_antiguedad->toDateString())
            ->toBe(Carbon::parse($fechaEsperada)->toDateString());
    }

    // Caso reportado: el ofrecimiento del código 17042 es posterior a su alta.
    $objetivo = $propiedades->first(fn ($propiedad) => (int) $propiedad->cod_alquiler === 17042);

    expect($objetivo)->not->toBeNull();
    expect($objetivo->fecha_antiguedad->toDateString())
        ->toBe(Carbon::parse($objetivo->fecha_ofrecimiento)->toDateString());
    expect($objetivo->fecha_antiguedad->toDateString())
        ->not->toBe(Carbon::parse($objetivo->created_at)->toDateString());
});
