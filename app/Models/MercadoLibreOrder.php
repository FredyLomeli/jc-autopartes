<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MercadoLibreOrder extends Model
{
    protected $table = 'mercadolibre_orders';

    protected $fillable = [
        'external_order_id',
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

    public function items(): HasMany
    {
        return $this->hasMany(MercadoLibreOrderItem::class, 'mercadolibre_order_id');
    }
}
