<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MercadoLibreOrder extends Model
{
    protected $table = 'mercadolibre_orders';

    protected $fillable = [
        'external_order_id',
        'customer_id',
        'seller_id',
        'status',
        'date_created',
        'date_closed',
        'total_amount',
        'paid_amount',
        'sale_fee_total',
        'currency_id',
        'buyer_nickname',
        'items_count',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'date_created' => 'datetime',
            'date_closed' => 'datetime',
            'total_amount' => 'float',
            'paid_amount' => 'float',
            'sale_fee_total' => 'float',
            'items_count' => 'integer',
            'raw_payload' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(MercadoLibreOrderItem::class, 'mercadolibre_order_id');
    }

    public function statusLabel(): string
    {
        return match (strtolower((string) $this->status)) {
            'paid' => 'Pagada',
            'confirmed' => 'Confirmada',
            'payment_required' => 'Pendiente de pago',
            'payment_in_process' => 'Pago en proceso',
            'partially_refunded' => 'Reembolso parcial',
            'cancelled' => 'Cancelada',
            'invalid' => 'Inválida',
            default => $this->status ? ucfirst((string) $this->status) : 'Sin estado',
        };
    }
}
