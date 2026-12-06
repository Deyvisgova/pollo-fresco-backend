<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cms_ofertas', function (Blueprint $table) {
            $table->unsignedBigInteger('cms_catalogo_publico_id')->nullable()->after('producto_id');
            $table->foreign('cms_catalogo_publico_id', 'cms_ofertas_catalogo_publico_fk')
                ->references('cms_catalogo_publico_id')->on('cms_catalogo_publico')
                ->nullOnDelete();
        });

        // Conserva asociaciones anteriores solo cuando el nombre coincide.
        $catalogo = DB::table('cms_catalogo_publico')->get(['cms_catalogo_publico_id', 'nombre'])
            ->keyBy(fn ($fila) => mb_strtolower(trim((string) $fila->nombre)));
        $productos = DB::table('productos')->pluck('nombre', 'producto_id');

        DB::table('cms_ofertas')->whereNotNull('producto_id')->orderBy('cms_oferta_id')->get()
            ->each(function ($oferta) use ($catalogo, $productos) {
                $nombre = mb_strtolower(trim((string) ($productos[$oferta->producto_id] ?? '')));
                $publico = $nombre !== '' ? $catalogo->get($nombre) : null;
                if ($publico) {
                    DB::table('cms_ofertas')->where('cms_oferta_id', $oferta->cms_oferta_id)->update([
                        'cms_catalogo_publico_id' => $publico->cms_catalogo_publico_id,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('cms_ofertas', function (Blueprint $table) {
            $table->dropForeign('cms_ofertas_catalogo_publico_fk');
            $table->dropColumn('cms_catalogo_publico_id');
        });
    }
};
