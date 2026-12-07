<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->index(['estado_id', 'fecha_hora_creacion'], 'pedidos_estado_fecha_idx');
            $table->index(['delivery_usuario_id', 'fecha_hora_creacion'], 'pedidos_delivery_fecha_idx');
        });

        Schema::table('ventas', function (Blueprint $table) {
            $table->index(
                ['codigo_tipo_comprobante', 'estado_sunat', 'fecha_emision'],
                'ventas_tipo_sunat_fecha_idx'
            );
        });

        Schema::table('otros_productos_ventas_diarias', function (Blueprint $table) {
            $table->index(['fecha_hora', 'estado', 'cerrado_en'], 'opvd_fecha_estado_cierre_idx');
        });

        Schema::table('compras_lote', function (Blueprint $table) {
            $table->index(['estado', 'fecha_ingreso'], 'compras_lote_estado_fecha_idx');
        });

        Schema::table('compras_lote_detalle', function (Blueprint $table) {
            $table->index(['producto_id', 'cantidad'], 'cld_producto_cantidad_idx');
        });

        Schema::table('otros_productos_venta_lotes_consumos', function (Blueprint $table) {
            $table->index(['venta_op_diaria_id', 'revertido_en'], 'op_consumos_venta_revertido_idx');
        });
    }

    public function down(): void
    {
        Schema::table('otros_productos_venta_lotes_consumos', function (Blueprint $table) {
            $table->dropIndex('op_consumos_venta_revertido_idx');
        });

        Schema::table('compras_lote_detalle', function (Blueprint $table) {
            $table->dropIndex('cld_producto_cantidad_idx');
        });

        Schema::table('compras_lote', function (Blueprint $table) {
            $table->dropIndex('compras_lote_estado_fecha_idx');
        });

        Schema::table('otros_productos_ventas_diarias', function (Blueprint $table) {
            $table->dropIndex('opvd_fecha_estado_cierre_idx');
        });

        Schema::table('ventas', function (Blueprint $table) {
            $table->dropIndex('ventas_tipo_sunat_fecha_idx');
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropIndex('pedidos_estado_fecha_idx');
            $table->dropIndex('pedidos_delivery_fecha_idx');
        });
    }
};
