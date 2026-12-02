<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection($this->connection)->table('tasaciones', function (Blueprint $table) {
            $table->decimal('m2_lote', 10, 2)->nullable()->after('folio');
            $table->decimal('m2_cub', 10, 2)->nullable()->after('m2_lote');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('tasaciones', function (Blueprint $table) {
            $table->dropColumn(['m2_lote', 'm2_cub']);
        });
    }
};