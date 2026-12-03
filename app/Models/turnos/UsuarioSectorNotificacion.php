<?php

namespace App\Models\turnos;

use Illuminate\Database\Eloquent\Model;

class UsuarioSectorNotificacion extends Model
{
    protected $connection = 'mysql7';

    protected $table = 'usuario_sector_notificacion';

    protected $fillable = [
        'usuario_id',
        'sector_id',
        'activo',
    ];

    public function sector()
    {
        return $this->belongsTo(Sector::class, 'sector_id');
    }
}
