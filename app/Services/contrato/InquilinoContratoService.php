<?php

namespace App\Services\contrato;

use App\Models\sys\Contratos_cabecera_sys;
use App\Models\sys\Padron_sys;

/**
 * Resuelve el nombre del inquilino vigente de una propiedad a partir del folio
 * y la empresa, consultando las tablas del sistema en la conexión `mysql2`.
 *
 * La consulta es de solo lectura: `mysql2` no admite escrituras. El contrato
 * vigente se determina por la fecha de inicio (`comienza`) más reciente y,
 * ante empate, por el mayor `id_contrato_cabecera`.
 */
class InquilinoContratoService
{
    /**
     * Devuelve la razón social del inquilino del contrato de alquiler más
     * reciente para el folio y la empresa indicados.
     *
     * @param  string|int|null  $folio  Folio (carpeta) de la propiedad.
     * @param  string|int|null  $empresa  Identificador de la empresa.
     * @return string|null  Razón social del inquilino, o `null` si no hay
     *                      propiedad, contrato, inquilino o razón social.
     */
    public function resolverNombrePorFolioEmpresa($folio, $empresa): ?string
    {
        // Validación estricta: evita que MySQL convierta valores no numéricos
        // (ej. 'abc' -> 0, '828abc' -> 828) y matchee carpetas o empresas ajenas.
        $folioInt = filter_var($folio, FILTER_VALIDATE_INT);
        $empresaInt = filter_var($empresa, FILTER_VALIDATE_INT);

        if ($folioInt === false || $empresaInt === false) {
            return null;
        }

        // Contrato vigente del folio+empresa: se une propiedades con
        // contratos_cabecera por id_casa porque `carpeta` no es única y el
        // mismo folio puede existir en varias propiedades/empresas. Se elige
        // el `comienza` más reciente y, a igualdad, el mayor id de contrato.
        $idInquilino = Contratos_cabecera_sys::query()
            ->join('propiedades', 'propiedades.id_casa', '=', 'contratos_cabecera.id_casa')
            ->where('propiedades.carpeta', $folioInt)
            ->where('contratos_cabecera.id_empresa', $empresaInt)
            ->orderByDesc('contratos_cabecera.comienza')
            ->orderByDesc('contratos_cabecera.id_contrato_cabecera')
            ->value('contratos_cabecera.id_inquilino');

        if (empty($idInquilino)) {
            return null;
        }

        $razonSocial = Padron_sys::where('id_inquilino', $idInquilino)->value('razon_social');

        if ($razonSocial === null || trim((string) $razonSocial) === '') {
            return null;
        }

        return (string) $razonSocial;
    }
}
