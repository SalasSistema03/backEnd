<?php

use App\Models\proceso\Estado_repactado;
use App\Models\proceso\Historial_estado_renovacion;
use App\Models\proceso\Historial_estado_repactado;
use App\Models\usuarios_y_permisos\Usuario;
use App\Services\proceso\RenovacionService;
use App\Services\proceso\RepactadoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pruebas del listado de renovaciones y de la re-vinculación de sus versiones
 * al actualizar un repactado.
 *
 * Todas las escrituras se ejecutan sobre mysql10 dentro de una transacción que
 * se revierte al finalizar cada prueba. Los datos de propiedades y usuarios se
 * leen de sus conexiones reales sin modificarlos.
 */
beforeEach(function () {
    DB::connection('mysql10')->beginTransaction();
});

afterEach(function () {
    DB::connection('mysql10')->rollBack();
});

if (!function_exists('propiedadesRenovacionPrueba')) {
    /**
     * Devuelve IDs de propiedades con empresa asociada y sin repactado en el período.
     *
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param int $cantidad Cantidad de propiedades distintas requeridas.
     * @return array<int, int> IDs de propiedades disponibles.
     */
    function propiedadesRenovacionPrueba(string $periodo, int $cantidad = 1): array
    {
        $idsEmpresa = DB::connection('mysql')
            ->table('empresa_propiedad')
            ->pluck('propiedad_id')
            ->unique()
            ->values()
            ->all();

        $idsOcupados = DB::connection('mysql10')
            ->table('historial_estado_repactado')
            ->where('periodo_cargado', $periodo)
            ->pluck('propiedad_id')
            ->all();

        $disponibles = array_values(array_diff($idsEmpresa, $idsOcupados));

        expect(count($disponibles))->toBeGreaterThanOrEqual($cantidad);

        return array_map('intval', array_slice($disponibles, 0, $cantidad));
    }
}

if (!function_exists('usuariosRenovacionPrueba')) {
    /**
     * Devuelve usuarios reales distintos para usar como responsables de versiones.
     *
     * @param int $cantidad Cantidad de usuarios requeridos.
     * @return array<int, Usuario>
     */
    function usuariosRenovacionPrueba(int $cantidad = 3): array
    {
        $usuarios = Usuario::query()
            ->orderBy('id')
            ->limit($cantidad)
            ->get()
            ->all();

        expect(count($usuarios))->toBeGreaterThanOrEqual($cantidad);

        return $usuarios;
    }
}

if (!function_exists('crearRepactadoRenovacionPrueba')) {
    /**
     * Inserta un repactado mínimo en el período indicado y devuelve su ID.
     *
     * @param int $propiedadId Propiedad del repactado.
     * @param int $usuarioId Usuario que guardó el repactado.
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param array $extra Columnas adicionales que sobrescriben los valores por defecto.
     * @return int ID del repactado creado.
     */
    function crearRepactadoRenovacionPrueba(
        int $propiedadId,
        int $usuarioId,
        string $periodo,
        array $extra = []
    ): int {
        return DB::connection('mysql10')->table('historial_estado_repactado')->insertGetId(array_merge([
            'estado' => 1,
            'cuenta_corriente' => 'Buena',
            'observaciones_estado' => 'Obs repactado',
            'quien_guardo' => $usuarioId,
            'propiedad_id' => $propiedadId,
            'periodo_cargado' => $periodo,
            'monto_alquiler_viejo' => 1000,
            'monto_documento' => 0,
            'reconocimiento' => 0,
            'inicio_contrato' => '2099-01-01',
            'vencimiento_contrato' => '2099-12-31',
        ], $extra));
    }
}

