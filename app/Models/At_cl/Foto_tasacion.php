<?php

namespace App\Models\At_cl;

use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Database\Eloquent\Model;

class Foto_tasacion extends Model
{
    protected $connection = 'mysql';

    protected $table = 'fotos_tasaciones';

    protected $fillable = [
        'tasacion_id',
        'url',
        'notes',
        'quien_cargo',
    ];

    public function tasacion()
    {
        return $this->belongsTo(Tasaciones::class, 'tasacion_id');
    }

    public function quien_cargo()
    {
        return $this->belongsTo(Usuario::class, 'quien_cargo', 'id');
    }
}
