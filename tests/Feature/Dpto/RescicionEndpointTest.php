<?php

use App\Models\proceso\Estado_repactado;
use App\Models\usuarios_y_permisos\Usuario;
use App\Services\proceso\RescicionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Contrato de los endpoints de resciciones del Departamento Técnico.
 *
 * Los endpoints quedan protegidos por el guard auth:api, validan la entrada y
 * responden con el mismo contrato que los de repactado. Las pruebas no
 * escriben en mysql2 ni en mysql10.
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

it('rechaza sin token los endpoints nuevos de resciciones', function (string $metodo, string $url) {
    $this->json($metodo, $url)->assertUnauthorized();
})->with([
    'carga' => ['GET', '/api/v1/getRescicionesDelMes'],
    'listado' => ['GET', '/api/v1/getRescicionesFiltrado'],
    'observaciones' => ['GET', '/api/v1/getObservacionesRescicion'],
    'actualización' => ['PUT', '/api/v1/updateRescicion'],
]);

it('valida los parámetros de la carga de rescisiones', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getRescicionesDelMes')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['mes', 'anio', 'empresa']);
});

it('exige al menos un filtro en el listado de rescisiones', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getRescicionesFiltrado')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['filtros']);
});

it('devuelve el contrato del listado de rescisiones con filtro', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $response = $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getRescicionesFiltrado?anio=1900');

    $response->assertOk()->assertJson([
        'success' => true,
        'data' => [],
    ]);
});

it('valida el domicilio en el listado de rescisiones', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getRescicionesFiltrado?domicilio[]=a')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['domicilio']);

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getRescicionesFiltrado?domicilio=' . str_repeat('a', 256))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['domicilio']);

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getRescicionesFiltrado?domicilio=' . str_repeat('a', 255))
        ->assertOk();
});

it('filtra el listado de rescisiones por domicilio sin incluir otros períodos', function () {
    $conexion = DB::connection('mysql10');

    $periodo = $conexion->table('historial_estado_rescicion')
        ->select('periodo_cargado')
        ->groupBy('periodo_cargado')
        ->orderByDesc('periodo_cargado')
        ->value('periodo_cargado');

    if (! $periodo || ! preg_match('/^(\d{4})-(\d{2})$/', (string) $periodo, $partes)) {
        $this->markTestSkipped('La base configurada no tiene historial de rescisiones con período válido.');
    }

    $service = new RescicionService();
    $anio = (int) $partes[1];
    $mes = (int) $partes[2];

    $filas = $service->getRescisionesFiltrado(
        Request::create('/getRescisionesFiltrado', 'GET', ['anio' => $anio, 'mes' => $mes])
    );

    $filaConDomicilio = collect($filas)->first(fn($fila) => ! empty($fila['direccion']));

    if (! $filaConDomicilio) {
        $this->markTestSkipped('El período consultado no tiene domicilios.');
    }

    $domicilio = $filaConDomicilio['direccion'];

    $normalizar = fn(string $texto) => mb_strtolower(\Illuminate\Support\Str::ascii($texto), 'UTF-8');
    $esperadas = collect($filas)
        ->filter(fn($fila) => ! empty($fila['direccion'])
            && str_contains($normalizar($fila['direccion']), $normalizar($domicilio)))
        ->pluck('id')
        ->sort()
        ->values()
        ->all();

    $filtradas = $service->getRescisionesFiltrado(
        Request::create('/getRescisionesFiltrado', 'GET', [
            'anio' => $anio,
            'mes' => $mes,
            'domicilio' => mb_strtoupper($domicilio),
        ])
    );

    expect(collect($filtradas)->pluck('id')->sort()->values()->all())->toBe($esperadas)
        ->and($esperadas)->not->toBeEmpty();

    // El domicilio existe en el período consultado; en otro período distinto no
    // debe aparecer aunque el domicilio coincida.
    $periodosConDatos = $conexion->table('historial_estado_rescicion')
        ->distinct()
        ->pluck('periodo_cargado')
        ->all();

    $otroAnio = $anio;
    $otroMes = $mes === 1 ? 12 : $mes - 1;

    if ($mes === 1) {
        $otroAnio = $anio - 1;
    }

    $otroPeriodo = sprintf('%04d-%02d', $otroAnio, $otroMes);

    if (in_array($otroPeriodo, $periodosConDatos, true)) {
        $this->markTestSkipped('El período adyacente también tiene datos cargados.');
    }

    $resultadoOtro = $service->getRescisionesFiltrado(
        Request::create('/getRescisionesFiltrado', 'GET', [
            'anio' => $otroAnio,
            'mes' => $otroMes,
            'domicilio' => $domicilio,
        ])
    );

    expect($resultadoOtro)->toBe([]);
});

