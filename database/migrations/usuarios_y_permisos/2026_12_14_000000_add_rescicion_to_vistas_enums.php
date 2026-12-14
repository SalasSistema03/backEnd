<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agrega los valores de resciciones a los ENUM de la tabla vistas.
 *
 * El registro de la vista se crea fuera de las migraciones (tabla de
 * usuarios y permisos); esta migración solo deja preparado el esquema para
 * que los valores 'rescicion' y 'Resciciones' existan en cualquier entorno.
 */
return new class extends Migration
{
    protected $connection = 'mysql4';

    /**
     * Agrega los valores faltantes a los ENUM indicados.
     *
     * Es idempotente: si el valor ya existe en la columna no ejecuta el ALTER.
     *
     * @return void
     */
    public function up(): void
    {
        $this->agregarValoresEnum('vista_nombre', ['rescicion']);
        $this->agregarValoresEnum('Seccion', ['Resciciones']);
    }

    /**
     * No elimina los valores porque el registro de la vista puede estar en uso.
     *
     * @return void
     */
    public function down(): void
    {
        // Sin reversión: quitar valores de un ENUM podría invalidar filas existentes.
    }

    /**
     * Agrega valores nuevos al final de un ENUM sin perder los existentes.
     *
     * @param string $columna Columna ENUM de la tabla vistas.
     * @param array<int, string> $valores Valores a agregar.
     * @return void
     */
    private function agregarValoresEnum(string $columna, array $valores): void
    {
        $tipo = DB::connection($this->connection)->selectOne(
            "SELECT COLUMN_TYPE AS tipo
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'vistas'
               AND COLUMN_NAME = ?",
            [$columna]
        )?->tipo;

        if (! is_string($tipo) || ! str_starts_with($tipo, 'enum(')) {
            return;
        }

        // COLUMN_TYPE llega como enum('a','b'); se quita el envoltorio y se parsea.
        $existentes = str_getcsv(substr($tipo, 5, -1), ',', "'");
        $faltantes = array_values(array_diff($valores, $existentes));

        if (empty($faltantes)) {
            return;
        }

        $todos = array_merge($existentes, $faltantes);
        $lista = implode(',', array_map(
            static fn (string $valor): string => "'" . str_replace("'", "''", $valor) . "'",
            $todos
        ));

        DB::connection($this->connection)->statement(
            "ALTER TABLE vistas MODIFY {$columna} ENUM({$lista})"
        );
    }
};
