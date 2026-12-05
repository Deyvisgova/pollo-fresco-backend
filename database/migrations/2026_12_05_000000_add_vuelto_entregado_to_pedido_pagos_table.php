<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_pagos', function (Blueprint $table) {
            if (!Schema::hasColumn('pedido_pagos', 'vuelto_entregado_en')) {
                $table->dateTime('vuelto_entregado_en')->nullable()->after('vuelto');
            }

            if (!Schema::hasColumn('pedido_pagos', 'vuelto_entregado_por')) {
                $table->unsignedInteger('vuelto_entregado_por')->nullable()->after('vuelto_entregado_en');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pedido_pagos', function (Blueprint $table) {
            foreach (['vuelto_entregado_por', 'vuelto_entregado_en'] as $columna) {
                if (Schema::hasColumn('pedido_pagos', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};