if (!function_exists('crearVersionRenovacionPrueba')) {
    /**
     * Inserta una versión de renovación vinculada a un repactado y devuelve su ID.
     *
     * @param int $repactadoId Repactado al que pertenece la renovación.
     * @param int $propiedadId Propiedad de la renovación.
     * @param int $usuarioId Usuario que guardó la versión.
     * @param array $extra Columnas adicionales que sobrescriben los valores por defecto.
     * @return int ID de la versión creada.
     */
    function crearVersionRenovacionPrueba(
        int $repactadoId,
        int $propiedadId,
        int $usuarioId,
        array $extra = []
    ): int {
        return DB::connection('mysql10')->table('historial_estado_renovacion')->insertGetId(array_merge([
            'id_historial_estado_repactado' => $repactadoId,
            'propiedad_id' => $propiedadId,
            'fecha_carga' => '2099-12-01 10:00:00',
            'quien_guardo' => $usuarioId,
        ], $extra));
    }
}

if (!function_exists('guardarVersionRenovacionPrueba')) {
    /**
     * Registra una versión de renovación mediante el servicio real.
     *
     * @param int $repactadoId ID del repactado usado como destino.
     * @param array $extra Campos que sobrescriben los valores por defecto.
     * @return Historial_estado_renovacion Versión creada.
     */
    function guardarVersionRenovacionPrueba(int $repactadoId, array $extra = []): Historial_estado_renovacion
    {
        return (new RenovacionService())->updateRenovacion(
            Request::create('/updateRenovacion', 'PUT', array_merge([
                'id' => $repactadoId,
            ], $extra))
        )['data'];
    }
}

if (!function_exists('actualizarRepactadoRenovacionPrueba')) {
    /**
     * Actualiza un repactado mediante el servicio real.
     *
     * @param int $repactadoId ID del repactado a actualizar.
     * @param array $extra Campos que sobrescriben los valores por defecto.
     * @return array Resultado del servicio.
     */
    function actualizarRepactadoRenovacionPrueba(int $repactadoId, array $extra = []): array
    {
        return (new RepactadoService())->updateRepactado(
            Request::create('/updateRepactado', 'PUT', array_merge([
                'id' => $repactadoId,
                'estado' => 1,
                'cuenta_corriente' => 'Buena',
                'monto_documento' => 0,
                'reconocimiento' => 0,
            ], $extra))
        );
    }
}

if (!function_exists('listarRenovacionesRenovacionPrueba')) {
    /**
     * Ejecuta el listado filtrado de renovaciones para el período indicado.
     *
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @return array Listado de filas en formato camelCase.
     */
    function listarRenovacionesRenovacionPrueba(string $periodo): array
    {
        [$anio, $mes] = array_map('intval', explode('-', $periodo));

        return (new RenovacionService())->getRenovacionesFiltrado(
            Request::create('/getRenovacionesFiltrado', 'GET', [
                'anio' => $anio,
                'mes' => $mes,
            ])
        );
    }
}

it('usa como gestor el quien_guardo de la versión de renovación de mayor ID', function () {
    $periodo = '2099-12';
    $propiedadId = propiedadesRenovacionPrueba($periodo, 1)[0];
    [$usuarioRepactado, $usuarioPrimera, $usuarioUltima] = usuariosRenovacionPrueba(3);

    $repactadoId = crearRepactadoRenovacionPrueba(
        $propiedadId,
        $usuarioRepactado->id,
        $periodo
    );

    $primeraVersionId = crearVersionRenovacionPrueba($repactadoId, $propiedadId, $usuarioPrimera->id, [
        'estado_carpeta' => 'PENDIENTE DE CONTROL',
        'observaciones' => 'Primera versión',
        'fecha_carga' => '2099-12-05 09:00:00',
    ]);

    $ultimaVersionId = crearVersionRenovacionPrueba($repactadoId, $propiedadId, $usuarioUltima->id, [
        'pedido_documentacion' => '2099-12-06',
        'documentacion_completa' => '2099-12-07',
        'fecha_preaprobacion' => '2099-12-08',
        'fecha_confeccion_contrato' => '2099-12-09',
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Última versión',
        'fecha_carga' => '2099-12-06 15:30:00',
    ]);

    expect($ultimaVersionId)->toBeGreaterThan($primeraVersionId);

    $fila = collect(listarRenovacionesRenovacionPrueba($periodo))
        ->firstWhere('id', $repactadoId);

    expect($fila)->not->toBeNull()
        ->and($fila['gestorRepactado'])->toBe($usuarioUltima->username)
        ->and($fila['cargadoPorRenovacion'])->toBe($usuarioUltima->username)
        ->and($fila['renovacionId'])->toBe($ultimaVersionId)
        ->and($fila['estadoCarpeta'])->toBe('FIRMADO')
        ->and($fila['observaciones'])->toBe('Última versión')
        ->and($fila['pedidoDocumentacion'])->toBe('2099-12-06')
        ->and($fila['documentacionCompleta'])->toBe('2099-12-07')
        ->and($fila['fechaPreAprobacion'])->toBe('2099-12-08')
        ->and($fila['fechaConfeccionContrato'])->toBe('2099-12-09')
        ->and($fila['fechaCargaRenovacion'])->toBe('2099-12-06 15:30:00')
        ->and($fila['observacionesRepactado'])->toBe('Obs repactado');
});

