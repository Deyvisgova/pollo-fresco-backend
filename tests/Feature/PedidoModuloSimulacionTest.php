<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\PedidoPago;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PedidoModuloSimulacionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_usuario_con_permisos_multiples_puede_cambiar_de_contexto_y_cerrar_un_delivery(): void
    {
        $usuario = $this->crearUsuario(1, 'multi', [1, 2, 3]);
        $vendedor = $this->crearUsuario(2, 'solo-vendedor', [2]);
        $cliente = $this->crearCliente('Simulación Roles');

        Sanctum::actingAs($usuario, ['role:vendor']);

        $pedido = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'delivery_usuario_id' => $usuario->id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 1,
                'unidad' => 'KG',
                'descripcion' => 'Pollo de simulación',
                'precio_unitario' => 20,
            ]],
        ])->assertCreated()->json();

        $pedidoId = (int) $pedido['pedido_id'];

        // Un vendedor sin permiso administrativo no debe consultar el historial.
        Sanctum::actingAs($vendedor, ['role:vendor']);
        $this->getJson('/api/pedidos-delivery?rol=vendedor')->assertForbidden();

        Sanctum::actingAs($usuario, ['role:delivery']);

        $this->getJson('/api/pedidos-delivery?rol=delivery')
            ->assertOk()
            ->assertJsonFragment(['pedido_id' => $pedidoId]);

        $gestion = $this->patchJson("/api/pedidos-delivery/{$pedidoId}/gestion", [
            'estado_id' => 2,
            'estado_pago' => 'COMPLETO',
            'monto_recibido' => 25,
            'pago_parcial' => 20,
        ])->assertOk()
            ->assertJsonPath('estado_id', 2)
            ->assertJsonPath('estado_pago_calculado', 'COMPLETO')
            ->assertJsonPath('saldo_pendiente', 0)
            ->json();

        $pago = PedidoPago::query()->where('pedido_id', $pedidoId)->firstOrFail();
        $this->assertSame('5.00', number_format((float) $pago->vuelto, 2, '.', ''));
        $this->assertNotEmpty($gestion['pagos']);

        $this->patchJson("/api/pedidos-delivery/{$pedidoId}/pagos/{$pago->pedido_pago_id}/vuelto-entregado")
            ->assertOk();

        $this->assertNotNull($pago->fresh()->vuelto_entregado_en);

        // Un pedido cerrado no debe reabrirse desde una llamada directa al API.
        $this->patchJson("/api/pedidos-delivery/{$pedidoId}/gestion", [
            'estado_id' => 1,
            'estado_pago' => 'PENDIENTE',
            'monto_recibido' => 0,
            'pago_parcial' => 0,
        ])->assertStatus(409);

        Sanctum::actingAs($usuario, ['role:admin']);

        $this->getJson('/api/pedidos-delivery?rol=supervision')
            ->assertOk()
            ->assertJsonFragment(['pedido_id' => $pedidoId]);
    }

    public function test_solo_se_puede_asignar_delivery_a_un_usuario_con_ese_permiso(): void
    {
        $vendedor = $this->crearUsuario(2, 'vendedor', [2]);
        $sinPermisoDelivery = $this->crearUsuario(1, 'admin-sin-delivery', [1, 2]);
        $cliente = $this->crearCliente('Simulación Asignación');

        Sanctum::actingAs($vendedor, ['role:vendor']);

        $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'delivery_usuario_id' => $sinPermisoDelivery->id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 1,
                'unidad' => 'KG',
                'descripcion' => 'Pollo asignación',
                'precio_unitario' => 12,
            ]],
        ])->assertUnprocessable();
    }

    public function test_un_delivery_con_permiso_vendedor_puede_registrar_al_entrar_como_vendedor(): void
    {
        $usuario = $this->crearUsuario(3, 'delivery-vendedor', [2, 3]);
        $cliente = $this->crearCliente('Simulación Cambio Rol');
        $password = 'Temporal-Segura-2026!';

        $login = $this->postJson('/api/auth/login', [
            'usuario' => $usuario->usuario,
            'password' => $password,
        ])->assertOk()
            ->assertJsonPath('requires_role_selection', true);

        $token = $this->postJson('/api/auth/select-role', [
            'challenge' => $login->json('role_challenge'),
            'role' => 'vendor',
        ])->assertOk()
            ->assertJsonPath('user.role', 'cashier')
            ->json('token');

        $this->withToken($token)->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 1,
                'unidad' => 'KG',
                'descripcion' => 'Cambio de rol',
                'precio_unitario' => 16,
            ]],
        ])->assertCreated();
    }

    public function test_un_vendedor_con_permiso_delivery_puede_entrar_como_delivery_y_gestionar(): void
    {
        $usuario = $this->crearUsuario(2, 'vendedor-delivery', [2, 3]);
        $cliente = $this->crearCliente('Simulación Delivery Alterno');
        $password = 'Temporal-Segura-2026!';

        $loginVendedor = $this->postJson('/api/auth/login', [
            'usuario' => $usuario->usuario,
            'password' => $password,
            'role' => 'vendor',
        ])->assertOk()
            ->assertJsonPath('user.role', 'cashier')
            ->json('token');

        $pedido = $this->withToken($loginVendedor)->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 1,
                'unidad' => 'KG',
                'descripcion' => 'Cambio a delivery',
                'precio_unitario' => 21,
            ]],
        ])->assertCreated()->json();

        $loginDelivery = $this->postJson('/api/auth/login', [
            'usuario' => $usuario->usuario,
            'password' => $password,
            'role' => 'delivery',
        ])->assertOk()
            ->assertJsonPath('user.role', 'delivery')
            ->json('token');

        $pedidoId = (int) $pedido['pedido_id'];
        app('auth')->forgetGuards();
        $deliveryIndex = $this->flushHeaders()->withToken($loginDelivery)->getJson('/api/pedidos-delivery?rol=delivery');
        $deliveryIndex
            ->assertOk()
            ->assertJsonFragment(['pedido_id' => $pedidoId]);

        $this->flushHeaders()->withToken($loginDelivery)->patchJson("/api/pedidos-delivery/{$pedidoId}/gestion", [
            'estado_id' => 2,
            'estado_pago' => 'COMPLETO',
            'monto_recibido' => 21,
            'pago_parcial' => 21,
        ])->assertOk()
            ->assertJsonPath('estado_id', 2)
            ->assertJsonPath('estado_pago_calculado', 'COMPLETO');
    }

    public function test_delivery_mesa_parcial_no_entregado_pagos_y_vuelto(): void
    {
        $vendedor = $this->crearUsuario(2, 'vendedor-flujo', [2]);
        $delivery = $this->crearUsuario(3, 'delivery-flujo', [3]);
        $admin = $this->crearUsuario(1, 'admin-flujo', [1, 2, 3]);
        $cliente = $this->crearCliente('Simulación Operativa');

        Sanctum::actingAs($vendedor, ['role:vendor']);

        $mesaId = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'MESA',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 2,
                'unidad' => 'KG',
                'descripcion' => 'Mesa pollo',
                'precio_unitario' => 30,
            ]],
        ])->assertCreated()
            ->assertJsonPath('estado_id', 2)
            ->assertJsonPath('mesa', null)
            ->assertJsonPath('total_entregado', '60.00')
            ->json('pedido_id');

        Sanctum::actingAs($admin, ['role:admin']);
        $this->postJson("/api/pedidos-delivery/{$mesaId}/pagos", ['monto' => 30])
            ->assertOk()
            ->assertJsonPath('estado_pago_calculado', 'PARCIAL')
            ->assertJsonPath('saldo_pendiente', 30);
        $this->postJson("/api/pedidos-delivery/{$mesaId}/pagos", ['monto' => 30])
            ->assertOk()
            ->assertJsonPath('estado_pago_calculado', 'COMPLETO')
            ->assertJsonPath('saldo_pendiente', 0);

        Sanctum::actingAs($vendedor, ['role:vendor']);
        $partial = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'delivery_usuario_id' => $delivery->id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [
                ['cantidad' => 2, 'unidad' => 'KG', 'descripcion' => 'Parcial pollo', 'precio_unitario' => 15],
                ['cantidad' => 1, 'unidad' => 'KG', 'descripcion' => 'Parcial patitas', 'precio_unitario' => 10],
            ],
        ])->assertCreated()->json();

        $partialDetailId = (int) $partial['detalles'][0]['pedido_detalle_id'];
        $partialId = (int) $partial['pedido_id'];

        Sanctum::actingAs($delivery, ['role:delivery']);
        $partialPayment = $this->patchJson("/api/pedidos-delivery/{$partialId}/gestion", [
            'estado_id' => 6,
            'detalles_entrega' => [[
                'pedido_detalle_id' => $partialDetailId,
                'cantidad_entregada' => 1,
            ]],
            'estado_pago' => 'COMPLETO',
            'monto_recibido' => 20,
            'pago_parcial' => 15,
        ])->assertOk()
            ->assertJsonPath('estado_id', 6)
            ->assertJsonPath('total_entregado', '15.00')
            ->assertJsonPath('estado_pago_calculado', 'COMPLETO')
            ->json();

        $partialPaymentId = (int) collect($partialPayment['pagos'])->first()['pedido_pago_id'];
        $this->patchJson("/api/pedidos-delivery/{$partialId}/pagos/{$partialPaymentId}/vuelto-entregado")
            ->assertOk();

        Sanctum::actingAs($vendedor, ['role:vendor']);
        $noEntregado = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'delivery_usuario_id' => $delivery->id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 1,
                'unidad' => 'KG',
                'descripcion' => 'Incidencia puerta',
                'precio_unitario' => 18,
            ]],
        ])->assertCreated()->json('pedido_id');

        Sanctum::actingAs($delivery, ['role:delivery']);
        $this->patchJson("/api/pedidos-delivery/{$noEntregado}/gestion", [
            'estado_id' => 5,
            'motivo_cancelacion' => 'El cliente no abrió la puerta',
            'estado_pago' => 'PENDIENTE',
            'monto_recibido' => 0,
            'pago_parcial' => 0,
        ])->assertOk()
            ->assertJsonPath('estado_id', 5)
            ->assertJsonPath('estado_pago_calculado', 'NO_APLICA')
            ->assertJsonPath('saldo_pendiente', 0);
    }

    public function test_cobros_atrasados_muestra_un_delivery_antiguo_con_saldo(): void
    {
        $vendedor = $this->crearUsuario(2, 'vendedor-cobros', [2]);
        $delivery = $this->crearUsuario(3, 'delivery-cobros', [3]);
        $cliente = $this->crearCliente('Simulación Cobro Atrasado');

        Sanctum::actingAs($vendedor, ['role:vendor']);
        $pedido = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'delivery_usuario_id' => $delivery->id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->subDay()->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 1,
                'unidad' => 'KG',
                'descripcion' => 'Cobro antiguo',
                'precio_unitario' => 20,
            ]],
        ])->assertCreated()->json();

        Sanctum::actingAs($delivery, ['role:delivery']);
        $this->patchJson("/api/pedidos-delivery/{$pedido['pedido_id']}/gestion", [
            'estado_id' => 2,
            'estado_pago' => 'PARCIAL',
            'monto_recibido' => 10,
            'pago_parcial' => 10,
        ])->assertOk()
            ->assertJsonPath('estado_pago_calculado', 'PARCIAL')
            ->assertJsonPath('saldo_pendiente', 10);

        $cuentas = $this->getJson('/api/pedidos-delivery/cobros-atrasados')
            ->assertOk()
            ->json();
        $cuenta = collect($cuentas)->firstWhere('cliente.cliente_id', $cliente->cliente_id);

        $this->assertNotNull($cuenta);
        $this->assertSame(10.0, (float) $cuenta['saldo_pendiente']);
        $this->assertContains((int) $pedido['pedido_id'], array_column($cuenta['pedidos'], 'pedido_id'));
    }

    public function test_cobro_atrasado_distribuye_un_adelanto_desde_la_deuda_mas_antigua(): void
    {
        $vendedor = $this->crearUsuario(2, 'vendedor-cuenta', [2]);
        $delivery = $this->crearUsuario(3, 'delivery-cuenta', [3]);
        $cliente = $this->crearCliente('Simulación Adelanto Cuenta');

        Sanctum::actingAs($vendedor, ['role:vendor']);
        $primero = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->subDays(2)->setTime(10, 0)->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 2,
                'unidad' => 'KG',
                'descripcion' => 'Cuenta antigua',
                'precio_unitario' => 50,
            ]],
        ])->assertCreated()->json();

        $segundo = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->subDay()->setTime(15, 0)->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 3,
                'unidad' => 'KG',
                'descripcion' => 'Cuenta reciente',
                'precio_unitario' => 50,
            ]],
        ])->assertCreated()->json();

        $primeroId = (int) $primero['pedido_id'];
        $segundoId = (int) $segundo['pedido_id'];
        Sanctum::actingAs($delivery, ['role:delivery']);

        foreach ([$primeroId, $segundoId] as $pedidoId) {
            $this->patchJson("/api/pedidos-delivery/{$pedidoId}/gestion", [
                'estado_id' => 2,
                'estado_pago' => 'PENDIENTE',
                'monto_recibido' => 0,
                'pago_parcial' => 0,
            ])->assertOk();
        }

        $this->postJson("/api/pedidos-delivery/cobros-atrasados/clientes/{$cliente->cliente_id}/pagos", [
            'monto' => 120,
            'modo' => 'automatico',
        ])->assertOk()
            ->assertJsonPath('monto_aplicado', 120)
            ->assertJsonPath('saldo_cuenta_antes', 250)
            ->assertJsonPath('saldo_cuenta_despues', 130)
            ->assertJsonPath('aplicaciones.0.pedido_id', $primeroId)
            ->assertJsonPath('aplicaciones.0.monto_aplicado', 100)
            ->assertJsonPath('aplicaciones.0.estado_pago', 'COMPLETO')
            ->assertJsonPath('aplicaciones.1.pedido_id', $segundoId)
            ->assertJsonPath('aplicaciones.1.monto_aplicado', 20)
            ->assertJsonPath('aplicaciones.1.estado_pago', 'PARCIAL');
    }

    public function test_cobro_atrasado_permite_elegir_un_pedido_y_no_desborda_su_saldo(): void
    {
        $vendedor = $this->crearUsuario(2, 'vendedor-pedido', [2]);
        $delivery = $this->crearUsuario(3, 'delivery-pedido', [3]);
        $cliente = $this->crearCliente('Simulación Pedido Elegido');

        Sanctum::actingAs($vendedor, ['role:vendor']);
        $primero = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->subDays(2)->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 2,
                'unidad' => 'KG',
                'descripcion' => 'Pedido elegido antiguo',
                'precio_unitario' => 20,
            ]],
        ])->assertCreated()->json();

        $segundo = $this->postJson('/api/pedidos-delivery', [
            'cliente_id' => $cliente->cliente_id,
            'tipo_pedido' => 'DELIVERY',
            'fecha_hora_creacion' => now('America/Lima')->subDay()->toDateTimeString(),
            'detalles' => [[
                'cantidad' => 3,
                'unidad' => 'KG',
                'descripcion' => 'Pedido elegido reciente',
                'precio_unitario' => 20,
            ]],
        ])->assertCreated()->json();

        $primeroId = (int) $primero['pedido_id'];
        $segundoId = (int) $segundo['pedido_id'];
        Sanctum::actingAs($delivery, ['role:delivery']);

        foreach ([$primeroId, $segundoId] as $pedidoId) {
            $this->patchJson("/api/pedidos-delivery/{$pedidoId}/gestion", [
                'estado_id' => 2,
                'estado_pago' => 'PENDIENTE',
                'monto_recibido' => 0,
                'pago_parcial' => 0,
            ])->assertOk();
        }

        $this->postJson("/api/pedidos-delivery/cobros-atrasados/clientes/{$cliente->cliente_id}/pagos", [
            'monto' => 55,
            'modo' => 'pedido',
            'pedido_id' => $segundoId,
        ])->assertOk()
            ->assertJsonPath('monto_aplicado', 55)
            ->assertJsonPath('aplicaciones.0.pedido_id', $segundoId)
            ->assertJsonPath('aplicaciones.0.saldo_pendiente', 5)
            ->assertJsonPath('saldo_cuenta_despues', 45);

        $this->postJson("/api/pedidos-delivery/cobros-atrasados/clientes/{$cliente->cliente_id}/pagos", [
            'monto' => 6,
            'modo' => 'pedido',
            'pedido_id' => $segundoId,
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'El monto supera el saldo del pedido seleccionado. Usa el modo automático para repartirlo entre pedidos.');
    }

    private function crearCliente(string $apellido): Cliente
    {
        return Cliente::create([
            'dni' => null,
            'ruc' => null,
            'nombres' => 'Cliente',
            'apellidos' => $apellido,
            'nombre_empresa' => '',
            'celular' => '999999999',
            'direccion' => 'Dirección de simulación',
            'direccion_fiscal' => null,
            'referencias' => null,
            'activo' => 1,
        ]);
    }

    private function crearUsuario(int $rolId, string $prefijo, array $rolesPermitidos): User
    {
        $sufijo = bin2hex(random_bytes(4));

        return User::create([
            'rol_id' => $rolId,
            'roles_permitidos' => $rolesPermitidos,
            'nombres' => 'Prueba',
            'apellidos' => 'Pedidos',
            'usuario' => "{$prefijo}_{$sufijo}",
            'email' => "{$prefijo}_{$sufijo}@example.test",
            'telefono' => null,
            'password_hash' => Hash::make('Temporal-Segura-2026!'),
            'activo' => true,
        ]);
    }
}
