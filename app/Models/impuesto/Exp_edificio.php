<?php

namespace App\Models\impuesto;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Edificio o consorcio administrado dentro del módulo de expensas.
 *
 * Persiste los datos de facturación del consorcio. Cuando el método de pago
 * es DEPOSITO se utilizan además el titular, el CUIT y el tipo de cuenta bancaria.
 */
class Exp_edificio extends Model
{
    use HasFactory;

    // Conexión a MySQL 9
    protected $connection = 'mysql9';

    // Nombre de la tabla
    protected $table = 'exp_edificios';

    // Clave primaria
    protected $primaryKey = 'id';

    // Campos asignables
    protected $fillable = [
        'direccion',
        'altura',
        'nombre_consorcio',
        'id_administrador_consorcio',
        // Datos de la cuenta bancaria asociada al consorcio.
        'metodo_pago',
        'id_cbu',
        'numero_cbu',
        // Datos del titular utilizados cuando el método de pago es DEPOSITO.
        'titular',
        'cuit',
        // Clasificación de la cuenta bancaria informada para pagos por DEPOSITO.
        'tipo_cuenta'
    ];

    // Si la tabla no tiene created_at / updated_at
    public $timestamps = false;



    // Un edificio puede tener un solo exp_administrador_consorcio
    public function exp_administrador_consorcio()
    {
        return $this->hasOne(Exp_administrador_consorcio::class);
    }

    // Un edificio puede tener muchas exp_unidades
    /* public function exp_unidades()
    {
        return $this->hasMany(ExpUnidad::class);
    } */

    // Definimos la relación: "Un edificio pertenece a un administrador"
    public function administrador()
    {
        return $this->belongsTo(Exp_administrador_consorcio::class, 'id_administrador_consorcio', 'id');
    }

    public function bancos()
    {
        return $this->hasOne(Bancos::class, 'id', 'id_cbu');
    }
}
