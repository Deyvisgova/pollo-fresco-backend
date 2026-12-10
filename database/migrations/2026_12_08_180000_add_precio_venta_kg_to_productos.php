<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('productos', 'precio_venta_kg')) {
            Schema::table('productos', function (Blueprint $table) {
                $table->decimal('precio_venta_kg', 12, 2)->nullable()->after('grupo_venta');
            });
        }

        DB::table('productos as p')
            ->joinSub(
                DB::table('compras_lote_detalle as cld')
                    ->join('compras_lote as cl', 'cl.compra_lote_id', '=', 'cld.compra_lote_id')
                    ->where('cl.estado', 'ABIERTO')
                    ->select('cld.producto_id', 'cld.precio_venta')
                    ->whereRaw('cl.compra_lote_id = (SELECT MAX(cl2.compra_lote_id) FROM compras_lote_detalle cld2 INNER JOIN compras_lote cl2 ON cl2.compra_lote_id = cld2.compra_lote_id WHERE cld2.producto_id = cld.producto_id AND cl2.estado = \'ABIERTO\')'),
                'ultimo_lote',
                'ultimo_lote.producto_id', '=', 'p.producto_id'
            )
            ->where('p.grupo_venta', 'CONGELADO')
            ->whereNull('p.precio_venta_kg')
            ->update(['p.precio_venta_kg' => DB::raw('ultimo_lote.precio_venta')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('productos', 'precio_venta_kg')) {
            Schema::table('productos', function (Blueprint $table) {
                $table->dropColumn('precio_venta_kg');
            });
        }
    }
};
