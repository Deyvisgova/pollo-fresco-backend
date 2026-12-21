<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\PedidoPago;
use App\Models\User;
use App\Services\VentasDiariasService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PedidoDeliveryController extends Controller
{
    public function __construct(private readonly VentasDiariasService $ventasDiarias)
    {
    }
    /**
     * Lista pedidos delivery con filtros para vendedor o repartidor.
     */
    public function index(Request $request)
    {
        $rolVista = $request->query('rol', 'vendedor');
        $usuario = $request->user();

        if ($usuario?->role === 'delivery') {
            $rolVista = 'delivery';
        } elseif (in_array($usuario?->role, ['vendor', 'cashier'], true)) {
            $rolVista = 'vendedor';
        }

        $query = Pedido::query()
            ->with(['cliente', 'detalles', 'pagos', 'delivery:usuario_id,rol_id,roles_permitidos,nombres,apellidos', 'vendedor:usuario_id,rol_id,roles_permitidos,nombres,apellidos'])
            ->orderByDesc('pedido_id');

        if ($rolVista === 'supervision' && $usuario?->role === 'admin') {
            $inicio = now('America/Lima')->startOfDay();
            $fin = $inicio->copy()->addDay();

            $query->where('tipo_pedido', 'DELIVERY')
                ->where(function ($entregas) use ($inicio, $fin) {
                    $entregas->whereIn('estado_id', [1, 3, 5])
                        ->orWhere(function ($realizadas) use ($inicio, $fin) {
                            $realizadas->whereIn('estado_id', [2, 6])
                                ->where(function ($fecha) use ($inicio, $fin) {
                                    $fecha->where('fecha_hora_entrega', '>=', $inicio)
                                        ->where('fecha_hora_entrega', '<', $fin)
                                        ->orWhere(function ($sinFechaEntrega) use ($inicio, $fin) {
                                            $sinFechaEntrega->whereNull('fecha_hora_entrega')
                                                ->where('fecha_hora_creacion', '>=', $inicio)
                                                ->where('fecha_hora_creacion', '<', $fin);
                                        });
                                });
                        });
                });
        } elseif ($rolVista === 'delivery') {
            $hoy = now('America/Lima')->toDateString();
            $query
                ->where('tipo_pedido', 'DELIVERY')
                ->where(function ($subquery) use ($hoy) {
                    $subquery
                        ->whereDate('fecha_hora_creacion', $hoy)
                        ->orWhereIn('estado_id', [1, 5, 6]);
                });

            if ($usuario?->role === 'delivery') {
                $query->where(function ($subquery) use ($usuario) {
                    $subquery
                        ->whereNull('delivery_usuario_id')
                        ->orWhere('delivery_usuario_id', $usuario->id);
                });
            }
        } elseif ($rolVista === 'vendedor' && in_array($usuario?->role, ['vendor', 'cashier'], true)) {
            $query
                ->where('vendedor_usuario_id', $usuario->id)
                ->where(fn ($pedidos) => $pedidos
                    ->where('tipo_pedido', 'MESA')
                    ->orWhereDate('fecha_hora_creacion', now('America/Lima')->toDateString()));
        }

        $pedidos = $this->anexarResumenPagos($query->get());

        return response()->json($pedidos);
    }

    /**
     * Crea un pedido con estado pendiente por defecto.
     */
    public function store(Request $request)
    {
        if ($this->usuarioEsDelivery($request->user())) {
            return response()->json(['message' => 'El rol delivery no puede registrar pedidos.'], 403);
        }

        $payload = $request->validate([
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,cliente_id'],
            'cliente_nuevo' => ['nullable', 'array'],
            'cliente_nuevo.nombres' => ['required_without:cliente_id', 'string', 'max:80'],
            'cliente_nuevo.apellidos' => ['nullable', 'string', 'max:80'],
            'cliente_nuevo.celular' => ['nullable', 'string', 'max:15'],
            'cliente_nuevo.direccion' => ['nullable', 'string', 'max:200'],
            'delivery_usuario_id' => ['nullable', 'integer', 'exists:usuarios,usuario_id'],
            'tipo_pedido' => ['nullable', Rule::in(['MESA', 'DELIVERY'])],
            'tipo_operacion' => ['nullable', Rule::in(['VENTA', 'ENCARGO'])],
            // Mesa identifica una venta fiada; no representa una mesa fisica ni requiere numero.
            'mesa' => ['nullable', 'string', 'max:50'],
            'fecha_hora_creacion' => ['required', 'date'],
            'detalles' => ['required', 'array', 'min:1'],
            'detalles.*.cantidad' => ['required', 'numeric', 'min:0.01'],
            'detalles.*.producto_id' => ['nullable', 'integer', 'exists:productos,producto_id'],
            'detalles.*.tipo_item' => ['nullable', Rule::in(['PROPIO', 'ENCARGO'])],
            'detalles.*.clasificacion_huevo_id' => ['nullable', 'integer', 'exists:clasificaciones_huevo,clasificacion_huevo_id'],
            'detalles.*.unidad' => ['required', 'string', 'max:11'],
            'detalles.*.descripcion' => ['required', 'string', 'max:120'],
            'detalles.*.precio_unitario' => ['required', 'numeric', 'min:0'],
            'detalles.*.presentacion_venta' => ['nullable', 'string', 'max:30'],
            'detalles.*.cantidad_presentacion' => ['nullable', 'numeric', 'min:0.01'],
            'detalles.*.factor_conversion' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        if (($payload['tipo_pedido'] ?? 'DELIVERY') !== 'MESA' && ! empty($payload['delivery_usuario_id'])) {
            $deliveryUsuario = User::query()->find((int) $payload['delivery_usuario_id']);
            if (
                ! $deliveryUsuario
                || ! $deliveryUsuario->activo
                || ! in_array(3, $deliveryUsuario->rolesPermitidosIds(), true)
            ) {
                return response()->json([
                    'message' => 'El usuario asignado debe estar activo y tener permiso delivery.',
                ], 422);
            }
        }

        $productos = DB::table('productos')
            ->whereIn('producto_id', collect($payload['detalles'])->pluck('producto_id')->filter()->values())
            ->get()
            ->keyBy('producto_id');
        foreach ($payload['detalles'] as $indice => $detalle) {
            $tipoItem = $detalle['tipo_item'] ?? 'PROPIO';
            if ($tipoItem === 'ENCARGO') {
                if (! empty($detalle['producto_id'])) {
                    return response()->json([
                        'message' => 'Una línea de encargo debe registrarse sin seleccionar productos del catálogo.',
                    ], 422);
                }
                $payload['detalles'][$indice]['producto_id'] = null;
                $payload['detalles'][$indice]['clasificacion_huevo_id'] = null;
                $payload['detalles'][$indice]['presentacion_venta'] = null;
                $payload['detalles'][$indice]['cantidad_presentacion'] = null;
                $payload['detalles'][$indice]['factor_conversion'] = null;
                continue;
            }

            $producto = ! empty($detalle['producto_id']) ? $productos->get((int) $detalle['producto_id']) : null;
            if (($producto->grupo_venta ?? '') === 'CONGELADO') {
                if ($producto->precio_venta_kg === null) {
                    return response()->json(['message' => 'Configura primero el precio fijo por kg de cada congelado.'], 422);
                }
                $payload['detalles'][$indice]['precio_unitario'] = (float) $producto->precio_venta_kg;
            }
            if (($producto->grupo_venta ?? '') !== 'HUEVOS') {
                continue;
            }

            $clasificacionId = (int) ($detalle['clasificacion_huevo_id'] ?? 0);
            if ($clasificacionId <= 0 || ! DB::table('clasificaciones_huevo')
                ->where('clasificacion_huevo_id', $clasificacionId)
                ->where('producto_id', (int) $producto->producto_id)
                ->where('activo', 1)
                ->exists()) {
                return response()->json(['message' => 'Cada línea de huevos debe tener un tamaño válido.'], 422);
            }
            $precioActual = $this->precioActualHuevo(
                (int) $producto->producto_id,
                $clasificacionId,
                strtoupper((string) ($detalle['presentacion_venta'] ?? 'UNIDAD'))
            );
            if ($precioActual !== null) {
                // El pedido guarda cantidad base en huevos; convertir el precio
                // de la presentación a precio unitario por huevo.
                $payload['detalles'][$indice]['precio_unitario'] = $precioActual / $this->factorPresentacionHuevo(
                    strtoupper((string) ($detalle['presentacion_venta'] ?? 'UNIDAD'))
                );
            }
        }

        $esMesa = ($payload['tipo_pedido'] ?? 'DELIVERY') === 'MESA';

        try {
            $pedido = DB::transaction(function () use ($payload, $request, $esMesa) {
            $clienteId = $payload['cliente_id'] ?? null;

            if ($clienteId === null && isset($payload['cliente_nuevo'])) {
                $cliente = Cliente::create([
                    'dni' => null,
                    'ruc' => null,
                    'nombres' => trim((string) ($payload['cliente_nuevo']['nombres'] ?? '')),
                    'apellidos' => trim((string) ($payload['cliente_nuevo']['apellidos'] ?? '')),
                    'nombre_empresa' => null,
                    'celular' => $payload['cliente_nuevo']['celular'] ?? null,
                    'direccion' => $payload['cliente_nuevo']['direccion'] ?? null,
                    'direccion_fiscal' => null,
                    'referencias' => null,
                ]);
                $clienteId = $cliente->cliente_id;
            }

            $pedido = Pedido::create([
                'cliente_id' => $clienteId,
                'vendedor_usuario_id' => $request->user()->id,
                'delivery_usuario_id' => $esMesa ? null : ($payload['delivery_usuario_id'] ?? null),
                // Una Mesa es una venta fiada: los productos ya salieron y solo queda cobrar.
                'estado_id' => $esMesa ? 2 : 1,
                'tipo_pedido' => $esMesa ? 'MESA' : 'DELIVERY',
                'mesa' => null,
                'fecha_hora_creacion' => $payload['fecha_hora_creacion'],
                'fecha_hora_entrega' => $esMesa ? now('America/Lima') : null,
                'total' => 0,
                'total_entregado' => $esMesa ? 0 : null,
                'tipo_operacion' => 'VENTA',
            ]);

            $total = 0;

            foreach ($payload['detalles'] as $detalle) {
                $cantidad = (float) $detalle['cantidad'];
                $precioUnitario = (float) $detalle['precio_unitario'];
                $subtotal = round($cantidad * $precioUnitario, 2);
                $total += $subtotal;

                PedidoDetalle::create([
                    'pedido_id' => $pedido->pedido_id,
                    'producto_id' => $detalle['producto_id'] ?? null,
                    'tipo_item' => $detalle['tipo_item'] ?? 'PROPIO',
                    'clasificacion_huevo_id' => $detalle['clasificacion_huevo_id'] ?? null,
                    'cantidad' => $cantidad,
                    'cantidad_entregada' => $esMesa ? $cantidad : null,
                    'precio_unitario' => $precioUnitario,
                    'subtotal' => $subtotal,
                    'descripcion' => trim((string) $detalle['descripcion']),
                    'unidad' => strtoupper(trim((string) $detalle['unidad'])),
                    'presentacion_venta' => $detalle['presentacion_venta'] ?? null,
                    'cantidad_presentacion' => $detalle['cantidad_presentacion'] ?? null,
                    'factor_conversion' => $detalle['factor_conversion'] ?? null,
                ]);
            }

            $pedido->total = $total;
            $pedido->total_entregado = $esMesa ? $total : null;
            $pedido->save();
            $this->ventasDiarias->sincronizarPedido((int) $pedido->pedido_id);

            return $pedido;
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->anexarResumenPago($pedido->load(['cliente', 'detalles', 'pagos'])), 201);
    }

    /**
     * Guarda estado del pedido y control de pagos en una sola operación.
     */
    public function gestionarEstadoPago(Request $request, Pedido $pedido)
    {
        $payload = $request->validate([
            'estado_id' => ['required', Rule::in([1, 2, 5, 6])],
            'motivo_cancelacion' => ['nullable', 'string', 'min:5', 'max:250', 'required_if:estado_id,5'],
            'detalles_entrega' => ['nullable', 'array', 'required_if:estado_id,6'],
            'detalles_entrega.*.pedido_detalle_id' => ['required', 'integer'],
            'detalles_entrega.*.cantidad_entregada' => ['required', 'numeric', 'min:0'],
            'estado_pago' => ['required', Rule::in(['COMPLETO', 'PENDIENTE', 'PARCIAL'])],
            'pago_parcial' => ['nullable', 'numeric', 'min:0'],
            'monto_recibido' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (($payload['estado_pago'] ?? '') === 'PARCIAL' && !isset($payload['pago_parcial'])) {
            return response()->json(['message' => 'Para registrar un pago a cuenta debes indicar el monto pagado.'], 422);
        }

        if (
            (int) $payload['estado_id'] === 5
            && (
                $payload['estado_pago'] !== 'PENDIENTE'
                || (float) ($payload['pago_parcial'] ?? 0) > 0
                || (float) ($payload['monto_recibido'] ?? 0) > 0
            )
        ) {
            return response()->json([
                'message' => 'Un pedido no entregado no puede registrar un pago en la misma operación.',
            ], 422);
        }

        DB::transaction(function () use ($pedido, $payload, $request) {
            $pedido = $this->bloquearPedidoParaGestion($pedido, $request->user());
            abort_if($pedido->tipo_pedido === 'MESA', 422, 'Las ventas fiadas se gestionan desde Registrar pago.');
            abort_unless(
                (int) $pedido->estado_id === 1,
                409,
                'Este pedido ya fue gestionado y no puede cambiarse desde esta operación.'
            );
            $pedido->load(['detalles', 'pagos']);

            $estadoId = (int) $payload['estado_id'];
            $detalles = $pedido->detalles->keyBy('pedido_detalle_id');
            $cantidadesEntregadas = [];

            if ($estadoId === 6) {
                foreach ($payload['detalles_entrega'] ?? [] as $detalleEntrega) {
                    $detalleId = (int) ($detalleEntrega['pedido_detalle_id'] ?? 0);
                    if (! $detalles->has($detalleId) || array_key_exists($detalleId, $cantidadesEntregadas)) {
                        abort(422, 'La selección de productos entregados no es válida.');
                    }

                    $cantidad = (float) $detalleEntrega['cantidad_entregada'];
                    $cantidadSolicitada = (float) $detalles->get($detalleId)->cantidad;
                    if ($cantidad > $cantidadSolicitada) {
                        abort(422, 'La cantidad entregada no puede superar la cantidad solicitada.');
                    }

                    $cantidadesEntregadas[$detalleId] = round($cantidad, 4);
                }

                $totalEntregado = 0;
                foreach ($detalles as $detalleId => $detalle) {
                    $cantidad = round((float) ($cantidadesEntregadas[$detalleId] ?? 0), 4);
                    $cantidadesEntregadas[$detalleId] = $cantidad;
                    $totalEntregado += round($cantidad * (float) $detalle->precio_unitario, 2);
                }
                $totalEntregado = round($totalEntregado, 2);

                if ($totalEntregado <= 0) {
                    abort(422, 'Selecciona al menos un producto para registrar una entrega parcial.');
                }
                if ($totalEntregado >= (float) $pedido->total - 0.009) {
                    abort(422, 'Si se entrega todo el pedido debes marcarlo como entregado.');
                }

                $pedido->total_entregado = $totalEntregado;
                $pedido->motivo_cancelacion = trim((string) ($payload['motivo_cancelacion'] ?? ''))
                    ?: $this->construirDetalleEntregaParcial($detalles, $cantidadesEntregadas);
                $pedido->fecha_hora_entrega = now();

                if ($this->montoPagadoPedido($pedido) > $totalEntregado + 0.009) {
                    abort(422, 'El total entregado no puede ser menor al monto ya pagado. Revisa el pago registrado.');
                }
            }

            $pedido->estado_id = $estadoId;

            if ($pedido->estado_id === 1) {
                $pedido->fecha_hora_entrega = null;
                $pedido->motivo_cancelacion = null;
                $pedido->total_entregado = null;
                $pedido->detalles->each(fn (PedidoDetalle $detalle) => $detalle->update(['cantidad_entregada' => null]));
            }

            if ($pedido->estado_id === 2) {
                $pedido->fecha_hora_entrega = now();
                $pedido->motivo_cancelacion = null;
                $pedido->total_entregado = round((float) $pedido->total, 2);
                $pedido->detalles->each(fn (PedidoDetalle $detalle) => $detalle->update([
                    'cantidad_entregada' => $detalle->cantidad,
                ]));
            }

            if ($pedido->estado_id === 5) {
                if ($this->montoPagadoPedido($pedido) > 0) {
                    abort(422, 'Este pedido ya tiene un pago registrado y requiere revisar la devolución antes de marcarlo como no entregado.');
                }
                $pedido->motivo_cancelacion = trim((string) ($payload['motivo_cancelacion'] ?? ''));
                $pedido->fecha_hora_entrega = null;
                $pedido->total_entregado = 0;
                $pedido->detalles->each(fn (PedidoDetalle $detalle) => $detalle->update(['cantidad_entregada' => 0]));
            }

            if ($pedido->estado_id === 6) {
                $pedido->detalles->each(fn (PedidoDetalle $detalle) => $detalle->update([
                    'cantidad_entregada' => $cantidadesEntregadas[(int) $detalle->pedido_detalle_id] ?? 0,
                ]));
            }

            $pedido->save();

            if ($pedido->estado_id === 5) {
                $this->ventasDiarias->anularPedido(
                    (int) $pedido->pedido_id,
                    (int) $request->user()->usuario_id,
                    (string) $pedido->motivo_cancelacion
                );

                return;
            }

            $this->ventasDiarias->sincronizarPedido((int) $pedido->pedido_id);

            if (($payload['estado_pago'] ?? '') === 'PENDIENTE') {
                return;
            }

            $totalCobro = $this->totalCobroPedido($pedido);
            $pagadoAntes = min($totalCobro, $this->montoPagadoPedido($pedido));
            $saldoAntes = max(0, round($totalCobro - $pagadoAntes, 2));
            $montoRecibido = (float) ($payload['monto_recibido'] ?? 0);
            $montoSolicitado = $payload['estado_pago'] === 'PARCIAL'
                ? (float) ($payload['pago_parcial'] ?? 0)
                : $montoRecibido;
            $pagoAplicado = min($saldoAntes, max(0, $montoSolicitado));
            $pagadoDespues = min($totalCobro, round($pagadoAntes + $pagoAplicado, 2));
            $estadoPago = $payload['estado_pago'] === 'PENDIENTE'
                ? 'PENDIENTE'
                : ($pagadoDespues >= $totalCobro ? 'COMPLETO' : 'PARCIAL');
            $vuelto = $estadoPago === 'COMPLETO'
                ? max(0, round($montoRecibido - $saldoAntes, 2))
                : 0;

            PedidoPago::create([
                'pedido_id' => $pedido->pedido_id,
                'registrado_por' => $request->user()->id,
                'fecha_hora' => now(),
                'estado_pago' => $estadoPago,
                'pago_parcial' => $pagoAplicado,
                'vuelto' => $vuelto,
            ]);
        });

        return response()->json($this->anexarResumenPago($pedido->fresh(['cliente', 'detalles', 'pagos'])));
    }

    /**
     * Registra un pago posterior para cuentas pendientes de mesa o delivery.
     */
    public function registrarPago(Request $request, Pedido $pedido)
    {
        $payload = $request->validate([
            'monto' => ['required', 'numeric', 'gt:0'],
        ]);

        DB::transaction(function () use ($pedido, $payload, $request) {
            $pedido = $this->bloquearPedidoParaGestion($pedido, $request->user());

            if (in_array((int) $pedido->estado_id, [3, 5], true)) {
                abort(422, 'No se puede registrar pago en un pedido no entregado.');
            }
            $totalCobro = $this->totalCobroPedido($pedido);
            $pagadoAntes = min($totalCobro, $this->montoPagadoPedido($pedido));
            $saldoAntes = max(0, round($totalCobro - $pagadoAntes, 2));

            if ($saldoAntes <= 0) {
                return;
            }

            $montoRecibido = (float) $payload['monto'];
            $pagoAplicado = min($saldoAntes, $montoRecibido);
            $pagadoDespues = min($totalCobro, round($pagadoAntes + $pagoAplicado, 2));

            PedidoPago::create([
                'pedido_id' => $pedido->pedido_id,
                'registrado_por' => $request->user()->id,
                'fecha_hora' => now(),
                'estado_pago' => $pagadoDespues >= $totalCobro ? 'COMPLETO' : 'PARCIAL',
                'pago_parcial' => $pagoAplicado,
                'vuelto' => max(0, round($montoRecibido - $saldoAntes, 2)),
            ]);
        });

        return response()->json($this->anexarResumenPago($pedido->fresh(['cliente', 'detalles', 'pagos'])));
    }

    /**
     * Confirma en el backend que el vuelto de un pago ya fue entregado.
     */
    public function confirmarVueltoEntregado(Request $request, Pedido $pedido, PedidoPago $pago)
    {
        DB::transaction(function () use ($request, $pedido, $pago) {
            $pedido = $this->bloquearPedidoParaGestion($pedido, $request->user());
            $pago = PedidoPago::query()
                ->whereKey($pago->getKey())
                ->where('pedido_id', $pedido->pedido_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if((float) $pago->vuelto <= 0, 422, 'Este pago no tiene vuelto pendiente.');

            if ($pago->vuelto_entregado_en === null) {
                $pago->fill([
                    'vuelto_entregado_en' => now(),
                    'vuelto_entregado_por' => $request->user()->id,
                ])->save();
            }
        });

        return response()->json($this->anexarResumenPago($pedido->fresh(['cliente', 'detalles', 'pagos'])));
    }

    /**
     * Lista clientes con saldo pendiente para la pantalla de cuentas por cobrar.
     */
    public function cuentasPorCobrar()
    {
        if ($this->usuarioEsDelivery(request()->user())) {
            return response()->json(['message' => 'El rol delivery no puede consultar cuentas por cobrar.'], 403);
        }

        $pedidosBase = $this->anexarResumenPagos(Pedido::query()
            ->with(['cliente', 'detalles', 'pagos', 'delivery:usuario_id,rol_id,roles_permitidos,nombres,apellidos', 'vendedor:usuario_id,rol_id,roles_permitidos,nombres,apellidos'])
            ->paraCartera()
            ->orderBy('fecha_hora_creacion')
            ->orderBy('pedido_id')
            ->get());

        $pedidosPendientes = $pedidosBase
            ->filter(fn (Pedido $pedido) => (float) $pedido->saldo_pendiente > 0)
            ->values();

        $clientePorPedido = $pedidosBase->pluck('cliente_id', 'pedido_id');
        $historialPorCliente = $this->historialPagos($pedidosBase)
            ->groupBy(fn (array $pago) => $clientePorPedido->get($pago['pedido_id']));

        $cuentas = $pedidosPendientes
            ->groupBy('cliente_id')
            ->map(fn ($pedidosCliente, $clienteId) => $this->construirCuentaCliente(
                (int) $clienteId,
                $pedidosCliente,
                $pedidosBase->where('cliente_id', (int) $clienteId)->values(),
                $historialPorCliente->get((int) $clienteId, collect())
            ))
            ->sortByDesc('saldo_pendiente')
            ->values();

        return response()->json($cuentas);
    }

    public function cuentaPorCobrarCliente(Cliente $cliente)
    {
        return response()->json($this->construirCuentaCliente((int) $cliente->cliente_id));
    }

    /**
     * Lista deudas antiguas de delivery para que el repartidor cobre pagos atrasados.
     */
    public function cobrosAtrasadosDelivery(Request $request)
    {
        $hoy = now('America/Lima')->toDateString();

        $query = Pedido::query()
            ->with(['cliente', 'detalles', 'pagos', 'delivery:usuario_id,rol_id,roles_permitidos,nombres,apellidos', 'vendedor:usuario_id,rol_id,roles_permitidos,nombres,apellidos'])
            ->where('tipo_pedido', 'DELIVERY')
            ->whereIn('estado_id', [2, 6])
            ->whereDate('fecha_hora_creacion', '<', $hoy);

        if ($this->usuarioEsDelivery($request->user())) {
            $query->where(function ($subquery) use ($request) {
                $subquery
                    ->whereNull('delivery_usuario_id')
                    ->orWhere('delivery_usuario_id', $request->user()->id);
            });
        }

        $pedidosBase = $this->anexarResumenPagos($query
            ->orderBy('fecha_hora_creacion')
            ->orderBy('pedido_id')
            ->get());

        $pedidosPendientes = $pedidosBase
            ->filter(fn (Pedido $pedido) => (float) $pedido->saldo_pendiente > 0)
            ->values();

        $clientePorPedido = $pedidosBase->pluck('cliente_id', 'pedido_id');
        $historialPorCliente = $this->historialPagos($pedidosBase)
            ->groupBy(fn (array $pago) => $clientePorPedido->get($pago['pedido_id']));

        $cuentas = $pedidosPendientes
            ->groupBy('cliente_id')
            ->map(fn ($pedidosCliente, $clienteId) => $this->construirCuentaCliente(
                (int) $clienteId,
                $pedidosCliente,
                $pedidosBase->where('cliente_id', (int) $clienteId)->values(),
                $historialPorCliente->get((int) $clienteId, collect())
            ))
            ->sortByDesc('saldo_pendiente')
            ->values();

        return response()->json($cuentas);
    }

    /**
     * Registra un cobro sobre la cuenta atrasada de un cliente.
     *
     * Por defecto aplica el dinero a los pedidos mas antiguos. El cliente
     * puede indicar un pedido concreto; en ese caso no se permite que el
     * monto se desborde hacia otro pedido sin que se elija el modo automatico.
     */
    public function registrarCobroAtrasadoDelivery(Request $request, Cliente $cliente)
    {
        $payload = $request->validate([
            'monto' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'modo' => ['nullable', Rule::in(['automatico', 'pedido'])],
            'pedido_id' => ['nullable', 'integer', 'required_if:modo,pedido'],
        ]);

        $modo = $payload['modo'] ?? 'automatico';
        $pedidoId = isset($payload['pedido_id']) ? (int) $payload['pedido_id'] : null;
        $montoRecibido = round((float) $payload['monto'], 2);

        $resultado = DB::transaction(function () use ($cliente, $modo, $pedidoId, $montoRecibido, $request) {
            $hoy = now('America/Lima')->toDateString();

            $query = Pedido::query()
                ->with(['cliente', 'detalles', 'pagos'])
                ->where('cliente_id', $cliente->cliente_id)
                ->where('tipo_pedido', 'DELIVERY')
                ->whereIn('estado_id', [2, 6])
                ->whereDate('fecha_hora_creacion', '<', $hoy)
                ->orderBy('fecha_hora_creacion')
                ->orderBy('pedido_id')
                ->lockForUpdate();

            if ($this->usuarioEsDelivery($request->user())) {
                $query->where(function ($subquery) use ($request) {
                    $subquery
                        ->whereNull('delivery_usuario_id')
                        ->orWhere('delivery_usuario_id', $request->user()->id);
                });
            }

            $pedidos = $this->anexarResumenPagos($query->get())
                ->filter(fn (Pedido $pedido) => (float) $pedido->saldo_pendiente > 0)
                ->values();

            abort_if($pedidos->isEmpty(), 422, 'Este cliente no tiene cobros atrasados pendientes.');

            $saldoTotal = round($pedidos->sum('saldo_pendiente'), 2);
            abort_if($montoRecibido > $saldoTotal, 422, 'El monto supera el saldo pendiente de la cuenta.');

            if ($modo === 'pedido') {
                $pedidoSeleccionado = $pedidos->firstWhere('pedido_id', $pedidoId);
                abort_if(!$pedidoSeleccionado, 422, 'El pedido seleccionado no pertenece a los cobros atrasados de este cliente.');
                abort_if(
                    $montoRecibido > (float) $pedidoSeleccionado->saldo_pendiente,
                    422,
                    'El monto supera el saldo del pedido seleccionado. Usa el modo automático para repartirlo entre pedidos.'
                );
                $pedidos = collect([$pedidoSeleccionado]);
            }

            $restante = $montoRecibido;
            $aplicaciones = [];

            foreach ($pedidos as $pedido) {
                if ($restante <= 0) {
                    break;
                }

                $pedidoBloqueado = $this->bloquearPedidoParaGestion($pedido, $request->user());
                $totalCobro = $this->totalCobroPedido($pedidoBloqueado);
                $pagadoAntes = min($totalCobro, $this->montoPagadoPedido($pedidoBloqueado));
                $saldoAntes = max(0, round($totalCobro - $pagadoAntes, 2));
                $pagoAplicado = min($saldoAntes, $restante);

                if ($pagoAplicado <= 0) {
                    continue;
                }

                $pagadoDespues = min($totalCobro, round($pagadoAntes + $pagoAplicado, 2));
                $estadoPago = $pagadoDespues >= $totalCobro ? 'COMPLETO' : 'PARCIAL';

                PedidoPago::create([
                    'pedido_id' => $pedidoBloqueado->pedido_id,
                    'registrado_por' => $request->user()->id,
                    'fecha_hora' => now(),
                    'estado_pago' => $estadoPago,
                    'pago_parcial' => $pagoAplicado,
                    'vuelto' => 0,
                ]);

                $restante = round($restante - $pagoAplicado, 2);
                $aplicaciones[] = [
                    'pedido_id' => (int) $pedidoBloqueado->pedido_id,
                    'monto_aplicado' => round($pagoAplicado, 2),
                    'estado_pago' => $estadoPago,
                    'saldo_pendiente' => round(max(0, $totalCobro - $pagadoDespues), 2),
                ];
            }

            return [
                'modo' => $modo,
                'monto_recibido' => $montoRecibido,
                'monto_aplicado' => round($montoRecibido - $restante, 2),
                'aplicaciones' => $aplicaciones,
                'saldo_cuenta_antes' => $saldoTotal,
                'saldo_cuenta_despues' => round($saldoTotal - ($montoRecibido - $restante), 2),
            ];
        });

        return response()->json($resultado);
    }

    /**
     * Registra un pago de cliente y lo aplica primero a la deuda mas antigua.
     */
    public function registrarPagoCliente(Request $request, Cliente $cliente)
    {
        if ($this->usuarioEsDelivery($request->user())) {
            return response()->json(['message' => 'El rol delivery no puede registrar pagos de cuenta corriente.'], 403);
        }

        $payload = $request->validate([
            'monto' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ]);

        $montoRecibido = round((float) $payload['monto'], 2);

        DB::transaction(function () use ($cliente, $montoRecibido, $request) {
            $restante = $montoRecibido;

            $pedidos = $this->anexarResumenPagos(Pedido::query()
                ->with(['pagos'])
                ->where('cliente_id', $cliente->cliente_id)
                ->paraCartera()
                ->orderBy('fecha_hora_creacion')
                ->orderBy('pedido_id')
                ->lockForUpdate()
                ->get())
                ->filter(fn (Pedido $pedido) => (float) $pedido->saldo_pendiente > 0)
                ->values();

            $saldoTotal = round($pedidos->sum('saldo_pendiente'), 2);
            abort_if($saldoTotal <= 0, 422, 'Este cliente ya no tiene saldo pendiente.');
            abort_if($montoRecibido > $saldoTotal, 422, 'El monto supera el saldo pendiente de la cuenta.');

            foreach ($pedidos as $pedido) {
                if ($restante <= 0) {
                    break;
                }

                $saldoAntes = (float) $pedido->saldo_pendiente;
                $pagoAplicado = min($saldoAntes, $restante);
                $restante = round($restante - $pagoAplicado, 2);
                $pagadoDespues = round($this->montoPagadoPedido($pedido) + $pagoAplicado, 2);

                PedidoPago::create([
                    'pedido_id' => $pedido->pedido_id,
                    'registrado_por' => $request->user()->id,
                    'fecha_hora' => now(),
                    'estado_pago' => $pagadoDespues >= $this->totalCobroPedido($pedido) ? 'COMPLETO' : 'PARCIAL',
                    'pago_parcial' => $pagoAplicado,
                    'vuelto' => 0,
                ]);
            }
        });

        return response()->json($this->construirCuentaCliente((int) $cliente->cliente_id));
    }

    /**
     * Guarda coordenadas y evidencia del domicilio para futuros deliveries.
     */
    public function actualizarUbicacionEvidencia(Request $request, Pedido $pedido)
    {
        $payload = $request->validate([
            'latitud' => ['nullable', 'required_with:longitud', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'required_with:latitud', 'numeric', 'between:-180,180'],
            'foto_frontis_url' => [
                'nullable',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $url = trim((string) $value);
                    $esInterna = preg_match('#^/?api/frontis/[A-Za-z0-9._-]+$#', $url) === 1
                        || preg_match('#^/?assets/images/(?:img-)?frontis/[A-Za-z0-9._-]+$#', $url) === 1;
                    $esHttp = filter_var($url, FILTER_VALIDATE_URL)
                        && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
                    if ($url !== '' && !$esInterna && !$esHttp) {
                        $fail('La URL de la foto del frontis no es válida.');
                    }
                },
            ],
            'frontis_foto' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:min_width=120,min_height=120,max_width=10000,max_height=10000'],
            'referencias' => ['nullable', 'string', 'max:250'],
        ]);

        if ($request->hasFile('frontis_foto')) {
            $nombreArchivo = $this->guardarFrontisSeguro($request->file('frontis_foto'));
            $payload['foto_frontis_url'] = '/api/frontis/' . $nombreArchivo;
        }

        DB::transaction(function () use ($pedido, $payload, $request) {
            $pedido = $this->bloquearPedidoParaGestion($pedido, $request->user());
            abort_if($pedido->tipo_pedido === 'MESA', 422, 'La evidencia de domicilio solo corresponde a Delivery.');
            $pedido->loadMissing('cliente');

            $fotoFrontisUrl = array_key_exists('foto_frontis_url', $payload) && trim((string) ($payload['foto_frontis_url'] ?? '')) !== ''
                ? trim((string) $payload['foto_frontis_url'])
                : ($pedido->foto_frontis_url ?? $pedido->cliente?->foto_frontis_url);
            $fotoFrontisUrl = $this->normalizarUrlFrontis($fotoFrontisUrl);

            $pedido->fill([
                'latitud' => $payload['latitud'] ?? $pedido->latitud,
                'longitud' => $payload['longitud'] ?? $pedido->longitud,
                'foto_frontis_url' => $fotoFrontisUrl,
            ]);
            $pedido->save();

            $cliente = $pedido->cliente;
            if ($cliente) {
                $cliente->fill([
                    'latitud' => $payload['latitud'] ?? $cliente->latitud,
                    'longitud' => $payload['longitud'] ?? $cliente->longitud,
                    'foto_frontis_url' => $fotoFrontisUrl,
                    'referencias' => isset($payload['referencias']) ? trim((string) $payload['referencias']) : $cliente->referencias,
                    'ubicacion_actualizada_por' => $request->user()->id,
                    'ubicacion_actualizada_en' => now(),
                ]);
                $cliente->save();
            }
        });

        return response()->json($this->anexarResumenPago($pedido->fresh(['cliente', 'detalles', 'pagos'])));
    }

    /**
     * Sirve fotos del frontis desde el backend para que funcionen tambien por ngrok.
     */
    public function mostrarFotoFrontis(string $archivo)
    {
        abort_unless($archivo === basename($archivo) && preg_match('/^[A-Za-z0-9._-]+$/', $archivo), 404);

        $rutas = [
            storage_path('app/private/frontis/' . $archivo),
            public_path('assets/images/frontis/' . $archivo),
            public_path('assets/images/img-frontis/' . $archivo),
        ];

        foreach ($rutas as $ruta) {
            if (File::exists($ruta)) {
                return response()->file($ruta, [
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        abort(404);
    }

    private function guardarFrontisSeguro(object $archivo): string
    {
        $contenido = file_get_contents($archivo->getRealPath());
        $origen = $contenido !== false ? @imagecreatefromstring($contenido) : false;

        if ($origen === false) {
            abort(422, 'La foto del frontis no es una imagen valida.');
        }

        $ancho = imagesx($origen);
        $alto = imagesy($origen);
        if ($ancho <= 0 || $alto <= 0 || ($ancho * $alto) > 40000000) {
            imagedestroy($origen);
            abort(422, 'La resolucion de la foto no es valida.');
        }

        $escala = min(1, 1600 / $ancho, 1200 / $alto);
        $nuevoAncho = max(1, (int) round($ancho * $escala));
        $nuevoAlto = max(1, (int) round($alto * $escala));
        $destino = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        $fondo = imagecolorallocate($destino, 255, 255, 255);
        imagefill($destino, 0, 0, $fondo);
        imagecopyresampled($destino, $origen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);

        $directorio = storage_path('app/private/frontis');
        if (! File::exists($directorio)) {
            File::makeDirectory($directorio, 0750, true);
        }

        $nombreArchivo = 'frontis-'.Str::uuid().'.webp';
        $guardado = imagewebp($destino, $directorio.DIRECTORY_SEPARATOR.$nombreArchivo, 78);
        imagedestroy($origen);
        imagedestroy($destino);

        if (! $guardado) {
            abort(500, 'No se pudo guardar la foto del frontis.');
        }

        return $nombreArchivo;
    }

    private function normalizarUrlFrontis(?string $url): ?string
    {
        $valor = trim((string) $url);
        if ($valor === '') {
            return null;
        }

        $path = parse_url($valor, PHP_URL_PATH);
        $ruta = is_string($path) && $path !== '' ? $path : $valor;

        if (str_starts_with($ruta, '/api/frontis/')) {
            return $ruta;
        }

        if (str_starts_with($ruta, 'api/frontis/')) {
            return '/' . $ruta;
        }

        if (str_starts_with($ruta, '/assets/images/frontis/') || str_starts_with($ruta, '/assets/images/img-frontis/')) {
            return '/api/frontis/' . basename($ruta);
        }

        if (str_starts_with($ruta, 'assets/images/frontis/') || str_starts_with($ruta, 'assets/images/img-frontis/')) {
            return '/api/frontis/' . basename($ruta);
        }

        return $valor;
    }

    private function anexarResumenPago(Pedido $pedido): Pedido
    {
        return $this->anexarResumenPagos(collect([$pedido]))->first();
    }

    private function anexarResumenPagos($pedidos)
    {
        $pedidos = collect($pedidos)->values();
        $comprobantes = collect();

        if (
            $pedidos->isNotEmpty()
            && Schema::hasTable('ventas')
            && Schema::hasColumn('ventas', 'pedido_id')
        ) {
            $comprobantes = DB::table('ventas')
                ->select('pedido_id', 'comprobante_venta_id', 'tipo_comprobante', 'serie', 'numero', 'estado_sunat')
                ->whereIn('pedido_id', $pedidos->pluck('pedido_id'))
                ->get()
                ->keyBy('pedido_id');
        }

        return $pedidos->map(function (Pedido $pedido) use ($comprobantes) {
            $total = (float) $pedido->total;
            $esNoEntregado = in_array((int) $pedido->estado_id, [3, 5], true);
            $totalCobro = $esNoEntregado ? 0 : $this->totalCobroPedido($pedido);
            $pagado = min($totalCobro, $this->montoPagadoPedido($pedido));
            $saldo = $esNoEntregado ? 0 : max(0, round($totalCobro - $pagado, 2));

            $pedido->setAttribute('monto_pagado', round($pagado, 2));
            $pedido->setAttribute('saldo_pendiente', $saldo);
            $pedido->setAttribute('total_cobro', round($totalCobro, 2));
            $pedido->setAttribute(
                'estado_pago_calculado',
                $esNoEntregado
                    ? 'NO_APLICA'
                    : ($saldo <= 0 ? 'COMPLETO' : ($pagado > 0 ? 'PARCIAL' : 'PENDIENTE'))
            );
            $pedido->setAttribute('comprobante', $comprobantes->get($pedido->pedido_id));

            if ($pedido->relationLoaded('cliente') && $pedido->cliente) {
                $pedido->setAttribute('latitud', $pedido->latitud ?? $pedido->cliente->latitud);
                $pedido->setAttribute('longitud', $pedido->longitud ?? $pedido->cliente->longitud);
                $pedido->setAttribute('foto_frontis_url', $pedido->foto_frontis_url ?? $pedido->cliente->foto_frontis_url);
            }

            return $pedido;
        });
    }

    private function historialPagos($pedidosBase)
    {
        $pedidosPorId = collect($pedidosBase)->keyBy('pedido_id');

        if ($pedidosPorId->isEmpty()) {
            return collect();
        }

        return PedidoPago::query()
            ->with('usuario:usuario_id,nombres,apellidos')
            ->whereIn('pedido_id', $pedidosPorId->keys())
            ->where('estado_pago', '<>', 'PENDIENTE')
            ->orderByDesc('fecha_hora')
            ->orderByDesc('pedido_pago_id')
            ->get()
            ->map(function (PedidoPago $pago) use ($pedidosPorId) {
                $pedido = $pedidosPorId->get($pago->pedido_id);
                $nombreUsuario = $pago->usuario
                    ? trim((string) (($pago->usuario->nombres ?? '') . ' ' . ($pago->usuario->apellidos ?? '')))
                    : null;

                return [
                    'pedido_pago_id' => $pago->pedido_pago_id,
                    'pedido_id' => $pago->pedido_id,
                    'fecha_hora' => $pago->fecha_hora?->copy()->setTimezone('America/Lima')->toIso8601String(),
                    'dia_nombre' => $pago->fecha_hora?->copy()->setTimezone('America/Lima')->locale('es')->translatedFormat('l'),
                    'monto' => round((float) $pago->pago_parcial, 2),
                    'estado_pago' => $pago->estado_pago,
                    'tipo_pedido' => $pedido?->tipo_pedido,
                    'mesa' => $pedido?->mesa,
                    'registrado_por' => $nombreUsuario ?: 'Sistema',
                ];
            })
            ->values();
    }

    private function construirCuentaCliente(
        int $clienteId,
        $pedidosPendientes = null,
        $pedidosBasePreCargados = null,
        $historialPreCargado = null
    ): array {
        $pedidosBase = collect($pedidosBasePreCargados ?? $this->anexarResumenPagos(Pedido::query()
            ->with(['cliente', 'detalles', 'pagos', 'delivery:usuario_id,rol_id,roles_permitidos,nombres,apellidos', 'vendedor:usuario_id,rol_id,roles_permitidos,nombres,apellidos'])
            ->where('cliente_id', $clienteId)
            ->paraCartera()
            ->orderBy('fecha_hora_creacion')
            ->orderBy('pedido_id')
            ->get()))
            ->values();

        $cliente = $pedidosBase->first()?->cliente ?? Cliente::find($clienteId);
        $pendientes = collect($pedidosPendientes ?? $pedidosBase->filter(fn (Pedido $pedido) => (float) $pedido->saldo_pendiente > 0)->values())
            ->values();
        $historial = collect($historialPreCargado ?? $this->historialPagos($pedidosBase))->values();

        $total = round($pedidosBase->sum(fn (Pedido $pedido) => (float) ($pedido->total_cobro ?? $pedido->total)), 2);
        $pagado = round($pedidosBase->sum(fn (Pedido $pedido) => (float) $pedido->monto_pagado), 2);
        $saldo = round($pendientes->sum(fn (Pedido $pedido) => (float) $pedido->saldo_pendiente), 2);

        return [
            'cliente' => $cliente,
            'total_deuda' => $total,
            'monto_pagado' => $pagado,
            'saldo_pendiente' => $saldo,
            'cantidad_pedidos_pendientes' => $pendientes->count(),
            'fecha_deuda_mas_antigua' => optional($pendientes->first()?->fecha_hora_creacion)->toDateTimeString(),
            'ultimo_pago' => $historial->first(),
            'pedidos' => $pendientes->values(),
            'historial_pagos' => $historial,
        ];
    }

    private function montoPagadoPedido(Pedido $pedido): float
    {
        $pagos = $pedido->relationLoaded('pagos') ? $pedido->pagos : $pedido->pagos()->get();

        return round($pagos
            ->filter(fn (PedidoPago $pago) => $pago->estado_pago !== 'PENDIENTE')
            ->sum(fn (PedidoPago $pago) => (float) ($pago->pago_parcial ?? 0)), 2);
    }

    private function totalCobroPedido(Pedido $pedido): float
    {
        if (in_array((int) $pedido->estado_id, [3, 5], true)) {
            return 0;
        }

        if ($pedido->total_entregado !== null) {
            return max(0, round((float) $pedido->total_entregado, 2));
        }

        return max(0, round((float) $pedido->total, 2));
    }

    private function construirDetalleEntregaParcial($detalles, array $cantidadesEntregadas): string
    {
        $lineas = $detalles
            ->map(function (PedidoDetalle $detalle) use ($cantidadesEntregadas) {
                $solicitada = round((float) $detalle->cantidad, 4);
                $entregada = round((float) ($cantidadesEntregadas[(int) $detalle->pedido_detalle_id] ?? 0), 4);
                if ($entregada >= $solicitada - 0.0001) {
                    return null;
                }

                $cantidadEntregada = rtrim(rtrim(number_format($entregada, 2, '.', ''), '0'), '.');
                $cantidadSolicitada = rtrim(rtrim(number_format($solicitada, 2, '.', ''), '0'), '.');

                return $entregada > 0
                    ? "{$detalle->descripcion}: entregado {$cantidadEntregada} de {$cantidadSolicitada} {$detalle->unidad}"
                    : "{$detalle->descripcion}: no entregado";
            })
            ->filter()
            ->values()
            ->implode('; ');

        return Str::limit('Entrega parcial. ' . $lineas, 250, '');
    }

    private function precioActualHuevo(int $productoId, int $clasificacionHuevoId, string $presentacion = 'UNIDAD'): ?float
    {
        $precio = DB::table('clasificaciones_huevo_precios')
            ->join('clasificaciones_huevo as ch', 'ch.clasificacion_huevo_id', '=', 'clasificaciones_huevo_precios.clasificacion_huevo_id')
            ->where('ch.producto_id', $productoId)
            ->where('clasificaciones_huevo_precios.clasificacion_huevo_id', $clasificacionHuevoId)
            ->where('clasificaciones_huevo_precios.presentacion', $presentacion)
            ->where('clasificaciones_huevo_precios.activo', 1)
            ->value('clasificaciones_huevo_precios.precio_venta');

        return $precio === null ? null : (float) $precio;
    }

    private function factorPresentacionHuevo(string $presentacion): int
    {
        return match (strtoupper($presentacion)) {
            'MEDIO_CASILLERO' => 15,
            'CASILLERO' => 30,
            'CUARTO_JAVA' => 90,
            'MEDIA_JAVA' => 180,
            'JAVA' => 360,
            default => 1,
        };
    }

    private function usuarioEsDelivery(?object $usuario): bool
    {
        // El permiso activo prevalece sobre el rol principal. Un delivery que
        // tambien tenga permiso vendedor debe poder registrar al entrar como vendedor.
        return ($usuario?->role ?? null) === 'delivery';
    }

    /**
     * Bloquea y asigna el pedido de forma atomica para que dos repartidores no
     * puedan gestionarlo simultaneamente.
     */
    private function bloquearPedidoParaGestion(Pedido $pedido, ?object $usuario): Pedido
    {
        $pedidoBloqueado = Pedido::query()
            ->whereKey($pedido->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        if (!$this->usuarioEsDelivery($usuario)) {
            return $pedidoBloqueado;
        }

        abort_if(
            ($pedidoBloqueado->tipo_pedido ?? 'DELIVERY') !== 'DELIVERY',
            422,
            'El rol delivery solo puede gestionar pedidos delivery.'
        );
        abort_if(
            $pedidoBloqueado->delivery_usuario_id !== null
                && (int) $pedidoBloqueado->delivery_usuario_id !== (int) $usuario->id,
            403,
            'Este pedido esta asignado a otro delivery.'
        );

        if ($pedidoBloqueado->delivery_usuario_id === null) {
            $pedidoBloqueado->delivery_usuario_id = $usuario->id;
            $pedidoBloqueado->save();
        }

        return $pedidoBloqueado;
    }
}
