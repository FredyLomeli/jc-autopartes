<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MercadoLibreOrderItem extends Model
{
    protected $table = 'mercadolibre_order_items';

    protected $fillable = [
        'mercadolibre_order_id',
        'product_id',
        'external_item_id',
        'title',
        'category',
        'quantity',
        'unit_price',
        'subtotal',
        'sale_fee',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'float',
            'subtotal' => 'float',
            'sale_fee' => 'float',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MercadoLibreOrder::class, 'mercadolibre_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
