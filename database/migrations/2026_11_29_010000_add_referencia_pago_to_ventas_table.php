<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ventas') && ! Schema::hasColumn('ventas', 'referencia_pago')) {
            Schema::table('ventas', function (Blueprint $table): void {
                $table->string('referencia_pago', 80)->nullable()->after('metodo_pago');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ventas') && Schema::hasColumn('ventas', 'referencia_pago')) {
            Schema::table('ventas', function (Blueprint $table): void {
                $table->dropColumn('referencia_pago');
            });
        }
    }
};
