<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega la fecha de carga del comentario a los historiales de rescisión y
 * repactado.
 *
 * Las filas existentes quedan con `fecha_carga` en null porque no hay un dato
 * real para reconstruir el momento en que se cargó el comentario.
 */
return new class extends Migration
{
    protected $connection = 'mysql10';

    public function up(): void
    {
        Schema::connection($this->connection)->table('historial_estado_rescicion', function (Blueprint $table) {
            $table->dateTime('fecha_carga')->nullable();
        });

        Schema::connection($this->connection)->table('historial_estado_repactado', function (Blueprint $table) {
            $table->dateTime('fecha_carga')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('historial_estado_rescicion', function (Blueprint $table) {
            $table->dropColumn('fecha_carga');
        });

        Schema::connection($this->connection)->table('historial_estado_repactado', function (Blueprint $table) {
            $table->dropColumn('fecha_carga');
        });
    }
};
