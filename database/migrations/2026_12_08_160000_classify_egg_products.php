<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $productoBase = DB::table('productos')
            ->where('grupo_venta', 'HUEVOS')
            ->where(function ($query) {
                $query->where('nombre', 'Huevos')
                    ->orWhere('nombre', 'Huevos pequeños');
            })
            ->orderBy('producto_id')
            ->first();

        if ($productoBase && $productoBase->nombre === 'Huevos') {
            DB::table('productos')
                ->where('producto_id', $productoBase->producto_id)
                ->update(['nombre' => 'Huevos pequeños']);
        }

        foreach (['Huevos medianos', 'Huevos extra'] as $nombre) {
            $existe = DB::table('productos')
                ->where('grupo_venta', 'HUEVOS')
                ->where('nombre', $nombre)
                ->exists();

            if (! $existe) {
                DB::table('productos')->insert([
                    'nombre' => $nombre,
                    'activo' => 1,
                    'grupo_venta' => 'HUEVOS',
                ]);
            }
        }
    }

    public function down(): void
    {
        // No eliminamos los nuevos productos: podrían tener lotes o ventas.
        // Solo revertimos el nombre del registro original si sigue siendo único.
        $pequeno = DB::table('productos')
            ->where('grupo_venta', 'HUEVOS')
            ->where('nombre', 'Huevos pequeños')
            ->first();

        if ($pequeno) {
            DB::table('productos')
                ->where('producto_id', $pequeno->producto_id)
                ->update(['nombre' => 'Huevos']);
        }
    }
};
