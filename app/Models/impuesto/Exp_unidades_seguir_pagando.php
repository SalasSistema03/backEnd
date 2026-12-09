<?php

namespace App\Models\impuesto;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelo para persistir la continuidad de pago de unidades inactivas por casa.
 */
class Exp_unidades_seguir_pagando extends Model
{
    use HasFactory;

    protected $connection = 'mysql9';

    protected $table = 'exp_unidades_seguir_pagando';

    protected $fillable = [
        'id_casa',
        'seguir_pagando',
        'folio_seguir_pagando',
    ];

    protected $casts = [
        'seguir_pagando' => 'boolean',
    ];
}
