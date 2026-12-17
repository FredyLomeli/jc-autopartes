<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderRefund extends Model
{
    protected $fillable = [
        'order_id',
        'user_id',
        'amount',
        'is_partial',
        'restock_items',
        'reason',
        'gateway',
        'gateway_refund_id',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'is_partial' => 'boolean',
            'restock_items' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
