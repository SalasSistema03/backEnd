<?php

use App\Models\proceso\Historial_estado_renovacion;
use App\Models\proceso\Historial_estado_repactado;
use App\Models\usuarios_y_permisos\Usuario;
use App\Services\proceso\RenovacionService;
use App\Services\proceso\RepactadoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pruebas adversariales del gestor de renovaciones y de la re-vinculación de
 * versiones al actualizar un repactado.
 *
 * Todas las escrituras se hacen en mysql10 dentro de una transacción que se
 * revierte al finalizar cada prueba. Las lecturas auxiliares sobre `mysql` y la
 * consulta a usuarios son de solo lectura; nunca se escribe en `mysql2`.
 */
beforeEach(function () {
    DB::connection('mysql10')->beginTransaction();
});

afterEach(function () {
    DB::connection('mysql10')->rollBack();
});

if (!function_exists('advRenovacionPropiedades')) {
    /**
     * Devuelve propiedades con empresa asociada y sin repactado en el período.
     *
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param int $cantidad Cantidad de propiedades distintas.
     * @return array<int, int> IDs de propiedades disponibles.
     */
    function advRenovacionPropiedades(string $periodo, int $cantidad = 1): array
    {
        $idsEmpresa = DB::connection('mysql')
            ->table('empresa_propiedad')
            ->pluck('propiedad_id')
            ->unique()
            ->values()
            ->all();

        $ocupados = DB::connection('mysql10')
            ->table('historial_estado_repactado')
            ->where('periodo_cargado', $periodo)
            ->pluck('propiedad_id')
            ->all();

        $disponibles = array_values(array_diff($idsEmpresa, $ocupados));

        expect(count($disponibles))->toBeGreaterThanOrEqual($cantidad);

        return array_map('intval', array_slice($disponibles, 0, $cantidad));
    }
}

