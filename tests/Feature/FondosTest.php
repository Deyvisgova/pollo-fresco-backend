<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\GastoController;
use App\Http\Controllers\Api\PagoProveedorController;
use App\Http\Controllers\Api\ReporteController;
use App\Services\FondosService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FondosTest extends TestCase
{
    private function req(array $params, string $method = 'POST'): Request
    {
        $r = Request::create('/', $method, $params);
        $r->setUserResolver(fn () => (object) ['usuario_id' => 1]);

        return $r;
    }

    public function test_cuadre_credito_reserva_y_cierre(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requiere el esquema MySQL de Pollo Fresco.');
        }
        // Tablas temporales de la sesión. No reconectar si se pierde la sesión.
        DB::connection()->setReconnector(fn () => throw new \RuntimeException('Se perdió la sesión temporal.'));
        $c = new GastoController;
        try {
            Carbon::setTestNow('2027-02-02 12:00:00');
            foreach (explode(' ', 'usuarios proveedores gastos gasto_cuadres gasto_cierres_mensuales gasto_auditoria entregas_proveedor pagos_proveedor pagos_proveedor_detalles pedidos pedido_detalle pedido_pagos otros_productos_ventas_diarias otros_productos_venta_lotes_consumos compras_lote compras_lote_detalle productos ventas_pollo_gallina_diarias gasto_categorias') as $tabla) {
                $ddl = DB::selectOne("SHOW CREATE TABLE $tabla")->{'Create Table'};
                $ddl = preg_replace('/,\s*CONSTRAINT [^\n]+?(?=,?\n)/', '', $ddl);
                DB::statement(str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', $ddl));
            }
            DB::statement("SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION'");
            DB::table('usuarios')->insert(['usuario_id' => 1, 'usuario' => 'prueba']);
            DB::table('proveedores')->insert(['proveedor_id' => 1, 'nombres' => 'Prueba']);
            DB::table('productos')->insert([['producto_id' => 1, 'grupo_venta' => 'HUEVOS'], ['producto_id' => 2, 'grupo_venta' => 'CONGELADO']]);
            DB::table('entregas_proveedor')->insert(['entrega_id' => 1, 'proveedor_id' => 1, 'tipo' => 'POLLO', 'costo_total' => 2400, 'fecha_hora' => '2027-01-01 10:00:00', 'estado_pago' => 'PENDIENTE']);
            DB::table('pedidos')->insert(['pedido_id' => 1, 'estado_id' => 2, 'fecha_hora_creacion' => '2027-01-01 10:00:00', 'fecha_hora_entrega' => '2027-01-01 11:00:00', 'total_entregado' => 300]);
            DB::table('pedido_detalle')->insert(['pedido_id' => 1, 'tipo_item' => 'PROPIO', 'subtotal' => 300, 'producto_id' => null]);
            DB::table('pedido_pagos')->insert(['pedido_id' => 1, 'fecha_hora' => '2027-01-02 13:00:00', 'pago_parcial' => 100, 'estado_pago' => 'PARCIAL']);
            foreach ([[1, 800, 650], [2, 1200, 900]] as [$id,$total,$costo]) {
                DB::table('otros_productos_ventas_diarias')->insert(['venta_op_diaria_id' => $id, 'producto_id' => $id, 'fecha_hora' => '2027-01-01 10:00:00', 'estado' => 'ACTIVA', 'total' => $total]);
                DB::table('otros_productos_venta_lotes_consumos')->insert(['venta_op_diaria_id' => $id, 'costo_total' => $costo]);
            }
            DB::table('otros_productos_ventas_diarias')->insert(['producto_id' => 2, 'fecha_hora' => '2027-01-01 10:00:00', 'estado' => 'ANULADA', 'total' => 700]);
            foreach (['GENERAL' => 150, 'HUEVOS' => 50] as $f => $m) {
                $this->assertTrue($c->guardarGasto($this->req(['fondo' => $f, 'monto' => $m, 'descripcion' => 'prueba', 'fecha' => '2027-01-01']))->status() < 300, 'gasto '.$f);
            }
            $q = ['fecha' => '2027-01-01', 'total' => 5000, 'conocido' => 2000, 'version' => 0];
            $this->assertTrue($c->guardarCuadre($this->req($q))->status() === 200, 'cuadre');
            $this->assertTrue($c->guardarCuadre($this->req($q))->status() === 409, 'sin duplicar cuadre');
            $q['version'] = 1;
            $q['nota'] = 'rectificar';
            $this->assertTrue($c->guardarCuadre($this->req($q))->status() === 200, 'corrección');
            $this->assertTrue($c->guardarCuadre($this->req(['fecha' => '2027-01-02', 'total' => 300, 'conocido' => 100, 'version' => 0]))->status() === 200, 'sobrante y cobro');
            $summary = fn () => $c->resumen($this->req(['fecha_desde' => '2027-01-01', 'fecha_hasta' => '2027-01-02'], 'GET'))->getData(true);
            $r = $summary();
            $g = $r['fondos']['GENERAL'];

            $this->assertTrue($g['ganancia'] == 1350 && $g['dia'] == 200 && $g['anio'] == 1350, 'venta crédito, sobrante y costos');
            $this->assertTrue($g['saldo_disponible'] == 2700 && $g['cobros'] == 5300 && $g['ventas'] == 5500, 'cobros sin duplicar y reserva');
            $this->assertTrue($r['fondos']['HUEVOS']['ganancia'] == 100 && $r['fondos']['CONGELADO']['ganancia'] == 300, 'huevos y congelados');
            $this->assertTrue($r['reserva'] == 2400, 'reserva completa');
            $reporte = app(ReporteController::class)->resumen($this->req(['fecha_desde' => '2027-01-01', 'fecha_hasta' => '2027-01-02'], 'GET'))->getData(true);
            $this->assertTrue($reporte['resumen']['ventas_generadas'] == 5500 && $reporte['resumen']['dinero_cobrado'] == 5300 && $reporte['resumen']['resultado_neto'] == 1350, 'ventas, cobros y ganancia en reportes');
            Carbon::setTestNow('2027-01-02 15:00:00');
            $pago = app(PagoProveedorController::class)->store($this->req(['usuario_id' => 1, 'entregas_ids' => [1], 'monto_efectivo' => 2400, 'monto_transferencia' => 0]));
            $this->assertEquals(201, $pago->status());
            Carbon::setTestNow('2027-02-02 12:00:00');
            $r = $summary();
            $this->assertTrue($r['reserva'] == 0 && $r['fondos']['GENERAL']['saldo_disponible'] == 2700, 'pago de proveedor sin segundo descuento');
            $this->assertTrue($c->cerrarMes($this->req(['periodo' => '2027-01']))->status() === 200, 'cierre');
            $this->assertTrue($c->guardarCuadre($this->req($q))->status() === 409, 'bloqueo mes cerrado');
            $libro = (new FondosService)->cargar('2027-01-01', '2028-01-01');
            $siguiente = $libro->resumen('2028-01-01', '2028-01-01', '2028-01-01')['fondos']['GENERAL'];
            $this->assertEquals(0, $siguiente['anio']);
            $this->assertEquals(1350, $siguiente['acumulada']);
            DB::table('pedidos')->where('pedido_id', 1)->update(['estado_id' => 3]);
            $this->assertTrue($summary()['fondos']['GENERAL']['ganancia'] == 1350, 'cierre estable');
            $fecha = '2027-02-01';
            $base = ['fecha' => $fecha, 'conocido' => 0, 'version' => 0];
            $this->assertSame(200, $c->guardarCuadre($this->req($base + ['incremento' => 1500]))->status());
            $this->assertSame(409, $c->guardarCuadre($this->req($base + ['incremento' => 1500]))->status());
            $base['version'] = 1;
            $this->assertSame(200, $c->guardarCuadre($this->req($base + ['incremento' => 100]))->status());
            DB::table('ventas_pollo_gallina_diarias')->insert([
                'usuario_id' => 1, 'fecha' => $fecha, 'venta_pollo' => 50, 'venta_gallina' => 0,
            ]);
            $dia = (new FondosService)->cargar($fecha, $fecha)->cuadre($fecha);
            $this->assertEquals(1600, $dia['mostrador']);
            $this->assertEquals(50, $dia['conocido']);
            $this->assertEquals(1650, $dia['total']);
            $historial = $c->cuadre($this->req(['fecha' => $fecha], 'GET'))->getData(true)['historial'];
            $this->assertCount(2, $historial);
            $this->assertEquals(100, $historial[0]['importe']);
            $this->assertEquals(1600, $historial[0]['acumulado']);
            $otro = (new FondosService)->cargar('2027-02-02', '2027-02-02')->cuadre('2027-02-02');
            $this->assertEquals(0, $otro['mostrador']);
            $this->assertNull($otro['total']);
        } finally {
            Carbon::setTestNow();
            DB::purge();
        }
    }
}
