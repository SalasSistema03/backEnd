<?php

use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;

/**
 * Consistencia del PDF de ofrecimiento entre la fecha usada para ordenar
 * (fecha_antiguedad) y el texto mostrado (antiguedad).
 *
 * Un desajuste entre ambos campos deja el listado ordenado por una fecha y
 * mostrando otra, que es el síntoma que tenía el bug de created_at.
 */
it('mantiene coherentes fecha_antiguedad y antiguedad en el listado de ofrecimiento', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $datosVista = null;

    $vistaSimulada = Mockery::mock(\Illuminate\Contracts\View\View::class);
    $vistaSimulada->shouldReceive('render')->andReturn('');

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

    // Misma regla de formato del controlador, usada solo como oráculo de la prueba.
    $formatear = function ($fecha): string {
        $diff = Carbon::parse($fecha)->diff(now());
        $partes = [];

        if ($diff->y > 0) {
            $partes[] = $diff->y . ' año' . ($diff->y > 1 ? 's' : '');
        }

        if ($diff->m > 0) {
            $partes[] = $diff->m . ' mes' . ($diff->m > 1 ? 'es' : '');
        }

        if ($diff->d > 0) {
            $partes[] = $diff->d . ' día' . ($diff->d > 1 ? 's' : '');
        }

        return implode(' ', $partes) ?: '0 días';
    };

    foreach ($propiedades as $propiedad) {
        expect($propiedad->fecha_antiguedad)->not->toBeNull();
        expect($propiedad->antiguedad)->toBe($formatear($propiedad->fecha_antiguedad));
    }
});
