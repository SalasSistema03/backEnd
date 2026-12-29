<?php

namespace App\Models\proceso;

use App\Models\At_cl\Propiedad;
use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial de versiones de una renovación de contrato.
 *
 * Cada guardado inserta una fila nueva vinculada al repactado de origen
 * (`id_historial_estado_repactado`). Las versiones anteriores no se modifican:
 * el listado y las observaciones toman la versión de mayor ID. Los campos
 * `pedido_documentacion`, `documentacion_completa`, `fecha_preaprobacion`,
 * `fecha_confeccion_contrato`, `estado_carpeta` y `observaciones` los completa
 * el gestor desde el modal de gestión; `fecha_carga` guarda el momento del
 * guardado y `quien_guardo` el usuario que lo realizó.
 *
 * Utiliza la conexión `mysql10`, correspondiente a la base de datos del
 * proceso inmobiliario.
 */
class Historial_estado_renovacion extends Model
{
    protected $connection = 'mysql10';

    protected $table = 'historial_estado_renovacion';

    protected $primaryKey = 'id';

    public $incrementing = true;

    public $timestamps = false;

    /**
     * Campos habilitados para asignación masiva.
     */
    protected $fillable = [
        'id_historial_estado_repactado',
        'id_proceso_propiedad',
        'propiedad_id',
        'pedido_documentacion',
        'documentacion_completa',
        'fecha_preaprobacion',
        'fecha_confeccion_contrato',
        'estado_carpeta',
        'observaciones',
        'fecha_carga',
        'quien_guardo',
    ];

    /**
     * Obtiene el repactado que originó la renovación.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function repactado()
    {
        return $this->belongsTo(Historial_estado_repactado::class, 'id_historial_estado_repactado', 'id');
    }

    /**
     * Obtiene el proceso de propiedad al que pertenece la renovación.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function proceso()
    {
        return $this->belongsTo(Proceso_propiedad::class, 'id_proceso_propiedad', 'id');
    }

    /**
     * Obtiene la propiedad asociada a la renovación.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function propiedad()
    {
        return $this->belongsTo(Propiedad::class, 'propiedad_id', 'id');
    }

    /**
     * Obtiene el usuario que guardó la versión de la renovación.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function usuarioGuardo()
    {
        return $this->belongsTo(Usuario::class, 'quien_guardo', 'id');
    }
}
