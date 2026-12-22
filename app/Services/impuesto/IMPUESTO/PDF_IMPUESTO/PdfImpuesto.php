<?php

namespace App\Services\impuesto\IMPUESTO\PDF_IMPUESTO;


use App\Models\impuesto\Tgi_padron;
use App\Models\impuesto\Tgi_carga;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\impuesto\AGUA\PadronAguaService;
use App\Services\impuesto\TGI\PadronTgiService;
use App\Models\impuesto\Agua_padron;
use App\Models\impuesto\Agua_carga;
use App\Services\impuesto\IMPUESTO\CargaImpuestoService;
use Carbon\Carbon;

class PdfImpuesto
{

    //Indica si el registro pertenece a un broche especial (no debe salir en los PDFs comunes)
    private function esRegistroEspecial($registro): bool
    {
        return in_array($registro->origen_carga ?? null, ['VENCIDA', 'FUERA_BROCHE'], true);
    }

    //Este servicio se consume en la EXPORTACION DE PDF
    //Este servicio obtiene todos los registros por, año, mes y ordenado por folio separados por grupos de num_broche
    //  -- IMPORTANTE  --  SOLO ARMA BROCHE PARA REGISTROS QUE NO TENGAN FOLIOS 50000 EN ADELANTE
    //    Y QUE TENGAN ASIGNADO UN NUM_BROCHE DIFERENTE DE NULL
    //    Y QUE NO TENGAN BAJADO EN "S"
    public function obtenerRegistrosPorBroche($anio, $mes, $impuesto)
    {
        // 1️⃣ Traer los registros filtrados por año y mes
        $modelo = (new CargaImpuestoService())->obtenerModeloCargaPorImpuesto($impuesto);
        $registros = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->get();

        // 2️⃣ Filtrar registros que:
        //    - NO tengan folios >= 50000 en compartidos
        //    - Y tengan num_broche distinto de null
        $registrosFiltrados = $registros->filter(function ($registro) {
            if ($this->esRegistroEspecial($registro)) {
                return false; // Los broches especiales tienen su propia exportación
            }
            if (is_null($registro->num_broche)) {
                return false; // Excluir si num_broche es null
            }
            if (isset($registro->bajado) && $registro->bajado === 'S') {
                return false; // Excluir si el registro está bajado en "S"
            }



            $compartidos = json_decode($registro->compartidos, true);
            if (!is_array($compartidos)) return true;

            foreach ($compartidos as $item) {
                if (isset($item['folio']) && CargaImpuestoService::esFolioSalas($item['folio'])) {
                    return false; // Excluir si tiene un folio de Salas
                }
            }


            return true;
        });

        // 3️⃣ Agregar propiedad "folio" (usamos el primero válido)
        foreach ($registrosFiltrados as $registro) {
            $compartidos = json_decode($registro->compartidos, true);
            $folio = null;

            if (is_array($compartidos) && isset($compartidos[0]['folio'])) {
                $folio = $compartidos[0]['folio'];
            }

            $registro->folio = $folio ?? 0;
        }

        // 4️⃣ Ordenar los registros por EMPRESA (1, 2, 3) y luego por FOLIO (ASC)
        $registrosOrdenados = $registrosFiltrados
            ->map(function ($registro) {
                $compartidos = json_decode($registro['compartidos'], true);

                if (is_array($compartidos)) {
                    $activos = collect($compartidos)
                        ->where('estado', 'ACTIVO')
                        ->sortBy('folio')
                        ->values();

                    if ($activos->isNotEmpty()) {
                        $primero = $activos->first();
                        $registro['compartidos'] = [$primero];
                        $registro['folio'] = $primero['folio'];
                        // Extraemos la empresa para poder ordenar por ella después
                        $registro['empresa_para_ordenar'] = $primero['empresa'] ?? 99;
                    } else {
                        $registro['compartidos'] = [];
                        $registro['folio'] = null;
                        $registro['empresa_para_ordenar'] = 99;
                    }
                }
                return $registro;
            })
            ->filter(fn($registro) => !empty($registro['compartidos']))
            // ORDENAMIENTO CRUCIAL AQUÍ:
            ->sort(function ($a, $b) {
                // Primero comparamos por empresa (1, 2, 3)
                if ($a['empresa_para_ordenar'] != $b['empresa_para_ordenar']) {
                    return $a['empresa_para_ordenar'] <=> $b['empresa_para_ordenar'];
                }
                // Si la empresa es igual, comparamos por folio
                return $a['folio'] <=> $b['folio'];
            })
            ->values();

        // 5️⃣ Agrupar por num_broche (manteniendo el orden que ya traemos)
        $grupos = [];

        foreach ($registrosOrdenados as $registro) {
            $numBroche = $registro->num_broche;

            if (!isset($grupos[$numBroche])) {
                $grupos[$numBroche] = [
                    'num_broche' => $numBroche,
                    'total' => 0,
                    'items' => []
                ];
            }

            $importe = floatval(str_replace(',', '.', $registro->importe));
            $grupos[$numBroche]['total'] += $importe;

            // Al hacer push aquí, se mantiene el orden de Empresa -> Folio que hicimos arriba
            $grupos[$numBroche]['items'][] = $registro;
        }

        // 6️⃣ Ordenar los grupos por número de broche
        ksort($grupos);
        //Log::info('grupos', ['grupos' => $grupos]);

        // 7️⃣ Calcular total general
        $totalGeneral = array_sum(array_column($grupos, 'total'));

        // 8️⃣ Retornar estructura final
        return [
            'total_general' => $totalGeneral,
            'broches' => array_values($grupos)
        ];
    }


