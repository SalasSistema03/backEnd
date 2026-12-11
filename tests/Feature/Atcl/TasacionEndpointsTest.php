<?php

use App\Models\At_cl\Tasaciones;
use App\Services\At_cl\TasacionService;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * Integración front <-> back para ModalTasacionesPropiedad.vue.
 *
 * El front (src/components/Atcl/Tasaciones/ModalTasacionesPropiedad.vue) envía el
 * payload camelCase definido en tests/mocks/modalTasaciones.js (TASACION_PAYLOAD_KEYS).
 * Estos tests verifican que la API mapea correctamente esos campos a la tabla `tasaciones`.
 *
 * Se usa DatabaseTransactions sobre la conexión por defecto (`mysql` = sistema_atcl),
 * que es la conexión del modelo App\Models\At_cl\Tasaciones, así que cada test
 * hace rollback y no deja datos.
 */
uses(DatabaseTransactions::class);

/**
 * Payload EXACTO que arma `guardarTasacion()` en el componente Vue.
 * Mantener sincronizado con TASACION_PAYLOAD_KEYS del test de frontend.
 */
function payloadDesdeFront(): array
{
    return [
        'inmuebleId' => 1,
        'calle' => 'Av. Santa Fe (texto, el back usa id_calle)',
        'id_calle' => 2,
        'numeroCalle' => '1234',
        'piso' => '5',
        'departamento' => 'A',
        'localidadId' => 3,
        'folio' => 12345,
        'm2Lote' => 500,
        'm2Cub' => 300,
        'propietarioId' => 7,
        'propietario' => 'Perez, Juan',
        'ingreso' => 'Presencial',
        'tipoTasacion' => 'Venta',
        'tasacionVenta' => 150000,
        'tasacionAlquiler' => null,
        'costoTasacion' => 15000,
        'tasadorId' => 9,
        'tasacionInformada' => 'Pasado, Ingreso',
        'observaciones' => 'Observación de prueba',
        'fecha' => '2024-03-15',
    ];
}

beforeEach(function () {
    // Saltea sólo el guard JWT; el resto del stack de la API sigue activo.
    $this->withoutMiddleware(Authenticate::class);
});

