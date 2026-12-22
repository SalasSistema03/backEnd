<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql10';

    /**
     * Agrega la referencia al historial de rescisión en `proceso_propiedad`.
     */
    public function up(): void
    {
        Schema::connection($this->connection)->table('proceso_propiedad', function (Blueprint $table) {
            $table->unsignedBigInteger('id_historial_estado_rescicion')
                ->nullable()
                ->after('id_historial_estado_repactado')
                ->index('idx_proceso_propiedad_id_historial_estado_rescicion');
        });
    }

    /**
     * Revierte el agregado de `id_historial_estado_rescicion`.
     */
    public function down(): void
    {
        Schema::connection($this->connection)->table('proceso_propiedad', function (Blueprint $table) {
            $table->dropIndex('idx_proceso_propiedad_id_historial_estado_rescicion');
            $table->dropColumn('id_historial_estado_rescicion');
        });
    }
};
