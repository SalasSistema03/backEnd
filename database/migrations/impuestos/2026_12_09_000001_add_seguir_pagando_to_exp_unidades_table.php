<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conexión de base de datos correspondiente al dominio de impuestos.
     *
     * @var string
     */
    protected $connection = 'mysql9';

    /**
     * Crea la tabla dedicada para registrar continuidad de pago por casa sin que se borre al actualizar exp_unidades_sys.
     */
    public function up(): void
    {
        Schema::connection($this->connection)->create('exp_unidades_seguir_pagando', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_casa')->unique();
            $table->boolean('seguir_pagando')->default(false);
            $table->string('folio_seguir_pagando', 50)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Revierte los cambios eliminando la tabla creada.
     */
    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('exp_unidades_seguir_pagando');
    }
};
