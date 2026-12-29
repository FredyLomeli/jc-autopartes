<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;

class Order extends Model
{
    use HasFactory;

    public const PAYMENT_PENDING = 'pending_payment';
    public const PAYMENT_PAID = 'paid';
    public const PAYMENT_FAILED = 'failed';
    public const PAYMENT_PARTIALLY_REFUNDED = 'partially_refunded';
    public const PAYMENT_REFUNDED = 'refunded';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PREPARING = 'preparing';
    public const STATUS_READY_FOR_PICKUP = 'ready_for_pickup';
    public const STATUS_READY_TO_SHIP = 'ready_to_ship';
    public const STATUS_SHIPPED = 'shipped';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_CANCELLED = 'cancelled';

    public const DELIVERY_SHIPPING = 'shipping';
    public const DELIVERY_PICKUP = 'pickup';

    public const GATEWAY_MERCADOPAGO = 'mercadopago';
    public const GATEWAY_CASH_ON_PICKUP = 'cash_on_pickup';

    /** @var array<string, string> */
    public const TAX_REGIMES = [
        '601' => '601 - General de Ley Personas Morales',
        '603' => '603 - Personas Morales con Fines no Lucrativos',
        '605' => '605 - Sueldos y Salarios e Ingresos Asimilados',
        '606' => '606 - Arrendamiento',
        '612' => '612 - Personas Físicas con Actividades Empresariales y Profesionales',
        '616' => '616 - Sin obligaciones fiscales',
        '621' => '621 - Incorporación Fiscal',
        '625' => '625 - Régimen de Actividades Empresariales vía Plataformas',
        '626' => '626 - Régimen Simplificado de Confianza (RESICO)',
    ];

    /** @var array<string, string> */
    public const CFDI_USES = [
        'G01' => 'G01 - Adquisición de mercancías',
        'G03' => 'G03 - Gastos en general',
        'S01' => 'S01 - Sin efectos fiscales',
        'CP01' => 'CP01 - Pagos',
    ];

