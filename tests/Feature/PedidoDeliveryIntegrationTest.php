<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\PedidoPago;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PedidoDeliveryIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private User $delivery;
    private User $vendor;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->delivery = $this->crearUsuario(3, 'delivery');
        $this->vendor = $this->crearUsuario(2, 'vendor');
        $this->cliente = Cliente::create([
            'dni' => null,
            'ruc' => null,
            'nombres' => 'Cliente',
            'apellidos' => 'Integración',
            'nombre_empresa' => '',
            'celular' => '999999999',
            'direccion' => 'Dirección de prueba',
            'direccion_fiscal' => null,
            'referencias' => null,
            'activo' => 1,
        ]);
        Sanctum::actingAs($this->delivery, ['role:delivery']);
    }

    public function test_delivery_index_includes_accumulated_pending_orders(): void
    {
        $anterior = $this->crearPedido(1, now('America/Lima')->subDays(2));

        $this->getJson('/api/pedidos-delivery?rol=delivery')
            ->assertOk()
            ->assertJsonFragment(['pedido_id' => $anterior->pedido_id]);
    }

    public function test_vendor_cannot_read_registered_orders(): void
    {
        Sanctum::actingAs($this->vendor, ['role:vendor']);

        $this->getJson('/api/pedidos-delivery?rol=vendedor')
            ->assertForbidden();
    }

    public function test_terminal_state_cannot_silently_discard_a_payment(): void
    {
        $pedido = $this->crearPedido();

        $this->patchJson("/api/pedidos-delivery/{$pedido->pedido_id}/gestion", [
            'estado_id' => 5,
            'motivo_cancelacion' => 'No se encontró al cliente',
            'estado_pago' => 'COMPLETO',
            'monto_recibido' => 100,
            'pago_parcial' => 100,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('pedidos', ['pedido_id' => $pedido->pedido_id, 'estado_id' => 1]);
        $this->assertDatabaseMissing('pedido_pagos', ['pedido_id' => $pedido->pedido_id]);

        $this->patchJson("/api/pedidos-delivery/{$pedido->pedido_id}/gestion", [
            'estado_id' => 5,
            'motivo_cancelacion' => 'No se encontró al cliente',
            'estado_pago' => 'PENDIENTE',
            'monto_recibido' => 0,
            'pago_parcial' => 0,
        ])->assertOk()
            ->assertJsonPath('estado_pago_calculado', 'NO_APLICA')
            ->assertJsonPath('saldo_pendiente', 0)
            ->assertJsonPath('motivo_cancelacion', 'No se encontró al cliente');
    }

    public function test_terminal_state_requires_a_manual_detail(): void
    {
        $pedido = $this->crearPedido();

        $this->patchJson("/api/pedidos-delivery/{$pedido->pedido_id}/gestion", [
            'estado_id' => 5,
            'motivo_cancelacion' => 'No',
            'estado_pago' => 'PENDIENTE',
            'monto_recibido' => 0,
            'pago_parcial' => 0,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['motivo_cancelacion']);

        $this->assertDatabaseHas('pedidos', [
            'pedido_id' => $pedido->pedido_id,
            'estado_id' => 1,
        ]);
    }

    public function test_partial_delivery_records_selected_quantities_and_charges_only_delivered_products(): void
    {
        $pedido = $this->crearPedido();
        $pollo = PedidoDetalle::create([
            'pedido_id' => $pedido->pedido_id,
            'producto_id' => null,
            'clasificacion_huevo_id' => null,
            'cantidad' => 2,
            'cantidad_entregada' => null,
            'precio_unitario' => 30,
            'subtotal' => 60,
            'descripcion' => 'Pollo fresco',
            'unidad' => 'KG',
        ]);
        $menudencia = PedidoDetalle::create([
            'pedido_id' => $pedido->pedido_id,
            'producto_id' => null,
            'clasificacion_huevo_id' => null,
            'cantidad' => 1,
            'cantidad_entregada' => null,
            'precio_unitario' => 40,
            'subtotal' => 40,
            'descripcion' => 'Menudencia',
            'unidad' => 'KG',
        ]);

        $this->patchJson("/api/pedidos-delivery/{$pedido->pedido_id}/gestion", [
            'estado_id' => 6,
            'detalles_entrega' => [
                ['pedido_detalle_id' => $pollo->pedido_detalle_id, 'cantidad_entregada' => 2.0001],
            ],
            'estado_pago' => 'PENDIENTE',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'La cantidad entregada no puede superar la cantidad solicitada.');

        $this->patchJson("/api/pedidos-delivery/{$pedido->pedido_id}/gestion", [
            'estado_id' => 6,
            'detalles_entrega' => [
                ['pedido_detalle_id' => $pollo->pedido_detalle_id, 'cantidad_entregada' => 1],
                ['pedido_detalle_id' => $menudencia->pedido_detalle_id, 'cantidad_entregada' => 0],
            ],
            'estado_pago' => 'COMPLETO',
            'monto_recibido' => 40,
            'pago_parcial' => 30,
        ])->assertOk()
            ->assertJsonPath('estado_id', 6)
            ->assertJsonPath('total_entregado', '30.00')
            ->assertJsonPath('saldo_pendiente', 0)
            ->assertJsonPath('estado_pago_calculado', 'COMPLETO');

        $this->assertDatabaseHas('pedido_detalle', [
            'pedido_detalle_id' => $pollo->pedido_detalle_id,
            'cantidad_entregada' => 1,
        ]);
        $this->assertDatabaseHas('pedido_detalle', [
            'pedido_detalle_id' => $menudencia->pedido_detalle_id,
            'cantidad_entregada' => 0,
        ]);
        $this->assertDatabaseHas('pedido_pagos', [
            'pedido_id' => $pedido->pedido_id,
            'pago_parcial' => 30,
            'vuelto' => 10,
        ]);
    }

    public function test_location_requires_a_complete_pair_and_accepts_an_edited_frontis_url(): void
    {
        $pedido = $this->crearPedido();

        $this->postJson("/api/pedidos-delivery/{$pedido->pedido_id}/ubicacion-evidencia", [
            'latitud' => -6.062585,
        ])->assertUnprocessable()->assertJsonValidationErrors(['longitud']);

        $this->postJson("/api/pedidos-delivery/{$pedido->pedido_id}/ubicacion-evidencia", [
            'latitud' => -6.062585,
            'longitud' => -76.9708283,
            'foto_frontis_url' => 'https://example.test/frontis/casa.webp',
            'referencias' => 'Portón verde',
        ])->assertOk()->assertJsonPath('foto_frontis_url', 'https://example.test/frontis/casa.webp');

        $this->assertDatabaseHas('pedidos', [
            'pedido_id' => $pedido->pedido_id,
            'foto_frontis_url' => 'https://example.test/frontis/casa.webp',
        ]);
    }

    public function test_change_delivery_is_persisted_in_the_backend(): void
    {
        $pedido = $this->crearPedido(2);
        $pago = PedidoPago::create([
            'pedido_id' => $pedido->pedido_id,
            'registrado_por' => $this->delivery->id,
            'fecha_hora' => now(),
            'estado_pago' => 'COMPLETO',
            'pago_parcial' => 100,
            'vuelto' => 10,
        ]);

        $this->patchJson("/api/pedidos-delivery/{$pedido->pedido_id}/pagos/{$pago->pedido_pago_id}/vuelto-entregado")
            ->assertOk();

        $this->assertDatabaseHas('pedido_pagos', [
            'pedido_pago_id' => $pago->pedido_pago_id,
            'vuelto_entregado_por' => $this->delivery->id,
        ]);
        $this->assertNotNull($pago->fresh()->vuelto_entregado_en);
    }

    public function test_delivery_cannot_use_admin_accounts_receivable_contract(): void
    {
        $this->getJson('/api/cuentas-por-cobrar')->assertForbidden();
        $this->postJson("/api/cuentas-por-cobrar/clientes/{$this->cliente->cliente_id}/pagos", ['monto' => 10])
            ->assertForbidden();
    }

    public function test_mesa_is_recorded_as_delivered_and_can_be_paid_later(): void
    {
        Sanctum::actingAs($this->vendor, ['role:vendor']);

        $id = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $this->cliente->cliente_id,
            'tipo_pedido' => 'MESA',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 2,
                'unidad' => 'KG',
                'descripcion' => 'Pollo fresco',
                'precio_unitario' => 50,
            ]],
        ])->assertCreated()
            ->assertJsonPath('tipo_pedido', 'MESA')
            ->assertJsonPath('mesa', null)
            ->assertJsonPath('estado_id', 2)
            ->assertJsonPath('estado_pago_calculado', 'PENDIENTE')
            ->json('pedido_id');

        $this->assertDatabaseHas('pedidos', [
            'pedido_id' => $id,
            'estado_id' => 2,
            'delivery_usuario_id' => null,
            'total_entregado' => 100,
        ]);
        $this->assertDatabaseHas('pedido_detalle', [
            'pedido_id' => $id,
            'cantidad_entregada' => 2,
        ]);

        $admin = $this->crearUsuario(1, 'admin-mesa');
        Sanctum::actingAs($admin, ['role:admin']);

        $this->postJson("/api/pedidos-delivery/{$id}/pagos", ['monto' => 30])
            ->assertOk()
            ->assertJsonPath('estado_id', 2)
            ->assertJsonPath('estado_pago_calculado', 'PARCIAL')
            ->assertJsonPath('saldo_pendiente', 70);

        $cuentas = $this->getJson('/api/cuentas-por-cobrar')->assertOk()->json();
        $cuenta = collect($cuentas)->firstWhere('cliente.cliente_id', $this->cliente->cliente_id);
        $this->assertNotNull($cuenta);
        $this->assertContains($id, array_column($cuenta['pedidos'], 'pedido_id'));

        $pagoFinal = $this->postJson("/api/pedidos-delivery/{$id}/pagos", ['monto' => 70])
            ->assertOk()
            ->assertJsonPath('estado_id', 2)
            ->assertJsonPath('estado_pago_calculado', 'COMPLETO')
            ->json();
        $this->assertContains($id, array_column($pagoFinal['pagos'], 'pedido_id'));

        $this->getJson("/api/ventas/preparar-desde-pedido/{$id}")
            ->assertOk()
            ->assertJsonPath('pagado_completo', true);

        $cuentas = $this->getJson('/api/cuentas-por-cobrar')->assertOk()->json();
        $this->assertFalse(collect($cuentas)
            ->flatMap(fn (array $cuenta) => $cuenta['pedidos'] ?? [])
            ->contains('pedido_id', $id));
    }

    private function crearPedido(int $estado = 1, mixed $fecha = null): Pedido
    {
        return Pedido::create([
            'cliente_id' => $this->cliente->cliente_id,
            'vendedor_usuario_id' => $this->vendor->id,
            'delivery_usuario_id' => $this->delivery->id,
            'estado_id' => $estado,
            'tipo_pedido' => 'DELIVERY',
            'mesa' => null,
            'fecha_hora_creacion' => $fecha ?? now('America/Lima'),
            'fecha_hora_entrega' => $estado === 2 ? now('America/Lima') : null,
            'motivo_cancelacion' => null,
            'total' => 100,
            'total_entregado' => null,
        ]);
    }

    private function crearUsuario(int $rolId, string $prefijo): User
    {
        $sufijo = bin2hex(random_bytes(4));

        return User::create([
            'rol_id' => $rolId,
            'roles_permitidos' => [$rolId],
            'nombres' => 'Prueba',
            'apellidos' => 'Delivery',
            'usuario' => "{$prefijo}_{$sufijo}",
            'email' => "{$prefijo}_{$sufijo}@example.test",
            'telefono' => null,
            'password_hash' => Hash::make('Temporal-Segura-2026!'),
            'activo' => true,
        ]);
    }
}
