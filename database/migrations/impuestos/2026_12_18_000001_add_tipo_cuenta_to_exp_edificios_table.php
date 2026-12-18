<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql9';

    /**
     * Agrega el tipo de cuenta bancaria, opcional, a los edificios de expensas.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::connection($this->connection)->table('exp_edificios', function (Blueprint $table) {
            $table->string('tipo_cuenta')->nullable()->after('cuit');
        });
    }

    /**
     * Revierte la migración quitando la columna tipo_cuenta.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::connection($this->connection)->table('exp_edificios', function (Blueprint $table) {
            $table->dropColumn('tipo_cuenta');
        });
    }
};
