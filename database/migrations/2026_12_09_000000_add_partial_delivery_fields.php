<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            if (! Schema::hasColumn('pedidos', 'total_entregado')) {
                $table->decimal('total_entregado', 12, 2)->nullable()->after('total');
            }
        });

        Schema::table('pedido_detalle', function (Blueprint $table) {
            if (! Schema::hasColumn('pedido_detalle', 'cantidad_entregada')) {
                $table->decimal('cantidad_entregada', 12, 4)->nullable()->after('cantidad');
            }
        });

        // Se conserva el historial de estados antiguos. Solo se agrega el
        // nuevo estado oficial para los pedidos entregados parcialmente.
        DB::table('pedido_estados')->updateOrInsert(
            ['estado_id' => 5],
            ['nombre' => 'NO_ENTREGADO']
        );
        DB::table('pedido_estados')->updateOrInsert(
            ['estado_id' => 6],
            ['nombre' => 'ENTREGA_PARCIAL']
        );
    }

    public function down(): void
    {
        DB::table('pedido_estados')->where('estado_id', 6)->delete();

        Schema::table('pedido_detalle', function (Blueprint $table) {
            if (Schema::hasColumn('pedido_detalle', 'cantidad_entregada')) {
                $table->dropColumn('cantidad_entregada');
            }
        });

        Schema::table('pedidos', function (Blueprint $table) {
            if (Schema::hasColumn('pedidos', 'total_entregado')) {
                $table->dropColumn('total_entregado');
            }
        });
    }
};
