<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PedidoDetalle extends Model
{
    use HasFactory;

    protected $table = 'pedido_detalle';
    protected $primaryKey = 'pedido_detalle_id';
    public $timestamps = false;

    protected $fillable = [
        'pedido_id',
        'producto_id',
        'tipo_item',
        'clasificacion_huevo_id',
        'cantidad',
        'cantidad_entregada',
        'precio_unitario',
        'subtotal',
        'descripcion',
        'unidad',
        'presentacion_venta',
        'cantidad_presentacion',
        'factor_conversion',
    ];

    protected $casts = [
        'cantidad' => 'decimal:2',
        'cantidad_entregada' => 'decimal:4',
        'precio_unitario' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'cantidad_presentacion' => 'decimal:2',
        'factor_conversion' => 'decimal:2',
    ];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_id', 'pedido_id');
    }
}