it('cambia el gestor al guardar una nueva versión de renovación con otro usuario', function () {
    $periodo = '2099-12';
    $propiedadId = propiedadesRenovacionPrueba($periodo, 1)[0];
    [$usuarioRepactado, $usuarioPrimera, $usuarioSegunda] = usuariosRenovacionPrueba(3);

    $repactadoId = crearRepactadoRenovacionPrueba(
        $propiedadId,
        $usuarioRepactado->id,
        $periodo
    );

    $this->actingAs($usuarioPrimera, 'api');

    $primera = (new RenovacionService())->updateRenovacion(
        Request::create('/updateRenovacion', 'PUT', [
            'id' => $repactadoId,
            'estado_carpeta' => 'A LA FIRMA',
            'observaciones' => 'Guardada por el primer gestor',
        ])
    )['data'];

    $this->actingAs($usuarioSegunda, 'api');

    $segunda = (new RenovacionService())->updateRenovacion(
        Request::create('/updateRenovacion', 'PUT', [
            'id' => $repactadoId,
            'pedido_documentacion' => '2099-12-10',
            'documentacion_completa' => '2099-12-11',
            'fecha_preaprobacion' => '2099-12-12',
            'fecha_confeccion_contrato' => '2099-12-13',
            'estado_carpeta' => 'FIRMADO',
            'observaciones' => 'Guardada por el segundo gestor',
        ])
    )['data'];

    expect($segunda->id)->toBeGreaterThan($primera->id)
        ->and((int) $primera->quien_guardo)->toBe((int) $usuarioPrimera->id)
        ->and((int) $segunda->quien_guardo)->toBe((int) $usuarioSegunda->id);

    $fila = collect(listarRenovacionesRenovacionPrueba($periodo))
        ->firstWhere('id', $repactadoId);

    expect($fila['gestorRepactado'])->toBe($usuarioSegunda->username)
        ->and($fila['cargadoPorRenovacion'])->toBe($usuarioSegunda->username)
        ->and($fila['renovacionId'])->toBe($segunda->id)
        ->and($fila['estadoCarpeta'])->toBe('FIRMADO')
        ->and($fila['observaciones'])->toBe('Guardada por el segundo gestor')
        ->and($fila['pedidoDocumentacion'])->toBe('2099-12-10')
        ->and($fila['fechaCargaRenovacion'])
        ->toBe(Historial_estado_renovacion::findOrFail($segunda->id)->fecha_carga);
});

it('usa el gestor del repactado y deja vacíos los campos de renovación sin versiones', function () {
    $periodo = '2099-12';
    $propiedadId = propiedadesRenovacionPrueba($periodo, 1)[0];
    [$usuarioRepactado] = usuariosRenovacionPrueba(1);

    $repactadoId = crearRepactadoRenovacionPrueba(
        $propiedadId,
        $usuarioRepactado->id,
        $periodo,
        ['observaciones_estado' => 'Observación propia del repactado']
    );

    $fila = collect(listarRenovacionesRenovacionPrueba($periodo))
        ->firstWhere('id', $repactadoId);

    expect($fila)->not->toBeNull()
        ->and($fila['gestorRepactado'])->toBe($usuarioRepactado->username)
        ->and($fila['observacionesRepactado'])->toBe('Observación propia del repactado')
        ->and($fila['cargadoPorRenovacion'])->toBeNull()
        ->and($fila['renovacionId'])->toBeNull()
        ->and($fila['pedidoDocumentacion'])->toBeNull()
        ->and($fila['documentacionCompleta'])->toBeNull()
        ->and($fila['fechaPreAprobacion'])->toBeNull()
        ->and($fila['fechaConfeccionContrato'])->toBeNull()
        ->and($fila['estadoCarpeta'])->toBeNull()
        ->and($fila['fechaCargaRenovacion'])->toBeNull()
        ->and($fila['observaciones'])->toBeNull();
});

