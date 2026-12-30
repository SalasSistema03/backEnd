<?php

namespace App\Models\proceso;

use App\Models\At_cl\Propiedad;
use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial de cierres de contrato por rescisión anticipada o por vencimiento.
 *
 * Guarda una fila por cada versión cargada de una propiedad y período. `motivo`
 * distingue el tipo de cierre (`RESCICION` cuando la rescisión es anticipada;
 * `VTO. CONTRATO` cuando el cierre coincide con el vencimiento o no hay
 * rescisión previa) y `vencimiento_contrato` conserva la fecha efectiva de
 * cierre: la rescisión si es anticipada, o el vencimiento en caso contrario.
 * Los campos `fecha_verificacion`, `verificado`, `fecha_cierre` y `observacion`
 * se completan a mano desde el modal de edición y `fecha_carga` guarda la fecha
 * y hora del comentario. Editar un registro crea una fila nueva y conserva la
 * anterior; el listado muestra la versión de mayor ID. La edición solo está
 * habilitada para filas con motivo `RESCICION`. `id_proceso_propiedad`
 * identifica el ciclo (`proceso_propiedad`)
 * al que pertenece la fila, para aislar las observaciones de cada ciclo de
 * repactación/rescisión de una misma propiedad. Usa la conexión `mysql10`, de la
 * base de datos del proceso inmobiliario.
 */
class Historial_estado_rescicion extends Model
{
    protected $connection = 'mysql10';

    protected $table = 'historial_estado_rescicion';

    protected $primaryKey = 'id';

    public $incrementing = true;

    public $timestamps = false;

    /**
     * Campos habilitados para asignación masiva.
     */
    protected $fillable = [
        'empresa_id',
        'propiedad_id',
        'id_proceso_propiedad',
        'periodo_cargado',
        'motivo',
        'vencimiento_contrato',
        'fecha_verificacion',
        'verificado',
        'fecha_cierre',
        'observacion',
        'quien_modifico',
        'fecha_carga',
    ];

    /**
     * Obtiene la propiedad asociada a la rescisión.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function propiedad()
    {
        return $this->belongsTo(Propiedad::class, 'propiedad_id', 'id');
    }

    /**
     * Obtiene el usuario que verificó la rescisión.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function usuarioVerificador()
    {
        return $this->belongsTo(Usuario::class, 'verificado', 'id');
    }

    /**
     * Obtiene el proceso de propiedad cuyo `id_historial_estado_rescicion`
     * apunta a este registro.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function procesoPropiedad()
    {
        return $this->hasOne(Proceso_propiedad::class, 'id_historial_estado_rescicion', 'id');
    }

    /**
     * Obtiene el proceso de propiedad al que pertenece esta rescisión
     * mediante `id_proceso_propiedad`.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function proceso()
    {
        return $this->belongsTo(Proceso_propiedad::class, 'id_proceso_propiedad', 'id');
    }
}
