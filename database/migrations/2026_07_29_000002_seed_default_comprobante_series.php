<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            ['01', 'Factura', 'F001'],
            ['03', 'Boleta', 'B001'],
            ['07', 'Nota de credito', 'FC01'],
            ['08', 'Nota de debito', 'FD01'],
            ['NV', 'Nota de venta interna', 'NV01'],
        ] as [$codigo, $nombre, $serie]) {
            DB::table('comprobante_series')->insertOrIgnore([
                'codigo_tipo_comprobante' => $codigo,
                'nombre_tipo' => $nombre,
                'serie' => $serie,
                'correlativo_actual' => 0,
                'activo' => true,
                'creado_en' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // No se eliminan series para preservar correlativos ya utilizados.
    }
};