it('re-vincula las versiones de renovación al actualizar el repactado sin afectar a otro repactado', function () {
    $periodo = '2099-12';
    [$propiedadA, $propiedadB] = propiedadesRenovacionPrueba($periodo, 2);
    [$usuarioRepactado, $usuarioPrimera, $usuarioSegunda] = usuariosRenovacionPrueba(3);
    $estadoNuevo = Estado_repactado::query()->orderByDesc('id')->firstOrFail();

    $repactadoAId = crearRepactadoRenovacionPrueba(
        $propiedadA,
        $usuarioRepactado->id,
        $periodo,
        [
            'cuenta_corriente' => 'Buena',
            'observaciones_estado' => 'Repactado A original',
            'monto_alquiler_viejo' => 1000,
            'monto_documento' => 0,
            'reconocimiento' => 0,
        ]
    );

    // Dos versiones de renovación del repactado A guardadas por usuarios distintos.
    $this->actingAs($usuarioPrimera, 'api');
    $versionA1 = (new RenovacionService())->updateRenovacion(
        Request::create('/updateRenovacion', 'PUT', [
            'id' => $repactadoAId,
            'estado_carpeta' => 'PENDIENTE DE CONTROL',
            'observaciones' => 'A versión 1',
        ])
    )['data'];

    $this->actingAs($usuarioSegunda, 'api');
    $versionA2 = (new RenovacionService())->updateRenovacion(
        Request::create('/updateRenovacion', 'PUT', [
            'id' => $repactadoAId,
            'pedido_documentacion' => '2099-12-10',
            'documentacion_completa' => '2099-12-11',
            'fecha_preaprobacion' => '2099-12-12',
            'fecha_confeccion_contrato' => '2099-12-13',
            'estado_carpeta' => 'FIRMADO',
            'observaciones' => 'A versión 2',
        ])
    )['data'];

    // Repactado B con su propia renovación, que no debe moverse.
    $repactadoBId = crearRepactadoRenovacionPrueba(
        $propiedadB,
        $usuarioSegunda->id,
        $periodo
    );
    $versionB1 = crearVersionRenovacionPrueba($repactadoBId, $propiedadB, $usuarioPrimera->id, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'B versión 1',
    ]);

    $resultado = (new RepactadoService())->updateRepactado(
        Request::create('/updateRepactado', 'PUT', [
            'id' => $repactadoAId,
            'estado' => $estadoNuevo->id,
            'cuenta_corriente' => 'Mala',
            'observaciones_estado' => 'Repactado A actualizado',
            'monto_documento' => 0,
            'reconocimiento' => 0,
        ])
    );

    $nuevoRepactadoA = $resultado['data'];

    expect($nuevoRepactadoA->id)->not->toBe($repactadoAId);

    $repactadoOriginal = Historial_estado_repactado::findOrFail($repactadoAId);
    expect($repactadoOriginal->observaciones_estado)->toBe('Repactado A original')
        ->and($repactadoOriginal->cuenta_corriente)->toBe('Buena');

    // Ambas versiones de A quedan vinculadas al nuevo historial; la de B no se mueve.
    expect((int) Historial_estado_renovacion::findOrFail($versionA1->id)->id_historial_estado_repactado)
        ->toBe((int) $nuevoRepactadoA->id)
        ->and((int) Historial_estado_renovacion::findOrFail($versionA2->id)->id_historial_estado_repactado)
        ->toBe((int) $nuevoRepactadoA->id)
        ->and((int) Historial_estado_renovacion::findOrFail($versionB1)->id_historial_estado_repactado)
        ->toBe($repactadoBId);

    // La última versión de A conserva todos sus datos.
    $ultimaVersionA = Historial_estado_renovacion::findOrFail($versionA2->id);
    expect($ultimaVersionA->estado_carpeta)->toBe('FIRMADO')
        ->and($ultimaVersionA->observaciones)->toBe('A versión 2')
        ->and($ultimaVersionA->pedido_documentacion)->toBe('2099-12-10')
        ->and($ultimaVersionA->documentacion_completa)->toBe('2099-12-11')
        ->and($ultimaVersionA->fecha_preaprobacion)->toBe('2099-12-12')
        ->and($ultimaVersionA->fecha_confeccion_contrato)->toBe('2099-12-13')
        ->and((int) $ultimaVersionA->quien_guardo)->toBe((int) $usuarioSegunda->id);

    $filas = collect(listarRenovacionesRenovacionPrueba($periodo));

    expect($filas->pluck('id')->all())->not->toContain($repactadoAId)
        ->and($filas->pluck('id')->all())->toContain((int) $nuevoRepactadoA->id)
        ->and($filas->pluck('id')->all())->toContain($repactadoBId);

    $filaA = $filas->firstWhere('id', (int) $nuevoRepactadoA->id);
    $filaB = $filas->firstWhere('id', $repactadoBId);

    expect($filaA)->not->toBeNull()
        ->and($filaA['renovacionId'])->toBe($versionA2->id)
        ->and($filaA['gestorRepactado'])->toBe($usuarioSegunda->username)
        ->and($filaA['cargadoPorRenovacion'])->toBe($usuarioSegunda->username)
        ->and($filaA['estadoCarpeta'])->toBe('FIRMADO')
        ->and($filaA['observaciones'])->toBe('A versión 2')
        ->and($filaA['pedidoDocumentacion'])->toBe('2099-12-10')
        ->and($filaA['documentacionCompleta'])->toBe('2099-12-11')
        ->and($filaA['fechaPreAprobacion'])->toBe('2099-12-12')
        ->and($filaA['fechaConfeccionContrato'])->toBe('2099-12-13')
        ->and($filaA['observacionesRepactado'])->toBe('Repactado A actualizado');

    expect($filaB)->not->toBeNull()
        ->and($filaB['renovacionId'])->toBe($versionB1)
        ->and($filaB['gestorRepactado'])->toBe($usuarioPrimera->username)
        ->and($filaB['estadoCarpeta'])->toBe('A LA FIRMA')
        ->and($filaB['observaciones'])->toBe('B versión 1');
});

