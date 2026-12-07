<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otros_productos_ventas_diarias', function (Blueprint $table) {
            $table->unsignedBigInteger('comprobante_venta_id')->nullable()->after('pedido_id');
            $table->unsignedBigInteger('origen_detalle_id')->nullable()->after('origen');
            $table->string('origen_clave', 120)->nullable()->after('origen_detalle_id');
            $table->string('estado', 15)->default('ACTIVA')->after('origen_clave');
            $table->dateTime('anulado_en')->nullable()->after('cerrado_en');
            $table->unsignedInteger('anulado_por')->nullable()->after('anulado_en');
            $table->string('motivo_anulacion', 250)->nullable()->after('anulado_por');
            $table->unique('origen_clave', 'opvd_origen_clave_unique');
            $table->index(['origen', 'pedido_id'], 'opvd_origen_pedido_idx');
            $table->index(['origen', 'comprobante_venta_id'], 'opvd_origen_comprobante_idx');
            $table->index(['estado', 'cerrado_en'], 'opvd_estado_cierre_idx');
        });

        Schema::table('otros_productos_venta_lotes_consumos', function (Blueprint $table) {
            $table->dateTime('revertido_en')->nullable()->after('creado_en');
        });

        Schema::table('pedido_detalle', function (Blueprint $table) {
            $table->integer('producto_id')->nullable()->after('pedido_id');
            $table->string('presentacion_venta', 30)->nullable()->after('unidad');
            $table->decimal('cantidad_presentacion', 12, 2)->nullable()->after('presentacion_venta');
            $table->decimal('factor_conversion', 12, 2)->nullable()->after('cantidad_presentacion');
            $table->index('producto_id', 'pedido_detalle_producto_idx');
        });

        Schema::table('venta_detalle', function (Blueprint $table) {
            $table->integer('producto_id')->nullable()->after('comprobante_venta_id');
            $table->string('presentacion_venta', 30)->nullable()->after('unidad');
            $table->decimal('cantidad_presentacion', 12, 2)->nullable()->after('presentacion_venta');
            $table->decimal('factor_conversion', 12, 2)->nullable()->after('cantidad_presentacion');
            $table->index('producto_id', 'venta_detalle_producto_idx');
        });

        Schema::table('ventas', function (Blueprint $table) {
            $table->dateTime('anulado_en')->nullable()->after('creado_en');
            $table->unsignedInteger('anulado_por')->nullable()->after('anulado_en');
            $table->string('motivo_anulacion', 250)->nullable()->after('anulado_por');
        });

        DB::table('otros_productos_ventas_diarias')
            ->whereNull('estado')
            ->update(['estado' => 'ACTIVA']);

        DB::table('otros_productos_ventas_diarias')
            ->where('origen', 'PEDIDO_DELIVERY')
            ->whereNotNull('pedido_id')
            ->whereNull('origen_clave')
            ->orderBy('venta_op_diaria_id')
            ->get(['venta_op_diaria_id', 'pedido_id'])
            ->each(function ($fila) {
                DB::table('otros_productos_ventas_diarias')
                    ->where('venta_op_diaria_id', $fila->venta_op_diaria_id)
                    ->update(['origen_clave' => "PEDIDO_DELIVERY:{$fila->pedido_id}:LEGACY:{$fila->venta_op_diaria_id}"]);
            });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn(['anulado_en', 'anulado_por', 'motivo_anulacion']);
        });
        Schema::table('venta_detalle', function (Blueprint $table) {
            $table->dropIndex('venta_detalle_producto_idx');
            $table->dropColumn(['producto_id', 'presentacion_venta', 'cantidad_presentacion', 'factor_conversion']);
        });
        Schema::table('pedido_detalle', function (Blueprint $table) {
            $table->dropIndex('pedido_detalle_producto_idx');
            $table->dropColumn(['producto_id', 'presentacion_venta', 'cantidad_presentacion', 'factor_conversion']);
        });
        Schema::table('otros_productos_venta_lotes_consumos', function (Blueprint $table) {
            $table->dropColumn('revertido_en');
        });
        Schema::table('otros_productos_ventas_diarias', function (Blueprint $table) {
            $table->dropUnique('opvd_origen_clave_unique');
            $table->dropIndex('opvd_origen_pedido_idx');
            $table->dropIndex('opvd_origen_comprobante_idx');
            $table->dropIndex('opvd_estado_cierre_idx');
            $table->dropColumn([
                'comprobante_venta_id', 'origen_detalle_id', 'origen_clave', 'estado',
                'anulado_en', 'anulado_por', 'motivo_anulacion',
            ]);
        });
    }
};
