<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql7';

    /**
     * Configuracion general por usuario: si recibe o no notificaciones de turnos.
     */
    public function up(): void
    {
        if (Schema::connection($this->connection)->hasTable('usuario_notificacion_turno')) {
            return;
        }

        Schema::connection($this->connection)->create('usuario_notificacion_turno', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id')->unique();
            $table->boolean('activo')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('usuario_notificacion_turno');
    }
};