it('guarda la renovación en la versión vigente cuando se envía el id de un repactado reemplazado', function () {
    $periodo = '2099-11';
    $propiedadId = propiedadesRenovacionPrueba($periodo, 1)[0];
    [$usuarioRepactado, $usuarioRenovacion] = usuariosRenovacionPrueba(2);

    $repactadoOriginalId = crearRepactadoRenovacionPrueba(
        $propiedadId,
        $usuarioRepactado->id,
        $periodo
    );

    $vigente = actualizarRepactadoRenovacionPrueba($repactadoOriginalId, [
        'observaciones_estado' => 'Versión vigente del repactado',
    ])['data'];

    $this->actingAs($usuarioRenovacion, 'api');
    $version = guardarVersionRenovacionPrueba($repactadoOriginalId, [
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Guardada con ID reemplazado',
    ]);

    expect($version->id)->toBeGreaterThan(0)
        ->and((int) $version->id_historial_estado_repactado)->toBe((int) $vigente->id);

    $filas = collect(listarRenovacionesRenovacionPrueba($periodo));
    $filaVigente = $filas->firstWhere('id', (int) $vigente->id);

    expect($filas->pluck('id')->all())->not->toContain($repactadoOriginalId)
        ->and($filaVigente)->not->toBeNull()
        ->and($filaVigente['renovacionId'])->toBe($version->id)
        ->and($filaVigente['estadoCarpeta'])->toBe('FIRMADO')
        ->and($filaVigente['observaciones'])->toBe('Guardada con ID reemplazado')
        ->and($filaVigente['gestorRepactado'])->toBe($usuarioRenovacion->username);
});

