<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pedido extends Model
{
    use HasFactory;

    protected $table = 'pedidos';
    protected $primaryKey = 'pedido_id';
    public $timestamps = false;

    protected $fillable = [
        'cliente_id',
        'vendedor_usuario_id',
        'delivery_usuario_id',
        'estado_id',
        'fecha_hora_creacion',
        'fecha_hora_entrega',
        'motivo_cancelacion',
        'latitud',
        'longitud',
        'foto_frontis_url',
        'total',
        'total_entregado',
        'tipo_pedido',
        'tipo_operacion',
        'mesa',
    ];

    protected $casts = [
        'fecha_hora_creacion' => 'datetime',
        'fecha_hora_entrega' => 'datetime',
        'latitud' => 'decimal:7',
        'longitud' => 'decimal:7',
        'total' => 'decimal:2',
        'total_entregado' => 'decimal:2',
    ];

    public function scopeParaCartera(Builder $query): Builder
    {
        return $query
            ->whereNotIn('estado_id', [3, 5])
            ->where(fn (Builder $pedidos) => $pedidos
                ->where('tipo_pedido', 'MESA')
                ->orWhereIn('estado_id', [2, 6]));
    }

    /**
     * Las fechas de pedidos se registran como hora local de Lima en columnas
     * DATETIME sin zona. Se agrega el desplazamiento al serializarlas para
     * evitar que el navegador reste cinco horas como si fueran UTC.
     */
    protected function serializeDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d\TH:i:s') . '-05:00';
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id', 'cliente_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(PedidoDetalle::class, 'pedido_id', 'pedido_id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PedidoPago::class, 'pedido_id', 'pedido_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendedor_usuario_id');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivery_usuario_id');
    }
}
