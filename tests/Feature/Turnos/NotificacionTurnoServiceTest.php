<?php

namespace Tests\Feature\Turnos;

use App\Models\turnos\Sector;
use App\Models\turnos\Turno;
use App\Models\turnos\UsuarioNotificacionTurno;
use App\Models\turnos\UsuarioSectorNotificacion;
use App\Services\turno\NotificacionTurnoService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class NotificacionTurnoServiceTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * La tabla de notificaciones vive en mysql7 (sistema_turnos).
     *
     * @var array<int, string>
     */
    protected $connectionsToTransact = ['mysql7'];

    public function test_no_devuelve_turnos_si_la_notificacion_general_esta_desactivada(): void
    {
        $usuarioId = random_int(900000, 999999);
        $sectorId = $this->crearSector();

        UsuarioNotificacionTurno::create([
            'usuario_id' => $usuarioId,
            'activo' => false,
        ]);

        UsuarioSectorNotificacion::create([
            'usuario_id' => $usuarioId,
            'sector_id' => $sectorId,
            'activo' => 1,
        ]);

        Turno::create([
            'sector' => $sectorId,
            'numero_identificador' => 1234,
            'tipo_identificador' => 'DNI',
            'fecha_carga' => now(),
            'activo' => 1,
        ]);

        $turnos = (new NotificacionTurnoService())->getTurnosPendientes($usuarioId);

        $this->assertCount(0, $turnos);
    }

    public function test_devuelve_solo_turnos_de_los_sectores_habilitados(): void
    {
        $usuarioId = random_int(900000, 999999);
        $sectorHabilitado = $this->crearSector();
        $sectorNoHabilitado = $this->crearSector();

        UsuarioNotificacionTurno::create([
            'usuario_id' => $usuarioId,
            'activo' => true,
        ]);

        UsuarioSectorNotificacion::create([
            'usuario_id' => $usuarioId,
            'sector_id' => $sectorHabilitado,
            'activo' => 1,
        ]);

        $turnoEsperado = Turno::create([
            'sector' => $sectorHabilitado,
            'numero_identificador' => 5555,
            'tipo_identificador' => 'DNI',
            'fecha_carga' => now(),
            'activo' => 1,
        ]);

        Turno::create([
            'sector' => $sectorNoHabilitado,
            'numero_identificador' => 6666,
            'tipo_identificador' => 'DNI',
            'fecha_carga' => now(),
            'activo' => 1,
        ]);

        $turnos = (new NotificacionTurnoService())->getTurnosPendientes($usuarioId);

        $this->assertCount(1, $turnos);
        $this->assertSame($turnoEsperado->id, $turnos->first()->id);

        $sectorSerializado = $turnos->first()->toArray()['sector'];
        $this->assertSame($sectorHabilitado, $sectorSerializado['id']);
        $this->assertArrayHasKey('nombre', $sectorSerializado);
    }

    public function test_guardar_configuracion_desactiva_los_sectores_que_ya_no_estan_seleccionados(): void
    {
        $usuarioId = random_int(900000, 999999);
        $sectorA = $this->crearSector();
        $sectorB = $this->crearSector();

        $service = new NotificacionTurnoService();

        $service->guardarConfiguracion($usuarioId, true, [$sectorA, $sectorB]);
        $service->guardarConfiguracion($usuarioId, true, [$sectorB]);

        $config = UsuarioNotificacionTurno::where('usuario_id', $usuarioId)->firstOrFail();
        $this->assertTrue($config->activo);

        $this->assertDatabaseHas('usuario_sector_notificacion', [
            'usuario_id' => $usuarioId,
            'sector_id' => $sectorA,
            'activo' => 0,
        ], 'mysql7');

        $this->assertDatabaseHas('usuario_sector_notificacion', [
            'usuario_id' => $usuarioId,
            'sector_id' => $sectorB,
            'activo' => 1,
        ], 'mysql7');
    }

    private function crearSector(): int
    {
        return (int) Sector::create([
            'nombre' => 'TEST_NOTIF_' . uniqid(),
            'activo' => 1,
        ])->id;
    }
}
