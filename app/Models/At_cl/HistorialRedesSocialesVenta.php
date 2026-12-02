<?php

namespace App\Models\At_cl;

use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HistorialRedesSocialesVenta extends Model
{
    use HasFactory;

    protected $connection = 'mysql';
    protected $table = 'historial_redes_sociales_venta';

    // Le indica a Laravel que la tabla no tiene columna created_at, solo updated_at
    const CREATED_AT = null;

    protected $fillable = [
        'id_propiedad',
        'tipo',
        'fecha',
        'id_usuarios',
        'updated_at',
    ];

    public function propiedad()
    {
        return $this->belongsTo(Propiedad::class, 'id_propiedad');
    }

    public function usuario()
    {
        return $this->belongsTo(Usuario::class, 'id_usuarios', 'id');
    }
}