it('valida los campos editables de la rescisión', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->putJson('/api/v1/updateRescicion', [
            'id' => 1,
            'fecha_verificacion' => 'no-es-fecha',
            'verificado' => 'no-es-id',
            'fecha_cierre' => 'no-es-fecha',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['fecha_verificacion', 'verificado', 'fecha_cierre']);
});

it('responde 400 al actualizar una rescisión inexistente', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->putJson('/api/v1/updateRescicion', [
            'id' => 999999999,
            'fecha_verificacion' => '2026-12-01',
            'verificado' => null,
            'fecha_cierre' => '2026-12-15',
            'observacion' => 'Prueba',
        ])
        ->assertStatus(400)
        ->assertJson([
            'success' => false,
            'message' => 'La rescisión seleccionada no existe.',
        ]);
});

it('crea una nueva versión al actualizar una fila con motivo VTO. CONTRATO y conserva la original', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    DB::connection('mysql10')->beginTransaction();

    try {
        $id = DB::connection('mysql10')->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => 999999,
            'motivo' => 'VTO. CONTRATO',
            'vencimiento_contrato' => '2026-12-31',
            'periodo_cargado' => '2026-12',
            'observacion' => 'Observación original',
            'quien_modifico' => $usuario->id,
        ]);

        $response = $this->actingAs($usuario, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $id,
                'fecha_verificacion' => '2026-12-10',
                'verificado' => $usuario->id,
                'fecha_cierre' => '2026-12-16',
                'observacion' => 'Actualizado desde test VTO. CONTRATO',
            ])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Rescisión actualizada correctamente.',
            ]);

        $idNueva = (int) $response->json('data.id');

        expect($idNueva)->not->toBe((int) $id)
            ->and($response->json('data.observacion'))->toBe('Actualizado desde test VTO. CONTRATO')
            ->and($response->json('data.fecha_verificacion'))->toBe('2026-12-10');

        $original = DB::connection('mysql10')
            ->table('historial_estado_rescicion')
            ->where('id', $id)
            ->first();

        expect($original->fecha_verificacion)->toBeNull()
            ->and($original->verificado)->toBeNull()
            ->and($original->fecha_cierre)->toBeNull()
            ->and($original->observacion)->toBe('Observación original')
            ->and($original->fecha_carga)->toBeNull()
            ->and((int) $original->quien_modifico)->toBe((int) $usuario->id);

        $nueva = DB::connection('mysql10')
            ->table('historial_estado_rescicion')
            ->where('id', $idNueva)
            ->first();

        expect((int) $nueva->empresa_id)->toBe(1)
            ->and((int) $nueva->propiedad_id)->toBe(999999)
            ->and($nueva->motivo)->toBe('VTO. CONTRATO')
            ->and($nueva->vencimiento_contrato)->toBe('2026-12-31')
            ->and($nueva->periodo_cargado)->toBe('2026-12')
            ->and($nueva->fecha_verificacion)->toBe('2026-12-10')
            ->and((int) $nueva->verificado)->toBe((int) $usuario->id)
            ->and($nueva->fecha_cierre)->toBe('2026-12-16')
            ->and($nueva->observacion)->toBe('Actualizado desde test VTO. CONTRATO')
            ->and((int) $nueva->quien_modifico)->toBe((int) $usuario->id)
            ->and($nueva->fecha_carga)->not->toBeNull();
    } finally {
        DB::connection('mysql10')->rollBack();
    }
});

