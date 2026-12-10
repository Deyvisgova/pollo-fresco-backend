<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clasificaciones_huevo_precios')) {
            return;
        }

        Schema::create('clasificaciones_huevo_precios', function (Blueprint $table): void {
            $table->bigIncrements('clasificacion_huevo_precio_id');
            $table->unsignedBigInteger('clasificacion_huevo_id');
            $table->string('presentacion', 30);
            $table->decimal('precio_venta', 12, 4);
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['clasificacion_huevo_id', 'presentacion'], 'uq_clasificacion_huevo_presentacion');
            $table->foreign('clasificacion_huevo_id', 'fk_huevo_precio_clasificacion')
                ->references('clasificacion_huevo_id')
                ->on('clasificaciones_huevo')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clasificaciones_huevo_precios');
    }
};
