<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Serializa cierres y escrituras financieras, incluso con el libro vacío.
        Schema::create('gasto_control', fn (Blueprint $t) => $t->unsignedInteger('id')->primary());
        DB::table('gasto_control')->insert(['id' => 1]);
        Schema::create('gasto_cuadres', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->unique();
            $table->unsignedBigInteger('usuario_id');
            $table->decimal('total', 14, 2);
            $table->decimal('mostrador', 14, 2);
            $table->unsignedInteger('version');
            $table->string('nota', 250)->nullable();
            $table->timestamps();
        });
        Schema::table('gasto_cierres_mensuales', function (Blueprint $table) {
            $table->longText('resumen_json')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gasto_cierres_mensuales', fn (Blueprint $t) => $t->dropColumn('resumen_json'));
        Schema::dropIfExists('gasto_cuadres');
        Schema::dropIfExists('gasto_control');
    }
};