    //Este servicio se consume en la EXPORTACION DE PDF
    //Este servicio obtiene todos los registros por, año, mes y ordenado por folio separados por grupos de num_broche
    //  -- IMPORTANTE  --  SOLO ARMA BROCHE PARA REGISTROS QUE TENGAN FOLIOS 50000 EN ADELANTE
    public function obtenerRegistrosDesdeFolio50000($anio, $mes, $impuesto)
    {
        // 1️⃣ Traer los registros filtrados por año y mes
        $modelo = (new CargaImpuestoService())->obtenerModeloCargaPorImpuesto($impuesto);
        $registros = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->get();


        // 2️⃣ Filtrar registros que tengan al menos un folio >= 50000
        $registrosFiltrados = $registros->filter(function ($registro) {
            if ($this->esRegistroEspecial($registro)) {
                return false; // Los broches especiales tienen su propia exportación
            }

            // Los registros INACTIVOS no van al broche de Salas
            if (!CargaImpuestoService::esRegistroActivoParaBroche($registro)) {
                return false;
            }

            $compartidos = json_decode($registro->compartidos, true);

            if (!is_array($compartidos)) return false;

            foreach ($compartidos as $item) {
                // Incluir si comparte algún folio de Salas
                if (isset($item['folio']) && CargaImpuestoService::esFolioSalas($item['folio'])) {
                    return true;
                }
            }


            return false; // Excluir si no tiene folios de Salas
        });

        // 3️⃣ Agregar propiedad "folio" (usamos el primero que sea >= 50000)
        foreach ($registrosFiltrados as $registro) {
            $compartidos = json_decode($registro->compartidos, true);
            $folio = null;

            if (is_array($compartidos)) {
                foreach ($compartidos as $item) {
                    if (isset($item['folio']) && CargaImpuestoService::esFolioSalas($item['folio'])) {
                        $folio = $item['folio'];
                        break; // tomamos el primero que cumpla
                    }
                }
            }

            $registro->folio = $folio ?? 0;
        }

        // 4️⃣ Ordenar los registros por folio (de menor a mayor)
        $registrosOrdenados = $registrosFiltrados->sortBy('folio')->values();

        // 5️⃣ Agrupar por num_broche y sumar importes
        $grupos = [];

        foreach ($registrosOrdenados as $registro) {
            $numBroche = $registro->num_broche ?? 0;

            if (!isset($grupos[$numBroche])) {
                $grupos[$numBroche] = [
                    'num_broche' => $numBroche,
                    'total' => 0,
                    'items' => []
                ];
            }

            $importe = floatval(str_replace(',', '.', $registro->importe));
            $grupos[$numBroche]['total'] += $importe;
            $grupos[$numBroche]['items'][] = $registro;
        }

        // 6️⃣ Ordenar los grupos por número de broche
        ksort($grupos);

        // 7️⃣ Calcular total general
        $totalGeneral = array_sum(array_column($grupos, 'total'));

        // 8️⃣ Retornar estructura final
        return [
            'total_general' => $totalGeneral,
            'broches' => array_values($grupos)
        ];
    }

