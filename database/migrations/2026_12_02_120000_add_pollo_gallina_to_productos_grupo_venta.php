<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE productos MODIFY grupo_venta ENUM('POLLO_GALLINA','HUEVOS','CONGELADO','OTROS') NOT NULL DEFAULT 'OTROS'");
    }

    public function down(): void
    {
        DB::table('productos')->where('grupo_venta', 'POLLO_GALLINA')->update(['grupo_venta' => 'OTROS']);
        DB::statement("ALTER TABLE productos MODIFY grupo_venta ENUM('HUEVOS','CONGELADO','OTROS') NOT NULL DEFAULT 'OTROS'");
    }
};
