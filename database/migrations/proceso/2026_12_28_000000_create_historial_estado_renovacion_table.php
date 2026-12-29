<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crea la tabla de historial de renovaciones de contratos.
 *
 * Guarda una fila nueva por cada guardado (historial por versiones) y vincula
 * cada versión con la fila de repactado que le dio origen. Los índices usan
 * nombres explícitos para no superar el límite de 64 caracteres de MySQL.
 */
return new class extends Migration
{
    protected $connection = 'mysql10';

    public function up(): void
    {
        Schema::connection($this->connection)->create('historial_estado_renovacion', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('id_historial_estado_repactado');
            $table->unsignedBigInteger('id_proceso_propiedad')->nullable();
            $table->unsignedBigInteger('propiedad_id');
            $table->date('pedido_documentacion')->nullable();
            $table->date('documentacion_completa')->nullable();
            $table->date('fecha_preaprobacion')->nullable();
            $table->date('fecha_confeccion_contrato')->nullable();
            $table->string('estado_carpeta', 50)->nullable();
            $table->text('observaciones')->nullable();
            $table->dateTime('fecha_carga')->nullable();
            $table->integer('quien_guardo')->nullable();

            // La última versión de cada repactado se resuelve por esta clave.
            $table->index('id_historial_estado_repactado', 'idx_her_renov_id_hist_repactado');
            // Aísla las renovaciones por ciclo de proceso.
            $table->index('id_proceso_propiedad', 'idx_her_renov_id_proceso_propiedad');
            // Respaldo del listado sin proceso vinculado por propiedad.
            $table->index('propiedad_id', 'idx_her_renov_propiedad_id');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('historial_estado_renovacion');
    }
};
