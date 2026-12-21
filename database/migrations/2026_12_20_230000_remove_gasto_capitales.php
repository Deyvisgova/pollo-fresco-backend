<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Solo para instalaciones anteriores que aún tengan la tabla retirada.
        Schema::dropIfExists('gasto_capitales');
    }

    public function down(): void
    {
        // El módulo retirado no se vuelve a crear al revertir otras migraciones.
    }
};
