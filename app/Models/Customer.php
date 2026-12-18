<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasFactory;

    public const SOURCE_WEB = 'web';

    public const SOURCE_MERCADOLIBRE = 'mercadolibre';

    public const SOURCE_WHATSAPP = 'whatsapp';

    public const SOURCE_MANUAL = 'manual';

    protected $fillable = [
        'name',
        'email',
        'phone',
        'normalized_phone',
        'mercadolibre_buyer_id',
        'mercadolibre_nickname',
        'rfc',
        'postal_code',
        'city',
        'state',
        'notes',
        'source',
        'last_order_at',
    ];

    protected function casts(): array
    {
        return [
            'last_order_at' => 'datetime',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id')->orderByDesc('id');
    }

    public function mercadolibreOrders(): HasMany
    {
        return $this->hasMany(MercadoLibreOrder::class, 'customer_id')->orderByDesc('date_closed')->orderByDesc('id');
    }

    public function whatsappConversations(): HasMany
    {
        return $this->hasMany(WhatsAppConversation::class, 'customer_id')->orderByDesc('last_message_at')->orderByDesc('id');
    }

    public function getWhatsappUrlAttribute(): ?string
    {
        if (empty($this->normalized_phone)) {
            return null;
        }

        return 'https://wa.me/' . $this->normalized_phone;
    }
}
