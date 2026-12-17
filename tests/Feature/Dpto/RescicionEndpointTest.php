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

it('permite actualizar una fila con motivo VTO. CONTRATO', function () {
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
            'quien_modifico' => $usuario->id,
        ]);

        $this->actingAs($usuario, 'api')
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
            ]);

        $actualizado = DB::connection('mysql10')
            ->table('historial_estado_rescicion')
            ->where('id', $id)
            ->first();

        expect($actualizado->fecha_verificacion)->toBe('2026-12-10');
        expect((int) $actualizado->verificado)->toBe((int) $usuario->id);
        expect($actualizado->fecha_cierre)->toBe('2026-12-16');
        expect($actualizado->observacion)->toBe('Actualizado desde test VTO. CONTRATO');
        expect((int) $actualizado->quien_modifico)->toBe((int) $usuario->id);
        expect($actualizado->fecha_carga)->not->toBeNull();
    } finally {
        DB::connection('mysql10')->rollBack();
    }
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
