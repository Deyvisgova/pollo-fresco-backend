<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\VentasDiariasService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VentasDiariasIntegracionTest extends TestCase
{
    use DatabaseTransactions;

    private User $usuario;
    private VentasDiariasService $servicio;
    private int $clienteId;
    private int $proveedorId;

    protected function setUp(): void
    {
        parent::setUp();
        $sufijo = bin2hex(random_bytes(4));
        $this->usuario = User::create([
            'rol_id' => 1, 'roles_permitidos' => [1], 'nombres' => 'Prueba', 'apellidos' => 'Ventas',
            'usuario' => "ventas_{$sufijo}", 'email' => "ventas_{$sufijo}@example.test",
            'telefono' => null, 'password_hash' => Hash::make('Temporal-Segura-2026!'), 'activo' => true,
        ]);
        Sanctum::actingAs($this->usuario, ['role:admin']);
        $this->servicio = app(VentasDiariasService::class);
        $this->clienteId = DB::table('clientes')->insertGetId([
            'dni' => null, 'ruc' => null, 'nombres' => 'Cliente', 'apellidos' => 'Integración',
            'nombre_empresa' => '', 'celular' => '999999999', 'direccion' => 'Dirección de prueba',
            'direccion_fiscal' => null, 'referencias' => null, 'activo' => 1,
        ]);
        $this->proveedorId = DB::table('proveedores')->insertGetId([
            'dni' => null, 'ruc' => null, 'nombres' => 'Proveedor', 'apellidos' => 'Prueba',
            'nombre_empresa' => null, 'direccion' => 'Dirección de prueba', 'direccion_fiscal' => null,
            'telefono' => null, 'activo' => 1, 'creado_en' => now(), 'actualizado_en' => now(),
        ]);
    }

    public function test_pedido_sync_is_idempotent_and_only_accepts_huevos_and_congelados(): void
    {
        $huevo = $this->crearProducto('HUEVOS');
        $otro = $this->crearProducto('OTROS');
        $this->crearLote($huevo, 100);
        $pedido = $this->crearPedido();
        $this->crearDetallePedido($pedido, $huevo, 30, 0.50, 'CASILLERO', 1, 30);
        $this->crearDetallePedido($pedido, $otro, 2, 10);

        $this->servicio->sincronizarPedido($pedido);
        $this->servicio->sincronizarPedido($pedido);

        $filas = DB::table('otros_productos_ventas_diarias')->where('pedido_id', $pedido)->get();
        $this->assertCount(1, $filas);
        $this->assertSame($huevo, (int) $filas->first()->producto_id);
        $this->assertSame('PEDIDO_DELIVERY', $filas->first()->origen);
        $this->assertNotNull($filas->first()->origen_clave);
    }

    public function test_cancel_before_close_removes_open_row_and_restores_reserved_stock(): void
    {
        $producto = $this->crearProducto('CONGELADO');
        $detalleLote = $this->crearLote($producto, 5);
        $pedido = $this->crearPedido();
        $this->crearDetallePedido($pedido, $producto, 2, 12);
        $this->servicio->sincronizarPedido($pedido);
        $this->assertEquals(3, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));

        $this->servicio->anularPedido($pedido, $this->usuario->usuario_id, 'Cliente canceló');

        $this->assertDatabaseMissing('otros_productos_ventas_diarias', ['pedido_id' => $pedido]);
        $this->assertEquals(5, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));
    }

    public function test_cancel_after_close_keeps_history_and_restores_exact_lot(): void
    {
        $producto = $this->crearProducto('CONGELADO');
        $detalleLote = $this->crearLote($producto, 10);
        $pedido = $this->crearPedido();
        $this->crearDetallePedido($pedido, $producto, 3, 10);
        $this->servicio->sincronizarPedido($pedido);
        $venta = DB::table('otros_productos_ventas_diarias')->where('pedido_id', $pedido)->first();
        DB::table('otros_productos_ventas_diarias')->where('venta_op_diaria_id', $venta->venta_op_diaria_id)->update([
            'cerrado_en' => now('America/Lima'), 'compra_lote_detalle_id' => $detalleLote,
        ]);
        $this->servicio->anularPedido($pedido, $this->usuario->usuario_id, 'Anulación posterior');

        $this->assertEquals(10, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));
        $this->assertDatabaseHas('otros_productos_ventas_diarias', [
            'venta_op_diaria_id' => $venta->venta_op_diaria_id, 'estado' => 'ANULADA',
        ]);
        $this->assertNotNull(DB::table('otros_productos_venta_lotes_consumos')->where('venta_op_diaria_id', $venta->venta_op_diaria_id)->value('revertido_en'));
    }

    public function test_manual_api_rejects_products_outside_allowed_groups(): void
    {
        $otro = $this->crearProducto('OTROS');
        $this->putJson('/api/otros-productos/ventas-diarias', [
            'fecha' => now('America/Lima')->toDateString(),
            'filas' => [[
                'producto_id' => $otro, 'cantidad' => 1, 'precio' => 10,
                'fecha_hora' => now('America/Lima')->toDateTimeString(), 'origen' => 'MANUAL',
            ]],
        ])->assertUnprocessable()->assertJsonPath('message', 'Ventas diarias solo acepta productos de HUEVOS y CONGELADO.');
    }

    public function test_manual_sale_reserves_stock_immediately_and_blocks_overselling(): void
    {
        $producto = $this->crearProducto('CONGELADO');
        $detalleLote = $this->crearLote($producto, 5);
        $fecha = now('America/Lima')->toDateString();

        $respuesta = $this->putJson('/api/otros-productos/ventas-diarias', [
            'fecha' => $fecha,
            'filas' => [[
                'client_key' => 'primera', 'producto_id' => $producto, 'cantidad' => 4,
                'precio' => 10, 'fecha_hora' => now('America/Lima')->toDateTimeString(),
            ]],
        ])->assertOk();
        $ventaId = (int) $respuesta->json('filas.0.venta_op_diaria_id');
        $this->assertEquals(1, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));

        $this->putJson('/api/otros-productos/ventas-diarias', [
            'fecha' => $fecha,
            'filas' => [
                ['venta_op_diaria_id' => $ventaId, 'producto_id' => $producto, 'cantidad' => 4, 'precio' => 10],
                ['client_key' => 'exceso', 'producto_id' => $producto, 'cantidad' => 2, 'precio' => 10],
            ],
        ])->assertUnprocessable()->assertJsonPath('message', fn ($mensaje) => str_contains($mensaje, 'Stock insuficiente'));

        $this->assertEquals(1, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));
        $this->assertSame(1, DB::table('otros_productos_ventas_diarias')->where('producto_id', $producto)->count());
    }

    public function test_delivery_order_with_insufficient_stock_is_rejected_and_rolled_back(): void
    {
        $producto = $this->crearProducto('CONGELADO');
        $detalleLote = $this->crearLote($producto, 1);

        $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $this->clienteId,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'producto_id' => $producto, 'cantidad' => 2, 'unidad' => 'KG',
                'descripcion' => DB::table('productos')->where('producto_id', $producto)->value('nombre'),
                'precio_unitario' => 10,
            ]],
        ])->assertUnprocessable()->assertJsonPath('message', fn ($mensaje) => str_contains($mensaje, 'Stock insuficiente'));

        $this->assertEquals(1, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));
        $this->assertSame(0, DB::table('otros_productos_ventas_diarias')->where('producto_id', $producto)->count());
    }

    public function test_new_lot_blocks_a_sale_price_below_weighted_cost(): void
    {
        $producto = $this->crearProducto('CONGELADO');
        $detalleAnterior = $this->crearLote($producto, 1);
        DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleAnterior)->update([
            'costo_kilo' => 12, 'costo_total_compra' => 12, 'precio_venta' => 13,
        ]);

        $payload = [
            'producto_id' => $producto, 'cantidad' => 3, 'costo_kilo' => 8,
            'costo_total_compra' => 24, 'precio_venta' => 8.99,
            'codigo_comprobante' => 'MIN-' . bin2hex(random_bytes(3)),
            'fecha_ingreso' => now('America/Lima')->toDateString(), 'proveedor_id' => $this->proveedorId,
        ];

        $this->postJson('/api/otros-productos/lotes', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'El precio de venta no puede ser menor a S/ 9.00 para evitar pérdidas.');

        $this->postJson('/api/otros-productos/lotes', [...$payload, 'precio_venta' => 9])
            ->assertCreated()
            ->assertJsonPath('precio_venta', 9);
    }

    public function test_complete_flow_creates_closes_reopens_and_cancels_without_losing_history(): void
    {
        $fecha = '2099-01-02';
        $producto = $this->crearProducto('CONGELADO');
        $detalleLote = $this->crearLote($producto, 10);

        $pedido = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $this->clienteId,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => "{$fecha} 10:00:00",
            'detalles' => [[
                'producto_id' => $producto, 'cantidad' => 3, 'unidad' => 'KG',
                'descripcion' => DB::table('productos')->where('producto_id', $producto)->value('nombre'),
                'precio_unitario' => 10,
            ]],
        ])->assertCreated()->json('pedido_id');

        $this->assertDatabaseHas('otros_productos_ventas_diarias', [
            'pedido_id' => $pedido, 'origen' => 'PEDIDO_DELIVERY', 'estado' => 'ACTIVA',
        ]);
        $this->assertEquals(7, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));

        $this->postJson('/api/otros-productos/ventas-diarias/cerrar', ['fecha' => $fecha])->assertOk();
        $this->assertEquals(7, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));

        $this->postJson('/api/otros-productos/ventas-diarias/reabrir', ['fecha' => $fecha])->assertOk();
        $this->assertEquals(7, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));

        $this->postJson('/api/otros-productos/ventas-diarias/cerrar', ['fecha' => $fecha])->assertOk();
        $this->patchJson("/api/pedidos-delivery/{$pedido}/gestion", [
            'estado_id' => 5, 'motivo_cancelacion' => 'Cliente canceló después del cierre',
            'estado_pago' => 'PENDIENTE', 'monto_recibido' => 0, 'pago_parcial' => 0,
        ])->assertOk();

        $this->assertEquals(10, (float) DB::table('compras_lote_detalle')->where('compra_lote_detalle_id', $detalleLote)->value('cantidad'));
        $this->assertDatabaseHas('otros_productos_ventas_diarias', [
            'pedido_id' => $pedido, 'estado' => 'ANULADA', 'motivo_anulacion' => 'Cliente canceló después del cierre',
        ]);
    }

    public function test_factura_and_boleta_are_synchronized_in_backend_without_duplicates(): void
    {
        $producto = $this->crearProducto('CONGELADO');
        $this->crearLote($producto, 10);
        $detalle = [
            'producto_id' => $producto, 'descripcion' => DB::table('productos')->where('producto_id', $producto)->value('nombre'),
            'unidad' => 'KG', 'cantidad' => 2, 'precio_unitario' => 12,
        ];
        $base = [
            'fecha_emision' => now('America/Lima')->toDateString(), 'moneda' => 'PEN', 'forma_pago' => 'Contado',
            'metodo_pago' => 'efectivo', 'referencia_pago' => null, 'pedido_id' => null,
            'cliente_direccion' => 'Dirección', 'monto_recibido' => 24, 'vuelto' => 0, 'detalles' => [$detalle],
        ];

        $facturaId = $this->postJson('/api/ventas', [...$base,
            'tipo_comprobante' => 'factura', 'cliente_tipo_documento' => 'ruc',
            'cliente_documento' => '20123456789', 'cliente_nombre' => 'EMPRESA PRUEBA SAC',
        ])->assertCreated()->json('comprobante_venta_id');
        $this->servicio->sincronizarComprobante((int) $facturaId);

        $this->assertSame(1, DB::table('otros_productos_ventas_diarias')->where('comprobante_venta_id', $facturaId)->count());
        $this->assertDatabaseHas('otros_productos_ventas_diarias', [
            'comprobante_venta_id' => $facturaId, 'origen' => 'FACTURA', 'estado' => 'ACTIVA',
        ]);

        $boletaId = $this->postJson('/api/ventas', [...$base,
            'tipo_comprobante' => 'boleta', 'cliente_tipo_documento' => 'dni',
            'cliente_documento' => '12345678', 'cliente_nombre' => 'CLIENTE PRUEBA',
        ])->assertCreated()->json('comprobante_venta_id');
        $this->assertDatabaseHas('otros_productos_ventas_diarias', [
            'comprobante_venta_id' => $boletaId, 'origen' => 'BOLETA', 'estado' => 'ACTIVA',
        ]);

        $this->postJson("/api/ventas/{$boletaId}/anular", ['motivo' => 'Error antes del cierre'])->assertOk();
        $this->assertDatabaseMissing('otros_productos_ventas_diarias', ['comprobante_venta_id' => $boletaId]);
    }

    private function crearProducto(string $grupo): int
    {
        return DB::table('productos')->insertGetId([
            'nombre' => $grupo . ' PRUEBA ' . bin2hex(random_bytes(3)),
            'activo' => 1,
            'grupo_venta' => $grupo,
            'precio_venta_kg' => $grupo === 'CONGELADO' ? 10 : null,
        ]);
    }

    private function crearPedido(): int
    {
        return DB::table('pedidos')->insertGetId([
            'cliente_id' => $this->clienteId, 'vendedor_usuario_id' => $this->usuario->usuario_id,
            'delivery_usuario_id' => null, 'estado_id' => 1, 'fecha_hora_creacion' => now('America/Lima'),
            'fecha_hora_entrega' => null, 'motivo_cancelacion' => null, 'total' => 0,
            'tipo_pedido' => 'DELIVERY', 'mesa' => null,
        ]);
    }

    private function crearDetallePedido(int $pedido, int $producto, float $cantidad, float $precio, ?string $presentacion = null, ?float $cantidadPresentacion = null, ?float $factor = null): int
    {
        $nombre = DB::table('productos')->where('producto_id', $producto)->value('nombre');
        return DB::table('pedido_detalle')->insertGetId([
            'pedido_id' => $pedido, 'producto_id' => $producto, 'cantidad' => $cantidad,
            'precio_unitario' => $precio, 'subtotal' => round($cantidad * $precio, 2),
            'descripcion' => $nombre, 'unidad' => 'UND', 'presentacion_venta' => $presentacion,
            'cantidad_presentacion' => $cantidadPresentacion, 'factor_conversion' => $factor,
        ]);
    }

    private function crearLote(int $producto, float $cantidad): int
    {
        $lote = DB::table('compras_lote')->insertGetId([
            'usuario_id' => $this->usuario->usuario_id, 'proveedor_id' => null,
            'codigo_comprobante' => 'TEST-' . bin2hex(random_bytes(3)),
            'fecha_ingreso' => now('America/Lima')->toDateString(), 'estado' => 'ABIERTO', 'creado_en' => now(),
        ]);
        return DB::table('compras_lote_detalle')->insertGetId([
            'compra_lote_id' => $lote, 'producto_id' => $producto, 'cantidad' => $cantidad,
            'presentacion_ingreso' => null, 'cantidad_presentacion' => null, 'factor_conversion' => null,
            'costo_kilo' => 5, 'costo_total_compra' => $cantidad * 5, 'precio_venta' => 10,
        ]);
    }
}
