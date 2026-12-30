<?php

namespace App\Services\proceso;

use App\Models\At_cl\Propiedad;
use App\Models\proceso\Historial_estado_renovacion;
use App\Models\proceso\Historial_estado_repactado;
use App\Models\usuarios_y_permisos\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Servicio de gestión de renovaciones de contrato.
 *
 * Reutiliza el listado de RepactadoService sobre `historial_estado_repactado`
 * y devuelve todos los repactados del período, sin filtrar por condición. Cada
 * fila se enriquece con la última versión de `historial_estado_renovacion`, el
 * gestor de esa última versión (o el del repactado si no hay renovación) y el
 * domicilio completo de la propiedad.
 */
class RenovacionService extends RepactadoService
{
    /**
     * Estados canónicos de la carpeta de renovación.
     */
    public const ESTADOS_CARPETA = [
        'SIN CONTRATO',
        'A LA FIRMA',
        'FIRMADO',
        'ARCHIVADO',
        'PENDIENTE DOCUMENTACION',
        'PENDIENTE DE CONTROL',
        'PRE APROBADO',
    ];

    /**
     * Lista todos los repactados del período en formato camelCase.
     *
     * Acepta los mismos filtros que el listado de repactado (mes, anio,
     * empresa, folio, estado, direccion y usuario) y también `domicilio` como
     * alias de `direccion`. Exige al menos un filtro. Devuelve todos los
     * repactados sin importar su condición. Sobre cada fila devuelta por el
     * listado base se fusiona la última versión de
     * `historial_estado_renovacion` (mayor ID) del repactado. El campo
     * `gestorRepactado` expone el usuario de esa última versión de renovación o,
     * si el repactado aún no tiene renovaciones, el del repactado.
     *
     * @param Request $request Filtros del listado.
     * @return array Filas en formato camelCase con los campos de renovación.
     * @throws \Illuminate\Validation\ValidationException Cuando no se informa ningún filtro o los datos son inválidos.
     */
    public function getRenovacionesFiltrado(Request $request): array
    {
        // `domicilio` se valida igual que `direccion` y se usa como alias cuando
        // el frontend envía el filtro por domicilio.
        $request->validate([
            'domicilio' => ['nullable', 'string', 'max:255'],
        ]);

        if (!$request->filled('direccion') && $request->filled('domicilio')) {
            $request->merge(['direccion' => $request->input('domicilio')]);
        }

        $filas = collect($this->listarFiltrado($request))->values();

        if ($filas->isEmpty()) {
            return [];
        }

        $idsRepactados = $filas->pluck('id')->map(fn($id) => (int) $id)->all();

        $repactados = Historial_estado_repactado::query()
            ->whereIn('id', $idsRepactados)
            ->get(['id', 'propiedad_id', 'id_proceso_propiedad', 'quien_guardo'])
            ->keyBy('id');

        // Se toma únicamente la versión de mayor ID de cada repactado.
        $renovaciones = Historial_estado_renovacion::query()
            ->whereIn('id', function ($query) use ($idsRepactados) {
                $query->selectRaw('MAX(id)')
                    ->from('historial_estado_renovacion')
                    ->whereIn('id_historial_estado_repactado', $idsRepactados)
                    ->groupBy('id_historial_estado_repactado');
            })
            ->get()
            ->keyBy('id_historial_estado_repactado');

        $idsUsuarios = $repactados->pluck('quien_guardo')
            ->merge($renovaciones->pluck('quien_guardo'))
            ->filter()
            ->unique()
            ->values();

        $usuarios = $idsUsuarios->isEmpty()
            ? collect()
            : Usuario::query()
                ->whereIn('id', $idsUsuarios)
                ->get(['id', 'username'])
                ->keyBy('id');

        $idsPropiedades = $filas->pluck('propiedadId')
            ->merge($repactados->pluck('propiedad_id'))
            ->filter()
            ->unique()
            ->values();

        $propiedades = $idsPropiedades->isEmpty()
            ? collect()
            : Propiedad::with('calle')
                ->whereIn('id', $idsPropiedades)
                ->get()
                ->keyBy('id');

        return $filas->map(function ($fila) use ($repactados, $renovaciones, $usuarios, $propiedades) {
            $idRepactado = (int) $fila['id'];
            $repactado = $repactados->get($idRepactado);
            $renovacion = $renovaciones->get($idRepactado);
            $propiedad = $propiedades->get($fila['propiedadId'] ?? $repactado?->propiedad_id);

            // El campo `observaciones` del listado de repactado pasa a
            // `observacionesRepactado` para reservar `observaciones` a la renovación.
            $fila['observacionesRepactado'] = $fila['observaciones'] ?? null;
            $fila['observaciones'] = $renovacion?->observaciones;
            // El gestor visible es el último que guardó la renovación; solo si el
            // repactado aún no tiene versiones de renovación se usa su gestor, sin
            // caer al del repactado cuando la renovación existe pero no registró usuario.
            $gestorId = $renovacion ? $renovacion->quien_guardo : $repactado?->quien_guardo;
            $fila['gestorRepactado'] = $gestorId !== null
                ? $usuarios->get($gestorId)?->username
                : null;
            $fila['domicilioCompleto'] = $this->armarDomicilioCompleto($propiedad);
            $fila['renovacionId'] = $renovacion?->id;
            $fila['pedidoDocumentacion'] = $renovacion?->pedido_documentacion;
            $fila['documentacionCompleta'] = $renovacion?->documentacion_completa;
            $fila['fechaPreAprobacion'] = $renovacion?->fecha_preaprobacion;
            $fila['fechaConfeccionContrato'] = $renovacion?->fecha_confeccion_contrato;
            $fila['estadoCarpeta'] = $renovacion?->estado_carpeta;
            $fila['fechaCargaRenovacion'] = $renovacion?->fecha_carga;
            $fila['cargadoPorRenovacion'] = $usuarios->get($renovacion?->quien_guardo)?->username;

            return $fila;
        })->values()->all();
    }

