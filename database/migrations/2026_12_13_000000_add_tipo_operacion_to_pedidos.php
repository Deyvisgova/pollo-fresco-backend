<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pedidos', 'tipo_operacion')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->string('tipo_operacion', 20)
                    ->default('VENTA')
                    ->after('tipo_pedido');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pedidos', 'tipo_operacion')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->dropColumn('tipo_operacion');
            });
        }
    }
};