    public function obtenerRegistroPorBrocheSP($anio, $mes, $impuesto)
    {
        $modelo = (new CargaImpuestoService())->obtenerModeloCargaPorImpuesto($impuesto);

        $registros = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->with('padron')
            ->get();

        $registrosFiltrados = $registros->filter(function ($registro) {
            if ($this->esRegistroEspecial($registro)) {
                return false; // Los broches especiales tienen su propia exportación
            }

            // Descartar si ya fue bajado
            if (isset($registro->bajado) && $registro->bajado === 'S') {
                return false;
            }

            $padron = $registro->padron;
            if (!$padron) {
                return false;
            }

            return strtoupper($padron->estado ?? '') === 'INACTIVO'
                && strtoupper($padron->administra ?? '') === 'L'
                && strtoupper($padron->seguir_pagando ?? '') === 'S';
        });

        // 3️⃣ Agregar propiedad "folio" (usamos el primero válido)
        foreach ($registrosFiltrados as $registro) {
            $compartidos = json_decode($registro->compartidos, true);
            $folio = null;

            if (is_array($compartidos) && isset($compartidos[0]['folio'])) {
                $folio = $compartidos[0]['folio'];
            }

            $registro->folio = $folio ?? 0;
        }

        // 4️⃣ Ordenar los registros por EMPRESA (1, 2, 3) y luego por FOLIO (ASC)
        $registrosOrdenados = $registrosFiltrados
            ->map(function ($registro) {
                $compartidos = json_decode($registro['compartidos'], true);

                if (is_array($compartidos)) {
                    $activos = collect($compartidos)
                        ->where('estado', 'INACTIVO')
                        ->sortBy('folio')
                        ->values();

                    if ($activos->isNotEmpty()) {
                        $primero = $activos->first();
                        $registro['compartidos'] = [$primero];
                        $registro['folio'] = $primero['folio'];
                        // Extraemos la empresa para poder ordenar por ella después
                        $registro['empresa_para_ordenar'] = $primero['empresa'] ?? 99;
                    } else {
                        $registro['compartidos'] = [];
                        $registro['folio'] = null;
                        $registro['empresa_para_ordenar'] = 99;
                    }
                }
                return $registro;
            })
            ->filter(fn($registro) => !empty($registro['compartidos']))
            // ORDENAMIENTO CRUCIAL AQUÍ:
            ->sort(function ($a, $b) {
                // Primero comparamos por empresa (1, 2, 3)
                if ($a['empresa_para_ordenar'] != $b['empresa_para_ordenar']) {
                    return $a['empresa_para_ordenar'] <=> $b['empresa_para_ordenar'];
                }
                // Si la empresa es igual, comparamos por folio
                return $a['folio'] <=> $b['folio'];
            })
            ->values();

        // 5️⃣ Agrupar por num_broche (manteniendo la misma estructura de broches que los otros métodos)
        $grupos = [];

        foreach ($registrosOrdenados as $registro) {
            $numBroche = $registro->num_broche ?? 'SP';

            if (!isset($grupos[$numBroche])) {
                $grupos[$numBroche] = [
                    'num_broche' => $numBroche,
                    'total' => 0,
                    'items' => []
                ];
            }

            $importe = floatval(str_replace(',', '.', $registro->importe));
            $grupos[$numBroche]['total'] += $importe;
            $grupos[$numBroche]['items'][] = $registro;
        }

        ksort($grupos);

        // 7️⃣ Calcular total general
        $totalGeneral = array_sum(array_column($grupos, 'total'));

        // 8️⃣ Retornar estructura final
        return [
            'total_general' => round($totalGeneral, 2),
            'broches' => array_values($grupos)
        ];
    }

