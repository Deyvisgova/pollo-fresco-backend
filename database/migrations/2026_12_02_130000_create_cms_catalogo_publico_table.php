<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cms_catalogo_publico', function (Blueprint $table) {
            $table->id('cms_catalogo_publico_id');
            $table->string('nombre', 150);
            $table->string('categoria', 80);
            $table->decimal('precio_referencia', 10, 2)->nullable();
            $table->text('descripcion')->nullable();
            $table->unsignedBigInteger('cms_multimedia_id')->nullable();
            $table->boolean('visible')->default(false);
            $table->unsignedInteger('orden')->default(0);
            $table->timestamps();
            $table->index(['visible', 'orden']);
            $table->foreign('cms_multimedia_id')
                ->references('cms_multimedia_id')->on('cms_multimedia')
                ->nullOnDelete();
        });

        // Preserva las fichas públicas anteriores sin conservar su dependencia operativa.
        if (! Schema::hasTable('cms_productos_publicos') || ! Schema::hasTable('productos')) {
            return;
        }

        $categorias = [
            'POLLO_GALLINA' => 'Pollo, gallina y menudencias',
            'HUEVOS' => 'Huevos',
            'CONGELADO' => 'Congelados',
            'OTROS' => 'Otros productos',
        ];

        $anteriores = DB::table('cms_productos_publicos as cp')
            ->leftJoin('productos as p', 'p.producto_id', '=', 'cp.producto_id')
            ->orderBy('cp.orden')
            ->orderBy('cp.cms_producto_publico_id')
            ->get([
                'cp.titulo_publico', 'cp.descripcion', 'cp.precio_referencia',
                'cp.cms_multimedia_id', 'cp.visible', 'cp.orden', 'cp.created_at', 'cp.updated_at',
                'p.nombre as nombre_interno', 'p.grupo_venta',
            ]);

        foreach ($anteriores->chunk(500) as $lote) {
            $filas = $lote->map(function ($anterior) use ($categorias) {
                $nombre = trim((string) $anterior->titulo_publico);
                if ($nombre === '') {
                    $nombre = trim((string) $anterior->nombre_interno);
                }

                $grupoAnterior = strtoupper((string) $anterior->grupo_venta);

                return [
                    'nombre' => $nombre !== '' ? $nombre : 'Producto',
                    'categoria' => $categorias[$grupoAnterior] ?? ($grupoAnterior !== '' ? $grupoAnterior : 'Otros productos'),
                    'precio_referencia' => $anterior->precio_referencia,
                    'descripcion' => $anterior->descripcion,
                    'cms_multimedia_id' => $anterior->cms_multimedia_id,
                    'visible' => (bool) $anterior->visible,
                    'orden' => (int) $anterior->orden,
                    'created_at' => $anterior->created_at ?: now(),
                    'updated_at' => $anterior->updated_at ?: now(),
                ];
            })->all();

            if ($filas) {
                DB::table('cms_catalogo_publico')->insert($filas);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cms_catalogo_publico');
    }
};
