<?php

namespace App\Services;

use App\Contracts\ShippingLabelProvider;
use App\Models\Order;
use App\Services\Shipping\PaquetexpressShipmentService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminOrderService
{
    private readonly ShippingLabelProvider $shippingLabelProvider;

    public function __construct(
        private readonly OrderService $orderService,
        private readonly PriceService $priceService,
        ?ShippingLabelProvider $shippingLabelProvider = null,
    ) {
        $this->shippingLabelProvider = $shippingLabelProvider ?? app(ShippingLabelProvider::class);
    }

    /**
     * Obtiene el listado paginado y filtrado de pedidos para el panel administrativo.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     data: array<int, array<string, mixed>>,
     *     links: array<int, mixed>,
     *     current_page: int,
     *     last_page: int,
     *     per_page: int,
     *     total: int,
     *     from: ?int,
     *     to: ?int
     * }
     */
    public function getPaginatedOrders(array $filters = [], int $perPage = 15): array
    {
        try {
            $query = Order::query()
                ->with(['items.product'])
                ->orderByDesc('id');

            // 1. Filtro de búsqueda libre (Folio, Cliente, Email, Teléfono, ID Mercado Pago)
            $search = trim((string) ($filters['q'] ?? ''));
            if ($search !== '') {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('order_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_email', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%")
                        ->orWhere('mercadopago_payment_id', 'like', "%{$search}%");
                });
            }

            // 2. Filtro de estado de pago
            $paymentStatus = trim((string) ($filters['payment_status'] ?? ''));
            if ($paymentStatus !== '' && $paymentStatus !== 'all') {
                $query->where('payment_status', $paymentStatus);
            }

            // 3. Filtro de estado logístico
            $orderStatus = trim((string) ($filters['order_status'] ?? ''));
            if ($orderStatus !== '' && $orderStatus !== 'all') {
                $query->where('order_status', $orderStatus);
            }

            // 4. Filtro de método de entrega
            $deliveryMethod = trim((string) ($filters['delivery_method'] ?? ''));
            if ($deliveryMethod !== '' && $deliveryMethod !== 'all') {
                $query->where('delivery_method', $deliveryMethod);
            }

            /** @var LengthAwarePaginator $paginator */
            $paginator = $query->paginate($perPage)->withQueryString();

            $transformedData = collect($paginator->items())->map(function (Order $order) {
                return $this->formatOrderListItem($order);
            })->all();

            return [
                'data' => $transformedData,
                'links' => $paginator->linkCollection()->toArray(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ];
        } catch (Throwable $e) {
            Log::warning('No se pudo consultar orders en DB (modo testing/offline): ' . $e->getMessage());

            return [
                'data' => [],
                'links' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
                'from' => null,
                'to' => null,
            ];
        }
    }

    /**
     * Formatea un pedido para la tabla de administración.
     *
     * @return array<string, mixed>
     */
    public function formatOrderListItem(Order $order): array
    {
        $itemsCount = $order->relationLoaded('items') ? $order->items->sum('quantity') : 0;
        $firstItemTitle = $order->relationLoaded('items') && $order->items->isNotEmpty()
            ? $order->items->first()->product_title
            : 'Sin partidas';

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'delivery_method' => $order->delivery_method,
            'delivery_method_label' => $order->deliveryMethodLabel(),
            'items_count' => $itemsCount,
            'summary_item' => $firstItemTitle . ($itemsCount > 1 ? " (+".($itemsCount - 1)." más)" : ''),
            'requires_invoice' => $order->requiresInvoice(),
            'tax_amount' => $order->taxAmount(),
            'total' => $order->total,
            'formatted_total' => $this->priceService->format($order->total),
            'payment_status' => $order->payment_status,
            'payment_status_label' => $order->paymentStatusLabel(),
            'payment_gateway' => $order->payment_gateway,
            'payment_gateway_label' => $order->paymentGatewayLabel(),
            'is_cash_on_pickup' => $order->isCashOnPickup(),
            'tracking_carrier' => $order->trackingCarrier(),
            'tracking_number' => $order->trackingNumber(),
            'order_status' => $order->order_status,
            'order_status_label' => $order->orderStatusLabel(),
            'paid_at_formatted' => $order->paid_at ? $order->paid_at->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
            'created_at_formatted' => $order->created_at ? $order->created_at->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
        ];
    }

    /**
     * Obtiene los detalles completos de una orden para la pantalla de detalle.
     *
     * @return array<string, mixed>
     */
    public function getOrderDetails(Order $order): array
    {
        if ($order->exists && ! $order->relationLoaded('items')) {
            try {
                $order->loadMissing(['items.product.primaryPhoto', 'refunds.processedBy']);
            } catch (Throwable) {
                // Offline / testing
            }
        } elseif ($order->exists && ! $order->relationLoaded('refunds')) {
            try {
                $order->loadMissing(['refunds.processedBy']);
            } catch (Throwable) {
                // Offline / testing
            }
        }

        $items = $order->items->map(function ($item) {
            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_title' => $item->product_title,
                'product_sku' => $item->product_sku,
                'part_number' => $item->part_number,
                'unit_price' => $item->unit_price,
                'formatted_unit_price' => $this->priceService->format($item->unit_price),
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
                'formatted_subtotal' => $this->priceService->format($item->subtotal),
                'photo_url' => $item->photo_url,
                'warranty_days' => $item->warranty_days,
            ];
        })->all();

        $discountAmount = $order->discountAmount();

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'delivery_method' => $order->delivery_method,
            'delivery_method_label' => $order->deliveryMethodLabel(),
            'delivery_variant' => $order->deliveryVariant(),
            'shipping_address' => $order->shipping_address,
            'shipping_neighborhood' => $order->shipping_neighborhood,
            'shipping_city' => $order->shipping_city,
            'shipping_state' => $order->shipping_state,
            'shipping_postal_code' => $order->shipping_postal_code,
            'shipping_notes' => $order->shipping_notes,
            'items_subtotal' => $order->items_subtotal,
            'formatted_subtotal' => $this->priceService->format($order->items_subtotal),
            'discount_amount' => $discountAmount,
            'formatted_discount_amount' => $this->priceService->format($discountAmount),
            'coupon_code' => $order->couponCode(),
            'shipping_cost' => $order->shipping_cost,
            'formatted_shipping_cost' => $this->priceService->format($order->shipping_cost),
            'requires_invoice' => $order->requiresInvoice(),
            'tax_rate' => (float) ($order->tax_rate ?? 0.0),
            'tax_amount' => $order->taxAmount(),
            'formatted_tax_amount' => $this->priceService->format($order->taxAmount()),
            'billing_rfc' => $order->billing_rfc,
            'billing_name' => $order->billing_name,
            'billing_tax_regime' => $order->billing_tax_regime,
            'billing_tax_regime_label' => $order->billingTaxRegimeLabel(),
            'billing_cfdi_use' => $order->billing_cfdi_use,
            'billing_cfdi_use_label' => $order->billingCfdiUseLabel(),
            'billing_postal_code' => $order->billing_postal_code,
            'total' => $order->total,
            'formatted_total' => $this->priceService->format($order->total),
            'currency' => $order->currency ?? 'MXN',
            'payment_status' => $order->payment_status,
            'payment_status_label' => $order->paymentStatusLabel(),
            'payment_gateway' => $order->payment_gateway,
            'payment_gateway_label' => $order->paymentGatewayLabel(),
            'is_cash_on_pickup' => $order->isCashOnPickup(),
            'tracking_carrier' => $order->trackingCarrier(),
            'tracking_number' => $order->trackingNumber(),
            'paquetexpress_shipment' => $order->metadata['paquetexpress_shipment'] ?? null,
            'paquetexpress_shipment_history' => array_values((array) ($order->metadata['paquetexpress_shipment_history'] ?? [])),
            'paquetexpress_tracking' => $order->metadata['paquetexpress_tracking'] ?? null,
            'can_refresh_paquetexpress_tracking' => $this->resolveTrackablePaquetexpressNumber($order) !== null,
            'can_mark_delivered_from_tracking' => $order->isShipping()
                && $order->order_status === Order::STATUS_SHIPPED
                && ! empty($order->metadata['paquetexpress_tracking']['summary']['is_delivered']),
            'paquetexpress_draft_destination' => $this->buildPaquetexpressDraftDestination($order),
            'paquetexpress_draft_packages' => $this->buildPaquetexpressDraftPackages($order),
            'can_generate_paquetexpress_guide' => $order->isShipping()
                && $order->isPaid()
                && $order->order_status === Order::STATUS_READY_TO_SHIP
                && empty($order->metadata['paquetexpress_shipment']),
            'can_mark_ready_to_ship' => $order->isShipping()
                && $order->isPaid()
                && in_array($order->order_status, [Order::STATUS_PENDING, Order::STATUS_PREPARING], true)
                && empty($order->metadata['paquetexpress_shipment']),
            'order_status' => $order->order_status,
            'order_status_label' => $order->orderStatusLabel(),
            'allowed_order_statuses' => collect($order->allowedOrderStatuses())->map(fn (string $status) => [
                'value' => $status,
                'label' => Order::statusLabel($status, $order->delivery_method),
            ])->all(),
            'admin_notes' => $order->adminNotes(),
            'cancellation_reason' => $order->cancellationReason(),
            'can_confirm_cash_payment' => $order->isCashOnPickup() && $order->isPendingPayment() && ! $order->isCancelled(),
            'refunded_amount' => $order->refundedAmount(),
            'formatted_refunded_amount' => $this->priceService->format($order->refundedAmount()),
            'refundable_remaining' => $order->refundableRemaining(),
            'formatted_refundable_remaining' => $this->priceService->format($order->refundableRemaining()),
            'can_refund' => $order->canBeRefunded(),
            'can_restock_on_refund' => $order->canRestockOnRefund(),
            'refunds' => $order->relationLoaded('refunds') ? $order->refunds->map(fn ($refund) => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'formatted_amount' => $this->priceService->format($refund->amount),
                'is_partial' => $refund->is_partial,
                'restock_items' => $refund->restock_items,
                'reason' => $refund->reason,
                'gateway' => $refund->gateway,
                'gateway_refund_id' => $refund->gateway_refund_id,
                'processed_by' => $refund->relationLoaded('processedBy') ? $refund->processedBy?->name : null,
                'created_at_formatted' => $refund->created_at ? $refund->created_at->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
            ])->all() : [],
            'mercadopago_preference_id' => $order->mercadopago_preference_id,
            'mercadopago_merchant_order_id' => $order->mercadopago_merchant_order_id,
            'mercadopago_payment_id' => $order->mercadopago_payment_id,
            'mercadopago_payment_type' => $order->mercadopago_payment_type,
            'paid_at_formatted' => $order->paid_at ? $order->paid_at->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
            'cancelled_at_formatted' => $order->cancelled_at ? $order->cancelled_at->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
            'created_at_formatted' => $order->created_at ? $order->created_at->copy()->timezone('America/Mexico_City')->format('d/m/Y H:i') : null,
            'items' => $items,
        ];
    }

    /**
     * Actualiza el estado logístico de un pedido validando las transiciones permitidas por modalidad de entrega.
     */
    public function updateOrderStatus(
        Order $order,
        string $newStatus,
        ?string $notes = null,
        ?string $trackingCarrier = null,
        ?string $trackingNumber = null,
        bool $notifyCustomer = true,
    ): Order {
        if (! in_array($newStatus, Order::allOrderStatuses(), true)) {
            throw new \InvalidArgumentException("Estado de pedido «{$newStatus}» no válido.");
        }

        if (! in_array($newStatus, $order->allowedOrderStatuses(), true)) {
            throw new \InvalidArgumentException("El estado «{$newStatus}» no aplica para la modalidad de entrega de este pedido.");
        }

        $previousStatus = $order->order_status;

        // Si se cancela la orden, delegamos a OrderService para que restituya el stock si estaba pagada o apartada
        if ($newStatus === Order::STATUS_CANCELLED) {
            $wasCancelled = $order->isCancelled();
            $reason = $notes !== null && trim($notes) !== ''
                ? trim($notes)
                : 'Cancelado desde panel de administración';

            $cancelledOrder = $this->orderService->cancelOrder($order, $reason);

            if ($notifyCustomer && ! $wasCancelled) {
                $this->orderService->sendOrderStatusUpdatedEmail($cancelledOrder);
            }

            return $cancelledOrder;
        }

        $order->order_status = $newStatus;

        $metadata = $order->metadata ?? [];
        $metadata['status_updated_at'] = now()->toIso8601String();

        if ($notes !== null && trim($notes) !== '') {
            $metadata['admin_notes'] = trim($notes);
        }

        if ($trackingCarrier !== null && trim($trackingCarrier) !== '') {
            $metadata['tracking_carrier'] = trim($trackingCarrier);
        }

        if ($trackingNumber !== null && trim($trackingNumber) !== '') {
            $metadata['tracking_number'] = trim($trackingNumber);
        }

        $order->metadata = $metadata;
        $order->save();

        $updatedOrder = $order->fresh();

        if ($notifyCustomer && $previousStatus !== $newStatus && $newStatus !== Order::STATUS_PENDING) {
            $this->orderService->sendOrderStatusUpdatedEmail($updatedOrder);
        }

        return $updatedOrder;
    }

    /**
     * Confirma en mostrador que un pedido contra entrega fue liquidado en efectivo.
     */
    public function confirmCashPickupPayment(Order $order): Order
    {
        return $this->orderService->markCashPickupAsPaid($order);
    }

    /**
     * Procesa una devolución o reembolso total/parcial para un pedido pagado.
     */
    public function refundOrder(
        Order $order,
        float $amount,
        string $reason,
        bool $restockItems = false,
        ?int $adminUserId = null,
    ): Order {
        return $this->orderService->refundOrder($order, $amount, $reason, $restockItems, $adminUserId);
    }

    /**
     * Genera una guía / Carta Porte de Paquetexpress para un pedido de envío.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function generatePaquetexpressShipment(
        Order $order,
        array $payload,
        bool $markAsShipped = false,
        bool $notifyCustomer = false,
    ): array {
        if ($order->isPickup()) {
            return [
                'ok' => false,
                'message' => 'No se puede emitir guía de paquetería para un pedido de recolección en mostrador.',
            ];
        }

        if ($order->isCancelled()) {
            return [
                'ok' => false,
                'message' => 'No se puede emitir guía de paquetería para un pedido cancelado.',
            ];
        }

        if (! $order->isPaid()) {
            return [
                'ok' => false,
                'message' => 'El pedido debe estar pagado antes de emitir la guía Paquetexpress.',
            ];
        }

        if ($order->order_status !== Order::STATUS_READY_TO_SHIP) {
            return [
                'ok' => false,
                'message' => 'Cambia primero el estado del pedido a «Listo para Embarcar» una vez empacada la refacción para generar la guía.',
            ];
        }

        $activeShipment = $order->metadata['paquetexpress_shipment'] ?? null;
        if (is_array($activeShipment) && ($activeShipment['status'] ?? '') === 'active' && ! empty($activeShipment['tracking_number'])) {
            return [
                'ok' => false,
                'message' => "Este pedido ya cuenta con una guía activa ({$activeShipment['tracking_number']}). Cancélala primero si necesitas re-emitir.",
            ];
        }

        $result = $this->shippingLabelProvider->createShipment($order, $payload);
        if (empty($result['ok'])) {
            return $result;
        }

        $trackingNumber = (string) $result['tracking_number'];
        $shipmentRecord = [
            'status' => 'active',
            'tracking_number' => $trackingNumber,
            'folio_letter_porte' => (string) ($result['folio_letter_porte'] ?? ''),
            'env' => (string) ($result['env'] ?? 'qa'),
            'delivery_variant' => (string) ($result['delivery_variant'] ?? $order->deliveryVariant()),
            'insurance_applied' => (bool) ($result['insurance_applied'] ?? false),
            'declared_value' => (float) ($result['declared_value'] ?? 0.0),
            'packages_count' => (int) ($result['packages_count'] ?? 1),
            'additional_data' => $result['additional_data'] ?? [],
            'latency' => $result['latency'] ?? null,
            'created_at' => now('America/Mexico_City')->toIso8601String(),
            'created_at_formatted' => now('America/Mexico_City')->format('d/m/Y H:i'),
            'pickup_order' => null,
        ];

        $metadata = $order->metadata ?? [];
        $metadata['paquetexpress_shipment'] = $shipmentRecord;
        $metadata['tracking_carrier'] = 'Paquetexpress';
        $metadata['tracking_number'] = $trackingNumber;
        $order->metadata = $metadata;
        $order->save();

        if ($markAsShipped) {
            $this->updateOrderStatus(
                $order->fresh(),
                Order::STATUS_SHIPPED,
                null,
                'Paquetexpress',
                $trackingNumber,
                $notifyCustomer,
            );
        }

        return [
            'ok' => true,
            'shipment' => $shipmentRecord,
        ];
    }

    /**
     * Descarga el PDF tamaño hoja carta de la guía activa de Paquetexpress.
     *
     * @return array<string, mixed>
     */
    public function downloadPaquetexpressLabelPdf(Order $order): array
    {
        $shipment = $order->metadata['paquetexpress_shipment'] ?? null;
        if (! is_array($shipment) || ($shipment['status'] ?? '') !== 'active' || empty($shipment['tracking_number'])) {
            return [
                'ok' => false,
                'message' => 'Este pedido no tiene una guía activa de Paquetexpress para imprimir.',
            ];
        }

        return $this->shippingLabelProvider->downloadLabelPdf(
            (string) $shipment['tracking_number'],
            isset($shipment['env']) ? (string) $shipment['env'] : null,
        );
    }

    /**
     * Cancela una guía activa de Paquetexpress (antes de recolección) y la mueve al historial.
     *
     * @return array<string, mixed>
     */
    public function cancelPaquetexpressShipment(Order $order): array
    {
        $shipment = $order->metadata['paquetexpress_shipment'] ?? null;
        if (! is_array($shipment) || ($shipment['status'] ?? '') !== 'active' || empty($shipment['tracking_number'])) {
            return [
                'ok' => false,
                'message' => 'No hay una guía activa de Paquetexpress para cancelar.',
            ];
        }

        $trackingNumber = (string) $shipment['tracking_number'];
        $result = $this->shippingLabelProvider->cancelShipment(
            $trackingNumber,
            isset($shipment['env']) ? (string) $shipment['env'] : null,
        );

        if (empty($result['ok'])) {
            return $result;
        }

        $metadata = $order->metadata ?? [];
        $history = array_values((array) ($metadata['paquetexpress_shipment_history'] ?? []));
        $cancelledEntry = array_merge($shipment, [
            'status' => 'cancelled',
            'cancelled_at' => now('America/Mexico_City')->toIso8601String(),
            'cancelled_at_formatted' => now('America/Mexico_City')->format('d/m/Y H:i'),
        ]);
        array_unshift($history, $cancelledEntry);

        $metadata['paquetexpress_shipment_history'] = $history;
        $metadata['paquetexpress_shipment'] = null;

        if (($metadata['tracking_number'] ?? null) === $trackingNumber) {
            unset($metadata['tracking_number']);
        }

        $order->metadata = $metadata;
        $order->save();

        return [
            'ok' => true,
            'message' => (string) ($result['message'] ?? 'Guía cancelada correctamente.'),
        ];
    }

    /**
     * Programa una orden de recolección a domicilio (RAD) para la guía activa del pedido.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function schedulePaquetexpressPickup(Order $order, array $options): array
    {
        $shipment = $order->metadata['paquetexpress_shipment'] ?? null;
        if (! is_array($shipment) || ($shipment['status'] ?? '') !== 'active' || empty($shipment['tracking_number'])) {
            return [
                'ok' => false,
                'message' => 'Primero genera la guía de Paquetexpress antes de programar la recolección.',
            ];
        }

        $result = $this->shippingLabelProvider->schedulePickup(
            (string) $shipment['tracking_number'],
            max(1, (int) ($shipment['packages_count'] ?? 1)),
            array_merge($options, [
                'env' => $shipment['env'] ?? null,
            ]),
        );

        if (empty($result['ok'])) {
            return $result;
        }

        $pickupOrder = [
            'order_number' => (string) $result['pickup_order_number'],
            'pickup_date' => (string) ($result['pickup_date'] ?? ''),
            'hour_from' => (string) ($result['hour_from'] ?? ''),
            'hour_to' => (string) ($result['hour_to'] ?? ''),
            'scheduled_at' => now('America/Mexico_City')->format('d/m/Y H:i'),
        ];

        $metadata = $order->metadata ?? [];
        $metadata['paquetexpress_shipment']['pickup_order'] = $pickupOrder;
        $order->metadata = $metadata;
        $order->save();

        return [
            'ok' => true,
            'pickup_order' => $pickupOrder,
        ];
    }

    /**
     * Determina si el pedido tiene un número de guía rastreable con Paquetexpress.
     *
     * @return array{tracking_number: string, env: ?string}|null
     */
    public function resolveTrackablePaquetexpressNumber(Order $order): ?array
    {
        if (! $order->isShipping()) {
            return null;
        }

        $shipment = $order->metadata['paquetexpress_shipment'] ?? null;
        if (is_array($shipment) && ($shipment['status'] ?? '') === 'active' && ! empty($shipment['tracking_number'])) {
            return [
                'tracking_number' => trim((string) $shipment['tracking_number']),
                'env' => isset($shipment['env']) && $shipment['env'] !== '' ? (string) $shipment['env'] : null,
            ];
        }

        $trackingNumber = $order->trackingNumber();
        $carrier = $order->trackingCarrier();
        if ($trackingNumber !== null && ($carrier === null || stripos($carrier, 'paquetexpress') !== false)) {
            return [
                'tracking_number' => $trackingNumber,
                'env' => null,
            ];
        }

        return null;
    }

    /**
     * Consulta y persiste el historial de trazabilidad Paquetexpress (Tracking v3) en metadata.
     *
     * @return array<string, mixed>
     */
    public function refreshPaquetexpressTracking(
        Order $order,
        bool $forceRefresh = true,
        bool $allowAutoMarkDelivered = false,
    ): array {
        $trackable = $this->resolveTrackablePaquetexpressNumber($order);
        if ($trackable === null) {
            return [
                'ok' => false,
                'message' => 'Este pedido no cuenta con una guía activa de Paquetexpress para rastrear.',
            ];
        }

        $result = $this->shippingLabelProvider->fetchTrackingHistory(
            $trackable['tracking_number'],
            $trackable['env'],
            $forceRefresh,
        );

        if (empty($result['ok'])) {
            return $result;
        }

        $snapshot = [
            'tracking_number' => (string) $result['tracking_number'],
            'env' => (string) ($result['env'] ?? 'qa'),
            'checked_at' => (string) ($result['checked_at'] ?? now('America/Mexico_City')->toIso8601String()),
            'checked_at_formatted' => (string) ($result['checked_at_formatted'] ?? now('America/Mexico_City')->format('d/m/Y H:i')),
            'latency' => $result['latency'] ?? null,
            'auth_mode' => $result['auth_mode'] ?? null,
            'summary' => $result['summary'] ?? [],
            'events' => array_slice(array_values((array) ($result['events'] ?? [])), 0, 50),
        ];

        $metadata = $order->metadata ?? [];
        $metadata['paquetexpress_tracking'] = $snapshot;
        $order->metadata = $metadata;
        $order->save();

        $autoMarkedDelivered = false;
        if (
            $allowAutoMarkDelivered
            && $order->order_status === Order::STATUS_SHIPPED
            && ! empty($snapshot['summary']['is_delivered'])
            && app(CompanySettingService::class)->getPaquetexpressConfig()['auto_mark_delivered']
        ) {
            $this->updateOrderStatus(
                $order->fresh(),
                Order::STATUS_DELIVERED,
                'Entrega confirmada automáticamente por rastreo Paquetexpress.',
                null,
                null,
                true,
            );
            $autoMarkedDelivered = true;
        }

        return [
            'ok' => true,
            'tracking' => $snapshot,
            'from_cache' => (bool) ($result['from_cache'] ?? false),
            'auto_marked_delivered' => $autoMarkedDelivered,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildPaquetexpressDraftDestination(Order $order): array
    {
        $split = PaquetexpressShipmentService::splitStreetAndNumber($order->shipping_address);

        return [
            'street' => $split['street'],
            'ext_number' => $split['ext_number'],
            'neighborhood' => (string) ($order->shipping_neighborhood ?? ''),
            'city' => (string) ($order->shipping_city ?? ''),
            'state' => (string) ($order->shipping_state ?? ''),
            'postal_code' => (string) ($order->shipping_postal_code ?? ''),
            'notes' => (string) ($order->shipping_notes ?? ''),
            'contact_name' => (string) ($order->customer_name ?? ''),
            'phone' => (string) ($order->customer_phone ?? ''),
            'email' => (string) ($order->customer_email ?? ''),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildPaquetexpressDraftPackages(Order $order): array
    {
        $pqxConfig = app(CompanySettingService::class)->getPaquetexpressConfig();
        $defaultSat = $pqxConfig['default_sat_key'];
        $defaultPkg = $pqxConfig['default_packaging'];

        if (! $order->relationLoaded('items')) {
            return [];
        }

        $packages = [];
        foreach ($order->items as $item) {
            $product = $item->relationLoaded('product') ? $item->product : null;
            $weightKg = $product && (float) ($product->weight_kg ?? 0) > 0 ? (float) $product->weight_kg : 4.0;
            $lengthCm = $product && (float) ($product->length_cm ?? 0) > 0 ? (int) ceil((float) $product->length_cm) : 35;
            $widthCm = $product && (float) ($product->width_cm ?? 0) > 0 ? (int) ceil((float) $product->width_cm) : 30;
            $heightCm = $product && (float) ($product->height_cm ?? 0) > 0 ? (int) ceil((float) $product->height_cm) : 25;

            $packages[] = [
                'srvc_id' => $weightKg >= 61.0 ? 'TARIMA' : $defaultPkg,
                'product_id_sat' => $defaultSat,
                'weight_kg' => round($weightKg, 3),
                'length_cm' => $lengthCm,
                'width_cm' => $widthCm,
                'height_cm' => $heightCm,
                'quantity' => max(1, (int) $item->quantity),
                'content' => mb_substr((string) ($item->product_title ?: 'Refacciones automotrices'), 0, 100),
            ];
        }

        return $packages;
    }

    /**
     * Calcula métricas globales de órdenes para el panel.
     *
     * @return array{
     *     total_orders: int,
     *     paid_orders: int,
     *     preparing_orders: int,
     *     shipped_orders: int,
     *     total_revenue: float,
     *     formatted_total_revenue: string
     * }
     */
    public function getOrderStats(): array
    {
        try {
            $paidQuery = Order::query()->where('payment_status', Order::PAYMENT_PAID);

            $totalOrders = Order::query()->count();
            $paidOrders = (clone $paidQuery)->count();
            $totalRevenue = (float) (clone $paidQuery)->sum('total');
            $preparingOrders = Order::query()->where('order_status', Order::STATUS_PREPARING)->count();
            $shippedOrders = Order::query()->where('order_status', Order::STATUS_SHIPPED)->count();

            return [
                'total_orders' => $totalOrders,
                'paid_orders' => $paidOrders,
                'preparing_orders' => $preparingOrders,
                'shipped_orders' => $shippedOrders,
                'total_revenue' => $totalRevenue,
                'formatted_total_revenue' => $this->priceService->format($totalRevenue),
            ];
        } catch (Throwable $e) {
            Log::warning('No se pudo calcular order stats en DB: ' . $e->getMessage());

            return [
                'total_orders' => 0,
                'paid_orders' => 0,
                'preparing_orders' => 0,
                'shipped_orders' => 0,
                'total_revenue' => 0.0,
                'formatted_total_revenue' => $this->priceService->format(0.0),
            ];
        }
    }
}
