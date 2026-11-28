<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cms_contenidos', function (Blueprint $table) {
            $table->id('cms_contenido_id');
            $table->string('clave', 80)->unique();
            $table->json('contenido_borrador');
            $table->json('contenido_publicado')->nullable();
            $table->unsignedBigInteger('actualizado_por')->nullable();
            $table->unsignedBigInteger('publicado_por')->nullable();
            $table->timestamp('publicado_en')->nullable();
            $table->timestamps();
        });

        Schema::create('cms_versiones', function (Blueprint $table) {
            $table->id('cms_version_id');
            $table->foreignId('cms_contenido_id')->constrained('cms_contenidos', 'cms_contenido_id')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->json('contenido');
            $table->unsignedBigInteger('publicado_por')->nullable();
            $table->timestamp('publicado_en');
            $table->unique(['cms_contenido_id', 'numero']);
        });

        Schema::create('cms_multimedia', function (Blueprint $table) {
            $table->id('cms_multimedia_id');
            $table->string('tipo', 30);
            $table->string('categoria', 40)->default('general');
            $table->string('nombre_original', 255);
            $table->string('archivo', 255)->unique();
            $table->string('mime', 120);
            $table->unsignedBigInteger('tamano');
            $table->unsignedInteger('ancho')->nullable();
            $table->unsignedInteger('alto')->nullable();
            $table->string('texto_alternativo', 180)->nullable();
            $table->unsignedBigInteger('creado_por')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('cms_ofertas', function (Blueprint $table) {
            $table->id('cms_oferta_id');
            $table->integer('producto_id')->nullable();
            $table->string('titulo', 150);
            $table->text('descripcion')->nullable();
            $table->decimal('precio_normal', 10, 2)->nullable();
            $table->decimal('precio_promocional', 10, 2)->nullable();
            $table->unsignedBigInteger('cms_multimedia_id')->nullable();
            $table->dateTime('inicia_en')->nullable();
            $table->dateTime('finaliza_en')->nullable();
            $table->boolean('activa')->default(false);
            $table->unsignedInteger('orden')->default(0);
            $table->unsignedBigInteger('creado_por')->nullable();
            $table->timestamps();
            $table->foreign('producto_id')->references('producto_id')->on('productos')->nullOnDelete();
            $table->foreign('cms_multimedia_id')->references('cms_multimedia_id')->on('cms_multimedia')->nullOnDelete();
        });

        Schema::create('cms_productos_publicos', function (Blueprint $table) {
            $table->id('cms_producto_publico_id');
            $table->integer('producto_id');
            $table->string('titulo_publico', 150)->nullable();
            $table->text('descripcion')->nullable();
            $table->decimal('precio_referencia', 10, 2)->nullable();
            $table->unsignedBigInteger('cms_multimedia_id')->nullable();
            $table->boolean('visible')->default(true);
            $table->unsignedInteger('orden')->default(0);
            $table->timestamps();
            $table->unique('producto_id');
            $table->foreign('producto_id')->references('producto_id')->on('productos')->cascadeOnDelete();
            $table->foreign('cms_multimedia_id')->references('cms_multimedia_id')->on('cms_multimedia')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_productos_publicos');
        Schema::dropIfExists('cms_ofertas');
        Schema::dropIfExists('cms_multimedia');
        Schema::dropIfExists('cms_versiones');
        Schema::dropIfExists('cms_contenidos');
    }
};