    /**
     * Registra una nueva versión de la renovación de un repactado.
     *
     * Valida que el repactado exista y que los campos enviados cumplan el
     * formato. Inserta siempre una fila nueva en `historial_estado_renovacion`
     * con la propiedad y el proceso tomados del repactado; nunca modifica el
     * repactado ni versiones anteriores de la renovación.
     *
     * @param Request $request ID del repactado y datos editables de la renovación.
     * @return array Estructura con success, message y data (fila de renovación creada).
     * @throws \Illuminate\Validation\ValidationException Cuando los datos no son válidos.
     * @throws \RuntimeException Cuando el repactado no existe.
     */
    public function updateRenovacion(Request $request): array
    {
        $datos = $request->validate([
            'id' => ['required', 'integer', 'exists:mysql10.historial_estado_repactado,id'],
            'pedido_documentacion' => ['nullable', 'date_format:Y-m-d'],
            'documentacion_completa' => ['nullable', 'date_format:Y-m-d'],
            'fecha_preaprobacion' => ['nullable', 'date_format:Y-m-d'],
            'fecha_confeccion_contrato' => ['nullable', 'date_format:Y-m-d'],
            'estado_carpeta' => ['nullable', 'string', Rule::in(self::ESTADOS_CARPETA)],
            'observaciones' => ['nullable', 'string'],
        ]);

        $renovacion = DB::connection('mysql10')->transaction(function () use ($datos) {
            $repactado = Historial_estado_repactado::query()
                ->lockForUpdate()
                ->find($datos['id']);

            if (!$repactado) {
                throw new \RuntimeException('El repactado seleccionado no existe.');
            }

            // Si el cliente envía el ID de una versión reemplazada, la renovación se
            // cuelga de la versión vigente (mayor ID de la misma propiedad y período)
            // para que el listado la encuentre bajo el repactado actual.
            $vigente = Historial_estado_repactado::query()
                ->where('propiedad_id', $repactado->propiedad_id)
                ->where('periodo_cargado', $repactado->periodo_cargado)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first() ?: $repactado;

            return Historial_estado_renovacion::create([
                'id_historial_estado_repactado' => $vigente->id,
                'id_proceso_propiedad' => $vigente->id_proceso_propiedad,
                'propiedad_id' => $vigente->propiedad_id,
                'pedido_documentacion' => $datos['pedido_documentacion'] ?? null,
                'documentacion_completa' => $datos['documentacion_completa'] ?? null,
                'fecha_preaprobacion' => $datos['fecha_preaprobacion'] ?? null,
                'fecha_confeccion_contrato' => $datos['fecha_confeccion_contrato'] ?? null,
                'estado_carpeta' => $datos['estado_carpeta'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'fecha_carga' => now(),
                'quien_guardo' => auth('api')->id(),
            ]);
        });

        return [
            'success' => true,
            'message' => 'Renovación actualizada correctamente.',
            'data' => $renovacion,
        ];
    }

    /**
     * Arma el domicilio completo de la propiedad para el listado de renovaciones.
     *
     * Compone calle y altura, la cochera y su número cuando existen, y piso y
     * departamento si están cargados.
     *
     * @param Propiedad|null $propiedad Propiedad asociada al repactado.
     * @return string|null Domicilio compuesto o null si no hay datos.
     */
    private function armarDomicilioCompleto(?Propiedad $propiedad): ?string
    {
        if (!$propiedad) {
            return null;
        }

        $partes = array_filter(
            [$propiedad->calle->name ?? null, $propiedad->numero_calle],
            fn($parte) => $parte !== null && $parte !== ''
        );

        $cochera = trim((string) $propiedad->cochera);
        $numeroCochera = trim((string) $propiedad->numero_cochera);

        if ($numeroCochera !== '') {
            $partes[] = 'Cochera N° ' . $numeroCochera;
        } elseif ($cochera !== '' && !in_array(strtoupper($cochera), ['NO', 'N', '0'], true)) {
            $partes[] = strtoupper($cochera) === 'SI' ? 'Cochera' : 'Cochera ' . $cochera;
        }

        if ($propiedad->piso !== null && $propiedad->piso !== '') {
            $partes[] = 'Piso ' . $propiedad->piso;
        }

        if ($propiedad->departamento !== null && $propiedad->departamento !== '') {
            $partes[] = 'Depto ' . $propiedad->departamento;
        }

        return $partes !== [] ? implode(' ', $partes) : null;
    }
}
