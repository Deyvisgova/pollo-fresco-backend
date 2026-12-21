<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class FondosService
{
    public const NOMBRES = [
        'GENERAL' => 'General',
        'POLLO_GALLINA' => 'Pollo + Gallina',
        'HUEVOS' => 'Huevos',
        'CONGELADO' => 'Congelados',
        'CONGELADOS_HUEVOS' => 'Otros históricos',
    ];

    // El libro diario trabaja en céntimos. Solo la respuesta pública usa soles.
    private array $dias = [];

    private array $cuadres = [];

    private array $cerrados = [];

    private const POLLO = 'POLLO_GALLINA';

    private function sumar(string $fecha, string $fondo, string $campo, $valor): void
    {
        $this->dias[$fecha][$fondo][$campo] = ($this->dias[$fecha][$fondo][$campo] ?? 0) + (int) round($valor * 100);
    }

    public function cargar(string $desde, string $hasta): self
    {
        $this->dias = $this->cuadres = $this->cerrados = [];
        $rango = [$desde, $hasta];
        $horas = [$desde.' 00:00:00', $hasta.' 23:59:59'];
        foreach (DB::table('gastos')->where('estado', 'ACTIVO')->whereBetween('fecha', $rango)->get() as $r) {
            $this->sumar($r->fecha, $r->fondo, 'gastos', $r->monto);
        }
        foreach (DB::table('entregas_proveedor')->whereBetween('fecha_hora', $horas)
            ->whereRaw("UPPER(tipo) REGEXP 'POLLO|GALLINA'")
            ->selectRaw('DATE(fecha_hora) fecha, SUM(costo_total) monto')->groupByRaw('DATE(fecha_hora)')->get() as $r) {
            $this->sumar($r->fecha, self::POLLO, 'costos', $r->monto);
            $this->sumar($r->fecha, self::POLLO, 'compras', $r->monto);
        }
        // Las entregas antiguas pagadas sin detalle no se vuelven a reservar.
        // Los nuevos abonos reducen la reserva en su fecha, sin tocar la utilidad.
        $detalles = DB::table('pagos_proveedor_detalles as dp')
            ->join('entregas_proveedor as e', 'e.entrega_id', 'dp.entrega_id')
            ->join('pagos_proveedor as pp', 'pp.pago_id', 'dp.pago_id')
            ->whereRaw("UPPER(e.tipo) REGEXP 'POLLO|GALLINA'");
        foreach ((clone $detalles)->whereBetween('pp.creado_en', $horas)
            ->selectRaw('DATE(pp.creado_en) fecha, DATE(e.fecha_hora) entrega, dp.monto_entrega monto')->get() as $p) {
            $this->sumar($p->fecha, self::POLLO, 'pagado', $p->monto);
            if ($p->entrega >= '2027-01-01' || $p->fecha < '2027-01-01') {
                $this->sumar($p->fecha, self::POLLO, 'liberado', $p->monto);
            }
        }
        foreach (DB::table('entregas_proveedor')->whereBetween('fecha_hora', $horas)
            ->where('estado_pago', 'PAGADO')->whereRaw("UPPER(tipo) REGEXP 'POLLO|GALLINA'")
            ->whereNotIn('entrega_id', $detalles->select('dp.entrega_id'))
            ->selectRaw('DATE(fecha_hora) fecha, SUM(costo_total) monto')->groupByRaw('DATE(fecha_hora)')->get() as $r) {
            $this->sumar($r->fecha, self::POLLO, 'liberado', $r->monto);
        }
        foreach (DB::table('compras_lote_detalle as d')->join('compras_lote as l', 'l.compra_lote_id', 'd.compra_lote_id')
            ->join('productos as p', 'p.producto_id', 'd.producto_id')->whereIn('p.grupo_venta', ['HUEVOS', 'CONGELADO'])
            ->whereBetween('l.fecha_ingreso', $rango)
            ->selectRaw('l.fecha_ingreso fecha, p.grupo_venta fondo, SUM(COALESCE(d.costo_total_compra,d.costo_kilo*d.cantidad)) monto')
            ->groupBy('l.fecha_ingreso', 'p.grupo_venta')->get() as $r) {
            $this->sumar(substr($r->fecha, 0, 10), $r->fondo, 'compras', $r->monto);
        }
        $this->ventas($horas);
        foreach (DB::table('ventas_pollo_gallina_diarias')->whereBetween('fecha', $rango)->get() as $r) {
            $this->contado($r->fecha, self::POLLO, $r->venta_pollo + $r->venta_gallina);
        }
        foreach (DB::table('gasto_cuadres')->whereBetween('fecha', $rango)->get() as $r) {
            $this->cuadres[$r->fecha] = $r;
            $this->sumar($r->fecha, self::POLLO, 'ventas', $r->mostrador);
            $this->sumar($r->fecha, self::POLLO, 'cobros', $r->mostrador);
            $this->sumar($r->fecha, self::POLLO, 'mostrador', $r->mostrador);
        }
        // Un cambio posterior en inventario o pedidos no debe reescribir un cierre.
        foreach (DB::table('gasto_cierres_mensuales')->whereNotNull('resumen_json')
            ->where('fecha_hasta', '>=', $desde)->where('fecha_desde', '<=', $hasta)->get() as $c) {
            $this->cerrados[$c->periodo] = true;
            foreach (array_keys($this->dias) as $dia) {
                if (str_starts_with($dia, $c->periodo)) {
                    unset($this->dias[$dia]);
                }
            }
            foreach (json_decode($c->resumen_json, true, 512, JSON_THROW_ON_ERROR)['dias'] as $fecha => $datos) {
                if ($fecha >= $desde && $fecha <= $hasta) {
                    $this->dias[$fecha] = $datos;
                }
            }
        }
        krsort($this->dias);

        return $this;
    }

    private function contado(string $fecha, string $fondo, $importe): void
    {
        $this->sumar($fecha, $fondo, 'ventas', $importe);
        $this->sumar($fecha, $fondo, 'cobros', $importe);
    }

    private function ventas(array $horas): void
    {
        // Los pedidos se reconocen al entregar. Su comprobante no crea otra venta.
        $consumos = DB::table('otros_productos_venta_lotes_consumos')->whereNull('revertido_en')
            ->selectRaw('venta_op_diaria_id, SUM(costo_total) costo')->groupBy('venta_op_diaria_id');
        $ventas = DB::table('otros_productos_ventas_diarias as v')
            ->join('productos as p', 'p.producto_id', 'v.producto_id')
            ->leftJoin('compras_lote_detalle as d', 'd.compra_lote_detalle_id', 'v.compra_lote_detalle_id')
            ->leftJoinSub($consumos, 'c', 'c.venta_op_diaria_id', '=', 'v.venta_op_diaria_id')
            ->leftJoin('pedidos as pe', 'pe.pedido_id', 'v.pedido_id')
            ->where('v.estado', 'ACTIVA')->whereNull('v.anulado_en')
            ->whereIn('p.grupo_venta', ['HUEVOS', 'CONGELADO'])
            ->where(fn ($q) => $q->whereNull('v.pedido_id')->orWhereIn('pe.estado_id', [2, 6]))
            ->whereBetween(DB::raw('COALESCE(pe.fecha_hora_entrega,v.fecha_hora)'), $horas)
            ->selectRaw("DATE(COALESCE(pe.fecha_hora_entrega,v.fecha_hora)) fecha, p.grupo_venta fondo, v.total, v.pedido_id,
                COALESCE(c.costo, v.cantidad * COALESCE(CASE WHEN p.grupo_venta='HUEVOS'
                THEN d.costo_total_compra/NULLIF(d.cantidad_presentacion*d.factor_conversion,0) END,d.costo_kilo),0) costo")->get();
        foreach ($ventas as $v) {
            $this->sumar($v->fecha, $v->fondo, 'costos', $v->costo);
            if (! $v->pedido_id) {
                $this->contado($v->fecha, $v->fondo, $v->total);
            }
        }

        $pedidos = DB::table('pedidos as pe')->whereIn('pe.estado_id', [2, 6])
            ->where(function ($q) use ($horas) {
                $q->whereBetween(DB::raw('COALESCE(pe.fecha_hora_entrega,pe.fecha_hora_creacion)'), $horas)
                    ->orWhereIn('pe.pedido_id', DB::table('pedido_pagos')->whereBetween('fecha_hora', $horas)->select('pedido_id'));
            })
            ->join('pedido_detalle as d', 'd.pedido_id', 'pe.pedido_id')
            ->leftJoin('productos as p', 'p.producto_id', 'd.producto_id')
            ->selectRaw("pe.pedido_id, DATE(COALESCE(pe.fecha_hora_entrega,pe.fecha_hora_creacion)) fecha,
                CASE WHEN d.tipo_item='ENCARGO' THEN 'ENCARGO' ELSE COALESCE(p.grupo_venta,'POLLO_GALLINA') END fondo,
                CASE WHEN pe.estado_id=6 THEN ROUND(d.cantidad_entregada*d.precio_unitario,2) ELSE d.subtotal END monto")
            ->orderBy('d.pedido_detalle_id')->get()->groupBy('pedido_id');
        $pagos = DB::table('pedido_pagos')->where('estado_pago', '<>', 'PENDIENTE')
            ->whereIn('pedido_id', $pedidos->keys())->where('fecha_hora', '<=', $horas[1])
            ->orderBy('fecha_hora')->orderBy('pedido_pago_id')->get()->groupBy('pedido_id');
        foreach ($pedidos as $id => $lineas) {
            $partes = [];
            foreach ($lineas as $r) {
                $partes[$r->fondo] = ($partes[$r->fondo] ?? 0) + (int) round($r->monto * 100);
                if ($r->fondo !== 'ENCARGO' && $r->fecha >= substr($horas[0], 0, 10) && $r->fecha <= substr($horas[1], 0, 10)) {
                    $this->sumar($r->fecha, $r->fondo, 'ventas', $r->monto);
                    $this->sumar($r->fecha, $r->fondo, 'pedidos', $r->monto);
                }
            }
            $total = array_sum($partes);
            if ($total <= 0) {
                continue;
            }
            $cobrado = 0;
            $anterior = [];
            foreach ($pagos[$id] ?? [] as $p) {
                $cobrado = min($total, $cobrado + (int) round($p->pago_parcial * 100));
                $base = $asignado = 0;
                foreach ($partes as $fondo => $importe) {
                    $base += $importe;
                    $hasta = (int) round($cobrado * $base / $total);
                    $actual = $hasta - $asignado;
                    $asignado = $hasta;
                    $incremento = $actual - ($anterior[$fondo] ?? 0);
                    if ($p->fecha_hora >= $horas[0]) {
                        $this->sumar(substr($p->fecha_hora, 0, 10), $fondo === 'ENCARGO' ? 'GENERAL' : $fondo,
                            $fondo === 'ENCARGO' ? 'encargos' : 'cobros', $incremento / 100);
                    }
                    $anterior[$fondo] = $actual;
                }
            }
        }
    }

    public function fechas(): array
    {
        return array_keys($this->dias);
    }

    public function totales(string $desde, string $hasta, string $codigo = 'GENERAL'): array
    {
        $s = array_fill_keys(['ventas', 'cobros', 'compras', 'costos', 'gastos', 'pagado', 'liberado', 'encargos', 'mostrador', 'pedidos'], 0);
        $dias = $desde === $hasta ? [$desde => $this->dias[$desde] ?? []] : $this->dias;
        foreach ($dias as $fecha => $fondos) {
            if ($fecha < $desde || $fecha > $hasta) {
                continue;
            }
            foreach ($fondos as $fondo => $campos) {
                if ($codigo !== 'GENERAL' && $codigo !== $fondo) {
                    continue;
                }
                foreach ($campos as $campo => $valor) {
                    if (array_key_exists($campo, $s)) {
                        $s[$campo] += $valor;
                    }
                }
            }
        }
        $s['bruta'] = $s['ventas'] - $s['costos'];
        $s['ganancia'] = $s['bruta'] - $s['gastos'];
        $s['saldo_periodo'] = $s['cobros'] - $s['compras'] - $s['gastos'];
        $s['conocido'] = $s['cobros'] - $s['mostrador'] + $s['encargos'];

        return array_map(fn ($valor) => $valor / 100, $s);
    }

    public function cuadre(string $fecha): array
    {
        $dia = $this->totales($fecha, $fecha);
        $registro = $this->cuadres[$fecha] ?? null;

        return [
            'fecha' => $fecha, 'version' => $registro->version ?? 0,
            'total' => isset($registro) ? round((float) $registro->mostrador + $dia['conocido'], 2) : null,
            'mostrador' => (float) ($registro->mostrador ?? 0),
            'nota' => $registro->nota ?? '', 'conocido' => $dia['conocido'],
            'ventas' => $dia['ventas'] - $dia['mostrador'], 'costos' => $dia['costos'],
            'gastos' => $dia['gastos'], 'reserva' => $this->totales($fecha, $fecha, self::POLLO)['costos'],
            'cerrado' => isset($this->cerrados[substr($fecha, 0, 7)]),
        ];
    }

    public function resumen(string $desde, string $hasta, string $corte): array
    {
        $inicio = substr($corte, 0, 4).'-01-01';
        $base = min('2027-01-01', $inicio);
        $fondos = [];
        foreach (self::NOMBRES as $codigo => $nombre) {
            $periodo = $this->totales($desde, $hasta, $codigo);
            $anual = $this->totales($inicio, $corte, $codigo);
            $acumulado = $this->totales($base, $corte, $codigo);
            if ($codigo === 'CONGELADOS_HUEVOS' && ! array_filter($periodo) && ! array_filter($acumulado)) {
                continue;
            }
            $fondos[$codigo] = $periodo + [
                'nombre' => $nombre, 'codigo' => $codigo,
                'saldo_disponible' => $acumulado['saldo_periodo'],
                'dia' => $this->totales($corte, $corte, $codigo)['ganancia'],
                'mes' => $this->totales(substr($corte, 0, 7).'-01', $corte, $codigo)['ganancia'],
                'anio' => $anual['ganancia'], 'acumulada' => $acumulado['ganancia'],
            ];
        }
        $pollo = $this->totales($base, $corte, self::POLLO);
        $diario = [];
        foreach ($this->dias as $fecha => $fila) {
            if ($fecha >= $desde && $fecha <= $hasta) {
                $detalles = [];
                foreach (array_keys($fondos) as $codigo) {
                    $detalles[$codigo] = $this->totales($fecha, $fecha, $codigo);
                }
                $diario[] = ['fecha' => $fecha, 'fondos' => $detalles, 'cuadrado' => isset($this->cuadres[$fecha]),
                    'diferencia' => isset($this->cuadres[$fecha]) ? round($this->cuadres[$fecha]->total - $detalles['GENERAL']['conocido'] - $detalles['GENERAL']['mostrador'], 2) : 0];
            }
        }

        return [
            'corte' => $corte, 'fondos' => $fondos, 'diario' => $diario,
            'reserva' => round($pollo['compras'] - $pollo['liberado'], 2),
        ];
    }

    public function cierre(string $desde, string $hasta): array
    {
        $resumen = $this->resumen($desde, $hasta, $hasta);
        unset($resumen['diario']);
        $resumen['dias'] = array_filter($this->dias, fn ($fecha) => $fecha >= $desde && $fecha <= $hasta, ARRAY_FILTER_USE_KEY);

        return $resumen;
    }
}
