<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crea la tabla de historial de rescisiones.
 *
 * Guarda una fila por propiedad y período cargado con los datos de la
 * rescisión detectada en el sistema de contratos (fecha de rescisión en
 * `vencimiento_contrato`) y los cuatro campos que se completan a mano. La
 * edición actualiza esa misma fila y pisa `quien_modifico`.
 */
return new class extends Migration
{
    protected $connection = 'mysql10';

    public function up(): void
    {
        Schema::connection($this->connection)->create('historial_estado_rescicion', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('empresa_id');
            $table->unsignedBigInteger('propiedad_id');
            $table->string('periodo_cargado', 10);
            $table->string('motivo', 50)->default('RESCICION');
            $table->date('vencimiento_contrato');
            $table->date('fecha_verificacion')->nullable();
            $table->integer('verificado')->nullable();
            $table->date('fecha_cierre')->nullable();
            $table->text('observacion')->nullable();
            $table->integer('quien_modifico');
            // Nombre explícito: el generado por defecto podría superar el límite de 64 caracteres de MySQL.
            $table->index(['propiedad_id', 'periodo_cargado'], 'idx_her_propiedad_periodo');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('historial_estado_rescicion');
    }
};
