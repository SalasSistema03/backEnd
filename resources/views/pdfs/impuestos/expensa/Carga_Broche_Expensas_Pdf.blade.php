<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Listado de Expensas</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
        }

        thead th {
            white-space: nowrap;
        }

        thead td {
            white-space: nowrap;
        }

        h1 {
            margin: 0;
            font-size: 24px;
            padding-left: 0px;
            color: rgba(0, 175, 154, 0.96)
        }

        .header-table {
            width: 70%;
            margin-bottom: 20px;
            border: none;
            border-collapse: collapse;
            color: rgb(0, 85, 185)
        }

        .header-table td {
            vertical-align: middle;
            text-align: start;
            border: none;
        }

        .header-table img {
            height: 50px;
            padding-right: 1px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
            margin-bottom: 20px;
            border: 1px solid #dee2e6;
        }

        th,
        td {
            border: 1px solid #dee2e6;
            padding: 8px;
            text-align: center;
        }

        thead {
            background-color: rgb(0, 85, 185);
            color: rgba(255, 255, 255, 0.96);
            text-align: center;
            vertical-align: middle;
            font-size: 14px;
        }

        tbody tr:nth-child(odd) {
            background-color: rgba(255, 255, 255, 0.96);
            font-size: 12px;
        }

        tbody tr:nth-child(even) {
            background-color: rgba(95, 95, 95, 0.3);
            font-size: 12px;
        }

        .total-destacado {
            font-size: 18px;
            font-weight: bold;
            color: #000;
        }
    </style>
</head>

