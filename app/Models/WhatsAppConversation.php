<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppConversation extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_conversations';

    public const STATUS_OPEN = 'open';

    public const STATUS_PENDING = 'pending';

    public const STATUS_RESOLVED = 'resolved';

    protected $fillable = [
        'customer_id',
        'phone',
        'status',
        'assigned_user_id',
        'assigned_area',
        'last_message_preview',
        'last_message_at',
        'last_inbound_at',
        'last_auto_reply_at',
        'unread_count',
        'is_simulated',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_auto_reply_at' => 'datetime',
            'unread_count' => 'integer',
            'is_simulated' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'conversation_id')->orderBy('sent_at')->orderBy('id');
    }

    /**
     * Ventana oficial de Meta Cloud API: permite texto libre dentro de las 24h posteriores al último mensaje del cliente.
     */
    public function isWithin24HourWindow(): bool
    {
        if (! $this->last_inbound_at) {
            return false;
        }

        return $this->last_inbound_at->greaterThan(now()->subHours(24));
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_OPEN => 'Abierta',
            self::STATUS_PENDING => 'Pendiente',
            self::STATUS_RESOLVED => 'Resuelta',
        ];
    }
}
