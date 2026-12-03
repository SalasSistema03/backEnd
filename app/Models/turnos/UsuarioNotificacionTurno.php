<?php

namespace App\Models\turnos;

use Illuminate\Database\Eloquent\Model;

class UsuarioNotificacionTurno extends Model
{
    protected $connection = 'mysql7';

    protected $table = 'usuario_notificacion_turno';

    protected $fillable = [
        'usuario_id',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];
}
