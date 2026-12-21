<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CatalogosInicialesSeeder extends Seeder
{
    public function run(): void
    {
        // Los datos de referencia nunca crean usuarios ni reemplazan sus credenciales.
        foreach ([1 => 'ADMINISTRADOR', 2 => 'VENDEDOR', 3 => 'DELIVERY'] as $id => $nombre) {
            DB::table('roles')->insertOrIgnore(['rol_id' => $id, 'nombre' => $nombre]);
        }

        foreach ([1 => 'PENDIENTE', 2 => 'ENTREGADO', 3 => 'CANCELADO', 5 => 'NO_ENTREGADO', 6 => 'ENTREGA_PARCIAL'] as $id => $nombre) {
            DB::table('pedido_estados')->insertOrIgnore(['estado_id' => $id, 'nombre' => $nombre]);
        }
    }
}