it('conserva la observación anterior en la fila original y permite nueva observación o null en la nueva versión', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    DB::connection('mysql10')->beginTransaction();

    try {
        $idOriginal = DB::connection('mysql10')->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => 999998,
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2026-12-31',
            'periodo_cargado' => '2026-12',
            'observacion' => 'Observación inicial',
            'quien_modifico' => $usuario->id,
        ]);

        $primera = $this->actingAs($usuario, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $idOriginal,
                'fecha_verificacion' => '2026-12-10',
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => 'Observación intermedia',
            ])
            ->assertOk();

        $idIntermedia = (int) $primera->json('data.id');

        $segunda = $this->actingAs($usuario, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $idIntermedia,
                'fecha_verificacion' => null,
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => null,
            ])
            ->assertOk();

        $idFinal = (int) $segunda->json('data.id');

        expect($idFinal)->not->toBe($idIntermedia)
            ->and($idIntermedia)->not->toBe((int) $idOriginal);

        $original = DB::connection('mysql10')->table('historial_estado_rescicion')->where('id', $idOriginal)->first();
        $intermedia = DB::connection('mysql10')->table('historial_estado_rescicion')->where('id', $idIntermedia)->first();
        $final = DB::connection('mysql10')->table('historial_estado_rescicion')->where('id', $idFinal)->first();

        expect($original->observacion)->toBe('Observación inicial')
            ->and($intermedia->observacion)->toBe('Observación intermedia')
            ->and($final->observacion)->toBeNull()
            ->and($final->fecha_verificacion)->toBeNull();
    } finally {
        DB::connection('mysql10')->rollBack();
    }
});

it('muestra la última versión en el listado filtrado de rescisiones', function () {
    $usuario = Usuario::query()->first();
    $propiedad = DB::connection('mysql')
        ->table('empresa_propiedad')
        ->value('propiedad_id');

    if (! $usuario || ! $propiedad) {
        $this->markTestSkipped('La base configurada no tiene usuarios o propiedades de empresa.');
    }

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $periodosOcupados = $conexion->table('historial_estado_rescicion')
            ->where('periodo_cargado', 'like', '2099-%')
            ->pluck('periodo_cargado')
            ->all();

        $periodo = null;

        foreach (range(1, 12) as $mes) {
            $candidato = sprintf('2099-%02d', $mes);

            if (! in_array($candidato, $periodosOcupados, true)) {
                $periodo = $candidato;
                break;
            }
        }

        if ($periodo === null) {
            $this->markTestSkipped('No hay un período ficticio libre en 2099.');
        }

        [$anio, $mes] = array_map('intval', explode('-', $periodo));

        $idOriginal = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedad,
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-12-31',
            'periodo_cargado' => $periodo,
            'observacion' => 'Versión original',
            'quien_modifico' => $usuario->id,
        ]);

        $response = $this->actingAs($usuario, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $idOriginal,
                'fecha_verificacion' => '2099-05-10',
                'verificado' => $usuario->id,
                'fecha_cierre' => '2099-05-15',
                'observacion' => 'Versión final',
            ])
            ->assertOk();

        $idNueva = (int) $response->json('data.id');

        $filas = (new RescicionService())->getRescisionesFiltrado(
            Request::create('/getRescisionesFiltrado', 'GET', ['anio' => $anio, 'mes' => $mes])
        );

        $ids = collect($filas)->pluck('id')->map(fn($id) => (int) $id)->all();

        expect($ids)->toContain($idNueva)
            ->and($ids)->not->toContain((int) $idOriginal);

        $filaPropiedad = collect($filas)->firstWhere('propiedadId', (int) $propiedad);

        expect($filaPropiedad)->not->toBeNull()
            ->and((int) $filaPropiedad['id'])->toBe($idNueva)
            ->and($filaPropiedad['observacion'])->toBe('Versión final')
            ->and($filaPropiedad['fechaVerificacion'])->toBe('2099-05-10');
    } finally {
        $conexion->rollBack();
    }
});

