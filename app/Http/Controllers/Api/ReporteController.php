<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConfiguracionEmpresaService;
use App\Services\FondosService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReporteController extends Controller
{
    public function __construct(private readonly ConfiguracionEmpresaService $configuracionEmpresaService)
    {
    }

    public function inicio(Request $request)
    {
        [$desde, $hasta] = $this->resolverRango($request);
        $libro = (new FondosService())->cargar($desde, $hasta);
        $datos = $this->datosResumen($desde, $hasta, $libro)->getData(true);
        $resumen = $datos['resumen'];

        $ventasDiarias = $this->ventasPorDia($desde, $hasta, $libro);
        $productos = $this->productosMasVendidos($desde, $hasta);
        $stockBajo = collect($datos['stock'])->where('alerta', true)->take(5)->values();
        $mayoresDeudores = collect($datos['cuentas_cobrar'])->take(5)->values();
        $pedidosActivos = (int) DB::table('pedidos')->where('estado_id', 1)->count();
        $pedidosParciales = (int) DB::table('pedidos')->where('estado_id', 6)->count();
        $clientesNuevos = (int) DB::table('clientes')->whereBetween(DB::raw('DATE(creado_en)'), [$desde, $hasta])->count();
        $ventasGeneradas = round(
            (float) $resumen['ventas_pedidos']
            + (float) $resumen['ventas_otros_productos']
            + (float) $resumen['ventas_pollo_gallina'],
            2
        );
        $margen = $ventasGeneradas > 0 ? round(((float) $resumen['ganancia_bruta'] / $ventasGeneradas) * 100, 1) : 0;
        $dineroCobrado = round((float) ($resumen['dinero_cobrado'] ?? 0), 2);
        $pendientePeriodo = round((float) ($resumen['cuentas_por_cobrar'] ?? 0), 2);
        $porcentajeCobrado = $ventasGeneradas > 0 ? round((min($dineroCobrado, $ventasGeneradas) / $ventasGeneradas) * 100, 1) : 0;

        return response()->json([
            'fecha_desde' => $desde,
            'fecha_hasta' => $hasta,
            'indicadores' => array_merge($resumen, [
                'ventas_generadas' => $ventasGeneradas,
                'total_facturado' => $ventasGeneradas,
                'margen_porcentaje' => $margen,
                'porcentaje_cobrado' => max(0, min(100, $porcentajeCobrado)),
                'cobrado_periodo' => $dineroCobrado,
                'dinero_cobrado' => $dineroCobrado,
                'pendiente_periodo' => $pendientePeriodo,
                'pedidos_activos' => $pedidosActivos,
                'pedidos_parciales' => $pedidosParciales,
                'clientes_nuevos' => $clientesNuevos,
            ]),
            'ventas_diarias' => $ventasDiarias,
            'productos_mas_vendidos' => $productos,
            'stock_bajo' => $stockBajo,
            'mayores_deudores' => $mayoresDeudores,
            'delivery' => collect($datos['delivery'])->take(5)->values(),
            'distribucion' => [
                ['nombre' => 'Pedidos', 'valor' => round((float) $resumen['ventas_pedidos'], 2), 'color' => '#2455df'],
                ['nombre' => 'Otros productos', 'valor' => round((float) $resumen['ventas_otros_productos'], 2), 'color' => '#0f9f75'],
                ['nombre' => 'Pollo + gallina', 'valor' => round((float) $resumen['ventas_pollo_gallina'], 2), 'color' => '#e08a19'],
            ],
        ]);
    }

    public function resumen(Request $request)
    {
        [$desde, $hasta] = $this->resolverRango($request);

        $inicioAnio = substr($hasta, 0, 4).'-01-01';
        $libro = (new FondosService)->cargar($request->boolean('ganancias_periodos') ? min($desde, $inicioAnio) : $desde, $hasta);
        $respuesta = $this->datosResumen($desde, $hasta, $libro, $request->boolean('solo_resumen'));
        if ($request->boolean('ganancias_periodos')) {
            $periodos = ['dia' => $hasta, 'mes' => substr($hasta, 0, 7).'-01', 'anio' => $inicioAnio];
            $ganancias = [];
            foreach (['POLLO_GALLINA', 'HUEVOS', 'CONGELADO'] as $codigo) {
                foreach ($periodos as $periodo => $inicio) {
                    $ganancias[$codigo][$periodo] = $libro->totales($inicio, $hasta, $codigo)['ganancia'];
                }
            }
            $respuesta = response()->json($respuesta->getData(true) + ['ganancias_periodos' => $ganancias]);
        }
        return $respuesta;
    }

    public function detalle(Request $request)
    {
        [$desde, $hasta] = $this->resolverRango($request);
        $vista = (string) $request->query('vista');
        abort_unless(in_array($vista, ['ventas', 'stock', 'cobrar', 'proveedores', 'delivery', 'gastos', 'auditoria'], true), 422);
        if (in_array($vista, ['gastos', 'auditoria'], true)) {
            $tamano = min(50, max(1, (int) $request->query('por_pagina', 15)));
            $pagina = max(1, (int) $request->query('pagina', 1));
            $total = 0;
            $filas = $vista === 'gastos'
                ? $this->gastos($desde, $hasta, $pagina, $tamano, $total)
                : $this->auditoria($desde, $hasta, $pagina, $tamano, $total);

            return response()->json([
                'data' => $filas->values(), 'total' => $total,
                'pagina' => $pagina, 'por_pagina' => $tamano,
            ]);
        }

        $filas = match ($vista) {
            'ventas' => $this->combinarVentas(
                $this->ventasPedidos($desde, $hasta),
                $this->ventasOtros($desde, $hasta)->concat($this->mostrador((new FondosService())->cargar($desde, $hasta), $desde, $hasta))
            ),
            'stock' => $this->stock(),
            'cobrar' => $this->cuentasPorCobrar(),
            'proveedores' => $this->proveedores($desde, $hasta),
            'delivery' => $this->delivery($desde, $hasta),
            'gastos' => $this->gastos($desde, $hasta),
            'auditoria' => $this->auditoria($desde, $hasta),
        };
        $tamano = min(50, max(1, (int) $request->query('por_pagina', 15)));
        $pagina = min(max(1, (int) $request->query('pagina', 1)), max(1, (int) ceil($filas->count() / $tamano)));

        return response()->json([
            'data' => $filas->forPage($pagina, $tamano)->values(),
            'total' => $filas->count(), 'pagina' => $pagina, 'por_pagina' => $tamano,
        ]);
    }

    private function datosResumen(string $desde, string $hasta, FondosService $libro, bool $soloResumen = false)
    {
        $ventasPedidos = $soloResumen ? collect() : $this->ventasPedidos($desde, $hasta);
        $pedidosRegistrados = $soloResumen
            ? DB::table('pedidos')->whereIn('estado_id', [2, 6])
                ->whereBetween(DB::raw('DATE(COALESCE(fecha_hora_entrega,fecha_hora_creacion))'), [$desde, $hasta])->count()
            : $ventasPedidos->count();
        $ventasOtros = $soloResumen ? collect() : $this->ventasOtros($desde, $hasta);
        $gastos = $soloResumen ? collect() : $this->gastos($desde, $hasta);
        $cuentas = $this->cuentasPorCobrar();
        $proveedores = $this->proveedores($desde, $hasta);
        $delivery = $soloResumen ? collect() : $this->delivery($desde, $hasta);
        $stock = $this->stock();
        $auditoria = $soloResumen ? collect() : $this->auditoria($desde, $hasta);
        $general = $libro->totales($desde, $hasta);
        $pollo = $libro->totales($desde, $hasta, 'POLLO_GALLINA');
        // La distribución separa el canal pedidos del mostrador para no contar ambos.
        $totalPedidos = $general['pedidos'];
        $polloGallina = ['ventas' => round($pollo['ventas'] - $pollo['pedidos'], 2), 'costos' => $pollo['costos']];
        $totalOtros = round($general['ventas'] - $totalPedidos - $polloGallina['ventas'], 2);
        $costoOtros = round($general['costos'] - $pollo['costos'], 2);
        $totalGastos = $general['gastos'];
        $gananciaBruta = $general['bruta'];
        $dineroCobrado = $general['cobros'];
        $dineroCobradoPedidos = round($dineroCobrado - $totalOtros - $polloGallina['ventas'], 2);
        $ventasGeneradas = $general['ventas'];
        $lineas = [];
        foreach ([
            'POLLO_GALLINA' => 'Pollo y gallina',
            'HUEVOS' => 'Huevos',
            'CONGELADO' => 'Congelados',
            'CONGELADOS_HUEVOS' => 'Otros históricos',
        ] as $codigo => $nombre) {
            $t = $libro->totales($desde, $hasta, $codigo);
            $lineas[] = [
                'codigo' => $codigo, 'nombre' => $nombre,
                'ventas' => $t['ventas'], 'costos' => $t['costos'],
                'ganancia' => $t['bruta'], 'gastos' => $t['gastos'],
            ];
        }

        return response()->json([
            'fecha_desde' => $desde,
            'fecha_hasta' => $hasta,
            'resumen' => [
                'ventas_generadas' => $ventasGeneradas,
                'ventas_pedidos' => $totalPedidos,
                'ventas_otros_productos' => $totalOtros,
                'ventas_pollo_gallina' => $polloGallina['ventas'],
                'costos_pollo_gallina' => $polloGallina['costos'],
                'costos_otros_productos' => $costoOtros,
                'costos_registrados' => $general['costos'],
                'ganancia_bruta' => $gananciaBruta,
                'gastos' => $totalGastos,
                'resultado_neto' => round($gananciaBruta - $totalGastos, 2),
                'dinero_cobrado' => $dineroCobrado,
                'cobrado_periodo' => $dineroCobrado,
                'cobrado_pedidos' => $dineroCobradoPedidos,
                'cobrado_otros_productos' => $totalOtros,
                'cobrado_pollo_gallina' => $polloGallina['ventas'],
                'cuentas_por_cobrar' => round((float) $cuentas->sum('saldo'), 2),
                'deuda_proveedores' => round((float) $proveedores->sum('pendiente'), 2),
                'valor_stock' => round((float) $stock->sum('valor_stock'), 2),
                'pedidos_registrados' => $pedidosRegistrados,
            ],
            'lineas_negocio' => $lineas,
            'ventas' => $soloResumen ? [] : $this->combinarVentas($ventasPedidos, $ventasOtros->concat($this->mostrador($libro, $desde, $hasta))),
            'stock' => $soloResumen ? [] : $stock->values(),
            'cuentas_cobrar' => $soloResumen ? [] : $cuentas->values(),
            'proveedores' => $soloResumen ? [] : $proveedores->values(),
            'delivery' => $delivery->values(),
            'gastos' => $gastos->values(),
            'auditoria' => $auditoria->values(),
        ]);
    }

    public function pdf(Request $request)
    {
        $vista = (string) $request->query('vista', 'resumen');
        $vistasPermitidas = ['resumen', 'ventas', 'stock', 'cobrar', 'proveedores', 'delivery', 'gastos', 'auditoria'];
        abort_unless(in_array($vista, $vistasPermitidas, true), 422, 'Tipo de reporte no valido.');

        $datos = $this->resumen($request)->getData(true);
        $titulos = [
            'resumen' => 'Resumen ejecutivo',
            'ventas' => 'Ventas y ganancias',
            +'Stock y lotes',
            'cobrar' => 'Cuentas por cobrar',
            +'Compras a proveedores',
            'delivery' => 'Rendimiento delivery',
            'gastos' => 'Gastos del periodo',
            'auditoria' => 'Auditoria financiera',
        ];

        return Pdf::loadView('pdf.reporte-general', [
            'vista' => $vista,
            'titulo' => $titulos[$vista],
            'datos' => $datos,
            'generadoEn' => Carbon::now('America/Lima')->format('d/m/Y H:i'),
            'empresa' => $this->configuracionEmpresaService->obtener(),
            'logoEmpresa' => $this->configuracionEmpresaService->logoDataUri(),
        ])
            ->setPaper('a4', 'landscape')
            ->download("reporte-{$vista}-{$datos['fecha_desde']}-{$datos['fecha_hasta']}.pdf");
    }

    private function ventasPedidos(string $desde, string $hasta): Collection
    {
        $pagos = DB::table('pedido_pagos')
            ->where('estado_pago', '<>', 'PENDIENTE')
            ->select('pedido_id')
            ->selectRaw('SUM(COALESCE(pago_parcial, 0)) as pagado')
            ->groupBy('pedido_id');

        return DB::table('pedidos as p')
            ->leftJoin('clientes as c', 'c.cliente_id', '=', 'p.cliente_id')
            ->leftJoin('pedido_estados as pe', 'pe.estado_id', '=', 'p.estado_id')
            ->leftJoinSub($pagos, 'pp', fn ($join) => $join->on('pp.pedido_id', '=', 'p.pedido_id'))
            ->whereIn('p.estado_id', [2, 6])
            ->whereBetween(DB::raw('DATE(COALESCE(p.fecha_hora_entrega,p.fecha_hora_creacion))'), [$desde, $hasta])
            ->select([
                'p.pedido_id',
                DB::raw('COALESCE(p.fecha_hora_entrega,p.fecha_hora_creacion) as fecha_hora_creacion'),
                'p.tipo_pedido',
                'p.mesa',
                'pe.nombre as estado',
                'c.nombres',
                'c.apellidos',
                'c.nombre_empresa',
            ])
            ->selectRaw("CASE WHEN p.estado_id IN (3, 5) THEN 0 ELSE COALESCE(p.total_entregado, p.total) END as total")
            ->selectRaw("LEAST(CASE WHEN p.estado_id IN (3, 5) THEN 0 ELSE COALESCE(p.total_entregado, p.total) END, COALESCE(pp.pagado, 0)) as pagado")
            ->orderByDesc('p.fecha_hora_creacion')
            ->get()
            ->map(function ($item) {
                $cliente = trim((string) ($item->nombre_empresa ?: ($item->nombres . ' ' . $item->apellidos)));
                $pagado = round((float) $item->pagado, 2);
                $total = round((float) $item->total, 2);

                return [
                    'id' => (int) $item->pedido_id,
                    'fecha' => $item->fecha_hora_creacion,
                    'origen' => 'PEDIDO',
                    'tipo' => $item->tipo_pedido ?: 'PEDIDO',
                    'cliente_producto' => $cliente !== '' ? $cliente : 'Cliente no registrado',
                    'detalle' => $item->mesa ? 'Mesa ' . $item->mesa : ($item->estado ?? 'Sin estado'),
                    'total' => $total,
                    'costo' => null,
                    'ganancia' => null,
                    'pagado' => $pagado,
                    'saldo' => round(max(0, $total - $pagado), 2),
                    'estado' => $item->estado ?? 'SIN ESTADO',
                ];
            });
    }

    private function ventasOtros(string $desde, string $hasta): Collection
    {
        $costos = DB::table('otros_productos_venta_lotes_consumos')
            ->select('venta_op_diaria_id')
            ->selectRaw('SUM(costo_total) as costo_total')
            ->groupBy('venta_op_diaria_id');

        // Respaldo para ventas antiguas creadas antes de guardar el lote consumido.
        $costoPromedioProducto = DB::table('compras_lote_detalle')
            ->select('producto_id')
            ->selectRaw("
                SUM(COALESCE(costo_total_compra, costo_kilo * COALESCE(cantidad_presentacion * factor_conversion, cantidad)))
                / NULLIF(SUM(COALESCE(cantidad_presentacion * factor_conversion, cantidad)), 0) as costo_unitario
            ")
            ->groupBy('producto_id');

        return DB::table('otros_productos_ventas_diarias as v')
            ->join('productos as p', 'p.producto_id', '=', 'v.producto_id')
            ->leftJoin('usuarios as u', 'u.usuario_id', '=', 'v.usuario_id')
            ->leftJoin('compras_lote_detalle as d', 'd.compra_lote_detalle_id', '=', 'v.compra_lote_detalle_id')
            ->leftJoinSub($costos, 'vc', fn ($join) => $join->on('vc.venta_op_diaria_id', '=', 'v.venta_op_diaria_id'))
            ->leftJoinSub($costoPromedioProducto, 'cp', fn ($join) => $join->on('cp.producto_id', '=', 'v.producto_id'))
            ->whereBetween(DB::raw('DATE(v.fecha_hora)'), [$desde, $hasta])
            ->where('v.estado', 'ACTIVA')->whereNull('v.anulado_en')->whereNull('v.pedido_id')
            ->select([
                'v.venta_op_diaria_id',
                'v.fecha_hora',
                'v.cantidad',
                'v.presentacion_venta',
                'v.total',
                'p.nombre as producto',
                'p.grupo_venta',
                'u.nombres',
                'u.apellidos',
            ])
            ->selectRaw("
                COALESCE(
                    vc.costo_total,
                    CASE
                        WHEN d.compra_lote_detalle_id IS NULL THEN NULL
                        WHEN p.grupo_venta = 'HUEVOS'
                            AND COALESCE(d.cantidad_presentacion * d.factor_conversion, 0) > 0
                        THEN v.cantidad * (COALESCE(d.costo_total_compra, 0) / (d.cantidad_presentacion * d.factor_conversion))
                        ELSE v.cantidad * COALESCE(d.costo_kilo, 0)
                    END,
                    v.cantidad * cp.costo_unitario,
                    0
                ) as costo
            ")
            ->orderByDesc('v.fecha_hora')
            ->get()
            ->map(function ($item) {
                $total = round((float) $item->total, 2);
                $costo = round((float) $item->costo, 2);

                return [
                    'id' => (int) $item->venta_op_diaria_id,
                    'fecha' => $item->fecha_hora,
                    'origen' => 'OTROS_PRODUCTOS',
                    'tipo' => $item->grupo_venta,
                    'cliente_producto' => $item->producto,
                    'detalle' => $this->numero($item->cantidad) . ' ' . ($item->presentacion_venta ?: 'unidad base'),
                    'total' => $total,
                    'costo' => $costo,
                    'ganancia' => round($total - $costo, 2),
                    'pagado' => $total,
                    'saldo' => 0,
                    'estado' => 'REGISTRADA',
                    'usuario' => trim((string) ($item->nombres . ' ' . $item->apellidos)),
                ];
            });
    }

    private function mostrador(FondosService $libro, string $desde, string $hasta): Collection
    {
        $filas = collect();
        foreach ($libro->fechas() as $fecha) {
            if ($fecha < $desde || $fecha > $hasta) {
                continue;
            }
            $p = $libro->totales($fecha, $fecha, 'POLLO_GALLINA');
            $monto = round($p['ventas'] - $p['pedidos'], 2);
            if ($monto > 0) {
                $filas->push([
                    'id' => (int) str_replace('-', '', $fecha), 'fecha' => $fecha.' 23:59:59',
                    'origen' => 'MOSTRADOR', 'tipo' => 'POLLO_GALLINA', 'cliente_producto' => 'Pollo + Gallina',
                    'detalle' => 'Mostrador del día', 'total' => $monto, 'costo' => $p['costos'],
                    'ganancia' => round($monto - $p['costos'], 2), 'pagado' => $monto, 'saldo' => 0,
                    'estado' => 'REGISTRADA', 'usuario' => 'Caja general',
                ]);
            }
        }
        return $filas;
    }

    private function combinarVentas(Collection $pedidos, Collection $otros): Collection
    {
        return $pedidos
            ->concat($otros)
            ->sortByDesc('fecha')
            ->values();
    }

    private function stock(): Collection
    {
        return DB::table('compras_lote_detalle as d')
            ->join('compras_lote as l', 'l.compra_lote_id', '=', 'd.compra_lote_id')
            ->join('productos as p', 'p.producto_id', '=', 'd.producto_id')
            ->select(['p.producto_id', 'p.nombre', 'p.grupo_venta'])
            ->selectRaw('SUM(d.cantidad) as stock')
            ->selectRaw('COUNT(DISTINCT CASE WHEN d.cantidad > 0 THEN l.compra_lote_id END) as lotes_abiertos')
            ->selectRaw("
                SUM(
                    d.cantidad * CASE
                        WHEN p.grupo_venta = 'HUEVOS'
                            AND COALESCE(d.cantidad_presentacion * d.factor_conversion, 0) > 0
                        THEN COALESCE(d.costo_total_compra / (d.cantidad_presentacion * d.factor_conversion), d.costo_kilo, 0)
                        ELSE COALESCE(d.costo_kilo, 0)
                    END
                ) as valor_stock
            ")
            ->groupBy('p.producto_id', 'p.nombre', 'p.grupo_venta')
            ->orderBy('p.grupo_venta')
            ->orderBy('p.nombre')
            ->get()
            ->map(fn ($item) => [
                'producto_id' => (int) $item->producto_id,
                'producto' => $item->nombre,
                'grupo' => $item->grupo_venta,
                +round((float) $item->stock, 2),
                'unidad' => $item->grupo_venta === 'HUEVOS' ? 'huevos' : 'kg',
                'lotes_abiertos' => (int) $item->lotes_abiertos,
                'valor_stock' => round((float) $item->valor_stock, 2),
                'alerta' => (float) $item->stock <= 5,
            ]);
    }

    private function cuentasPorCobrar(): Collection
    {
        $pagos = DB::table('pedido_pagos')
            ->where('estado_pago', '<>', 'PENDIENTE')
            ->select('pedido_id')
            ->selectRaw('SUM(COALESCE(pago_parcial, 0)) as pagado')
            ->groupBy('pedido_id');

        return DB::table('pedidos as p')
            ->leftJoin('clientes as c', 'c.cliente_id', '=', 'p.cliente_id')
            ->leftJoinSub($pagos, 'pp', fn ($join) => $join->on('pp.pedido_id', '=', 'p.pedido_id'))
            ->whereIn('p.estado_id', [2, 6])
            ->select(['c.cliente_id', 'c.nombres', 'c.apellidos', 'c.nombre_empresa', 'c.celular'])
            ->selectRaw('COUNT(p.pedido_id) as pedidos')
            ->selectRaw("SUM(CASE WHEN p.estado_id IN (3, 5) THEN 0 ELSE COALESCE(p.total_entregado, p.total) END) as total")
            ->selectRaw("SUM(LEAST(CASE WHEN p.estado_id IN (3, 5) THEN 0 ELSE COALESCE(p.total_entregado, p.total) END, COALESCE(pp.pagado, 0))) as pagado")
            ->selectRaw("SUM(GREATEST(CASE WHEN p.estado_id IN (3, 5) THEN 0 ELSE COALESCE(p.total_entregado, p.total) END - COALESCE(pp.pagado, 0), 0)) as saldo")
            ->selectRaw("MIN(CASE WHEN (CASE WHEN p.estado_id IN (3, 5) THEN 0 ELSE COALESCE(p.total_entregado, p.total) END) > COALESCE(pp.pagado, 0) THEN DATE(p.fecha_hora_creacion) END) as deuda_desde")
            ->groupBy('c.cliente_id', 'c.nombres', 'c.apellidos', 'c.nombre_empresa', 'c.celular')
            ->havingRaw('saldo > 0')
            ->orderByDesc('saldo')
            ->get()
            ->map(fn ($item) => [
                'cliente_id' => $item->cliente_id ? (int) $item->cliente_id : null,
                'cliente' => trim((string) ($item->nombre_empresa ?: ($item->nombres . ' ' . $item->apellidos))) ?: 'Cliente no registrado',
                'celular' => $item->celular,
                'pedidos' => (int) $item->pedidos,
                'total' => round((float) $item->total, 2),
                'pagado' => round((float) $item->pagado, 2),
                'saldo' => round((float) $item->saldo, 2),
                'deuda_desde' => $item->deuda_desde,
            ]);
    }

    private function proveedores(string $desde, string $hasta): Collection
    {
        $pagos = DB::table('pagos_proveedor_detalles')
            ->select('entrega_id')
            ->selectRaw('SUM(COALESCE(monto_entrega, 0)) as pagado')
            ->groupBy('entrega_id');

        return DB::table('entregas_proveedor as e')
            ->join('proveedores as p', 'p.proveedor_id', '=', 'e.proveedor_id')
            ->leftJoinSub($pagos, 'pp', fn ($join) => $join->on('pp.entrega_id', '=', 'e.entrega_id'))
            ->whereBetween(DB::raw('DATE(e.fecha_hora)'), [$desde, $hasta])
            ->select(['p.proveedor_id', 'p.nombres', 'p.apellidos', 'p.nombre_empresa', 'p.telefono'])
            ->selectRaw('COUNT(e.entrega_id) as entregas')
            ->selectRaw('SUM(e.costo_total) as compras')
            ->selectRaw("SUM(CASE WHEN UPPER(e.estado_pago) = 'PAGADO' THEN 0 ELSE GREATEST(e.costo_total - COALESCE(pp.pagado, 0), 0) END) as pendiente")
            ->selectRaw('MAX(e.fecha_hora) as ultima_entrega')
            ->groupBy('p.proveedor_id', 'p.nombres', 'p.apellidos', 'p.nombre_empresa', 'p.telefono')
            ->orderByDesc('compras')
            ->get()
            ->map(fn ($item) => [
                'proveedor_id' => (int) $item->proveedor_id,
                'proveedor' => trim((string) ($item->nombre_empresa ?: ($item->nombres . ' ' . $item->apellidos))),
                'telefono' => $item->telefono,
                'entregas' => (int) $item->entregas,
                'compras' => round((float) $item->compras, 2),
                'pendiente' => round((float) $item->pendiente, 2),
                'ultima_entrega' => $item->ultima_entrega,
            ]);
    }

    private function delivery(string $desde, string $hasta): Collection
    {
        return DB::table('pedidos as p')
            ->join('usuarios as u', 'u.usuario_id', '=', 'p.delivery_usuario_id')
            ->whereBetween(DB::raw('DATE(p.fecha_hora_creacion)'), [$desde, $hasta])
            ->select(['u.usuario_id', 'u.nombres', 'u.apellidos', 'u.telefono'])
            ->selectRaw('COUNT(p.pedido_id) as asignados')
            ->selectRaw('SUM(CASE WHEN p.estado_id = 2 THEN 1 ELSE 0 END) as entregados')
            ->selectRaw('SUM(CASE WHEN p.estado_id = 6 THEN 1 ELSE 0 END) as parciales')
            ->selectRaw('SUM(CASE WHEN p.estado_id = 5 THEN 1 ELSE 0 END) as no_entregados')
            ->selectRaw('SUM(CASE WHEN p.estado_id IN (2, 6) THEN COALESCE(p.total_entregado, p.total) ELSE 0 END) as total_entregado')
            ->selectRaw('AVG(CASE WHEN p.fecha_hora_entrega IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, p.fecha_hora_creacion, p.fecha_hora_entrega) END) as minutos_promedio')
            ->groupBy('u.usuario_id', 'u.nombres', 'u.apellidos', 'u.telefono')
            ->orderByDesc('entregados')
            ->get()
            ->map(fn ($item) => [
                'usuario_id' => (int) $item->usuario_id,
                'delivery' => trim((string) ($item->nombres . ' ' . $item->apellidos)),
                'telefono' => $item->telefono,
                'asignados' => (int) $item->asignados,
                'entregados' => (int) $item->entregados,
                'parciales' => (int) $item->parciales,
                'no_entregados' => (int) $item->no_entregados,
                'efectividad' => (int) $item->asignados > 0 ? round(((int) $item->entregados / (int) $item->asignados) * 100, 1) : 0,
                'total_entregado' => round((float) $item->total_entregado, 2),
                'minutos_promedio' => $item->minutos_promedio ? round((float) $item->minutos_promedio) : null,
            ]);
    }

    private function gastos(string $desde, string $hasta, ?int &$pagina = null, int $tamano = 15, ?int &$total = null): Collection
    {
        $consulta = DB::table('gastos as g')
            ->leftJoin('gasto_categorias as c', 'c.categoria_id', '=', 'g.categoria_id')
            ->leftJoin('usuarios as u', 'u.usuario_id', '=', 'g.usuario_id')
            ->whereBetween('g.fecha', [$desde, $hasta])
            ->select(['g.gasto_id', 'g.fecha', 'g.fondo', 'g.descripcion', 'g.monto', 'g.estado', 'g.nota', 'c.nombre as categoria', 'u.nombres', 'u.apellidos'])
            ->orderByDesc('g.fecha')
            ->orderByDesc('g.gasto_id');

        if ($pagina !== null) {
            $total = (clone $consulta)->count();
            $pagina = min(max(1, $pagina), max(1, (int) ceil($total / $tamano)));
            $consulta->forPage($pagina, $tamano);
        }

        return $consulta->get()
            ->map(fn ($item) => [
                'gasto_id' => (int) $item->gasto_id,
                'fecha' => $item->fecha,
                'fondo' => $item->fondo,
                'categoria' => $item->categoria ?: 'Sin categoria',
                'descripcion' => $item->descripcion,
                'monto' => round((float) $item->monto, 2),
                'estado' => $item->estado,
                'nota' => $item->nota,
                'usuario' => trim((string) ($item->nombres . ' ' . $item->apellidos)),
            ]);
    }

    private function auditoria(string $desde, string $hasta, ?int &$pagina = null, int $tamano = 15, ?int &$total = null): Collection
    {
        $consulta = DB::table('gasto_auditoria as a')
            ->leftJoin('usuarios as u', 'u.usuario_id', '=', 'a.usuario_id')
            ->whereBetween(DB::raw('DATE(a.creado_en)'), [$desde, $hasta])
            ->select(['a.auditoria_id', 'a.accion', 'a.entidad', 'a.entidad_id', 'a.fondo', 'a.descripcion', 'a.creado_en', 'u.nombres', 'u.apellidos'])
            ->orderByDesc('a.creado_en')
            ->orderByDesc('a.auditoria_id');

        if ($pagina !== null) {
            $total = (clone $consulta)->count();
            $pagina = min(max(1, $pagina), max(1, (int) ceil($total / $tamano)));
            $consulta->forPage($pagina, $tamano);
        }

        return $consulta->get()
            ->map(fn ($item) => [
                'auditoria_id' => (int) $item->auditoria_id,
                'fecha' => $item->creado_en,
                'accion' => $item->accion,
                'entidad' => $item->entidad,
                'entidad_id' => $item->entidad_id,
                'fondo' => $item->fondo,
                'descripcion' => $item->descripcion,
                'usuario' => trim((string) ($item->nombres . ' ' . $item->apellidos)) ?: 'Sistema',
            ]);
    }

    private function ventasPorDia(string $desde, string $hasta, FondosService $libro): Collection
    {
        $inicio = Carbon::parse($desde);
        $fin = Carbon::parse($hasta);
        $dias = min($inicio->diffInDays($fin) + 1, 31);

        return collect(range(0, $dias - 1))->map(function ($indice) use ($inicio, $libro) {
            $fecha = $inicio->copy()->addDays($indice)->toDateString();

            return [
                'fecha' => $fecha,
                'etiqueta' => Carbon::parse($fecha)->format('d/m'),
                'total' => $libro->totales($fecha, $fecha)['ventas'],
            ];
        });
    }

    private function productosMasVendidos(string $desde, string $hasta): Collection
    {
        return DB::table('otros_productos_ventas_diarias as v')
            ->join('productos as p', 'p.producto_id', '=', 'v.producto_id')
            ->whereBetween(DB::raw('DATE(v.fecha_hora)'), [$desde, $hasta])
            ->where('v.estado', 'ACTIVA')->whereNull('v.anulado_en')
            ->select(['p.nombre', 'p.grupo_venta'])
            ->selectRaw('SUM(v.cantidad) as cantidad')
            ->selectRaw('SUM(v.total) as total')
            ->groupBy('p.producto_id', 'p.nombre', 'p.grupo_venta')
            ->orderByDesc('total')
            ->limit(6)
            ->get()
            ->map(fn ($item) => [
                'producto' => $item->nombre,
                'grupo' => $item->grupo_venta,
                'cantidad' => round((float) $item->cantidad, 2),
                'total' => round((float) $item->total, 2),
            ]);
    }

    private function resolverRango(Request $request): array
    {
        $hoy = Carbon::now('America/Lima');
        $desde = Carbon::parse($request->query('fecha_desde', $hoy->copy()->startOfMonth()->toDateString()))->toDateString();
        $hasta = Carbon::parse($request->query('fecha_hasta', $hoy->copy()->endOfMonth()->toDateString()))->toDateString();

        return $desde <= $hasta ? [$desde, $hasta] : [$hasta, $desde];
    }

    private function numero(mixed $valor): string
    {
        return rtrim(rtrim(number_format((float) $valor, 2, '.', ''), '0'), '.');
    }
}
