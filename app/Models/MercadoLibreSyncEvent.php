<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MercadoLibreSyncEvent extends Model
{
    protected $table = 'mercadolibre_sync_events';

    public $timestamps = false;

    protected $fillable = [
        'product_id',
        'mercadolibre_id',
        'direction',
        'trigger',
        'event',
        'summary',
        'payload_excerpt',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_excerpt' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
