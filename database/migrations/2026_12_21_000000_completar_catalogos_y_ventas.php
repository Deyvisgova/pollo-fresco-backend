<?php

use Database\Seeders\CatalogosInicialesSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        (new CatalogosInicialesSeeder)->run();

        // El índice se asegura al desplegar, nunca dentro de una venta o un cobro.
        if (! Schema::hasIndex('ventas', ['pedido_id'], 'unique')) {
            Schema::table('ventas', function (Blueprint $table) {
                $table->unique('pedido_id', 'ventas_pedido_unique');
            });
        }
    }

    public function down(): void
    {
        // No retirar catálogos referenciados ni un índice que podía existir previamente.
    }
};