it('re-vincula al nuevo repactado las versiones colgadas de cualquier versión anterior', function () {
    $periodo = '2099-10';
    [$propiedadA, $propiedadB] = propiedadesRenovacionPrueba($periodo, 2);
    [$usuarioRepactado, $usuarioViejo, $usuarioVigente] = usuariosRenovacionPrueba(3);

    $repactadoA1 = crearRepactadoRenovacionPrueba(
        $propiedadA,
        $usuarioRepactado->id,
        $periodo
    );

    $repactadoA2 = actualizarRepactadoRenovacionPrueba($repactadoA1, [
        'observaciones_estado' => 'Segunda versión del repactado',
    ])['data'];

    // Versión que quedó colgada del ID original, ya reemplazado por A2.
    $versionVieja = crearVersionRenovacionPrueba($repactadoA1, $propiedadA, $usuarioViejo->id, [
        'estado_carpeta' => 'PENDIENTE DE CONTROL',
        'observaciones' => 'Colgada del ID original',
    ]);

    // Versión guardada sobre la versión vigente A2.
    $this->actingAs($usuarioVigente, 'api');
    $versionVigente = guardarVersionRenovacionPrueba((int) $repactadoA2->id, [
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Guardada sobre la versión vigente',
    ]);

    expect($versionVigente->id)->toBeGreaterThan($versionVieja);

    $repactadoB = crearRepactadoRenovacionPrueba(
        $propiedadB,
        $usuarioRepactado->id,
        $periodo
    );
    $versionB = crearVersionRenovacionPrueba($repactadoB, $propiedadB, $usuarioViejo->id, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'Renovación de otra propiedad',
    ]);

    $repactadoA3 = actualizarRepactadoRenovacionPrueba((int) $repactadoA2->id, [
        'observaciones_estado' => 'Tercera versión del repactado',
    ])['data'];

    expect((int) $repactadoA3->id)->toBeGreaterThan((int) $repactadoA2->id)
        ->and((int) Historial_estado_renovacion::findOrFail($versionVieja)->id_historial_estado_repactado)
        ->toBe((int) $repactadoA3->id)
        ->and((int) Historial_estado_renovacion::findOrFail($versionVigente->id)->id_historial_estado_repactado)
        ->toBe((int) $repactadoA3->id)
        ->and((int) Historial_estado_renovacion::findOrFail($versionB)->id_historial_estado_repactado)
        ->toBe($repactadoB);

    $restantesEnAnteriores = DB::connection('mysql10')
        ->table('historial_estado_renovacion')
        ->whereIn('id_historial_estado_repactado', [$repactadoA1, (int) $repactadoA2->id])
        ->count();

    expect($restantesEnAnteriores)->toBe(0);

    $filas = collect(listarRenovacionesRenovacionPrueba($periodo));
    $filaA = $filas->firstWhere('id', (int) $repactadoA3->id);
    $filaB = $filas->firstWhere('id', $repactadoB);

    expect($filaA)->not->toBeNull()
        ->and($filaA['renovacionId'])->toBe($versionVigente->id)
        ->and($filaA['observaciones'])->toBe('Guardada sobre la versión vigente')
        ->and($filaA['gestorRepactado'])->toBe($usuarioVigente->username)
        ->and($filaB)->not->toBeNull()
        ->and($filaB['renovacionId'])->toBe($versionB)
        ->and($filaB['gestorRepactado'])->toBe($usuarioViejo->username);
});

