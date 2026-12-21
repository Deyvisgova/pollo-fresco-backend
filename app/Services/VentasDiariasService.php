<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VentasDiariasService
{
    private const GRUPOS_PERMITIDOS = ['HUEVOS', 'CONGELADO'];

    /** @var array<string, bool> */
    private static array $columnasDisponibles = [];

    public function sincronizarPedido(int $pedidoId): void
    {
        $pedido = DB::table('pedidos')->where('pedido_id', $pedidoId)->first();
        if (! $pedido) {
            return;
        }

        if (in_array((int) $pedido->estado_id, [3, 5], true)) {
            $this->anularPedido($pedidoId, (int) $pedido->vendedor_usuario_id, (string) ($pedido->motivo_cancelacion ?: 'Pedido no entregado'));

            return;
        }

        $detalles = DB::table('pedido_detalle')
            ->where('pedido_id', $pedidoId)
            ->where(function ($query) {
                $query->whereNull('tipo_item')->orWhere('tipo_item', '<>', 'ENCARGO');
            })
            ->orderBy('pedido_detalle_id')
            ->get();
        if ((int) $pedido->estado_id === 6) {
            $detalles = $detalles
                ->map(function ($detalle) {
                    $cantidad = round((float) ($detalle->cantidad_entregada ?? 0), 4);
                    $detalle->cantidad = $cantidad;
                    $detalle->subtotal = round($cantidad * (float) $detalle->precio_unitario, 2);

                    if (! empty($detalle->factor_conversion) && (float) $detalle->factor_conversion > 0) {
                        $detalle->cantidad_presentacion = round($cantidad / (float) $detalle->factor_conversion, 4);
                    }

                    return $detalle;
                })
                ->filter(fn ($detalle) => (float) $detalle->cantidad > 0)
                ->values();
        }
        $this->sincronizarOrigen(
            'PEDIDO_DELIVERY',
            $pedidoId,
            null,
            (int) $pedido->vendedor_usuario_id,
            (string) $pedido->fecha_hora_creacion,
            $detalles,
            'pedido_detalle_id'
        );
    }

    public function sincronizarComprobante(int $ventaId): void
    {
        $venta = DB::table('ventas')->where('comprobante_venta_id', $ventaId)->first();
        if (! $venta || ! in_array($venta->tipo_comprobante, ['boleta', 'factura'], true)) {
            return;
        }
        if (($venta->estado_sunat ?? '') === 'ANULADO' || $venta->anulado_en) {
            $this->anularComprobante($ventaId, (int) $venta->usuario_id, (string) ($venta->motivo_anulacion ?: 'Comprobante anulado'));

            return;
        }

        // El comprobante de un pedido no genera una segunda venta diaria.
        if (! empty($venta->pedido_id)) {
            $this->sincronizarPedido((int) $venta->pedido_id);

            return;
        }

        $detalles = DB::table('venta_detalle')->where('comprobante_venta_id', $ventaId)->orderBy('comprobante_venta_detalle_id')->get();
        $this->sincronizarOrigen(
            $venta->tipo_comprobante === 'factura' ? 'FACTURA' : 'BOLETA',
            null,
            $ventaId,
            (int) $venta->usuario_id,
            Carbon::parse($venta->fecha_emision, 'America/Lima')->startOfDay()->toDateTimeString(),
            $detalles,
            'comprobante_venta_detalle_id'
        );
    }

    public function sincronizarFuentesDeFecha(string $fecha): void
    {
        DB::table('pedidos')
            ->whereDate('fecha_hora_creacion', $fecha)
            ->whereNotIn('estado_id', [3, 5])
            ->orderBy('pedido_id')
            ->pluck('pedido_id')
            ->each(fn ($id) => $this->sincronizarPedido((int) $id));

        DB::table('ventas')
            ->whereDate('fecha_emision', $fecha)
            ->whereNull('pedido_id')
            ->whereIn('tipo_comprobante', ['boleta', 'factura'])
            ->where(function ($query) {
                $query->whereNull('anulado_en')->where('estado_sunat', '!=', 'ANULADO');
            })
            ->orderBy('comprobante_venta_id')
            ->pluck('comprobante_venta_id')
            ->each(fn ($id) => $this->sincronizarComprobante((int) $id));
    }

    public function anularPedido(int $pedidoId, ?int $usuarioId, string $motivo): void
    {
        $this->anularOrigen('PEDIDO_DELIVERY', 'pedido_id', $pedidoId, $usuarioId, $motivo);
    }

    public function anularComprobante(int $ventaId, ?int $usuarioId, string $motivo): void
    {
        $venta = DB::table('ventas')->where('comprobante_venta_id', $ventaId)->first();
        if (! $venta) {
            return;
        }
        if (! empty($venta->pedido_id)) {
            $this->anularPedido((int) $venta->pedido_id, $usuarioId, $motivo);

            return;
        }
        $this->anularOrigen(
            $venta->tipo_comprobante === 'factura' ? 'FACTURA' : 'BOLETA',
            'comprobante_venta_id',
            $ventaId,
            $usuarioId,
            $motivo
        );
    }

    /**
     * Reserva el stock real de una venta en el mismo momento en que se registra.
     * Si la venta ya estaba reservada con la misma cantidad, no descuenta dos veces.
     */
    public function reservarStockVenta(int $ventaId, int $productoId, float $cantidadNecesaria, ?int $clasificacionHuevoId = null): array
    {
        $cantidadNecesaria = round($cantidadNecesaria, 4);
        $consumosActuales = DB::table('otros_productos_venta_lotes_consumos')
            ->where('venta_op_diaria_id', $ventaId)
            ->whereNull('revertido_en')
            ->lockForUpdate()
            ->get();

        if ($consumosActuales->isNotEmpty()) {
            $cantidadReservada = round((float) $consumosActuales->sum('cantidad'), 4);
            if (abs($cantidadReservada - $cantidadNecesaria) < 0.0001) {
                return $consumosActuales->map(fn ($consumo) => [
                    'compra_lote_detalle_id' => (int) $consumo->compra_lote_detalle_id,
                    'cantidad' => (float) $consumo->cantidad,
                    'costo_total' => (float) $consumo->costo_total,
                ])->all();
            }

            $this->restaurarStockDeVentas([$ventaId]);
        }

        $restante = $cantidadNecesaria;
        $consumos = [];
        $lotes = DB::table('compras_lote_detalle as cld')
            ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
            ->join('productos as p', 'p.producto_id', '=', 'cld.producto_id')
            ->where('cld.producto_id', $productoId)
            ->where('cld.cantidad', '>', 0)
            ->where('cl.estado', 'ABIERTO')
            ->when($this->columnaDisponible('compras_lote_detalle', 'clasificacion_huevo_id') && $clasificacionHuevoId !== null,
                fn ($query) => $query->where('cld.clasificacion_huevo_id', $clasificacionHuevoId))
            ->when($this->columnaDisponible('compras_lote_detalle', 'clasificacion_huevo_id') && $clasificacionHuevoId === null,
                fn ($query) => $query->whereNull('cld.clasificacion_huevo_id'))
            ->orderBy('cl.fecha_ingreso')
            ->orderBy('cld.compra_lote_detalle_id')
            ->lockForUpdate()
            ->get([
                'cld.compra_lote_detalle_id', 'cld.cantidad', 'cld.costo_kilo',
                $this->columnaDisponible('compras_lote_detalle', 'costo_total_compra') ? 'cld.costo_total_compra' : DB::raw('NULL as costo_total_compra'),
                $this->columnaDisponible('compras_lote_detalle', 'cantidad_presentacion') ? 'cld.cantidad_presentacion' : DB::raw('NULL as cantidad_presentacion'),
                $this->columnaDisponible('compras_lote_detalle', 'factor_conversion') ? 'cld.factor_conversion' : DB::raw('NULL as factor_conversion'),
                'p.nombre as producto_nombre', 'p.grupo_venta',
            ]);

        foreach ($lotes as $lote) {
            if ($restante <= 0.0001) {
                break;
            }

            $cantidadConsumida = min($restante, (float) $lote->cantidad);
            $costoUnitario = $this->costoUnitarioLote($lote);
            $costoTotal = round($cantidadConsumida * $costoUnitario, 2);

            DB::table('compras_lote_detalle')
                ->where('compra_lote_detalle_id', $lote->compra_lote_detalle_id)
                ->update(['cantidad' => round((float) $lote->cantidad - $cantidadConsumida, 4)]);

            DB::table('otros_productos_venta_lotes_consumos')->insert([
                'venta_op_diaria_id' => $ventaId,
                'compra_lote_detalle_id' => $lote->compra_lote_detalle_id,
                'cantidad' => $cantidadConsumida,
                'costo_unitario' => $costoUnitario,
                'costo_total' => $costoTotal,
                'creado_en' => now('America/Lima'),
                'revertido_en' => null,
            ]);

            $consumos[] = [
                'compra_lote_detalle_id' => (int) $lote->compra_lote_detalle_id,
                'cantidad' => $cantidadConsumida,
                'costo_total' => $costoTotal,
            ];
            $restante = round($restante - $cantidadConsumida, 4);
        }

        if ($restante > 0.0001) {
            $nombre = (string) ($lotes->first()->producto_nombre
                ?? DB::table('productos')->where('producto_id', $productoId)->value('nombre')
                ?? 'el producto');
            throw new \RuntimeException("Stock insuficiente para {$nombre}. La venta no fue registrada.");
        }

        return $consumos;
    }

    /** Devuelve al lote una reserva eliminada o modificada. */
    public function restaurarStockDeVentas(iterable $ventaIds, bool $conservarHistorial = false): void
    {
        $ids = collect($ventaIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }

        $consumos = DB::table('otros_productos_venta_lotes_consumos')
            ->whereIn('venta_op_diaria_id', $ids)
            ->whereNull('revertido_en')
            ->lockForUpdate()
            ->get();

        foreach ($consumos->groupBy('compra_lote_detalle_id') as $detalleId => $filas) {
            DB::table('compras_lote_detalle')
                ->where('compra_lote_detalle_id', $detalleId)
                ->increment('cantidad', round((float) $filas->sum('cantidad'), 4));
        }

        if ($conservarHistorial) {
            DB::table('otros_productos_venta_lotes_consumos')
                ->whereIn('venta_op_diaria_id', $ids)
                ->whereNull('revertido_en')
                ->update(['revertido_en' => now('America/Lima')]);

            return;
        }

        DB::table('otros_productos_venta_lotes_consumos')
            ->whereIn('venta_op_diaria_id', $ids)
            ->delete();
    }

    private function sincronizarOrigen(
        string $origen,
        ?int $pedidoId,
        ?int $comprobanteId,
        int $usuarioId,
        string $fechaHora,
        Collection $detalles,
        string $campoDetalleId
    ): void {
        DB::transaction(function () use ($origen, $pedidoId, $comprobanteId, $usuarioId, $fechaHora, $detalles, $campoDetalleId) {
            $consulta = DB::table('otros_productos_ventas_diarias')->where('origen', $origen);
            $pedidoId !== null
                ? $consulta->where('pedido_id', $pedidoId)
                : $consulta->where('comprobante_venta_id', $comprobanteId);
            $existentes = $consulta->lockForUpdate()->get();

            if ($existentes->contains(fn ($fila) => $fila->cerrado_en !== null && ($fila->estado ?? 'ACTIVA') === 'ACTIVA')) {
                return;
            }

            $idsAbiertos = $existentes->whereNull('cerrado_en')->pluck('venta_op_diaria_id');
            if ($idsAbiertos->isNotEmpty()) {
                $this->restaurarStockDeVentas($idsAbiertos);
                DB::table('otros_productos_ventas_diarias')->whereIn('venta_op_diaria_id', $idsAbiertos)->delete();
            }

            [$productosPorId, $productosPorNombre] = $this->indexarProductos($detalles);
            $filas = $detalles->map(fn ($detalle) => $this->convertirDetalle(
                $detalle,
                $campoDetalleId,
                $productosPorId,
                $productosPorNombre
            ))
                ->filter()
                ->values();
            $totalHuevos = round((float) $filas->where('grupo_venta', 'HUEVOS')->sum('total'), 2);
            $totalCongelados = round((float) $filas->where('grupo_venta', 'CONGELADO')->sum('total'), 2);
            $origenId = $pedidoId ?? $comprobanteId;

            foreach ($filas as $fila) {
                $ventaId = DB::table('otros_productos_ventas_diarias')->insertGetId([
                    'usuario_id' => $usuarioId,
                    'pedido_id' => $pedidoId,
                    'comprobante_venta_id' => $comprobanteId,
                    'origen' => $origen,
                    'origen_detalle_id' => $fila['detalle_id'],
                    'origen_clave' => "{$origen}:{$origenId}:{$fila['detalle_id']}",
                    'estado' => 'ACTIVA',
                    'producto_id' => $fila['producto_id'],
                    'clasificacion_huevo_id' => $fila['clasificacion_huevo_id'],
                    'compra_lote_detalle_id' => null,
                    'cantidad' => $fila['cantidad'],
                    'presentacion_venta' => $fila['presentacion_venta'],
                    'cantidad_presentacion' => $fila['cantidad_presentacion'],
                    'factor_conversion' => $fila['factor_conversion'],
                    'precio' => $fila['precio'],
                    'fecha_hora' => Carbon::parse($fechaHora, 'America/Lima')->format('Y-m-d H:i:s'),
                    'total' => $fila['total'],
                    'total_huevos' => $totalHuevos,
                    'total_congelados' => $totalCongelados,
                    'cerrado_en' => null,
                    'creado_en' => now('America/Lima'),
                ]);
                $consumos = $this->reservarStockVenta(
                    $ventaId,
                    (int) $fila['producto_id'],
                    (float) $fila['cantidad'],
                    $fila['clasificacion_huevo_id']
                );
                DB::table('otros_productos_ventas_diarias')
                    ->where('venta_op_diaria_id', $ventaId)
                    ->update(['compra_lote_detalle_id' => $consumos[0]['compra_lote_detalle_id'] ?? null]);
            }
        });
    }

    private function convertirDetalle(
        object $detalle,
        string $campoDetalleId,
        Collection $productosPorId,
        Collection $productosPorNombre
    ): ?array {
        $producto = ! empty($detalle->producto_id)
            ? $productosPorId->get((int) $detalle->producto_id)
            : null;

        if (! $producto) {
            $nombre = $this->normalizarNombreProducto((string) $detalle->descripcion);
            $producto = $productosPorNombre->get($nombre);
        }
        if (! $producto || ! in_array($producto->grupo_venta, self::GRUPOS_PERMITIDOS, true)) {
            return null;
        }

        $cantidad = round((float) $detalle->cantidad, 2);
        $total = round((float) ($detalle->subtotal ?? $detalle->total_linea ?? ($cantidad * (float) $detalle->precio_unitario)), 2);
        $precio = $producto->grupo_venta === 'HUEVOS'
            ? $total
            : round((float) $detalle->precio_unitario, 2);

        return [
            'detalle_id' => (int) $detalle->{$campoDetalleId},
            'producto_id' => (int) $producto->producto_id,
            'grupo_venta' => $producto->grupo_venta,
            'clasificacion_huevo_id' => $producto->grupo_venta === 'HUEVOS' && ! empty($detalle->clasificacion_huevo_id)
                ? (int) $detalle->clasificacion_huevo_id
                : null,
            'cantidad' => $cantidad,
            'precio' => $precio,
            'total' => $total,
            'presentacion_venta' => $producto->grupo_venta === 'HUEVOS' ? ($detalle->presentacion_venta ?: 'UNIDAD') : null,
            'cantidad_presentacion' => $producto->grupo_venta === 'HUEVOS' ? (float) ($detalle->cantidad_presentacion ?: $cantidad) : null,
            'factor_conversion' => $producto->grupo_venta === 'HUEVOS' ? (float) ($detalle->factor_conversion ?: 1) : null,
        ];
    }

    /**
     * Carga todos los productos de los detalles en una sola consulta para evitar N+1.
     *
     * @return array{0: Collection, 1: Collection}
     */
    private function indexarProductos(Collection $detalles): array
    {
        $ids = $detalles->pluck('producto_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $nombres = $detalles
            ->pluck('descripcion')
            ->map(fn ($nombre) => $this->normalizarNombreProducto((string) $nombre))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty() && $nombres->isEmpty()) {
            return [collect(), collect()];
        }

        $consulta = DB::table('productos');
        $consulta->where(function ($query) use ($ids, $nombres) {
            if ($ids->isNotEmpty()) {
                $query->whereIn('producto_id', $ids);
            }

            if ($nombres->isNotEmpty()) {
                $metodo = $ids->isNotEmpty() ? 'orWhereIn' : 'whereIn';
                $query->{$metodo}(DB::raw('LOWER(nombre)'), $nombres);
            }
        });

        $productos = $consulta->get();

        return [
            $productos->keyBy(fn ($producto) => (int) $producto->producto_id),
            $productos->keyBy(fn ($producto) => mb_strtolower(trim((string) $producto->nombre))),
        ];
    }

    private function normalizarNombreProducto(string $nombre): string
    {
        $sinPresentacion = preg_replace('/\s*\([^)]*\)\s*$/u', '', $nombre);

        return mb_strtolower(trim((string) $sinPresentacion));
    }

    private function columnaDisponible(string $tabla, string $columna): bool
    {
        $clave = $tabla.'.'.$columna;

        return self::$columnasDisponibles[$clave]
            ??= Schema::hasColumn($tabla, $columna);
    }

    private function anularOrigen(string $origen, string $campoId, int $id, ?int $usuarioId, string $motivo): void
    {
        DB::transaction(function () use ($origen, $campoId, $id, $usuarioId, $motivo) {
            $filas = DB::table('otros_productos_ventas_diarias')
                ->where('origen', $origen)
                ->where($campoId, $id)
                ->where('estado', 'ACTIVA')
                ->lockForUpdate()
                ->get();

            foreach ($filas as $fila) {
                if ($fila->cerrado_en === null) {
                    $this->restaurarStockDeVentas([$fila->venta_op_diaria_id]);
                    DB::table('otros_productos_ventas_diarias')->where('venta_op_diaria_id', $fila->venta_op_diaria_id)->delete();

                    continue;
                }
                $this->restaurarStockDeVentas([$fila->venta_op_diaria_id], true);
                DB::table('otros_productos_ventas_diarias')
                    ->where('venta_op_diaria_id', $fila->venta_op_diaria_id)
                    ->update([
                        'estado' => 'ANULADA',
                        'anulado_en' => now('America/Lima'),
                        'anulado_por' => $usuarioId,
                        'motivo_anulacion' => mb_substr(trim($motivo), 0, 250),
                    ]);
            }
        });
    }

    private function costoUnitarioLote(object $lote): float
    {
        if (($lote->grupo_venta ?? '') === 'HUEVOS') {
            $cantidadOriginal = (float) ($lote->cantidad_presentacion ?? 0) * (float) ($lote->factor_conversion ?? 0);
            $costoTotal = (float) ($lote->costo_total_compra ?? 0);
            if ($cantidadOriginal > 0 && $costoTotal > 0) {
                return round($costoTotal / $cantidadOriginal, 6);
            }
        }

        return round((float) ($lote->costo_kilo ?? 0), 6);
    }
}
