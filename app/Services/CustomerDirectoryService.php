<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\MercadoLibreOrder;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Servicio central del directorio de clientes unificando Tienda Web y Mercado Libre.
 */
class CustomerDirectoryService
{
    public function __construct(
        private readonly PriceService $priceService,
    ) {}

    /**
     * Normaliza un número telefónico a dígitos internacionales (formato WhatsApp MX: 52 + 10 dígitos).
     */
    public function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '' || strlen($digits) < 7) {
            return null;
        }

        if (strlen($digits) === 10) {
            return '52' . $digits;
        }

        if (strlen($digits) === 13 && str_starts_with($digits, '521')) {
            return '52' . substr($digits, 3);
        }

        return substr($digits, 0, 24);
    }

    /**
     * Crea o actualiza la ficha del cliente a partir de un pedido de la tienda web y lo vincula.
     */
    public function upsertFromOrder(Order $order): Customer
    {
        $email = strtolower(trim((string) $order->customer_email));
        $email = $email !== '' ? $email : null;
        $rawPhone = trim((string) $order->customer_phone);
        $normalizedPhone = $this->normalizePhone($rawPhone);

        /** @var Customer|null $customer */
        $customer = null;

        if ($order->customer_id) {
            $customer = Customer::query()->find($order->customer_id);
        }

        if (! $customer && $normalizedPhone !== null) {
            $customer = Customer::query()->where('normalized_phone', $normalizedPhone)->first();
        }

        if (! $customer && $email !== null) {
            $customer = Customer::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        }

        $orderDate = $order->created_at ?? now();
        $name = trim((string) $order->customer_name) ?: ($email ?: 'Cliente Web');

        $payload = [
            'name' => $customer ? ($customer->name ?: $name) : $name,
            'email' => $customer?->email ?: $email,
            'phone' => $customer?->phone ?: ($rawPhone !== '' ? $rawPhone : null),
            'normalized_phone' => $customer?->normalized_phone ?: $normalizedPhone,
            'rfc' => ! empty($order->billing_rfc) ? strtoupper(trim((string) $order->billing_rfc)) : $customer?->rfc,
            'postal_code' => $order->shipping_postal_code ?: ($order->billing_postal_code ?: $customer?->postal_code),
            'city' => $order->shipping_city ?: $customer?->city,
            'state' => $order->shipping_state ?: $customer?->state,
            'last_order_at' => $this->maxTimestamp($customer?->last_order_at, $orderDate),
        ];

        if ($customer) {
            $customer->update($payload);
        } else {
            $customer = Customer::query()->create(array_merge($payload, [
                'source' => Customer::SOURCE_WEB,
            ]));
        }

        if ((int) $order->customer_id !== (int) $customer->id) {
            $order->forceFill(['customer_id' => $customer->id])->saveQuietly();
        }

        return $customer;
    }

    /**
     * Crea o actualiza la ficha del comprador a partir de una orden sincronizada de Mercado Libre.
     */
    public function upsertFromMercadoLibreOrder(MercadoLibreOrder $mlOrder): ?Customer
    {
        $payload = (array) ($mlOrder->raw_payload ?? []);
        $buyer = (array) ($payload['buyer'] ?? []);

        $buyerId = trim((string) ($buyer['id'] ?? ''));
        $buyerId = $buyerId !== '' ? substr($buyerId, 0, 32) : null;

        $nickname = trim((string) ($buyer['nickname'] ?? $mlOrder->buyer_nickname ?? ''));
        $nickname = $nickname !== '' ? substr($nickname, 0, 120) : null;

        if ($buyerId === null && $nickname === null) {
            return null;
        }

        $fullName = trim(implode(' ', array_filter([
            trim((string) ($buyer['first_name'] ?? '')),
            trim((string) ($buyer['last_name'] ?? '')),
        ])));
        $displayName = $fullName !== '' ? $fullName : ($nickname ?: "Comprador ML #{$buyerId}");

        /** @var Customer|null $customer */
        $customer = null;
        if ($mlOrder->customer_id) {
            $customer = Customer::query()->find($mlOrder->customer_id);
        }
        if (! $customer && $buyerId !== null) {
            $customer = Customer::query()->where('mercadolibre_buyer_id', $buyerId)->first();
        }
        if (! $customer && $nickname !== null) {
            $customer = Customer::query()->where('mercadolibre_nickname', $nickname)->first();
        }

        $orderDate = $mlOrder->date_closed ?? $mlOrder->date_created ?? $mlOrder->created_at ?? now();

        if ($customer) {
            $customer->update([
                'name' => $fullName !== '' && str_starts_with($customer->name, 'Comprador ML') ? $fullName : $customer->name,
                'mercadolibre_buyer_id' => $customer->mercadolibre_buyer_id ?: $buyerId,
                'mercadolibre_nickname' => $customer->mercadolibre_nickname ?: $nickname,
                'last_order_at' => $this->maxTimestamp($customer->last_order_at, $orderDate),
            ]);
        } else {
            $customer = Customer::query()->create([
                'name' => $displayName,
                'mercadolibre_buyer_id' => $buyerId,
                'mercadolibre_nickname' => $nickname,
                'source' => Customer::SOURCE_MERCADOLIBRE,
                'last_order_at' => $orderDate,
            ]);
        }

        if ((int) $mlOrder->customer_id !== (int) $customer->id) {
            $mlOrder->forceFill(['customer_id' => $customer->id])->saveQuietly();
        }

        return $customer;
    }

    /**
     * Pobla clientes de órdenes históricas web y de Mercado Libre sin duplicar registros.
     *
     * @return array{web_linked: int, ml_linked: int, customers_total: int}
     */
    public function backfillFromExistingOrders(): array
    {
        $webLinked = 0;
        $mlLinked = 0;

        Order::query()
            ->whereNull('customer_id')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (&$webLinked): void {
                foreach ($orders as $order) {
                    $this->upsertFromOrder($order);
                    $webLinked++;
                }
            });

        MercadoLibreOrder::query()
            ->whereNull('customer_id')
            ->orderBy('id')
            ->chunkById(100, function ($mlOrders) use (&$mlLinked): void {
                foreach ($mlOrders as $mlOrder) {
                    if ($this->upsertFromMercadoLibreOrder($mlOrder) !== null) {
                        $mlLinked++;
                    }
                }
            });

        return [
            'web_linked' => $webLinked,
            'ml_linked' => $mlLinked,
            'customers_total' => Customer::query()->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getPaginatedCustomers(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->applyAggregates(Customer::query());

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $digits = preg_replace('/\D+/', '', $search) ?? '';

            $query->where(function (Builder $q) use ($like, $digits): void {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('mercadolibre_nickname', 'like', $like)
                    ->orWhere('rfc', 'like', $like);

                if ($digits !== '') {
                    $q->orWhere('normalized_phone', 'like', '%' . $digits . '%');
                }
            });
        }

        $source = trim((string) ($filters['source'] ?? 'all'));
        if (in_array($source, [
            Customer::SOURCE_WEB,
            Customer::SOURCE_MERCADOLIBRE,
            Customer::SOURCE_WHATSAPP,
            Customer::SOURCE_MANUAL,
        ], true)) {
            $query->where('source', $source);
        }

        $segment = trim((string) ($filters['segment'] ?? 'all'));
        if ($segment === 'recurring') {
            $this->applyRecurringConstraint($query);
        }

        return $query
            ->orderByDesc('last_order_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(function (Customer $customer) {
                $webCount = (int) ($customer->orders_count ?? 0);
                $mlCount = (int) ($customer->mercadolibre_orders_count ?? 0);
                $totalSpent = round(
                    (float) ($customer->web_spent_sum ?? 0) + (float) ($customer->ml_spent_sum ?? 0),
                    2
                );

                return [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'normalized_phone' => $customer->normalized_phone,
                    'whatsapp_url' => $customer->whatsapp_url,
                    'mercadolibre_nickname' => $customer->mercadolibre_nickname,
                    'rfc' => $customer->rfc,
                    'city' => $customer->city,
                    'state' => $customer->state,
                    'source' => $customer->source,
                    'source_label' => $this->sourceLabel($customer->source),
                    'web_orders_count' => $webCount,
                    'ml_orders_count' => $mlCount,
                    'total_orders_count' => $webCount + $mlCount,
                    'total_spent' => $totalSpent,
                    'formatted_total_spent' => $this->priceService->format($totalSpent),
                    'last_order_at_formatted' => $customer->last_order_at?->format('d/m/Y H:i'),
                ];
            });
    }

    /**
     * @return array<string, int>
     */
    public function getDashboardStats(): array
    {
        $recurringQuery = Customer::query();
        $this->applyRecurringConstraint($recurringQuery);

        return [
            'total_customers' => Customer::query()->count(),
            'recurring_customers' => $recurringQuery->count(),
            'web_customers' => Customer::query()->where('source', Customer::SOURCE_WEB)->count(),
            'mercadolibre_customers' => Customer::query()->where('source', Customer::SOURCE_MERCADOLIBRE)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomerDetail(Customer $customer): array
    {
        $customer->load([
            'orders' => fn ($q) => $q->withCount('items')->limit(50),
            'mercadolibreOrders' => fn ($q) => $q->with('items')->limit(50),
        ]);

        $webOrders = $customer->orders->map(function (Order $order): array {
            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'total' => (float) $order->total,
                'formatted_total' => $this->priceService->format((float) $order->total),
                'payment_status' => $order->payment_status,
                'payment_status_label' => $order->paymentStatusLabel(),
                'order_status' => $order->order_status,
                'order_status_label' => $order->orderStatusLabel(),
                'delivery_method' => $order->delivery_method,
                'items_count' => (int) ($order->items_count ?? 0),
                'created_at_formatted' => $order->created_at?->format('d/m/Y H:i'),
            ];
        })->values()->all();

        $mlOrders = $customer->mercadolibreOrders->map(function (MercadoLibreOrder $mlOrder): array {
            return [
                'id' => $mlOrder->id,
                'external_order_id' => $mlOrder->external_order_id,
                'status' => $mlOrder->status,
                'status_label' => $mlOrder->statusLabel(),
                'total_amount' => (float) $mlOrder->total_amount,
                'formatted_total' => $this->priceService->format((float) $mlOrder->total_amount),
                'items_count' => (int) $mlOrder->items_count,
                'date_closed_formatted' => ($mlOrder->date_closed ?? $mlOrder->date_created)?->format('d/m/Y H:i'),
                'items' => $mlOrder->items->map(fn ($it) => [
                    'title' => $it->title,
                    'category' => $it->category,
                    'quantity' => (int) $it->quantity,
                    'formatted_subtotal' => $this->priceService->format((float) $it->subtotal),
                ])->values()->all(),
            ];
        })->values()->all();

        $webSpent = $customer->orders
            ->where('order_status', '!=', Order::STATUS_CANCELLED)
            ->sum('total');
        $mlSpent = $customer->mercadolibreOrders
            ->whereNotIn('status', ['cancelled', 'invalid'])
            ->sum('total_amount');
        $totalSpent = round((float) $webSpent + (float) $mlSpent, 2);

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email ?? '',
                'phone' => $customer->phone ?? '',
                'normalized_phone' => $customer->normalized_phone,
                'whatsapp_url' => $customer->whatsapp_url,
                'mercadolibre_buyer_id' => $customer->mercadolibre_buyer_id,
                'mercadolibre_nickname' => $customer->mercadolibre_nickname ?? '',
                'rfc' => $customer->rfc ?? '',
                'postal_code' => $customer->postal_code ?? '',
                'city' => $customer->city ?? '',
                'state' => $customer->state ?? '',
                'notes' => $customer->notes ?? '',
                'source' => $customer->source,
                'source_label' => $this->sourceLabel($customer->source),
                'last_order_at_formatted' => $customer->last_order_at?->format('d/m/Y H:i'),
                'created_at_formatted' => $customer->created_at?->format('d/m/Y H:i'),
                'web_orders_count' => count($webOrders),
                'ml_orders_count' => count($mlOrders),
                'total_orders_count' => count($webOrders) + count($mlOrders),
                'formatted_total_spent' => $this->priceService->format($totalSpent),
            ],
            'webOrders' => $webOrders,
            'mlOrders' => $mlOrders,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createManualCustomer(array $data): Customer
    {
        $attributes = $this->prepareManualAttributes($data);
        $attributes['source'] = in_array($data['source'] ?? '', [Customer::SOURCE_WHATSAPP, Customer::SOURCE_MANUAL], true)
            ? $data['source']
            : Customer::SOURCE_MANUAL;

        return DB::transaction(fn () => Customer::query()->create($attributes));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCustomer(Customer $customer, array $data): Customer
    {
        $attributes = $this->prepareManualAttributes($data, $customer->id);
        $customer->update($attributes);

        return $customer->fresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepareManualAttributes(array $data, ?int $ignoreId = null): array
    {
        $phone = trim((string) ($data['phone'] ?? ''));
        $normalizedPhone = $this->normalizePhone($phone);

        if ($normalizedPhone !== null) {
            $duplicate = Customer::query()
                ->where('normalized_phone', $normalizedPhone)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists();

            if ($duplicate) {
                throw new \InvalidArgumentException("Ya existe otro cliente registrado con el teléfono {$phone}.");
            }
        }

        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $rfc = strtoupper(trim((string) ($data['rfc'] ?? '')));

        return [
            'name' => trim((string) ($data['name'] ?? '')),
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'normalized_phone' => $normalizedPhone,
            'rfc' => $rfc !== '' ? $rfc : null,
            'postal_code' => ! empty($data['postal_code']) ? trim((string) $data['postal_code']) : null,
            'city' => ! empty($data['city']) ? trim((string) $data['city']) : null,
            'state' => ! empty($data['state']) ? trim((string) $data['state']) : null,
            'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
        ];
    }

    private function applyAggregates(Builder $query): Builder
    {
        return $query
            ->withCount(['orders', 'mercadolibreOrders'])
            ->withSum(['orders as web_spent_sum' => fn (Builder $q) => $q->where('order_status', '!=', Order::STATUS_CANCELLED)], 'total')
            ->withSum(['mercadolibreOrders as ml_spent_sum' => fn (Builder $q) => $q->whereNotIn('status', ['cancelled', 'invalid'])], 'total_amount');
    }

    private function applyRecurringConstraint(Builder $query): void
    {
        $query->whereRaw(
            '((SELECT COUNT(*) FROM orders WHERE orders.customer_id = customers.id) + (SELECT COUNT(*) FROM mercadolibre_orders WHERE mercadolibre_orders.customer_id = customers.id)) >= 2'
        );
    }

    private function sourceLabel(string $source): string
    {
        return match ($source) {
            Customer::SOURCE_WEB => 'Tienda Web',
            Customer::SOURCE_MERCADOLIBRE => 'Mercado Libre',
            Customer::SOURCE_WHATSAPP => 'WhatsApp',
            default => 'Manual',
        };
    }

    private function maxTimestamp(mixed $current, mixed $candidate): ?Carbon
    {
        $c1 = $current instanceof Carbon ? $current : ($current ? Carbon::parse($current) : null);
        $c2 = $candidate instanceof Carbon ? $candidate : ($candidate ? Carbon::parse($candidate) : null);

        if (! $c1) {
            return $c2;
        }
        if (! $c2) {
            return $c1;
        }

        return $c1->greaterThan($c2) ? $c1 : $c2;
    }
}