it('devuelve ambas versiones en getObservacionesRescicion tras actualizar', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $propiedadId = 999997;
        $periodo = '2099-04';

        $idOriginal = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-04-30',
            'observacion' => 'Original en historial',
            'quien_modifico' => $usuario->id,
            'fecha_carga' => '2099-04-01 10:00:00',
        ]);

        $response = $this->actingAs($usuario, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $idOriginal,
                'fecha_verificacion' => null,
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => 'Nueva en historial',
            ])
            ->assertOk();

        $idNueva = (int) $response->json('data.id');

        $resultado = (new RescicionService())->getObservacionesRescicion(
            Request::create('/getObservacionesRescicion', 'GET', ['id' => $idOriginal])
        );

        $rescisiones = $resultado['data']['rescisiones'];

        expect($rescisiones)->toHaveCount(2)
            ->and((int) $rescisiones[0]['id'])->toBe($idNueva)
            ->and($rescisiones[0]['observacion'])->toBe('Nueva en historial')
            ->and($rescisiones[0]['cargadoPor'])->toBe($usuario->username)
            ->and((int) $rescisiones[1]['id'])->toBe((int) $idOriginal)
            ->and($rescisiones[1]['observacion'])->toBe('Original en historial')
            ->and($rescisiones[1]['cargadoPor'])->toBe($usuario->username);
    } finally {
        $conexion->rollBack();
    }
});

it('copia id_proceso_propiedad en la nueva versión y obtenerObservacionesPorProceso devuelve ambas', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $idProceso = 999999983;

        $idOriginal = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => 999996,
            'id_proceso_propiedad' => $idProceso,
            'periodo_cargado' => '2099-03',
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-03-31',
            'observacion' => 'Original del proceso',
            'quien_modifico' => $usuario->id,
            'fecha_carga' => '2099-03-01 10:00:00',
        ]);

        $response = $this->actingAs($usuario, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $idOriginal,
                'fecha_verificacion' => null,
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => 'Nueva del proceso',
            ])
            ->assertOk();

        $idNueva = (int) $response->json('data.id');

        $nueva = $conexion->table('historial_estado_rescicion')->where('id', $idNueva)->first();

        expect((int) $nueva->id_proceso_propiedad)->toBe($idProceso);

        $resultado = (new RescicionService())->obtenerObservacionesPorProceso($idProceso);
        $rescisiones = $resultado['rescisiones'];

        expect($rescisiones)->toHaveCount(2)
            ->and((int) $rescisiones[0]['id'])->toBe($idNueva)
            ->and($rescisiones[0]['observacion'])->toBe('Nueva del proceso')
            ->and((int) $rescisiones[1]['id'])->toBe((int) $idOriginal)
            ->and($rescisiones[1]['observacion'])->toBe('Original del proceso');
    } finally {
        $conexion->rollBack();
    }
});

it('registra quien_modifico con el usuario autenticado al actualizar', function () {
    $usuarios = Usuario::query()->limit(2)->get();

    if ($usuarios->count() < 2) {
        $this->markTestSkipped('La base configurada no tiene al menos dos usuarios.');
    }

    $usuarioOriginal = $usuarios[0];
    $usuarioAutenticado = $usuarios[1];

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $idOriginal = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => 999995,
            'periodo_cargado' => '2099-02',
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-02-28',
            'quien_modifico' => $usuarioOriginal->id,
        ]);

        $response = $this->actingAs($usuarioAutenticado, 'api')
            ->putJson('/api/v1/updateRescicion', [
                'id' => $idOriginal,
                'fecha_verificacion' => null,
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => 'Con usuario autenticado',
            ])
            ->assertOk();

        $idConAutenticado = (int) $response->json('data.id');

        $nuevaAutenticada = $conexion->table('historial_estado_rescicion')->where('id', $idConAutenticado)->first();
        $original = $conexion->table('historial_estado_rescicion')->where('id', $idOriginal)->first();

        expect((int) $nuevaAutenticada->quien_modifico)->toBe((int) $usuarioAutenticado->id)
            ->and((int) $original->quien_modifico)->toBe((int) $usuarioOriginal->id);
    } finally {
        $conexion->rollBack();
    }
});