if (!function_exists('advRenovacionUsuarios')) {
    /**
     * Devuelve usuarios reales distintos para registrar versiones.
     *
     * @param int $cantidad Cantidad de usuarios requeridos.
     * @return array<int, Usuario>
     */
    function advRenovacionUsuarios(int $cantidad = 3): array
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

if (!function_exists('advRenovacionCrearRepactado')) {
    /**
     * Inserta un repactado mínimo y devuelve su ID.
     *
     * @param int $propiedadId Propiedad del repactado.
     * @param int|null $usuarioId Usuario que guardó el repactado.
     * @param string $periodo Período cargado (`YYYY-MM`).
     * @param array $extra Columnas adicionales.
     * @return int ID del repactado creado.
     */
    function advRenovacionCrearRepactado(
        int $propiedadId,
        ?int $usuarioId,
        string $periodo,
        array $extra = []
    ): int {
        return (int) DB::connection('mysql10')->table('historial_estado_repactado')->insertGetId(array_merge([
            'estado' => 1,
            'cuenta_corriente' => 'Buena',
            'observaciones_estado' => 'Obs repactado adversarial',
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

if (!function_exists('advRenovacionCrearVersion')) {
    /**
     * Inserta una versión de renovación y devuelve su ID.
     *
     * @param int $repactadoId Repactado al que pertenece la versión.
     * @param int $propiedadId Propiedad de la versión.
     * @param int|null $usuarioId Usuario que guardó la versión.
     * @param array $extra Columnas adicionales.
     * @return int ID de la versión creada.
     */
    function advRenovacionCrearVersion(
        int $repactadoId,
        int $propiedadId,
        ?int $usuarioId,
        array $extra = []
    ): int {
        return (int) DB::connection('mysql10')->table('historial_estado_renovacion')->insertGetId(array_merge([
            'id_historial_estado_repactado' => $repactadoId,
            'propiedad_id' => $propiedadId,
            'fecha_carga' => '2099-12-01 10:00:00',
            'quien_guardo' => $usuarioId,
        ], $extra));
    }
}

if (!function_exists('advRenovacionActualizarRepactado')) {
    /**
     * Actualiza un repactado mediante el servicio real.
     *
     * @param int $repactadoId ID del repactado.
     * @param array $extra Datos que sobrescriben los valores por defecto.
     * @return array Resultado del servicio.
     */
    function advRenovacionActualizarRepactado(int $repactadoId, array $extra = []): array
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

if (!function_exists('advRenovacionGuardarVersion')) {
    /**
     * Registra una versión de renovación mediante el servicio real.
     *
     * @param int $repactadoId Repactado destino.
     * @param array $extra Campos de la versión.
     * @return Historial_estado_renovacion Versión creada.
     */
    function advRenovacionGuardarVersion(int $repactadoId, array $extra = []): Historial_estado_renovacion
    {
        return (new RenovacionService())->updateRenovacion(
            Request::create('/updateRenovacion', 'PUT', array_merge([
                'id' => $repactadoId,
            ], $extra))
        )['data'];
    }
}

if (!function_exists('advRenovacionListar')) {
    /**
     * Ejecuta el listado filtrado de renovaciones.
     *
     * @param string $periodo Período (`YYYY-MM`).
     * @param array $filtros Filtros adicionales del listado.
     * @return array Filas del listado.
     */
    function advRenovacionListar(string $periodo, array $filtros = []): array
    {
        [$anio, $mes] = array_map('intval', explode('-', $periodo));

        return (new RenovacionService())->getRenovacionesFiltrado(
            Request::create('/getRenovacionesFiltrado', 'GET', array_merge([
                'anio' => $anio,
                'mes' => $mes,
            ], $filtros))
        );
    }
}

it('ADVERSARIAL no muestra una renovación guardada por API sobre un repactado ya reemplazado', function () {
    $periodo = '2096-03';
    $propiedadId = advRenovacionPropiedades($periodo, 1)[0];
    [$usuarioRepactado, $usuarioA, $usuarioB] = advRenovacionUsuarios(3);

    $repactadoOriginalId = advRenovacionCrearRepactado($propiedadId, $usuarioRepactado->id, $periodo);

    // El repactado se actualiza: su ID vigente pasa a ser el nuevo.
    $nuevoRepactado = advRenovacionActualizarRepactado($repactadoOriginalId, [
        'observaciones_estado' => 'Repactado vigente',
    ])['data'];

    // Un cliente con la lista vieja guarda la renovación contra el ID reemplazado.
    $this->actingAs($usuarioB, 'api');
    $versionSobreViejo = advRenovacionGuardarVersion($repactadoOriginalId, [
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Guardada con ID reemplazado',
    ]);

    expect($versionSobreViejo->id)->toBeGreaterThan(0);

    // La versión recién guardada queda colgada del ID viejo y el listado la ignora.
    $filaVigente = collect(advRenovacionListar($periodo))
        ->firstWhere('id', (int) $nuevoRepactado->id);

    expect($filaVigente)->not->toBeNull()
        ->and($filaVigente['renovacionId'])->toBe($versionSobreViejo->id)
        ->and($filaVigente['observaciones'])->toBe('Guardada con ID reemplazado');
});

it('ADVERSARIAL no pierde la versión más nueva cuando hay versiones mezcladas entre dos IDs del mismo repactado', function () {
    $periodo = '2096-04';
    $propiedadId = advRenovacionPropiedades($periodo, 1)[0];
    [$usuarioRepactado, $usuarioA, $usuarioB] = advRenovacionUsuarios(3);

    $repactadoId = advRenovacionCrearRepactado($propiedadId, $usuarioRepactado->id, $periodo);

    // Primera versión sobre el repactado original.
    $this->actingAs($usuarioA, 'api');
    $version1 = advRenovacionGuardarVersion($repactadoId, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'Versión 1',
    ]);

    // El repactado se actualiza: la versión 1 se mueve al nuevo ID.
    $segundoRepactado = advRenovacionActualizarRepactado($repactadoId)['data'];

    // Se guarda otra versión (ID mayor) contra el ID anterior del repactado.
    $this->actingAs($usuarioB, 'api');
    $version2 = advRenovacionGuardarVersion($repactadoId, [
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Versión 2 más nueva',
    ]);

    expect($version2->id)->toBeGreaterThan($version1->id);

    // Al actualizar el repactado vigente solo se mueven las versiones de su ID
    // inmediatamente anterior; la versión 2 (ID mayor) queda en el ID viejo.
    $tercerRepactado = advRenovacionActualizarRepactado((int) $segundoRepactado->id)['data'];

    expect((int) Historial_estado_renovacion::findOrFail($version2->id)->id_historial_estado_repactado)
        ->toBe((int) $tercerRepactado->id);

    $filaVigente = collect(advRenovacionListar($periodo))
        ->firstWhere('id', (int) $tercerRepactado->id);

    expect($filaVigente)->not->toBeNull()
        ->and($filaVigente['renovacionId'])->toBe($version2->id)
        ->and($filaVigente['observaciones'])->toBe('Versión 2 más nueva');
});

it('ADVERSARIAL no atribuye el gestor del repactado a una renovación guardada sin usuario', function () {
    $periodo = '2096-05';
    $propiedadId = advRenovacionPropiedades($periodo, 1)[0];
    [$usuarioRepactado] = advRenovacionUsuarios(1);

    $repactadoId = advRenovacionCrearRepactado($propiedadId, $usuarioRepactado->id, $periodo);

    $versionSinUsuario = advRenovacionCrearVersion($repactadoId, $propiedadId, null, [
        'estado_carpeta' => 'PENDIENTE DE CONTROL',
        'observaciones' => 'Guardada sin usuario autenticado',
    ]);

    $fila = collect(advRenovacionListar($periodo))->firstWhere('id', $repactadoId);

    expect($fila)->not->toBeNull()
        ->and($fila['renovacionId'])->toBe($versionSinUsuario)
        ->and($fila['cargadoPorRenovacion'])->toBeNull()
        ->and($fila['gestorRepactado'])->toBeNull();
});

it('ADVERSARIAL re-vincula todas las versiones a lo largo de una cadena de actualizaciones del repactado', function () {
    $periodo = '2096-06';
    $propiedadId = advRenovacionPropiedades($periodo, 1)[0];
    [$usuarioRepactado, $usuarioA, $usuarioB] = advRenovacionUsuarios(3);

    $repactadoId = advRenovacionCrearRepactado($propiedadId, $usuarioRepactado->id, $periodo);

    $this->actingAs($usuarioA, 'api');
    $version1 = advRenovacionGuardarVersion($repactadoId, [
        'estado_carpeta' => 'PENDIENTE DOCUMENTACION',
        'observaciones' => 'Primera',
    ]);

    $this->actingAs($usuarioB, 'api');
    $version2 = advRenovacionGuardarVersion($repactadoId, [
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Segunda',
    ]);

    $segundo = advRenovacionActualizarRepactado($repactadoId)['data'];
    $tercero = advRenovacionActualizarRepactado((int) $segundo->id)['data'];

    expect((int) Historial_estado_renovacion::findOrFail($version1->id)->id_historial_estado_repactado)
        ->toBe((int) $tercero->id)
        ->and((int) Historial_estado_renovacion::findOrFail($version2->id)->id_historial_estado_repactado)
        ->toBe((int) $tercero->id);

    $fila = collect(advRenovacionListar($periodo))->firstWhere('id', (int) $tercero->id);

    expect($fila)->not->toBeNull()
        ->and($fila['renovacionId'])->toBe($version2->id)
        ->and($fila['gestorRepactado'])->toBe($usuarioB->username)
        ->and($fila['cargadoPorRenovacion'])->toBe($usuarioB->username)
        ->and($fila['estadoCarpeta'])->toBe('FIRMADO');
});

it('ADVERSARIAL aísla la re-vinculación de renovaciones de otra propiedad y de otro período', function () {
    $periodoA = '2096-07';
    $periodoB = '2096-08';
    [$propiedadA, $propiedadB] = advRenovacionPropiedades($periodoA, 2);
    [$usuarioRepactado, $usuarioA] = advRenovacionUsuarios(2);

    $repactadoA = advRenovacionCrearRepactado($propiedadA, $usuarioRepactado->id, $periodoA);
    $versionA = advRenovacionCrearVersion($repactadoA, $propiedadA, $usuarioA->id);

    $repactadoOtraPropiedad = advRenovacionCrearRepactado($propiedadB, $usuarioRepactado->id, $periodoA);
    $versionOtraPropiedad = advRenovacionCrearVersion($repactadoOtraPropiedad, $propiedadB, $usuarioA->id);

    $repactadoOtroPeriodo = advRenovacionCrearRepactado($propiedadA, $usuarioRepactado->id, $periodoB);
    $versionOtroPeriodo = advRenovacionCrearVersion($repactadoOtroPeriodo, $propiedadA, $usuarioA->id);

    $nuevoA = advRenovacionActualizarRepactado($repactadoA)['data'];

    expect((int) Historial_estado_renovacion::findOrFail($versionA)->id_historial_estado_repactado)
        ->toBe((int) $nuevoA->id)
        ->and((int) Historial_estado_renovacion::findOrFail($versionOtraPropiedad)->id_historial_estado_repactado)
        ->toBe($repactadoOtraPropiedad)
        ->and((int) Historial_estado_renovacion::findOrFail($versionOtroPeriodo)->id_historial_estado_repactado)
        ->toBe($repactadoOtroPeriodo)
        ->and((int) Historial_estado_repactado::findOrFail($repactadoOtraPropiedad)->id)
        ->toBe($repactadoOtraPropiedad)
        ->and((int) Historial_estado_repactado::findOrFail($repactadoOtroPeriodo)->id)
        ->toBe($repactadoOtroPeriodo);
});

it('ADVERSARIAL no mueve renovaciones ni crea una versión si falla la actualización del repactado', function () {
    $periodo = '2096-09';
    $propiedadId = advRenovacionPropiedades($periodo, 1)[0];
    [$usuarioRepactado, $usuarioA] = advRenovacionUsuarios(2);

    $repactadoId = advRenovacionCrearRepactado($propiedadId, $usuarioRepactado->id, $periodo);
    $versionId = advRenovacionCrearVersion($repactadoId, $propiedadId, $usuarioA->id);

    expect(fn() => advRenovacionActualizarRepactado($repactadoId, ['estado' => 999999]))
        ->toThrow(\RuntimeException::class);

    $totalRepactados = DB::connection('mysql10')
        ->table('historial_estado_repactado')
        ->where('propiedad_id', $propiedadId)
        ->where('periodo_cargado', $periodo)
        ->count();

    expect($totalRepactados)->toBe(1)
        ->and((int) Historial_estado_renovacion::findOrFail($versionId)->id_historial_estado_repactado)
        ->toBe($repactadoId);
});

it('ADVERSARIAL el filtro por folio asigna la renovación correcta y no la de otro repactado', function () {
    $periodo = '2096-10';
    [$propiedadA, $propiedadB] = advRenovacionPropiedades($periodo, 2);
    [$usuarioRepactado, $usuarioA, $usuarioB] = advRenovacionUsuarios(3);

    $empresaPropiedad = DB::connection('mysql')
        ->table('empresa_propiedad')
        ->where('propiedad_id', $propiedadA)
        ->where('folio', '>', 0)
        ->first(['folio', 'empresa_id']);

    expect($empresaPropiedad)->not->toBeNull();
    $folio = (int) $empresaPropiedad->folio;
    $empresaId = (int) $empresaPropiedad->empresa_id;

    $repactadoA = advRenovacionCrearRepactado($propiedadA, $usuarioRepactado->id, $periodo);
    $versionA = advRenovacionCrearVersion($repactadoA, $propiedadA, $usuarioA->id, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'Propiedad A',
    ]);

    $repactadoB = advRenovacionCrearRepactado($propiedadB, $usuarioRepactado->id, $periodo);
    $versionB = advRenovacionCrearVersion($repactadoB, $propiedadB, $usuarioB->id, [
        'estado_carpeta' => 'FIRMADO',
        'observaciones' => 'Propiedad B',
    ]);

    $filtros = ['folio' => $folio];
    if (in_array($empresaId, [1, 2, 3], true)) {
        $filtros['empresa'] = $empresaId;
    }

    $filas = collect(advRenovacionListar($periodo, $filtros));
    $filaA = $filas->firstWhere('id', $repactadoA);

    expect($filaA)->not->toBeNull()
        ->and($filaA['renovacionId'])->toBe($versionA)
        ->and($filaA['observaciones'])->toBe('Propiedad A')
        ->and($filaA['gestorRepactado'])->toBe($usuarioA->username)
        ->and($filaA['renovacionId'])->not->toBe($versionB);
});

it('ADVERSARIAL no pierde el repactado vigente ni su renovación si se reenvía la actualización con un ID ya reemplazado', function () {
    $periodo = '2096-11';
    $propiedadId = advRenovacionPropiedades($periodo, 1)[0];
    [$usuarioRepactado, $usuarioA] = advRenovacionUsuarios(2);

    $repactadoOriginal = advRenovacionCrearRepactado($propiedadId, $usuarioRepactado->id, $periodo);
    $version = advRenovacionCrearVersion($repactadoOriginal, $propiedadId, $usuarioA->id, [
        'estado_carpeta' => 'A LA FIRMA',
        'observaciones' => 'Versión del repactado vigente',
    ]);

    $primerNuevo = advRenovacionActualizarRepactado($repactadoOriginal)['data'];

    expect((int) Historial_estado_renovacion::findOrFail($version)->id_historial_estado_repactado)
        ->toBe((int) $primerNuevo->id);

    // Un reintento del cliente vuelve a actualizar el ID original ya reemplazado.
    $segundoNuevo = advRenovacionActualizarRepactado($repactadoOriginal)['data'];

    expect((int) $segundoNuevo->id)->toBeGreaterThan((int) $primerNuevo->id);

    $filas = collect(advRenovacionListar($periodo));
    $filaVisible = $filas->firstWhere('id', (int) $segundoNuevo->id);

    expect($filaVisible)->not->toBeNull()
        ->and($filaVisible['renovacionId'])->toBe($version);
});

it('ADVERSARIAL conserva el aislamiento por proceso al re-vincular un repactado con proceso propio', function () {
    $periodo = '2096-12';
    [$propiedadA, $propiedadB] = advRenovacionPropiedades($periodo, 2);
    [$usuarioRepactado, $usuarioA] = advRenovacionUsuarios(2);

    $procesoA = (int) DB::connection('mysql10')->table('proceso_propiedad')->insertGetId([
        'asesor' => $usuarioRepactado->id,
        'id_propiedad' => $propiedadA,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 0,
        'monto_aceptado' => 0,
    ]);
    $procesoAjeno = (int) DB::connection('mysql10')->table('proceso_propiedad')->insertGetId([
        'asesor' => $usuarioRepactado->id,
        'id_propiedad' => $propiedadB,
        'tipo_reserva' => 'EFECTIVO',
        'moneda' => '$',
        'monto_reserva' => 0,
        'monto_aceptado' => 0,
    ]);

    $repactadoA = advRenovacionCrearRepactado($propiedadA, $usuarioRepactado->id, $periodo, [
        'id_proceso_propiedad' => $procesoA,
    ]);
    DB::connection('mysql10')->table('proceso_propiedad')
        ->where('id', $procesoA)
        ->update(['id_historial_estado_repactado' => $repactadoA]);

    $versionA = advRenovacionCrearVersion($repactadoA, $propiedadA, $usuarioA->id, [
        'id_proceso_propiedad' => $procesoA,
    ]);

    $repactadoAjeno = advRenovacionCrearRepactado($propiedadB, $usuarioRepactado->id, $periodo, [
        'id_proceso_propiedad' => $procesoAjeno,
    ]);
    DB::connection('mysql10')->table('proceso_propiedad')
        ->where('id', $procesoAjeno)
        ->update(['id_historial_estado_repactado' => $repactadoAjeno]);
    $versionAjena = advRenovacionCrearVersion($repactadoAjeno, $propiedadB, $usuarioA->id, [
        'id_proceso_propiedad' => $procesoAjeno,
    ]);

    $nuevoA = advRenovacionActualizarRepactado($repactadoA)['data'];

    $versionActual = Historial_estado_renovacion::findOrFail($versionA);
    $versionAjenoActual = Historial_estado_renovacion::findOrFail($versionAjena);

    expect((int) DB::connection('mysql10')->table('proceso_propiedad')->where('id', $procesoA)->value('id_historial_estado_repactado'))
        ->toBe((int) $nuevoA->id)
        ->and((int) DB::connection('mysql10')->table('proceso_propiedad')->where('id', $procesoAjeno)->value('id_historial_estado_repactado'))
        ->toBe($repactadoAjeno)
        ->and((int) $versionActual->id_historial_estado_repactado)
        ->toBe((int) $nuevoA->id)
        ->and((int) $versionActual->id_proceso_propiedad)
        ->toBe($procesoA)
        ->and((int) $versionAjenoActual->id_historial_estado_repactado)
        ->toBe($repactadoAjeno)
        ->and((int) $versionAjenoActual->id_proceso_propiedad)
        ->toBe($procesoAjeno);
});