describe('POST /api/v1/propiedad/tasacion (crear)', function () {
    it('crea la tasación mapeando el payload del frontend', function () {
        $response = $this->postJson('/api/v1/propiedad/tasacion', payloadDesdeFront());

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.tipo_inmueble', 1);
        $response->assertJsonPath('data.calle', 2);
        $response->assertJsonPath('data.tipo_tasacion', 'Venta');

        $this->assertNotNull($response->json('data.id'));

        $this->assertDatabaseHas('tasaciones', [
            'id' => $response->json('data.id'),
            'tipo_inmueble' => 1,
            'calle' => 2,
            'numero_calle' => '1234',
            'piso' => '5',
            'departamento' => 'A',
            'id_localidad' => 3,
            'folio' => 12345,
            'm2_lote' => 500,
            'm2_cub' => 300,
            'propietario' => 7,
            'origen' => 'Presencial',
            'tipo_tasacion' => 'Venta',
            'tasacion_venta' => 150000,
            'tasador' => 9,
            'tasacion_informada_prop' => 'Pasado, Ingreso',
            'observaciones' => 'Observación de prueba',
        ]);
    });

    it('ignora el texto libre `calle` y prioriza `id_calle`', function () {
        $payload = payloadDesdeFront();
        $payload['id_calle'] = 5;

        $response = $this->postJson('/api/v1/propiedad/tasacion', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('tasaciones', [
            'id' => $response->json('data.id'),
            'calle' => 5,
        ]);
    });

    it('permite guardar una tasación de alquiler', function () {
        $payload = payloadDesdeFront();
        $payload['tipoTasacion'] = 'Alquiler';
        $payload['tasacionVenta'] = null;
        $payload['tasacionAlquiler'] = 80000;

        $response = $this->postJson('/api/v1/propiedad/tasacion', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('tasaciones', [
            'id' => $response->json('data.id'),
            'tipo_tasacion' => 'Alquiler',
            'tasacion_alquiler' => 80000,
        ]);
    });

    it('guarda con montos nulos (carga incompleta)', function () {
        $payload = payloadDesdeFront();
        $payload['tasacionVenta'] = null;
        $payload['costoTasacion'] = null;

        $response = $this->postJson('/api/v1/propiedad/tasacion', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('tasaciones', [
            'id' => $response->json('data.id'),
            'tasacion_venta' => null,
            'costo_tasacion' => null,
        ]);
    });

    it('guarda sin calle/inmueble/propietario seleccionados (columnas NOT NULL quedan en 0)', function () {
        $payload = payloadDesdeFront();
        $payload['inmuebleId'] = '';
        $payload['id_calle'] = null;
        $payload['numeroCalle'] = '';
        $payload['propietarioId'] = null;

        $response = $this->postJson('/api/v1/propiedad/tasacion', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('tasaciones', [
            'id' => $response->json('data.id'),
            'tipo_inmueble' => 0,
            'calle' => 0,
            'numero_calle' => 0,
            'propietario' => 0,
        ]);
    });
});

describe('POST /api/v1/propiedad/tasacion/{id} (actualizar)', function () {
    it('actualiza la fila existente', function () {
        $id = $this->postJson('/api/v1/propiedad/tasacion', payloadDesdeFront())->json('data.id');

        $payload = payloadDesdeFront();
        $payload['numeroCalle'] = '9999';
        $payload['tipoTasacion'] = 'Alquiler y Venta';
        $payload['tasacionInformada'] = 'Cancelado';
        $payload['m2Lote'] = 650;
        $payload['m2Cub'] = 420;

        $response = $this->postJson("/api/v1/propiedad/tasacion/{$id}", $payload);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.id', $id);

        $this->assertDatabaseHas('tasaciones', [
            'id' => $id,
            'numero_calle' => '9999',
            'tipo_tasacion' => 'Alquiler y Venta',
            'tasacion_informada_prop' => 'Cancelado',
            'm2_lote' => 650,
            'm2_cub' => 420,
        ]);
    });

    it('devuelve 500 si la tasación no existe (findOrFail atrapado por el controller)', function () {
        $response = $this->postJson('/api/v1/propiedad/tasacion/999999999', payloadDesdeFront());

        $response->assertStatus(500);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('message', 'No se pudo actualizar la tasación.');
    });
});

describe('DELETE /api/v1/propiedad/tasacion/{id}', function () {
    it('elimina la tasación existente', function () {
        $id = $this->postJson('/api/v1/propiedad/tasacion', payloadDesdeFront())->json('data.id');

        $response = $this->deleteJson("/api/v1/propiedad/tasacion/{$id}");

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $this->assertDatabaseMissing('tasaciones', ['id' => $id]);
    });

    it('devuelve 404 si la tasación no existe', function () {
        $response = $this->deleteJson('/api/v1/propiedad/tasacion/999999999');

        $response->assertNotFound();
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('message', 'La tasación no existe o no se pudo eliminar.');
    });
});

describe('GET /api/v1/tasaciones/activas', function () {
    it('devuelve sólo las tasaciones con asignada = 0', function () {
        $activaId = $this->postJson('/api/v1/propiedad/tasacion', payloadDesdeFront())->json('data.id');

        $inactiva = Tasaciones::create([
            'tipo_inmueble' => 1,
            'calle' => 1,
            'numero_calle' => '0000',
            'propietario' => 1,
            'tipo_tasacion' => 'Venta',
            'asignada' => 1,
        ]);

        $response = $this->getJson('/api/v1/tasaciones/activas');

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $ids = collect($response->json('data'))->pluck('id');

        expect($ids)->toContain($activaId);
        expect($ids)->not->toContain($inactiva->id);
    });
});

describe('TasacionService (unidad de integración)', function () {
    it('eliminarTasacion devuelve true al borrar y false si no existe', function () {
        $tasacion = Tasaciones::create([
            'tipo_inmueble' => 1,
            'calle' => 1,
            'numero_calle' => '1',
            'propietario' => 1,
            'tipo_tasacion' => 'Venta',
        ]);

        $service = new TasacionService();

        expect($service->eliminarTasacion($tasacion->id))->toBeTrue();
        expect($service->eliminarTasacion($tasacion->id))->toBeFalse();
    });
});

describe('Fotos de la tasación (multipart)', function () {
    beforeEach(function () {
        $this->rutaTemporalFotos = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tas_ep_test_' . uniqid();
        \Illuminate\Support\Facades\File::makeDirectory($this->rutaTemporalFotos, 0777, true);
        config(['tasaciones.fotos_ruta_fisica' => $this->rutaTemporalFotos]);
    });

    afterEach(function () {
        \Illuminate\Support\Facades\File::deleteDirectory($this->rutaTemporalFotos);
    });

    it('crea la tasación con fotos y las incluye en la respuesta', function () {
        $response = $this->post('/api/v1/propiedad/tasacion', [
            ...payloadDesdeFront(),
            'fotos' => [\Illuminate\Http\UploadedFile::fake()->create('frente.jpg', 10, 'image/jpeg')],
            'comentarios' => ['frente de la casa'],
        ]);

        $response->assertCreated();
        $id = $response->json('data.id');

        $response->assertJsonPath('data.fotos.0.url', "/tasaciones/tasacion_{$id}/tasacion_{$id}_0.jpg");
        $response->assertJsonPath('data.fotos.0.notes', 'frente de la casa');

        $this->assertDatabaseHas('fotos_tasaciones', [
            'tasacion_id' => $id,
            'url' => "/tasaciones/tasacion_{$id}/tasacion_{$id}_0.jpg",
            'notes' => 'frente de la casa',
        ]);

        expect(file_exists($this->rutaTemporalFotos . DIRECTORY_SEPARATOR . "tasacion_{$id}" . DIRECTORY_SEPARATOR . "tasacion_{$id}_0.jpg"))->toBeTrue();
    });

    it('al actualizar elimina fotos indicadas, edita comentarios y carga nuevas', function () {
        $id = $this->post('/api/v1/propiedad/tasacion', [
            ...payloadDesdeFront(),
            'fotos' => [
                \Illuminate\Http\UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg'),
                \Illuminate\Http\UploadedFile::fake()->create('b.jpg', 10, 'image/jpeg'),
            ],
            'comentarios' => ['a', 'b'],
        ])->json('data.id');

        $fotoA = \App\Models\At_cl\Foto_tasacion::where('tasacion_id', $id)->orderBy('id')->first();

        $response = $this->post("/api/v1/propiedad/tasacion/{$id}", [
            ...payloadDesdeFront(),
            'fotos_modificadas' => json_encode([['id' => $fotoA->id, 'notes' => 'a editada']]),
            'fotos_eliminadas' => json_encode([999999999]), // id ajeno/inexistente: no rompe
            'fotos' => [\Illuminate\Http\UploadedFile::fake()->create('c.jpg', 10, 'image/jpeg')],
            'comentarios' => ['c'],
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('fotos_tasaciones', ['id' => $fotoA->id, 'notes' => 'a editada']);
        expect(\App\Models\At_cl\Foto_tasacion::where('tasacion_id', $id)->count())->toBe(3);

        // Ahora se elimina una foto real junto con la actualización
        $response = $this->post("/api/v1/propiedad/tasacion/{$id}", [
            ...payloadDesdeFront(),
            'fotos_eliminadas' => json_encode([$fotoA->id]),
        ]);

        $response->assertOk();
        $this->assertDatabaseMissing('fotos_tasaciones', ['id' => $fotoA->id]);
        expect(file_exists($this->rutaTemporalFotos . DIRECTORY_SEPARATOR . "tasacion_{$id}" . DIRECTORY_SEPARATOR . "tasacion_{$id}_0.jpg"))->toBeFalse();
    });

    it('rechaza archivos que no son imagen (error de validación)', function () {
        $response = $this->post('/api/v1/propiedad/tasacion', [
            ...payloadDesdeFront(),
            'fotos' => [\Illuminate\Http\UploadedFile::fake()->create('doc.txt', 10, 'text/plain')],
        ]);

        $response->assertSessionHasErrors('fotos.0');
    });
});
