<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 24px; }
        body { font-family: DejaVu Sans, sans-serif; color: #17233b; font-size: 9px; }
        h1 { margin: 0 0 4px; font-size: 18px; color: #12376c; }
        .cabecera { width: 100%; margin-bottom: 12px; border-bottom: 2px solid #dbe8fb; padding-bottom: 10px; }
        .cabecera td { vertical-align: middle; }
        .logo { width: 72px; }
        .logo img { width: 58px; max-height: 58px; object-fit: contain; }
        .logo-marca { width: 58px; height: 40px; border: 1px solid #bfdbfe; border-radius: 8px; color: #1d4ed8; text-align: center; padding-top: 18px; font-weight: bold; }
        .empresa { color: #60708c; text-transform: uppercase; letter-spacing: .04em; font-size: 8px; margin-bottom: 3px; }
        .meta { margin-bottom: 14px; color: #566982; }
        .kpis { width: 100%; border-spacing: 7px; margin: 0 -7px 14px; }
        .kpis td { width: 25%; padding: 10px; border: 1px solid #cbd8e8; background: #f4f7fb; }
        .kpis span { display: block; color: #60708c; font-size: 8px; text-transform: uppercase; }
        .kpis strong { display: block; margin-top: 4px; font-size: 14px; }
        table.datos { width: 100%; border-collapse: collapse; }
        .datos th { padding: 7px; color: #163568; background: #e8f0fb; text-align: left; border: 1px solid #cbd8e8; }
        .datos td { padding: 6px; border: 1px solid #d8e1ed; vertical-align: top; }
        .dinero { text-align: right; white-space: nowrap; }
        .pie { position: fixed; right: 0; bottom: -12px; color: #718096; font-size: 8px; }
    </style>
</head>
<body>
    <table class="cabecera">
        <tr>
            <td class="logo">
                @if($logoEmpresa)
                    <img src="{{ $logoEmpresa }}" alt="Logo">
                @else
                    <div class="logo-marca">{{ mb_substr($empresa->nombre_empresa ?? 'Empresa', 0, 2) }}</div>
                @endif
            </td>
            <td>
                <div class="empresa">{{ $empresa->nombre_empresa ?? 'Empresa' }}</div>
                <h1>{{ $titulo }}</h1>
                <div class="meta">Periodo: {{ $datos['fecha_desde'] }} al {{ $datos['fecha_hasta'] }} | Generado: {{ $generadoEn }}</div>
            </td>
        </tr>
    </table>

    @if ($vista === 'resumen')
        @php
            $r = $datos['resumen'];
        @endphp
        <table class="kpis">
            <tr>
                <td><span>Resultado neto</span><strong>S/ {{ number_format($r['resultado_neto'], 2) }}</strong></td>
                <td><span>Ventas generadas</span><strong>S/ {{ number_format($r['ventas_generadas'] ?? 0, 2) }}</strong></td>
                <td><span>Dinero cobrado</span><strong>S/ {{ number_format($r['dinero_cobrado'] ?? ($r['cobrado_periodo'] ?? 0), 2) }}</strong></td>
                <td><span>Ganancia bruta</span><strong>S/ {{ number_format($r['ganancia_bruta'], 2) }}</strong></td>
            </tr>
            <tr>
                <td><span>Gastos</span><strong>S/ {{ number_format($r['gastos'], 2) }}</strong></td>
                <td><span>Cuentas por cobrar</span><strong>S/ {{ number_format($r['cuentas_por_cobrar'], 2) }}</strong></td>
                <td><span>Deuda proveedores</span><strong>S/ {{ number_format($r['deuda_proveedores'], 2) }}</strong></td>
                <td><span>Valor stock</span><strong>S/ {{ number_format($r['valor_stock'], 2) }}</strong></td>
            </tr>

        </table>
        <h2>Resultado por línea de negocio</h2>
        <table class="datos">
            <thead><tr><th>Línea</th><th>Ventas</th><th>Costos registrados</th><th>Ganancia bruta</th></tr></thead>
            <tbody>
                @foreach(($datos['lineas_negocio'] ?? []) as $linea)
                    @if($linea['ventas'] || $linea['costos'] || $linea['gastos'])
                    <tr><td>{{ $linea['nombre'] }}</td><td>S/ {{ number_format($linea['ventas'], 2) }}</td><td>S/ {{ number_format($linea['costos'], 2) }}</td><td>S/ {{ number_format($linea['ganancia'], 2) }}</td></tr>
                    @endif
                @endforeach
            </tbody>
        </table>
        <p>En pollo y gallina se consideran los costos de las entregas de proveedores del periodo. El resultado depende de los costos registrados.</p>
    @else
        @php
            $config = [
                'ventas' => ['ventas', ['fecha'=>'Fecha','tipo'=>'Origen','cliente_producto'=>'Cliente / producto','detalle'=>'Detalle','total'=>'Total','costo'=>'Costo','ganancia'=>'Ganancia','saldo'=>'Saldo']],
                'stock' => ['stock', ['producto'=>'Producto','grupo'=>'Grupo','stock'=>'Stock','unidad'=>'Unidad','lotes_abiertos'=>'Lotes','valor_stock'=>'Valor stock']],
                'cobrar' => ['cuentas_cobrar', ['cliente'=>'Cliente','celular'=>'Contacto','pedidos'=>'Pedidos','total'=>'Total','pagado'=>'Pagado','saldo'=>'Saldo','deuda_desde'=>'Deuda desde']],
                'proveedores' => ['proveedores', ['proveedor'=>'Proveedor','telefono'=>'Telefono','entregas'=>'Entregas','compras'=>'Compras','pendiente'=>'Pendiente','ultima_entrega'=>'Ultima entrega']],
                'delivery' => ['delivery', ['delivery'=>'Deliverista','asignados'=>'Asignados','entregados'=>'Entregados','no_entregados'=>'No entregados','efectividad'=>'Efectividad %','minutos_promedio'=>'Tiempo promedio','total_entregado'=>'Total entregado']],
                'gastos' => ['gastos', ['fecha'=>'Fecha','fondo'=>'Actividad','categoria'=>'Categoria','descripcion'=>'Descripcion','usuario'=>'Responsable','estado'=>'Estado','monto'=>'Monto']],
                'auditoria' => ['auditoria', ['fecha'=>'Fecha','usuario'=>'Usuario','accion'=>'Accion','entidad'=>'Entidad','fondo'=>'Actividad','descripcion'=>'Descripcion']],
            ];
            [$llave, $columnas] = $config[$vista];
            $filas = $datos[$llave] ?? [];
            $actividades = ['POLLO_GALLINA' => 'Pollo + Gallina', 'HUEVOS' => 'Huevos', 'CONGELADO' => 'Congelados', 'CONGELADOS_HUEVOS' => 'Congelados + Huevos', 'GENERAL' => 'General'];
            $camposDinero = ['total','costo','ganancia','saldo','valor_stock','pagado','compras','pendiente','total_entregado','monto'];
        @endphp
        <table class="datos">
            <thead><tr>@foreach($columnas as $etiqueta)<th>{{ $etiqueta }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse($filas as $fila)
                <tr>
                @foreach($columnas as $campo => $etiqueta)
                    <td class="{{ in_array($campo, $camposDinero, true) ? 'dinero' : '' }}">
                        @if(in_array($campo, $camposDinero, true) && array_key_exists($campo, $fila) && $fila[$campo] === null) Sin detalle
                        @elseif(in_array($campo, $camposDinero, true)) S/ {{ number_format((float)($fila[$campo] ?? 0), 2) }}
                        @elseif($campo === 'fondo') {{ $actividades[$fila[$campo] ?? ''] ?? ($fila[$campo] ?? 'General') }}
                        @else {{ $fila[$campo] ?? '-' }}
                        @endif
                    </td>
                @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($columnas) }}">No hay registros para el periodo seleccionado.</td></tr>
            @endforelse
            </tbody>
        </table>
    @endif
    <div class="pie">Reporte generado por {{ $empresa->nombre_empresa ?? 'el sistema' }}</div>
</body>
</html>