<body>
    @php
        // Primer nivel: administrador (nombre), igual que el listado original.
        $agrupadoPorAdmin = collect($resultado)->groupBy('nombre');

        /*
         * Segundo nivel: fecha de vencimiento.
         * Cada combinación administrador + fecha se imprime en su propia hoja, porque las
         * unidades con distinto vencimiento no pertenecen al mismo aviso de pago.
         * La clave con formato Y-m-d ordena las fechas cronológicamente sin comparar objetos Carbon.
         */
        $secciones = collect();

        foreach ($agrupadoPorAdmin as $nombreAdmin => $items) {
            $itemsPorFecha = $items
                ->groupBy(fn ($item) => \Carbon\Carbon::parse($item->vencimiento)->format('Y-m-d'))
                ->sortKeys();

            foreach ($itemsPorFecha as $fechaVencimiento => $itemsFecha) {
                $secciones->push([
                    'nombre'      => $nombreAdmin,
                    'fecha'       => $fechaVencimiento,
                    'items'       => $itemsFecha,
                    // Total del administrador sobre todas sus fechas; se repite en cada hoja.
                    'total_admin' => $items->sum('total'),
                ]);
            }
        }
    @endphp

    @foreach ($secciones as $seccion)
        @php
            // El primer item de la sección aporta los datos del administrador y del edificio.
            $primerItem = $seccion['items']->first();
            $fecha = \Carbon\Carbon::parse($seccion['fecha']);
        @endphp

        <div class="admin-section">
            {{-- Header con logo (solo en la primera página) --}}
            @if ($loop->first)
                <table class="header-table">
                    <tr>
                        <td>
                            <img src="data:image/png;base64,{{ base64_encode(file_get_contents(public_path('image/logo.png'))) }}"
                                alt="logo">
                        </td>
                    </tr>
                </table>
            @endif

            {{-- Información del Administrador, repetida en cada fecha --}}
            <h2>{{ $seccion['nombre'] }}</h2>
            <p>
                <strong>CUIT:</strong> {{ $primerItem->administrador_cuit }} &nbsp;&nbsp; &nbsp;&nbsp;
                <strong>Dirección:</strong> {{ $primerItem->direccion_administra }} {{ $primerItem->altura_administra }}
            </p>

            @if($unicocbu === true)
            <p>
                <strong>Método Pago:</strong> {{ $primerItem->metodo_pago ?? 'No especificado' }} &nbsp;&nbsp; &nbsp;&nbsp;
                <strong>CBU:</strong> {{ $numero_cbu }}
            </p>
            {{-- Muestra titular y CUIT del edificio cuando el método de pago es depósito --}}
            @if(strtoupper($primerItem->metodo_pago ?? '') === 'DEPOSITO')
            <p>
                <strong>Titular:</strong> {{ $primerItem->edificio_titular ?: 'No informado' }} &nbsp;&nbsp; &nbsp;&nbsp;
                <strong>CUIT:</strong> {{ $primerItem->edificio_cuit ?: 'No informado' }} &nbsp;&nbsp; &nbsp;&nbsp;
                {{-- Alias provisto por ExpensasService::obtenerDatosBrochePdf para el tipo de cuenta del edificio. --}}
                <strong>Tipo de cuenta:</strong> {{ $primerItem->edificio_tipo_cuenta ?: 'No informado' }}
            </p>
            @endif
            @endif

            <p>
                <strong>Contacto:</strong> {{ $primerItem->contacto }} &nbsp;&nbsp; &nbsp;&nbsp;
                @if ($primerItem->pagina_web)
                    <strong>Web:</strong> {{ $primerItem->pagina_web }}
                @endif
            </p>
            <p>
                <strong>Vencimiento:</strong> {{ $fecha->format('d/m/Y') }} &nbsp;&nbsp;
                <strong>Total administrador:</strong>
                <span class="total-destacado">${{ number_format($seccion['total_admin'], 2, ',', '.') }}</span>
            </p>

            <hr>

            @php
                $itemsAgrupados = $seccion['items']->groupBy('id_edificio');
            @endphp

            @foreach ($itemsAgrupados as $edificioId => $itemsEdificio)
            {{-- @dd($itemsEdificio);  --}}
            @php
                $itemEdif = $itemsEdificio->first();
            @endphp
            <p>
                <strong>Edificio:</strong> {{ $itemEdif->nombre_consorcio }}&nbsp;&nbsp;
                <strong>Dirección:</strong> {{ $itemEdif->direccion_edificio }} {{ $itemEdif->altura_edificio }}
            </p>

            @if($unicocbu !== true)
            <p>
                <strong>Método Pago:</strong> {{ $itemEdif->metodo_pago ?? 'No especificado' }} &nbsp;&nbsp; &nbsp;&nbsp;
                <strong>CBU:</strong> {{ $itemEdif->numero_cbu ?? 'No asignado' }}
            </p>
            @endif
            {{-- Muestra titular y CUIT del edificio cuando el método de pago es depósito --}}
            @if(strtoupper($itemEdif->metodo_pago ?? '') === 'DEPOSITO')
            <p>
                <strong>Titular:</strong> {{ $itemEdif->edificio_titular ?: 'No informado' }} &nbsp;&nbsp; &nbsp;&nbsp;
                <strong>CUIT:</strong> {{ $itemEdif->edificio_cuit ?: 'No informado' }} &nbsp;&nbsp; &nbsp;&nbsp;
                <strong>Tipo de cuenta:</strong> {{ $itemEdif->edificio_tipo_cuenta ?: 'No informado' }}
            </p>
            @endif
                <table class="table table-striped table-hover">
                    <thead class="table-light">
                        <tr>
                            <th>Folio</th>
                            <th>Id_casa</th>
                            <th>Comisión</th>
                            <th>Piso</th>
                            <th>Departamento</th>
                            <th>Período</th>
                            <th>Ordinaria</th>
                            <th>Extraordinaria</th>
                            <th>Redondeo</th>
                            <th>Importe</th>
                            <th>Vencimiento</th>
                           {{--  <th>Observaciones</th> --}}
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($itemsEdificio as $item)
                            @php
                                $folioMostrado = ($item->estado_unidad === 'Inactivo' && !empty($item->seguir_pagando) && !empty($item->folio_seguir_pagando))
                                    ? $item->folio . '->' . $item->folio_seguir_pagando
                                    : $item->folio;
                            @endphp
                            <tr>
                                <td style="font-size: 15px; white-space: nowrap;">{{ $folioMostrado }}</td>
                                <td style="font-size: 15px;">{{ $item->id_casa ?? '-' }}</td>
                                <td style="font-size: 15px;">{{ $item->comision ?? '-' }}</td>
                                <td style="font-size: 15px;">{{ $item->piso }}</td>
                                <td style="font-size: 15px;">{{ $item->depto }}</td>
                                <td style="font-size: 15px;">{{ $item->periodo }}/{{ $item->anio }}</td>
                                <td style="font-size: 15px;">{{ number_format($item->ordinaria, 2, ',', '.') }}</td>
                                <td style="font-size: 15px;">{{ number_format($item->extraordinaria, 2, ',', '.') }}</td>
                                <td style="font-size: 15px;">{{ number_format($item->redondeo ?? 0, 2, ',', '.') }}</td>
                                <td style="font-size: 15px;">{{ number_format($item->total, 2, ',', '.') }}</td>
                                <td style="font-size: 15px;">
                                    {{ \Carbon\Carbon::parse($item->vencimiento)->format('d/m/Y') }}</td>
                               {{--  <td style="font-size: 15px;">{{ $item->observaciones }}</td> --}}
                            </tr>
                        @endforeach

                        {{-- Fila de total del edificio --}}
                        <tr class="total-row">
                            <td colspan="8" style="text-align: right; font-weight: bold;">TOTAL {{ $seccion['nombre'] }}</td>
                            <td class="total-destacado">${{ number_format($itemsEdificio->sum('total'), 2, ',', '.') }}</td>
                            <td></td>
                            <td></td>
                        </tr>
                    </tbody>
                </table>
            @endforeach
        </div>

        {{-- Salto de página entre secciones (administrador + fecha), excepto en la última --}}
        @if (!$loop->last)
            <div style="page-break-after: always;"></div>
        @endif
    @endforeach
</body>

</html>
