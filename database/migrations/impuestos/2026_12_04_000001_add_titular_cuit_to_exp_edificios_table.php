<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega los datos del titular de la cuenta bancaria utilizados por el método de pago DEPOSITO.
 */
return new class extends Migration
{
    protected $connection = 'mysql9';

    public function up(): void
    {
        Schema::connection($this->connection)->table('exp_edificios', function (Blueprint $table) {
            $table->string('titular')->nullable()->after('numero_cbu');
            $table->string('cuit')->nullable()->after('titular');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('exp_edificios', function (Blueprint $table) {
            $table->dropColumn(['titular', 'cuit']);
        });
    }
};
