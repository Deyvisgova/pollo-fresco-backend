<?php

namespace Database\Seeders;

use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\PedidoPago;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SimularCobrosAtrasadosSeeder extends Seeder
{
    /**
     * Carga casos de demostración para revisar Cobros atrasados en local.
     *
     * Los registros usan clientes marcados como DEMO LOCAL y no modifican
     * pedidos existentes. Si se ejecuta nuevamente, no duplica los casos.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
        $usuarioRegistro = User::query()
            ->where('rol_id', User::roleIdFromName(User::ROLE_ADMIN))
            ->where('activo', true)
            ->orderBy('usuario_id')
            ->first()
            ?? User::query()->where('activo', true)->orderBy('usuario_id')->firstOrFail();

        $clienteCuenta = Cliente::updateOrCreate(
            ['dni' => '99999998'],
            [
                'nombres' => 'CLIENTE DEMO',
                'apellidos' => 'CUENTA ATRASADA',
                'nombre_empresa' => '',
                'celular' => '999999998',
                'direccion' => 'Dirección de prueba local',
                'direccion_fiscal' => null,
                'referencias' => 'Datos de demostración, no es cliente real.',
                'activo' => true,
            ]
        );

        $clienteParcial = Cliente::updateOrCreate(
            ['dni' => '99999997'],
            [
                'nombres' => 'CLIENTE DEMO',
                'apellidos' => 'PAGO PARCIAL',
                'nombre_empresa' => '',
                'celular' => '999999997',
                'direccion' => 'Dirección de prueba local',
                'direccion_fiscal' => null,
                'referencias' => 'Datos de demostración, no es cliente real.',
                'activo' => true,
            ]
        );

        $this->crearPedidoDemo(
            cliente: $clienteCuenta,
            fecha: Carbon::now('America/Lima')->subDays(2)->setTime(10, 0),
            descripcion: 'Pollo fresco - DEMO anteayer',
            cantidad: 2,
            precio: 50,
            usuarioRegistro: $usuarioRegistro,
        );

        $this->crearPedidoDemo(
            cliente: $clienteCuenta,
            fecha: Carbon::now('America/Lima')->subDay()->setTime(15, 30),
            descripcion: 'Patitas - DEMO ayer',
            cantidad: 3,
            precio: 50,
            usuarioRegistro: $usuarioRegistro,
        );

        $pedidoParcial = $this->crearPedidoDemo(
            cliente: $clienteParcial,
            fecha: Carbon::now('America/Lima')->subDay()->setTime(17, 45),
            descripcion: 'Mollejitas - DEMO pago parcial',
            cantidad: 2,
            precio: 40,
            usuarioRegistro: $usuarioRegistro,
        );

        if (! $pedidoParcial->wasRecentlyCreated) {
            return;
        }

        PedidoPago::create([
            'pedido_id' => $pedidoParcial->pedido_id,
            'registrado_por' => $usuarioRegistro->usuario_id,
            'fecha_hora' => $pedidoParcial->fecha_hora_creacion,
            'estado_pago' => 'PARCIAL',
            'pago_parcial' => 30,
            'vuelto' => 0,
        ]);
        });
    }

    private function crearPedidoDemo(
        Cliente $cliente,
        Carbon $fecha,
        string $descripcion,
        float $cantidad,
        float $precio,
        User $usuarioRegistro,
    ): Pedido {
        $pedidoExistente = Pedido::query()
            ->where('cliente_id', $cliente->cliente_id)
            ->whereHas('detalles', fn ($query) => $query->where('descripcion', $descripcion))
            ->with('detalles')
            ->first();

        if ($pedidoExistente) {
            return $pedidoExistente;
        }

        $total = round($cantidad * $precio, 2);
        $pedido = Pedido::create([
            'cliente_id' => $cliente->cliente_id,
            'vendedor_usuario_id' => $usuarioRegistro->usuario_id,
            'delivery_usuario_id' => null,
            'estado_id' => 2,
            'tipo_pedido' => 'DELIVERY',
            'mesa' => null,
            'fecha_hora_creacion' => $fecha,
            'fecha_hora_entrega' => $fecha->copy()->addMinutes(35),
            'motivo_cancelacion' => null,
            'latitud' => null,
            'longitud' => null,
            'foto_frontis_url' => null,
            'total' => $total,
            'total_entregado' => $total,
        ]);

        PedidoDetalle::create([
            'pedido_id' => $pedido->pedido_id,
            'producto_id' => null,
            'clasificacion_huevo_id' => null,
            'cantidad' => $cantidad,
            'cantidad_entregada' => $cantidad,
            'precio_unitario' => $precio,
            'subtotal' => $total,
            'descripcion' => $descripcion,
            'unidad' => 'KG',
            'presentacion_venta' => null,
            'cantidad_presentacion' => null,
            'factor_conversion' => null,
        ]);

        return $pedido->load('detalles');
    }
}
