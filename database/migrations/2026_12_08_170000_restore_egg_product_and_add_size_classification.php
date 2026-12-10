<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLAS_CON_REFERENCIA = [
        'compras_lote_detalle',
        'otros_productos_ventas_diarias',
        'venta_detalle',
        'pedido_detalle',
        'cms_productos_publicos',
        'cms_ofertas',
    ];

    public function up(): void
    {
        // MySQL confirma automáticamente los cambios de esquema (ALTER/CREATE).
        // Por eso esta migración no envuelve DDL en una transacción manual.
        $productoHuevos = DB::table('productos')
            ->where('producto_id', 1)
            ->where('grupo_venta', 'HUEVOS')
            ->first();

        if ($productoHuevos && $productoHuevos->nombre === 'Huevos pequeños') {
            DB::table('productos')
                ->where('producto_id', 1)
                ->update(['nombre' => 'Huevos']);
        }

        $this->retirarProductosDerivadosSinReferencias();

        if (! Schema::hasTable('clasificaciones_huevo')) {
            Schema::create('clasificaciones_huevo', function (Blueprint $table): void {
                $table->bigIncrements('clasificacion_huevo_id');
                $table->integer('producto_id');
                $table->string('codigo', 20);
                $table->string('nombre', 40);
                $table->boolean('activo')->default(true);
                $table->unique(['producto_id', 'codigo'], 'clas_huevo_producto_codigo_unique');
                $table->index('producto_id', 'clas_huevo_producto_idx');
                $table->foreign('producto_id', 'clas_huevo_producto_fk')
                    ->references('producto_id')
                    ->on('productos')
                    ->restrictOnDelete();
            });
        }

        $huevosId = (int) (DB::table('productos')
            ->where('grupo_venta', 'HUEVOS')
            ->where('nombre', 'Huevos')
            ->value('producto_id') ?? 0);

        if ($huevosId > 0) {
            foreach ([
                ['codigo' => 'PEQUENO', 'nombre' => 'Pequeño'],
                ['codigo' => 'MEDIANO', 'nombre' => 'Mediano'],
                ['codigo' => 'EXTRA', 'nombre' => 'Extra'],
            ] as $clasificacion) {
                DB::table('clasificaciones_huevo')->updateOrInsert(
                    [
                        'producto_id' => $huevosId,
                        'codigo' => $clasificacion['codigo'],
                    ],
                    [
                        'nombre' => $clasificacion['nombre'],
                        'activo' => 1,
                    ]
                );
            }
        }

        $this->agregarColumnaClasificacion('compras_lote_detalle');
        $this->agregarColumnaClasificacion('otros_productos_ventas_diarias');
        $this->agregarColumnaClasificacion('venta_detalle');
        $this->agregarColumnaClasificacion('pedido_detalle');
    }

    public function down(): void
    {
        foreach (['pedido_detalle', 'venta_detalle', 'otros_productos_ventas_diarias', 'compras_lote_detalle'] as $tabla) {
            if (! Schema::hasTable($tabla) || ! Schema::hasColumn($tabla, 'clasificacion_huevo_id')) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table): void {
                $table->dropForeign($table->getTable() . '_clasificacion_huevo_fk');
                $table->dropIndex($table->getTable() . '_clasificacion_huevo_idx');
                $table->dropColumn('clasificacion_huevo_id');
            });
        }

        Schema::dropIfExists('clasificaciones_huevo');
    }

    private function agregarColumnaClasificacion(string $tabla): void
    {
        if (! Schema::hasTable($tabla)) {
            return;
        }

        if (! Schema::hasColumn($tabla, 'clasificacion_huevo_id')) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->unsignedBigInteger('clasificacion_huevo_id')->nullable()->after('producto_id');
            });
        }

        $indice = $tabla . '_clasificacion_huevo_idx';
        if (! DB::table('information_schema.statistics')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $tabla)
            ->where('INDEX_NAME', $indice)
            ->exists()) {
            Schema::table($tabla, function (Blueprint $table) use ($indice): void {
                $table->index('clasificacion_huevo_id', $indice);
            });
        }

        $llaveForanea = $tabla . '_clasificacion_huevo_fk';
        if (! DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $tabla)
            ->where('CONSTRAINT_NAME', $llaveForanea)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists()) {
            Schema::table($tabla, function (Blueprint $table) use ($llaveForanea): void {
                $table->foreign('clasificacion_huevo_id', $llaveForanea)
                    ->references('clasificacion_huevo_id')
                    ->on('clasificaciones_huevo')
                    ->nullOnDelete();
            });
        }
    }

    private function retirarProductosDerivadosSinReferencias(): void
    {
        $productos = DB::table('productos')
            ->where('grupo_venta', 'HUEVOS')
            ->whereIn('nombre', ['Huevos medianos', 'Huevos extra'])
            ->pluck('producto_id');

        foreach ($productos as $productoId) {
            $tieneReferencias = false;

            foreach (self::TABLAS_CON_REFERENCIA as $tabla) {
                if (! Schema::hasTable($tabla) || ! Schema::hasColumn($tabla, 'producto_id')) {
                    continue;
                }

                if (DB::table($tabla)->where('producto_id', $productoId)->exists()) {
                    $tieneReferencias = true;
                    break;
                }
            }

            if (! $tieneReferencias) {
                DB::table('productos')->where('producto_id', $productoId)->delete();
            }
        }
    }
};
