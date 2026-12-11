<?php

use App\Models\At_cl\Foto_tasacion;
use App\Models\At_cl\Tasaciones;
use App\Services\At_cl\TasacionFotosService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

// Carpeta temporal en lugar del recurso \\10.10.10.156; transacción en mysql revertida al final.
uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->rutaTemporal = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tas_test_'.uniqid();
    File::makeDirectory($this->rutaTemporal, 0777, true);
    config(['tasaciones.fotos_ruta_fisica' => $this->rutaTemporal]);
});

afterEach(function () {
    File::deleteDirectory($this->rutaTemporal);
});

function tasacionDePrueba(): Tasaciones
{
    return Tasaciones::create([
        'tipo_inmueble' => 1,
        'calle' => 1,
        'numero_calle' => 1234,
        'propietario' => 1,
        'tipo_tasacion' => 'Venta',
    ]);
}

it('guarda la foto como /tasaciones/tasacion_{id}/tasacion_{id}_0.ext y registra comentario y usuario', function () {
    $tasacion = tasacionDePrueba();
    $service = new TasacionFotosService;

    $archivo = UploadedFile::fake()->create('frente.jpg', 10, 'image/jpeg');
    $foto = $service->guardar($tasacion, [$archivo], ['frente de la casa'], 9)[0];

    expect($foto->url)->toBe("/tasaciones/tasacion_{$tasacion->id}/tasacion_{$tasacion->id}_0.jpg")
        ->and($foto->notes)->toBe('frente de la casa')
        ->and($foto->quien_cargo)->toBe(9)
        ->and($foto->tasacion_id)->toBe($tasacion->id);

    expect(file_exists($this->rutaTemporal.DIRECTORY_SEPARATOR."tasacion_{$tasacion->id}".DIRECTORY_SEPARATOR."tasacion_{$tasacion->id}_0.jpg"))->toBeTrue();
});

it('numera las fotos de la misma tasación en forma correlativa', function () {
    $tasacion = tasacionDePrueba();
    $service = new TasacionFotosService;

    $a = $service->guardar($tasacion, [UploadedFile::fake()->create('x.jpg', 1, 'image/jpeg')], [], 1)[0];
    $b = $service->guardar($tasacion, [UploadedFile::fake()->create('y.jpg', 1, 'image/jpeg')], [], 1)[0];

    expect($a->url)->toBe("/tasaciones/tasacion_{$tasacion->id}/tasacion_{$tasacion->id}_0.jpg")
        ->and($b->url)->toBe("/tasaciones/tasacion_{$tasacion->id}/tasacion_{$tasacion->id}_1.jpg");
});

it('eliminar borra el archivo físico y el registro', function () {
    $tasacion = tasacionDePrueba();
    $service = new TasacionFotosService;
    $foto = $service->guardar($tasacion, [UploadedFile::fake()->create('d.jpg', 1, 'image/jpeg')], [], 1)[0];

    $fisica = $this->rutaTemporal.DIRECTORY_SEPARATOR."tasacion_{$tasacion->id}".DIRECTORY_SEPARATOR."tasacion_{$tasacion->id}_0.jpg";
    expect(file_exists($fisica))->toBeTrue();

    $service->eliminar(Foto_tasacion::find($foto->id));

    expect(file_exists($fisica))->toBeFalse()
        ->and(Foto_tasacion::find($foto->id))->toBeNull();
});

it('eliminarPorIds y aplicarModificadas no tocan fotos de otra tasación', function () {
    $tasacion = tasacionDePrueba();
    $otra = tasacionDePrueba();
    $service = new TasacionFotosService;

    $foto = $service->guardar($tasacion, [UploadedFile::fake()->create('a.jpg', 1, 'image/jpeg')], ['original'], 1)[0];
    $fotoAjena = $service->guardar($otra, [UploadedFile::fake()->create('b.jpg', 1, 'image/jpeg')], ['ajena'], 1)[0];

    $service->aplicarModificadas($tasacion, [['id' => $foto->id, 'notes' => 'editada'], ['id' => $fotoAjena->id, 'notes' => 'no debería']]);
    $service->eliminarPorIds($tasacion, [$foto->id, $fotoAjena->id]);

    expect(Foto_tasacion::find($foto->id))->toBeNull()
        ->and(Foto_tasacion::find($fotoAjena->id)?->notes)->toBe('ajena');
});

it('aplicarModificadas actualiza el comentario de la foto propia', function () {
    $tasacion = tasacionDePrueba();
    $service = new TasacionFotosService;
    $foto = $service->guardar($tasacion, [UploadedFile::fake()->create('a.jpg', 1, 'image/jpeg')], ['viejo'], 1)[0];

    $service->aplicarModificadas($tasacion, [['id' => $foto->id, 'notes' => 'nuevo']]);

    expect(Foto_tasacion::find($foto->id)->notes)->toBe('nuevo');
});