it('conserva quien_modifico de la fila original cuando no hay usuario autenticado', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $idOriginal = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => 999994,
            'periodo_cargado' => '2099-01',
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-01-31',
            'quien_modifico' => $usuario->id,
        ]);

        $resultado = (new RescicionService())->updateRescicion(
            Request::create('/updateRescicion', 'PUT', [
                'id' => $idOriginal,
                'fecha_verificacion' => null,
                'verificado' => null,
                'fecha_cierre' => null,
                'observacion' => 'Sin usuario autenticado',
            ])
        );

        $idNueva = (int) $resultado['data']->id;
        $nueva = $conexion->table('historial_estado_rescicion')->where('id', $idNueva)->first();

        expect((int) $nueva->quien_modifico)->toBe((int) $usuario->id);
    } finally {
        $conexion->rollBack();
    }
});

it('valida que el usuario verificador exista al actualizar una rescisión', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->putJson('/api/v1/updateRescicion', [
            'id' => 1,
            'verificado' => 999999999,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['verificado']);
});

it('consulta los contratos de rescisión sin escribir en la base', function () {
    $service = new RescicionService();
    $method = new ReflectionMethod($service, 'consultaContratosDelMes');
    $method->setAccessible(true);

    $conexion = DB::connection('mysql2');
    $conexion->flushQueryLog();
    $conexion->enableQueryLog();

    try {
        $resultados = $method->invoke($service, '1900-01', 1);
    } finally {
        $conexion->disableQueryLog();
    }

    expect($resultados)->toBeArray();

    $consultas = collect($conexion->getQueryLog());

    expect($consultas)->toHaveCount(1);

    $consulta = $consultas->first();

    expect(strtolower(ltrim($consulta['query'])))->toStartWith('select')
        ->and($consulta['bindings'])->toBe(['1900-01', '1900-01', 1]);

    $modelo = new ReflectionMethod($service, 'modeloHistorial');
    $modelo->setAccessible(true);

    expect($modelo->invoke($service))->toBe(\App\Models\proceso\Historial_estado_rescicion::class);
});

it('deriva motivo y vencimiento de la rescisión anticipada o del vencimiento del contrato', function (string $rescicion, string $finaliza, string $motivoEsperado, string $fechaEsperada) {
    $service = new RescicionService();
    $method = new ReflectionMethod($service, 'atributosCreacion');
    $method->setAccessible(true);

    $resultado = (object) [
        'rescicion' => $rescicion,
        'finaliza' => $finaliza,
    ];

    $atributos = $method->invoke($service, $resultado, 2, '202612', null, 345);

    expect($atributos)->toMatchArray([
        'empresa_id' => 2,
        'propiedad_id' => 345,
        'periodo_cargado' => '202612',
        'motivo' => $motivoEsperado,
        'vencimiento_contrato' => $fechaEsperada,
        'quien_modifico' => null,
    ]);
})->with([
    'rescisión anticipada válida' => ['2026-06-10', '2026-12-31', 'RESCICION', '2026-06-10'],
    'sin rescisión (fecha cero)' => ['0000-00-00', '2026-12-31', 'VTO. CONTRATO', '2026-12-31'],
    'rescisión igual al vencimiento' => ['2026-12-31', '2026-12-31', 'VTO. CONTRATO', '2026-12-31'],
    'rescisión posterior al vencimiento' => ['2027-01-15', '2026-12-31', 'VTO. CONTRATO', '2026-12-31'],
]);

