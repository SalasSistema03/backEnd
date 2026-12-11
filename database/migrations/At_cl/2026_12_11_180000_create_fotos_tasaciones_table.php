<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotos asociadas a una tasación precargada (`tasaciones`).
 *
 * `url` es la ruta relativa servida por el alias /tasaciones de Apache,
 * que apunta al recurso \\10.10.10.156\compartida\TASACIONES.
 * `quien_cargo` es el id del usuario (sin clave foránea: usuarios vive en otra conexión).
 */
return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection($this->connection)->create('fotos_tasaciones', function (Blueprint $table) {
            $table->id();
            // int firmado: `tasaciones.id` es int(11), no bigint.
            $table->integer('tasacion_id');
            $table->string('url', 500);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('quien_cargo')->nullable();
            $table->timestamps();

            $table->foreign('tasacion_id')->references('id')->on('tasaciones')->cascadeOnDelete();
            $table->index('tasacion_id', 'idx_ft_tasacion');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('fotos_tasaciones');
    }
};
