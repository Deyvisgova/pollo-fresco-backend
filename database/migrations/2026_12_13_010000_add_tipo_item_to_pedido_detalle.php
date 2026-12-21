<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pedido_detalle', 'tipo_item')) {
            Schema::table('pedido_detalle', function (Blueprint $table) {
                $table->string('tipo_item', 15)
                    ->default('PROPIO')
                    ->after('producto_id');
            });
        }

        // Convierte los encargos registrados con la versión anterior,
        // donde la marca estaba en todo el pedido.
        DB::table('pedido_detalle')
            ->whereIn('pedido_id', DB::table('pedidos')
                ->where('tipo_operacion', 'ENCARGO')
                ->pluck('pedido_id'))
            ->update(['tipo_item' => 'ENCARGO', 'producto_id' => null]);

        DB::table('pedidos')
            ->where('tipo_operacion', 'ENCARGO')
            ->update(['tipo_operacion' => 'VENTA']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('pedido_detalle', 'tipo_item')) {
            Schema::table('pedido_detalle', function (Blueprint $table) {
                $table->dropColumn('tipo_item');
            });
        }
    }
};