    protected $fillable = [
        'order_number',
        'customer_id',
        'customer_name',
        'customer_email',
        'customer_phone',
        'delivery_method',
        'shipping_address',
        'shipping_neighborhood',
        'shipping_city',
        'shipping_state',
        'shipping_postal_code',
        'shipping_notes',
        'items_subtotal',
        'discount_amount',
        'requires_invoice',
        'tax_rate',
        'tax_amount',
        'billing_rfc',
        'billing_name',
        'billing_tax_regime',
        'billing_cfdi_use',
        'billing_postal_code',
        'shipping_cost',
        'total',
        'currency',
        'payment_status',
        'order_status',
        'payment_gateway',
        'mercadopago_preference_id',
        'mercadopago_payment_id',
        'mercadopago_payment_type',
        'mercadopago_merchant_order_id',
        'paid_at',
        'cancelled_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'items_subtotal' => 'float',
            'discount_amount' => 'float',
            'requires_invoice' => 'boolean',
            'tax_rate' => 'float',
            'tax_amount' => 'float',
            'shipping_cost' => 'float',
            'total' => 'float',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class, 'order_id')->orderByDesc('id');
    }

    public function isPaid(): bool
    {
        return $this->payment_status === self::PAYMENT_PAID;
    }

    public function isPartiallyRefunded(): bool
    {
        return $this->payment_status === self::PAYMENT_PARTIALLY_REFUNDED;
    }

    public function isRefunded(): bool
    {
        return $this->payment_status === self::PAYMENT_REFUNDED;
    }

    public function isPendingPayment(): bool
    {
        return $this->payment_status === self::PAYMENT_PENDING;
    }

    public function refundedAmount(): float
    {
        if ($this->relationLoaded('refunds')) {
            return round((float) $this->refunds->sum('amount'), 2);
        }

        if ($this->exists) {
            try {
                return round((float) $this->refunds()->sum('amount'), 2);
            } catch (\Throwable) {
                // Fallback en tests sin tabla order_refunds
            }
        }

        return round(max(0.0, (float) ($this->metadata['refunded_amount'] ?? 0.0)), 2);
    }

    public function refundableRemaining(): float
    {
        if (! in_array($this->payment_status, [self::PAYMENT_PAID, self::PAYMENT_PARTIALLY_REFUNDED], true)) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->total - $this->refundedAmount()), 2);
    }

    public function canBeRefunded(): bool
    {
        return $this->refundableRemaining() > 0.0;
    }

    public function canRestockOnRefund(): bool
    {
        return empty($this->metadata['stock_restored_at'])
            && ($this->isPaid() || $this->isPartiallyRefunded() || ! empty($this->metadata['stock_reserved']));
    }

    public function isCancelled(): bool
    {
        return $this->order_status === self::STATUS_CANCELLED;
    }

    public function isShipping(): bool
    {
        return $this->delivery_method === self::DELIVERY_SHIPPING;
    }

    public function isPickup(): bool
    {
        return $this->delivery_method === self::DELIVERY_PICKUP;
    }

    public function isCashOnPickup(): bool
    {
        return $this->payment_gateway === self::GATEWAY_CASH_ON_PICKUP;
    }

    public function hasReservedStock(): bool
    {
        return $this->isPaid() || ! empty($this->metadata['stock_reserved']);
    }

    public function paymentGatewayLabel(): string
    {
        return match ($this->payment_gateway) {
            self::GATEWAY_CASH_ON_PICKUP => 'Efectivo en Tienda (Contra Entrega)',
            default => 'Mercado Pago Checkout Pro',
        };
    }

    public function paymentStatusLabel(): string
    {
        if ($this->payment_status === self::PAYMENT_PENDING && $this->isCashOnPickup()) {
            return 'Pendiente de Cobro en Tienda';
        }

        return match ($this->payment_status) {
            self::PAYMENT_PAID => 'Pagado',
            self::PAYMENT_FAILED => 'Pago Fallido / Rechazado',
            self::PAYMENT_PARTIALLY_REFUNDED => 'Reembolso Parcial',
            self::PAYMENT_REFUNDED => 'Reembolsado',
            default => 'Pendiente de Pago',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function allOrderStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_PREPARING,
            self::STATUS_READY_FOR_PICKUP,
            self::STATUS_READY_TO_SHIP,
            self::STATUS_SHIPPED,
            self::STATUS_DELIVERED,
            self::STATUS_CANCELLED,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function validStatusesForDelivery(?string $deliveryMethod): array
    {
        if ($deliveryMethod === self::DELIVERY_PICKUP) {
            return [
                self::STATUS_PENDING,
                self::STATUS_PREPARING,
                self::STATUS_READY_FOR_PICKUP,
                self::STATUS_DELIVERED,
                self::STATUS_CANCELLED,
            ];
        }

        return [
            self::STATUS_PENDING,
            self::STATUS_PREPARING,
            self::STATUS_READY_TO_SHIP,
            self::STATUS_SHIPPED,
            self::STATUS_DELIVERED,
            self::STATUS_CANCELLED,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function allowedOrderStatuses(): array
    {
        return self::validStatusesForDelivery($this->delivery_method);
    }

    public static function statusLabel(?string $status, ?string $deliveryMethod = null): string
    {
        return match ($status) {
            self::STATUS_PREPARING => 'En Preparación / Almacén',
            self::STATUS_READY_FOR_PICKUP => 'Listo para Recoger en Mostrador',
            self::STATUS_READY_TO_SHIP => 'Listo para Embarcar',
            self::STATUS_SHIPPED => 'Enviado a Paquetería (con Guía)',
            self::STATUS_DELIVERED => $deliveryMethod === self::DELIVERY_PICKUP
                ? 'Entregado en Mostrador'
                : 'Entregado al Cliente',
            self::STATUS_CANCELLED => 'Cancelado',
            default => 'Pendiente',
        };
    }

    public function orderStatusLabel(): string
    {
        return self::statusLabel($this->order_status, $this->delivery_method);
    }

    public function trackingCarrier(): ?string
    {
        $carrier = $this->metadata['tracking_carrier'] ?? null;

        return is_string($carrier) && $carrier !== '' ? $carrier : null;
    }

    public function trackingNumber(): ?string
    {
        $number = $this->metadata['tracking_number'] ?? null;

        return is_string($number) && $number !== '' ? $number : null;
    }

    public function adminNotes(): ?string
    {
        $notes = $this->metadata['admin_notes'] ?? null;

        return is_string($notes) && $notes !== '' ? $notes : null;
    }

    public function cancellationReason(): ?string
    {
        $reason = $this->metadata['cancellation_reason'] ?? null;

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    public function discountAmount(): float
    {
        $columnDiscount = (float) ($this->discount_amount ?? 0.0);
        if ($columnDiscount > 0.0) {
            return round($columnDiscount, 2);
        }

        return round(max(0.0, (float) ($this->metadata['discount_amount'] ?? 0.0)), 2);
    }

    public function requiresInvoice(): bool
    {
        return (bool) ($this->requires_invoice ?? false);
    }

    public function taxAmount(): float
    {
        return round(max(0.0, (float) ($this->tax_amount ?? 0.0)), 2);
    }

    public function billingTaxRegimeLabel(): string
    {
        $code = (string) ($this->billing_tax_regime ?? '');

        return self::TAX_REGIMES[$code] ?? $code;
    }

    public function billingCfdiUseLabel(): string
    {
        $code = (string) ($this->billing_cfdi_use ?? '');

        return self::CFDI_USES[$code] ?? $code;
    }

    public function couponCode(): ?string
    {
        $code = $this->metadata['coupon']['code'] ?? null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    public function deliveryVariant(): string
    {
        $variant = $this->metadata['delivery_variant'] ?? null;

        if (is_string($variant) && in_array($variant, ['domicilio', 'ocurre', 'pickup'], true)) {
            return $variant;
        }

        return $this->delivery_method === self::DELIVERY_PICKUP ? 'pickup' : 'domicilio';
    }

    public function deliveryMethodLabel(): string
    {
        if ($this->delivery_method === self::DELIVERY_PICKUP) {
            return 'Recolección en Mostrador (Tepatitlán)';
        }

        return $this->deliveryVariant() === 'ocurre'
            ? 'Servicio Ocurre (Paquetería)'
            : 'Envío a Domicilio (Paquetería)';
    }

    /**
     * @return array<string, mixed>
     */
    public function toPaymentPayload(): array
    {
        if (! $this->relationLoaded('items') && $this->exists) {
            try {
                $this->loadMissing('items');
            } catch (\Throwable) {
                // Modo offline / testing
            }
        }

        return [
            'order_number' => $this->order_number,
            'customer_name' => $this->customer_name,
            'customer_email' => $this->customer_email,
            'customer_phone' => $this->customer_phone,
            'shipping_cost' => $this->shipping_cost,
            'items' => $this->buildPaymentItems(),
            'back_urls' => [
                'success' => URL::temporarySignedRoute('checkout.success', now()->addHours(24), ['external_reference' => $this->order_number]),
                'failure' => URL::temporarySignedRoute('checkout.failure', now()->addHours(24), ['external_reference' => $this->order_number]),
                'pending' => URL::temporarySignedRoute('checkout.pending', now()->addHours(24), ['external_reference' => $this->order_number]),
            ],
        ];
    }

    /**
     * Prorratea cualquier descuento de cupón entre los ítems enviados a Mercado Pago
     * para asegurar que el cobro en Checkout Pro coincida al centavo con el total de la orden.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildPaymentItems(): array
    {
        $orderItems = $this->relationLoaded('items') ? $this->items : collect();

        if ($orderItems->isEmpty()) {
            return [];
        }

        $discount = $this->discountAmount();
        $paymentItems = [];

        if ($discount <= 0.0) {
            $paymentItems = $orderItems->map(fn (OrderItem $item) => [
                'product_id' => $item->product_id ?? $item->id,
                'title' => $item->product_title,
                'sku' => $item->product_sku,
                'photo_url' => $item->photo_url,
                'quantity' => max(1, (int) $item->quantity),
                'unit_price' => round((float) $item->unit_price, 2),
            ])->all();
        } else {
            $lineItems = $orderItems->values()->map(function (OrderItem $item): array {
                $qty = max(1, (int) $item->quantity);
                $origCents = max(0, (int) round(((float) $item->unit_price) * $qty * 100));

                return [
                    'item' => $item,
                    'qty' => $qty,
                    'orig_cents' => $origCents,
                ];
            })->all();

            $totalOrigCents = array_sum(array_column($lineItems, 'orig_cents'));
            $subtotalCents = $this->items_subtotal > 0
                ? (int) round(((float) $this->items_subtotal) * 100)
                : $totalOrigCents;
            $discountCents = (int) round($discount * 100);
            $targetCents = max(0, $subtotalCents - $discountCents);

            if ($totalOrigCents > 0 && $targetCents > 0) {
                $allocated = [];
                $remainingTarget = $targetCents;
                $remainingOrig = $totalOrigCents;
                $lastIdx = count($lineItems) - 1;

                foreach ($lineItems as $idx => $entry) {
                    if ($idx === $lastIdx || $remainingOrig <= 0) {
                        $allocated[$idx] = max(0, $remainingTarget);
                    } else {
                        $share = (int) round($remainingTarget * ($entry['orig_cents'] / $remainingOrig));
                        $share = max(0, min($remainingTarget, $share));
                        $allocated[$idx] = $share;
                        $remainingTarget -= $share;
                        $remainingOrig -= $entry['orig_cents'];
                    }
                }

                foreach ($lineItems as $idx => $entry) {
                    /** @var OrderItem $item */
                    $item = $entry['item'];
                    $qty = $entry['qty'];
                    $lineCents = $allocated[$idx];

                    $baseUnitCents = intdiv($lineCents, $qty);
                    $remCents = $lineCents % $qty;

                    if ($remCents === 0) {
                        $paymentItems[] = [
                            'product_id' => $item->product_id ?? $item->id,
                            'title' => $item->product_title,
                            'sku' => $item->product_sku,
                            'photo_url' => $item->photo_url,
                            'quantity' => $qty,
                            'unit_price' => round($baseUnitCents / 100, 2),
                        ];
                    } else {
                        $paymentItems[] = [
                            'product_id' => $item->product_id ?? $item->id,
                            'title' => $item->product_title,
                            'sku' => $item->product_sku,
                            'photo_url' => $item->photo_url,
                            'quantity' => $qty - $remCents,
                            'unit_price' => round($baseUnitCents / 100, 2),
                        ];
                        $paymentItems[] = [
                            'product_id' => $item->product_id ?? $item->id,
                            'title' => $item->product_title,
                            'sku' => $item->product_sku,
                            'photo_url' => $item->photo_url,
                            'quantity' => $remCents,
                            'unit_price' => round(($baseUnitCents + 1) / 100, 2),
                        ];
                    }
                }
            }
        }

        if ($this->taxAmount() > 0.0) {
            $paymentItems[] = [
                'product_id' => 'IVA-16',
                'title' => 'IVA 16% (Facturación)',
                'sku' => 'IVA-16',
                'photo_url' => null,
                'quantity' => 1,
                'unit_price' => $this->taxAmount(),
            ];
        }

        return $paymentItems;
    }
}

