<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pedidos')) {
            $mesaIds = DB::table('pedidos')
                ->where('tipo_pedido', 'MESA')
                ->pluck('pedido_id');

            if ($mesaIds->isNotEmpty()) {
                // Mesa no usa numero o referencia fisica.
                DB::table('pedidos')
                    ->whereIn('pedido_id', $mesaIds)
                    ->update(['mesa' => null]);

                // Los registros antiguos creados como "mesa abierta" ya fueron entregados:
                // se conserva el saldo pendiente para cobrarlo despues.
                DB::table('pedidos')
                    ->whereIn('pedido_id', $mesaIds)
                    ->where('estado_id', 1)
                    ->update([
                        'estado_id' => 2,
                        'fecha_hora_entrega' => now('America/Lima'),
                        'total_entregado' => DB::raw('total'),
                        'delivery_usuario_id' => null,
                    ]);

                DB::table('pedidos')
                    ->whereIn('pedido_id', $mesaIds)
                    ->where('estado_id', 2)
                    ->whereNull('total_entregado')
                    ->update(['total_entregado' => DB::raw('total')]);

                DB::table('pedido_detalle')
                    ->whereIn('pedido_id', $mesaIds)
                    ->whereNull('cantidad_entregada')
                    ->update(['cantidad_entregada' => DB::raw('cantidad')]);
            }
        }

        if (Schema::hasColumn('pedidos', 'mesa_requiere_cierre')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->dropColumn('mesa_requiere_cierre');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pedidos') && ! Schema::hasColumn('pedidos', 'mesa_requiere_cierre')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->boolean('mesa_requiere_cierre')->default(false);
            });
        }
    }
};