it('conserva el usuario creador en los atributos cuando hay usuario autenticado', function () {
    $service = new RescicionService();
    $method = new ReflectionMethod($service, 'atributosCreacion');
    $method->setAccessible(true);

    $usuario = new Usuario();
    $usuario->id = 88;

    $resultado = (object) [
        'rescicion' => '2026-06-10',
        'finaliza' => '2026-12-31',
    ];

    $atributos = $method->invoke($service, $resultado, 1, '202606', $usuario, 10);

    expect($atributos['quien_modifico'])->toBe(88)
        ->and($atributos['motivo'])->toBe('RESCICION')
        ->and($atributos['vencimiento_contrato'])->toBe('2026-06-10');
});

it('consulta los contratos del período solo con SELECT sobre mysql2', function () {
    $service = new RescicionService();
    $method = new ReflectionMethod($service, 'consultaContratosDelMes');
    $method->setAccessible(true);

    $conexion = DB::connection('mysql2');
    $conexion->flushQueryLog();
    $conexion->enableQueryLog();

    try {
        $resultados = $method->invoke($service, '2026-12', 1);
    } finally {
        $conexion->disableQueryLog();
    }

    expect($resultados)->toBeArray();

    $consultas = collect($conexion->getQueryLog());

    expect($consultas)->toHaveCount(1);

    foreach ($consultas as $consulta) {
        expect(strtolower(ltrim($consulta['query'])))->toStartWith('select')
            ->and($consulta['bindings'])->toBe(['2026-12', '2026-12', 1]);
    }
});

it('no restringe el listado de rescisiones por motivo', function () {
    $conexion = DB::connection('mysql10');

    // Se busca un período real con al menos dos motivos distintos para comprobar
    // que el listado los devuelve todos y no solo las rescisiciones.
    $periodo = $conexion->table('historial_estado_rescicion')
        ->select('periodo_cargado')
        ->groupBy('periodo_cargado')
        ->havingRaw('COUNT(DISTINCT motivo) >= 2')
        ->orderByDesc('periodo_cargado')
        ->value('periodo_cargado');

    if (! $periodo || ! preg_match('/^(\d{4})-(\d{2})$/', (string) $periodo, $partes)) {
        $this->markTestSkipped('La base configurada no tiene un período con más de un motivo.');
    }

    $propiedadesEmpresa = DB::connection('mysql')
        ->table('empresa_propiedad')
        ->pluck('propiedad_id')
        ->map(fn($id) => (int) $id)
        ->unique();

    $esperadas = $conexion->table('historial_estado_rescicion')
        ->where('periodo_cargado', $periodo)
        ->orderByDesc('id')
        ->get()
        ->groupBy('propiedad_id')
        ->map(fn($grupo) => $grupo->first())
        ->filter(fn($fila) => $propiedadesEmpresa->contains((int) $fila->propiedad_id))
        ->values();

    expect($esperadas)->not->toBeEmpty()
        ->and($esperadas->pluck('motivo')->unique()->count())->toBeGreaterThanOrEqual(2);

    $service = new RescicionService();
    $conexion->flushQueryLog();
    $conexion->enableQueryLog();

    try {
        $filas = $service->getRescisionesFiltrado(
            Request::create('/getRescisionesFiltrado', 'GET', [
                'anio' => (int) $partes[1],
                'mes' => (int) $partes[2],
            ])
        );
    } finally {
        $conexion->disableQueryLog();
    }

    expect(collect($filas)->pluck('id')->sort()->values()->all())
        ->toBe($esperadas->pluck('id')->sort()->values()->all());

    $motivosEsperados = $esperadas->pluck('motivo')->unique()->sort()->values()->all();
    $motivosDevueltos = collect($filas)->pluck('situacion')->unique()->sort()->values()->all();

    expect($motivosDevueltos)->toBe($motivosEsperados);

    $consultasHistorial = collect($conexion->getQueryLog())
        ->pluck('query')
        ->filter(fn($sql) => str_contains($sql, 'historial_estado_rescicion'));

    expect($consultasHistorial)->not->toBeEmpty();

    foreach ($consultasHistorial as $sql) {
        expect($sql)->not->toContain('"motivo"')
            ->and($sql)->not->toContain('`motivo`')
            ->and($sql)->not->toContain('motivo =')
            ->and($sql)->not->toContain('motivo IN');
    }
});

