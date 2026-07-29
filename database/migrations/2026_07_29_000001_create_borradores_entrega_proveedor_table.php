<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('borradores_entrega_proveedor', function (Blueprint $table) {
            $table->bigIncrements('borrador_id');
            $table->unsignedBigInteger('usuario_id')->unique();
            $table->json('contenido');
            $table->timestamp('actualizado_en')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('borradores_entrega_proveedor');
    }
};
