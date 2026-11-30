<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mysql4';

    /**
     * Agrega el botón que habilita el filtro de propiedades por propietario.
     *
     * La vista se resuelve por nombre y ruta para no depender de IDs fijos,
     * ya que "propiedadBuscar" también se usa en la vista del mapa.
     */
    public function up(): void
    {
        DB::connection($this->connection)->statement("
            ALTER TABLE botones MODIFY btn_nombre ENUM(
                'propietario',
                'informacion_venta',
                'informacion_alquiler',
                'modificar',
                'editarPadron',
                'Acciones',
                'datosDeCalculo',
                'Guardar',
                'listarPropiedadesAlquiler',
                'listarPropietarioAlquiler',
                'listarPropiedadesVenta',
                'listarPropietarioVenta',
                'listarPropiedadesAsesorVenta',
                'seleccionarAsesor',
                'listarOfrecimientoVenta',
                'listarDevolucionesVenta',
                'listarConversacionesVenta',
                'modificarBajado_tgi',
                'listarAgendaVenta',
                'listarAgendaAlquiler',
                'modificarEstado_tgi',
                'eliminarImpuesto_tgi',
                'actualizaPadron_tgi',
                'modificarBajado_agua',
                'modificarEstado_agua',
                'eliminarImpuesto_agua',
                'actualizaPadron_agua',
                'modificarBajado_gas',
                'modificarEstado_gas',
                'eliminarImpuesto_gas',
                'actualizaPadron_gas',
                'listarCriteriosPorFecha',
                'listadoGeneralAgenda',
                'listarInformeNovedades',
                'actualizaPadron_api',
                'eliminarImpuesto_api',
                'modificarEstado_api',
                'modificarBajado_api',
                'listarAsesoresReserva',
                'listarReservasIdentificadas',
                'controlTirilla',
                'listarTiempoOfrecimiento',
                'GuardarInventario',
                'listarTasaciones',
                'listarCriteriosActivos',
                'filtrarPropiedadPropietario'
            )
        ");

        $vistaId = DB::connection($this->connection)
            ->table('vistas')
            ->where('vista_nombre', 'propiedadBuscar')
            ->where('ruta', 'propiedad-busqueda')
            ->value('id');

        if ($vistaId === null) {
            throw new RuntimeException('No se encontró la vista propiedadBuscar con ruta propiedad-busqueda.');
        }

        $existe = DB::connection($this->connection)
            ->table('botones')
            ->where('btn_nombre', 'filtrarPropiedadPropietario')
            ->exists();

        if (!$existe) {
            DB::connection($this->connection)->table('botones')->insert([
                'btn_nombre' => 'filtrarPropiedadPropietario',
                'nombre_visual' => 'Filtrar Propiedades por Propietarios',
                'vista_id' => $vistaId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Elimina el botón y restaura el enum anterior.
     *
     * Los permisos asociados se eliminan por la FK en cascada de permisos.boton_id.
     */
    public function down(): void
    {
        DB::connection($this->connection)
            ->table('botones')
            ->where('btn_nombre', 'filtrarPropiedadPropietario')
            ->delete();

        DB::connection($this->connection)->statement("
            ALTER TABLE botones MODIFY btn_nombre ENUM(
                'propietario',
                'informacion_venta',
                'informacion_alquiler',
                'modificar',
                'editarPadron',
                'Acciones',
                'datosDeCalculo',
                'Guardar',
                'listarPropiedadesAlquiler',
                'listarPropietarioAlquiler',
                'listarPropiedadesVenta',
                'listarPropietarioVenta',
                'listarPropiedadesAsesorVenta',
                'seleccionarAsesor',
                'listarOfrecimientoVenta',
                'listarDevolucionesVenta',
                'listarConversacionesVenta',
                'modificarBajado_tgi',
                'listarAgendaVenta',
                'listarAgendaAlquiler',
                'modificarEstado_tgi',
                'eliminarImpuesto_tgi',
                'actualizaPadron_tgi',
                'modificarBajado_agua',
                'modificarEstado_agua',
                'eliminarImpuesto_agua',
                'actualizaPadron_agua',
                'modificarBajado_gas',
                'modificarEstado_gas',
                'eliminarImpuesto_gas',
                'actualizaPadron_gas',
                'listarCriteriosPorFecha',
                'listadoGeneralAgenda',
                'listarInformeNovedades',
                'actualizaPadron_api',
                'eliminarImpuesto_api',
                'modificarEstado_api',
                'modificarBajado_api',
                'listarAsesoresReserva',
                'listarReservasIdentificadas',
                'controlTirilla',
                'listarTiempoOfrecimiento',
                'GuardarInventario',
                'listarTasaciones',
                'listarCriteriosActivos'
            )
        ");
    }
};