it('devuelve la clave situacion con el motivo guardado en el historial', function () {
    $conexion = DB::connection('mysql10');

    $periodo = $conexion->table('historial_estado_rescicion')
        ->orderByDesc('id')
        ->value('periodo_cargado');

    if (! $periodo || ! preg_match('/^(\d{4})-(\d{2})$/', (string) $periodo, $partes)) {
        $this->markTestSkipped('La base configurada no tiene historial de rescisiones con período válido.');
    }

    $service = new RescicionService();
    $conexion->flushQueryLog();
    $conexion->enableQueryLog();

    try {
        $filas = $service->getRescisionesFiltrado(
            Request::create('/getRescisionesFiltrado', 'GET', [
                'anio' => (int) $partes[1],
                'mes' => (int) $partes[2],
            ])
        );
    } finally {
        $conexion->disableQueryLog();
    }

    expect($filas)->not->toBeEmpty();

    $motivos = $conexion->table('historial_estado_rescicion')
        ->whereIn('id', collect($filas)->pluck('id')->all())
        ->pluck('motivo', 'id');

    foreach ($filas as $fila) {
        expect($fila)->toHaveKey('situacion');
        expect($fila['situacion'])->toBe($motivos[$fila['id']] ?? null);
    }

    expect(collect($filas)->pluck('situacion')->unique()->sort()->values()->all())
        ->toBe($motivos->unique()->sort()->values()->all());

    $consultasHistorial = collect($conexion->getQueryLog())
        ->pluck('query')
        ->filter(fn($sql) => str_contains($sql, 'historial_estado_rescicion'));

    foreach ($consultasHistorial as $sql) {
        expect($sql)->not->toContain('"motivo"')
            ->and($sql)->not->toContain('`motivo`')
            ->and($sql)->not->toContain('motivo =')
            ->and($sql)->not->toContain('motivo IN');
    }
});

it('valida el id en las observaciones de rescisión', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getObservacionesRescicion')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['id']);
});

it('responde 404 si la fila de rescisión de observaciones no existe', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getObservacionesRescicion?id=999999999')
        ->assertStatus(404)
        ->assertJson([
            'success' => false,
            'message' => 'La rescisión seleccionada no existe.',
        ]);
});

it('rechaza un origen inválido al obtener observaciones', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getObservacionesRescicion?id=1&origen=otro')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['origen']);
});

it('responde 404 si el repactado de observaciones no existe', function () {
    $usuario = Usuario::query()->first();

    if (! $usuario) {
        $this->markTestSkipped('La base configurada no tiene usuarios.');
    }

    $this->actingAs($usuario, 'api')
        ->getJson('/api/v1/getObservacionesRescicion?id=999999999&origen=repactado')
        ->assertStatus(404)
        ->assertJson([
            'success' => false,
            'message' => 'El repactado seleccionado no existe.',
        ]);
});

