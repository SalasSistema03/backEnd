<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql10';

    /**
     * Agrega `id_proceso_propiedad` nullable e indexado en `historial_estado_repactado`
     * y `historial_estado_rescicion` para aislar las observaciones por ciclo.
     */
    public function up(): void
    {
        Schema::connection($this->connection)->table('historial_estado_repactado', function (Blueprint $table) {
            $table->unsignedBigInteger('id_proceso_propiedad')
                ->nullable()
                ->after('propiedad_id')
                ->index('idx_her_rep_id_proceso_propiedad');
        });

        Schema::connection($this->connection)->table('historial_estado_rescicion', function (Blueprint $table) {
            $table->unsignedBigInteger('id_proceso_propiedad')
                ->nullable()
                ->after('propiedad_id')
                ->index('idx_her_res_id_proceso_propiedad');
        });
    }

    /**
     * Revierte el agregado de `id_proceso_propiedad` e índices en ambas tablas.
     */
    public function down(): void
    {
        Schema::connection($this->connection)->table('historial_estado_repactado', function (Blueprint $table) {
            $table->dropIndex('idx_her_rep_id_proceso_propiedad');
            $table->dropColumn('id_proceso_propiedad');
        });

        Schema::connection($this->connection)->table('historial_estado_rescicion', function (Blueprint $table) {
            $table->dropIndex('idx_her_res_id_proceso_propiedad');
            $table->dropColumn('id_proceso_propiedad');
        });
    }
};
