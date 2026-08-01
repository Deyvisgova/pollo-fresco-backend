<!doctype html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111827; }
    h2 { margin: 0 0 8px; }
    .cabecera { width: 100%; margin-bottom: 12px; border-bottom: 2px solid #dbe8fb; padding-bottom: 10px; }
    .cabecera td { vertical-align: middle; }
    .logo { width: 72px; }
    .logo img { width: 58px; max-height: 58px; object-fit: contain; }
    .logo-marca { width: 58px; height: 40px; border: 1px solid #bfdbfe; border-radius: 8px; color: #1d4ed8; text-align: center; padding-top: 18px; font-weight: bold; }
    .empresa { color: #60708c; text-transform: uppercase; letter-spacing: .04em; font-size: 9px; margin-bottom: 3px; }
    .meta { margin-bottom: 12px; color: #374151; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #d1d5db; padding: 6px; text-align: left; }
    th { background: #e5e7eb; }
    tfoot td { background: #eff6ff; font-weight: bold; }
    .total-etiqueta { text-align: right; }
    .fila-detalle > td { padding: 8px; background: #f8fafc; }
    .detalle-titulo { margin: 0 0 6px; color: #334155; font-size: 10px; font-weight: bold; }
    .tabla-detalle th, .tabla-detalle td { padding: 4px 6px; font-size: 9px; }
    .tabla-detalle th { background: #eff6ff; color: #334155; }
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
        <h2>{{ $tituloReporte }}</h2>
        <div class="meta">Generado: {{ $fechaGeneracion }}</div>
      </td>
    </tr>
  </table>

  <table>
    <thead>
      <tr>
        <th>Proveedor</th>
        <th>Total</th>
        <th>Transferencia</th>
        <th>Efectivo</th>
        <th>Saldo</th>
        <th>Estado</th>
        <th>Entregas</th>
        <th>Rango fechas</th>
      </tr>
    </thead>
    <tbody>
      @forelse($pagos as $pago)
        @php
          $proveedorPagado = trim((string)($pago->proveedor_pagado ?? ''), " \t\n\r\0\x0B\"'");
          $nombreProveedor = trim((string)(($pago->proveedor->nombres ?? '') . ' ' . ($pago->proveedor->apellidos ?? '')));
          $nombreProveedor = $nombreProveedor !== '' ? $nombreProveedor : trim((string)($pago->proveedor->nombre_empresa ?? ''));
          $textoProveedor = $proveedorPagado !== '' ? $proveedorPagado : ($nombreProveedor !== '' ? $nombreProveedor : ($pago->proveedor_id ? 'Proveedor #' . $pago->proveedor_id : '-'));
          $fechaDesde = $filtroFechaDesde !== '' ? $filtroFechaDesde : ($pago->fecha_desde ?? $pago->creado_en);
          $fechaHasta = $filtroFechaHasta !== '' ? $filtroFechaHasta : ($pago->fecha_hasta ?? $pago->creado_en);
        @endphp
        <tr>
          <td>{{ $textoProveedor }}</td>
          <td>S/ {{ number_format((float) $pago->total, 2) }}</td>
          <td>S/ {{ number_format((float) $pago->monto_transferencia, 2) }}</td>
          <td>S/ {{ number_format((float) $pago->monto_efectivo, 2) }}</td>
          <td>S/ {{ number_format((float) $pago->saldo, 2) }}</td>
          <td>{{ $pago->estado }}</td>
          <td>{{ $pago->cantidad_entregas }}</td>
          <td>{{ \Carbon\Carbon::parse($fechaDesde)->format('d/m/Y') }} a {{ \Carbon\Carbon::parse($fechaHasta)->format('d/m/Y') }}</td>
        </tr>
        @if(!empty($pago->detalle_entregas) && count($pago->detalle_entregas) > 0)
          <tr class="fila-detalle">
            <td colspan="8">
              <div class="detalle-titulo">Detalle de entregas pendientes</div>
              <table class="tabla-detalle">
                <thead>
                  <tr>
                    <th>Fecha y hora</th>
                    <th>Tipo</th>
                    <th>Cantidad</th>
                    <th>Peso total</th>
                    <th>Merma</th>
                    <th>Importe</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach($pago->detalle_entregas as $entrega)
                    <tr>
                      <td>{{ \Carbon\Carbon::parse($entrega->fecha_hora)->format('d/m/Y H:i') }}</td>
                      <td>{{ $entrega->tipo }}</td>
                      <td>{{ $entrega->cantidad_pollos }}</td>
                      <td>{{ number_format((float) $entrega->peso_total_kg, 2) }} kg</td>
                      <td>{{ number_format((float) $entrega->merma_kg, 2) }} kg</td>
                      <td>S/ {{ number_format((float) $entrega->costo_total, 2) }}</td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </td>
          </tr>
        @endif
      @empty
        <tr><td colspan="8">Sin pagos para los filtros seleccionados.</td></tr>
      @endforelse
    </tbody>
    @if($pagos->isNotEmpty())
      <tfoot>
        <tr>
          <td class="total-etiqueta">{{ $etiquetaTotal }}</td>
          <td>S/ {{ number_format($totalGeneral, 2) }}</td>
          <td colspan="6"></td>
        </tr>
      </tfoot>
    @endif
  </table>
</body>
</html>