it('obtiene observaciones usando una fila base de repactado', function () {
    $usuario = Usuario::query()->first();
    $estado = Estado_repactado::query()->first();

    if (! $usuario || ! $estado) {
        $this->markTestSkipped('La base configurada no tiene usuarios o estados de repactado.');
    }

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $propiedadId = 999999995;
        $periodo = '2099-08';

        $idRepactado = $conexion->table('historial_estado_repactado')->insertGetId([
            'estado' => $estado->id,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'observaciones_estado' => 'Origen repactado',
            'quien_guardo' => $usuario->id,
            'fecha_carga' => '2026-12-16 11:00:00',
            'monto_alquiler_viejo' => 1000,
            'monto_documento' => 0,
            'reconocimiento' => 0,
            'inicio_contrato' => '2099-01-01',
            'vencimiento_contrato' => '2099-08-31',
        ]);

        $response = $this->actingAs($usuario, 'api')
            ->getJson('/api/v1/getObservacionesRescicion?id=' . $idRepactado . '&origen=repactado');

        $response->assertOk()->assertJson([
            'success' => true,
            'data' => [
                'repactados' => [
                    ['id' => $idRepactado, 'observacion' => 'Origen repactado'],
                ],
            ],
        ]);
    } finally {
        $conexion->rollBack();
    }
});

it('devuelve observaciones de rescisión y repactado del mismo período con username resuelto', function () {
    $usuario = Usuario::query()->first();
    $estado = Estado_repactado::query()->first();

    if (! $usuario || ! $estado) {
        $this->markTestSkipped('La base configurada no tiene usuarios o estados de repactado.');
    }

    $conexion = DB::connection('mysql10');
    $conexion->beginTransaction();

    try {
        $propiedadId = 999999991;
        $periodo = '2099-12';

        $idBase = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-12-31',
            'observacion' => 'Observación de rescisión',
            'quien_modifico' => $usuario->id,
            'fecha_carga' => '2026-12-16 10:00:00',
        ]);

        $idOtra = $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'motivo' => 'VTO. CONTRATO',
            'vencimiento_contrato' => '2099-12-31',
            'observacion' => null,
            'quien_modifico' => $usuario->id,
            'fecha_carga' => null,
        ]);

        // Fila de otro período: no debe aparecer en la respuesta.
        $conexion->table('historial_estado_rescicion')->insertGetId([
            'empresa_id' => 1,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => '2099-11',
            'motivo' => 'RESCICION',
            'vencimiento_contrato' => '2099-11-30',
            'observacion' => 'Otro período',
            'quien_modifico' => $usuario->id,
            'fecha_carga' => '2026-12-15 10:00:00',
        ]);

        $idRepactado = $conexion->table('historial_estado_repactado')->insertGetId([
            'estado' => $estado->id,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'observaciones_estado' => 'Observación de repactado',
            'quien_guardo' => $usuario->id,
            'fecha_carga' => '2026-12-16 11:00:00',
            'monto_alquiler_viejo' => 1000,
            'monto_documento' => 0,
            'reconocimiento' => 0,
            'inicio_contrato' => '2099-01-01',
            'vencimiento_contrato' => '2099-12-31',
        ]);

        $response = $this->actingAs($usuario, 'api')
            ->getJson('/api/v1/getObservacionesRescicion?id=' . $idBase);

        $response->assertOk()->assertJson(['success' => true]);
        $data = $response->json('data');

        expect($data['rescisiones'])->toHaveCount(2);
        expect($data['rescisiones'][0]['id'])->toBe($idOtra);
        expect($data['rescisiones'][0]['observacion'])->toBeNull();
        expect($data['rescisiones'][0]['cargadoPor'])->toBe($usuario->username);
        expect($data['rescisiones'][1]['id'])->toBe($idBase);
        expect($data['rescisiones'][1]['estado'])->toBe('RESCICION');
        expect($data['rescisiones'][1]['observacion'])->toBe('Observación de rescisión');
        expect($data['rescisiones'][1]['cargadoPor'])->toBe($usuario->username);
        expect($data['rescisiones'][1]['fechaCarga'])->toContain('2026-12-16');

        $repactado = collect($data['repactados'])->firstWhere('id', $idRepactado);
        expect($repactado)->not->toBeNull();
        expect($repactado['estado'])->toBe($estado->estado);
        expect($repactado['observacion'])->toBe('Observación de repactado');
        expect($repactado['cargadoPor'])->toBe($usuario->username);
        expect($repactado['fechaCarga'])->toContain('2026-12-16');
    } finally {
        $conexion->rollBack();
    }
});