    //Obtiene los registros de un broche especial (VENCIDA o FUERA_BROCHE) para un período.
    //Se agrupan por num_broche; si todavía no se armó, se usa una etiqueta fallback.
    public function obtenerRegistrosPorMotivo($anio, $mes, $impuesto, $motivo)
    {
        $motivo = strtoupper(trim((string) $motivo));

        if (!in_array($motivo, ['VENCIDA', 'FUERA_BROCHE'], true)) {
            throw new \Exception('Motivo de broche especial no válido.');
        }

        $modelo = (new CargaImpuestoService())->obtenerModeloCargaPorImpuesto($impuesto);

        $registros = $modelo::where('periodo_anio', $anio)
            ->where('periodo_mes', $mes)
            ->where('origen_carga', $motivo)
            ->where(function ($q) {
                $q->whereNull('bajado')->orWhere('bajado', '!=', 'S');
            })
            ->with('padron')
            ->get();

        $prefijo = $motivo === 'VENCIDA' ? 'VENCIDAS' : 'FUERA BROCHE';
        $etiquetaFallback = $prefijo . ' - N°1';

        $etiquetaExistente = $registros->pluck('num_broche')->filter()->first();
        if ($etiquetaExistente) {
            $etiquetaFallback = $etiquetaExistente;
        }

        // Agregar folio y ordenar por empresa y folio igual que el PDF común.
        $registrosOrdenados = $registros
            ->map(function ($registro) {
                $compartidos = json_decode($registro['compartidos'], true);

                if (is_array($compartidos)) {
                    $activos = collect($compartidos)
                        ->where('estado', 'ACTIVO')
                        ->sortBy('folio')
                        ->values();

                    if ($activos->isNotEmpty()) {
                        $primero = $activos->first();
                        $registro['compartidos'] = [$primero];
                        $registro['folio'] = $primero['folio'];
                        $registro['empresa_para_ordenar'] = $primero['empresa'] ?? 99;
                    } else {
                        $registro['compartidos'] = [];
                        $registro['folio'] = null;
                        $registro['empresa_para_ordenar'] = 99;
                    }
                } else {
                    $registro['compartidos'] = [];
                    $registro['folio'] = null;
                    $registro['empresa_para_ordenar'] = 99;
                }

                return $registro;
            })
            ->filter(fn($registro) => !empty($registro['compartidos']))
            ->sort(function ($a, $b) {
                if ($a['empresa_para_ordenar'] != $b['empresa_para_ordenar']) {
                    return $a['empresa_para_ordenar'] <=> $b['empresa_para_ordenar'];
                }

                return $a['folio'] <=> $b['folio'];
            })
            ->values();

        $grupos = [];

        foreach ($registrosOrdenados as $registro) {
            $numBroche = $registro->num_broche ?: $etiquetaFallback;

            if (!isset($grupos[$numBroche])) {
                $grupos[$numBroche] = [
                    'num_broche' => $numBroche,
                    'total' => 0,
                    'items' => []
                ];
            }

            $importe = floatval(str_replace(',', '.', $registro->importe));
            $grupos[$numBroche]['total'] += $importe;
            $grupos[$numBroche]['items'][] = $registro;
        }

        ksort($grupos);

        $totalGeneral = array_sum(array_column($grupos, 'total'));

        return [
            'total_general' => round($totalGeneral, 2),
            'broches' => array_values($grupos)
        ];
    }
}