it('al reintentar la actualización con un id reemplazado replica la versión vigente y conserva las renovaciones', function () {
    $periodo = '2099-09';
    $propiedadId = propiedadesRenovacionPrueba($periodo, 1)[0];
    [$usuarioRepactado, $usuarioRenovacion] = usuariosRenovacionPrueba(2);

    $repactadoOriginal = crearRepactadoRenovacionPrueba(
        $propiedadId,
        $usuarioRepactado->id,
        $periodo,
        ['gestor' => 111]
    );

    $this->actingAs($usuarioRenovacion, 'api');
    $version = guardarVersionRenovacionPrueba($repactadoOriginal, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'Renovación vigente',
    ]);

    $primerNuevo = actualizarRepactadoRenovacionPrueba($repactadoOriginal, [
        'observaciones_estado' => 'Primera actualización',
    ])['data'];

    // La versión vigente lleva un valor que el reintento no envía: si se replica
    // la versión vigente, ese valor debe conservarse en la fila nueva.
    DB::connection('mysql10')
        ->table('historial_estado_repactado')
        ->where('id', (int) $primerNuevo->id)
        ->update(['gestor' => 222]);

    expect((int) $primerNuevo->id)->toBeGreaterThan($repactadoOriginal)
        ->and((int) Historial_estado_renovacion::findOrFail($version->id)->id_historial_estado_repactado)
        ->toBe((int) $primerNuevo->id);

    // Reintento del cliente con el ID original ya reemplazado.
    $segundoNuevo = actualizarRepactadoRenovacionPrueba($repactadoOriginal, [
        'observaciones_estado' => 'Reintento sobre ID reemplazado',
    ])['data'];

    expect((int) $segundoNuevo->id)->toBeGreaterThan((int) $primerNuevo->id)
        ->and((int) $segundoNuevo->gestor)->toBe(222)
        ->and((int) Historial_estado_renovacion::findOrFail($version->id)->id_historial_estado_repactado)
        ->toBe((int) $segundoNuevo->id);

    $repactadoVigente = Historial_estado_repactado::findOrFail((int) $primerNuevo->id);
    expect($repactadoVigente->observaciones_estado)->toBe('Primera actualización');

    $filas = collect(listarRenovacionesRenovacionPrueba($periodo));
    $fila = $filas->firstWhere('id', (int) $segundoNuevo->id);

    expect($filas->pluck('id')->all())->not->toContain($repactadoOriginal)
        ->and($filas->pluck('id')->all())->not->toContain((int) $primerNuevo->id)
        ->and($fila)->not->toBeNull()
        ->and($fila['renovacionId'])->toBe($version->id)
        ->and($fila['observaciones'])->toBe('Renovación vigente')
        ->and($fila['estadoCarpeta'])->toBe('A LA FIRMA')
        ->and($fila['gestorRepactado'])->toBe($usuarioRenovacion->username)
        ->and($fila['observacionesRepactado'])->toBe('Reintento sobre ID reemplazado');
});

it('deja el gestor nulo cuando la última renovación existe pero no registra quien_guardo', function () {
    $periodo = '2099-08';
    $propiedadId = propiedadesRenovacionPrueba($periodo, 1)[0];
    [$usuarioRepactado, $usuarioVersion] = usuariosRenovacionPrueba(2);

    $repactadoId = crearRepactadoRenovacionPrueba(
        $propiedadId,
        $usuarioRepactado->id,
        $periodo
    );

    crearVersionRenovacionPrueba($repactadoId, $propiedadId, $usuarioVersion->id, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'Versión con usuario',
    ]);

    $versionSinUsuario = crearVersionRenovacionPrueba($repactadoId, $propiedadId, $usuarioVersion->id, [
        'quien_guardo' => null,
        'estado_carpeta' => 'PENDIENTE DE CONTROL',
        'observaciones' => 'Versión final sin usuario',
    ]);

    $fila = collect(listarRenovacionesRenovacionPrueba($periodo))
        ->firstWhere('id', $repactadoId);

    expect($fila)->not->toBeNull()
        ->and($fila['renovacionId'])->toBe($versionSinUsuario)
        ->and($fila['cargadoPorRenovacion'])->toBeNull()
        ->and($fila['gestorRepactado'])->toBeNull()
        ->and($fila['estadoCarpeta'])->toBe('PENDIENTE DE CONTROL')
        ->and($fila['observaciones'])->toBe('Versión final sin usuario');
});
