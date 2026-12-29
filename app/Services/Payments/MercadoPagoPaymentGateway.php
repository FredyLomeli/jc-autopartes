<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\Order;
use App\Services\CompanySettingService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MercadoPagoPaymentGateway implements PaymentGateway
{
    private ?string $explicitAccessToken;
    private string $webhookSecret;
    private string $baseUrl;
    private bool $sandbox;

    public function __construct(
        ?string $accessToken = null,
        ?string $webhookSecret = null,
        ?string $baseUrl = null,
        ?bool $sandbox = null
    ) {
        $this->explicitAccessToken = $accessToken;
        $this->webhookSecret = $webhookSecret ?? (string) config('mercadopago.webhook_secret', '');
        $this->baseUrl = rtrim($baseUrl ?? (string) config('mercadopago.base_url', 'https://api.mercadopago.com'), '/');
        $this->sandbox = $sandbox ?? (bool) config('mercadopago.sandbox', true);
    }

    /**
     * Resuelve el Access Token vigente priorizando OAuth conectado en DB y respaldando con `.env`.
     */
    private function resolveAccessToken(): string
    {
        if ($this->explicitAccessToken !== null) {
            return $this->explicitAccessToken;
        }

        try {
            $oauthToken = app(MercadoPagoOAuthService::class)->getValidAccessToken();
            if (! empty($oauthToken)) {
                return $oauthToken;
            }
        } catch (Throwable $e) {
            Log::warning('No se pudo leer token OAuth de Mercado Pago; usando respaldo de configuración.', [
                'error' => $e->getMessage(),
            ]);
        }

        return (string) config('mercadopago.access_token', '');
    }

    /**
     * @return array{enabled: bool, max_installments: int, selected_plan_months: int}
     */
    private function resolveMsiConfig(): array
    {
        try {
            return app(CompanySettingService::class)->getMercadoPagoMsiConfig();
        } catch (Throwable) {
            return [
                'enabled' => false,
                'max_installments' => 1,
                'selected_plan_months' => 6,
            ];
        }
    }

    /**
     * Crea una orden de Checkout Pro usando la moderna Orders API (`POST /v1/orders`).
     *
     * @param  array<string, mixed>  $orderPayload
     * @return array{
     *     id: string,
     *     init_point: string,
     *     sandbox_init_point: string,
     *     external_reference: string
     * }
     */
    public function createCheckoutPreference(array $orderPayload): array
    {
        $orderNumber = (string) ($orderPayload['order_number'] ?? 'JC-' . time());
        $customerEmail = (string) ($orderPayload['customer_email'] ?? 'cliente@jcautopartes.mx');

        $rawItems = (array) ($orderPayload['items'] ?? []);
        $items = [];
        $computedTotal = 0.0;

        foreach ($rawItems as $item) {
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $unitPrice = round((float) ($item['unit_price'] ?? 0.0), 2);
            $computedTotal += $unitPrice * $quantity;

            $items[] = [
                'title' => mb_substr((string) ($item['title'] ?? 'Refacción automotriz'), 0, 250),
                'description' => mb_substr((string) ($item['sku'] ?? 'JC Autopartes'), 0, 250),
                'quantity' => $quantity,
                'unit_price' => number_format($unitPrice, 2, '.', ''),
            ];
        }

        $shippingCost = round((float) ($orderPayload['shipping_cost'] ?? 0.0), 2);
        if ($shippingCost > 0) {
            $computedTotal += $shippingCost;
            $items[] = [
                'title' => 'Envío / Paquetería',
                'description' => 'Servicio de envío',
                'quantity' => 1,
                'unit_price' => number_format($shippingCost, 2, '.', ''),
            ];
        }

        $backUrls = (array) ($orderPayload['back_urls'] ?? []);
        $successUrl = $backUrls['success'] ?? url('/checkout/exito');
        $failureUrl = $backUrls['failure'] ?? url('/checkout/fallo');
        $pendingUrl = $backUrls['pending'] ?? url('/checkout/pendiente');

        $msiConfig = $this->resolveMsiConfig();

        $orderBody = [
            'type' => 'online',
            'processing_mode' => 'manual',
            'total_amount' => number_format(round($computedTotal, 2), 2, '.', ''),
            'external_reference' => $orderNumber,
            'description' => "Pedido {$orderNumber} - JC Autopartes",
            'items' => $items,
            'payer' => [
                'email' => $customerEmail,
            ],
            'config' => [
                'online' => [
                    'success_url' => $successUrl,
                    'failure_url' => $failureUrl,
                    'pending_url' => $pendingUrl,
                    'auto_return' => 'approved',
                ],
                'payment_method' => [
                    'max_installments' => $msiConfig['max_installments'],
                ],
            ],
        ];

        $accessToken = $this->resolveAccessToken();

        // Si no hay token configurado (entorno de pruebas o desarrollo local inicial), simular orden
        if (empty($accessToken)) {
            $mockId = 'sim_ord_' . md5($orderNumber);

            return [
                'id' => $mockId,
                'init_point' => "https://www.mercadopago.com.mx/checkout/v1/redirect?order_id={$mockId}",
                'sandbox_init_point' => "https://sandbox.mercadopago.com.mx/checkout/v1/redirect?order_id={$mockId}",
                'external_reference' => $orderNumber,
            ];
        }

        try {
            $response = Http::withToken($accessToken)
                ->withHeaders([
                    'X-Idempotency-Key' => (string) Str::uuid(),
                ])
                ->acceptJson()
                ->post("{$this->baseUrl}/v1/orders", $orderBody);

            if ($response->successful()) {
                $data = (array) $response->json();
                $checkoutUrl = (string) ($data['checkout_url'] ?? $data['init_point'] ?? '');

                return [
                    'id' => (string) ($data['id'] ?? ''),
                    'init_point' => $checkoutUrl,
                    'sandbox_init_point' => $checkoutUrl,
                    'external_reference' => $orderNumber,
                ];
            }

            Log::error('Error al crear orden en Mercado Pago Orders API', [
                'status' => $response->status(),
                'response' => $response->body(),
                'payload' => $orderBody,
            ]);

            throw new RuntimeException("Error en Mercado Pago Orders API ({$response->status()}): {$response->body()}");
        } catch (Throwable $e) {
            Log::error("Excepción al conectar con Mercado Pago Orders API: {$e->getMessage()}", [
                'order' => $orderNumber,
            ]);

            throw $e;
        }
    }

    /**
     * Verifica la autenticidad y firma criptográfica de un Webhook de Mercado Pago.
     *
     * Algoritmo oficial Mercado Pago:
     * 1. Extraer ts y v1 del encabezado x-signature (ej. ts=1700000000,v1=abc1234...).
     * 2. Extraer x-request-id del encabezado.
     * 3. Extraer data.id de los parámetros o del body JSON.
     * 4. Crear template: "id:[data.id];request-id:[x-request-id];ts:[ts];"
     * 5. Calcular HMAC-SHA256 con el secret de webhook y comparar con v1.
     *
     * @param  array<string, mixed>  $headers
     * @param  string  $rawBody
     * @param  array<string, mixed>  $queryParams
     */
    public function verifyWebhookSignature(array $headers, string $rawBody, array $queryParams = []): bool
    {
        // Fail-closed: rechazar cualquier webhook si falta el secreto configurado
        if (empty($this->webhookSecret)) {
            return false;
        }

        $normalizedHeaders = array_change_key_case($headers, CASE_LOWER);
        $rawSig = $normalizedHeaders['x-signature'] ?? '';
        $rawReqId = $normalizedHeaders['x-request-id'] ?? '';
        $xSignature = (string) (is_array($rawSig) ? ($rawSig[0] ?? '') : $rawSig);
        $xRequestId = (string) (is_array($rawReqId) ? ($rawReqId[0] ?? '') : $rawReqId);

        if ($xSignature === '' || $xRequestId === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $xSignature) as $segment) {
            $pair = explode('=', trim($segment), 2);
            if (count($pair) === 2) {
                $parts[trim($pair[0])] = trim($pair[1]);
            }
        }

        $ts = $parts['ts'] ?? null;
        $v1 = $parts['v1'] ?? null;

        if (! $ts || ! $v1 || ! ctype_digit((string) $ts)) {
            return false;
        }

        // Validar ventana temporal contra ataques de repetición (replay)
        $tsInt = (int) $ts;
        if ($tsInt > 9999999999) {
            $tsInt = intdiv($tsInt, 1000);
        }
        $tolerance = max(1, (int) config('mercadopago.webhook_ts_tolerance', 300));
        if (abs(now()->timestamp - $tsInt) > $tolerance) {
            return false;
        }

        // Obtener data.id desde query string (contemplando conversión de "." a "_" en PHP) o body JSON
        $dataId = '';
        $queryData = $queryParams['data.id']
            ?? $queryParams['data_id']
            ?? (is_array($queryParams['data'] ?? null) ? ($queryParams['data']['id'] ?? null) : null);

        if (is_scalar($queryData) && trim((string) $queryData) !== '') {
            $dataId = strtolower(trim((string) $queryData));
        } else {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded) && isset($decoded['data']['id']) && is_scalar($decoded['data']['id'])) {
                $dataId = strtolower(trim((string) $decoded['data']['id']));
            }
        }

        $manifest = "id:{$dataId};request-id:{$xRequestId};ts:{$ts};";
        $computed = hash_hmac('sha256', $manifest, $this->webhookSecret);

        return hash_equals($computed, $v1);
    }

    /**
     * Consulta el estado y transacciones de una orden en Mercado Pago Orders API (`GET /v1/orders/{id}`).
     *
     * @return array<string, mixed>
     */
    public function getOrderDetails(string $orderId): array
    {
        $accessToken = $this->resolveAccessToken();

        if (empty($accessToken)) {
            return [
                'id' => $orderId,
                'status' => 'processed',
                'status_detail' => 'accredited',
                'external_reference' => null,
                'transactions' => [
                    'payments' => [
                        [
                            'id' => 'sim_pay_' . $orderId,
                            'status' => 'processed',
                            'payment_method' => ['type' => 'credit_card', 'installments' => 1],
                        ],
                    ],
                ],
            ];
        }

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->get("{$this->baseUrl}/v1/orders/{$orderId}");

            if ($response->successful()) {
                return (array) $response->json();
            }

            Log::error("Error al consultar orden {$orderId} en Mercado Pago Orders API", [
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new RuntimeException("Error consultando orden en Mercado Pago ({$response->status()}): {$response->body()}");
        } catch (Throwable $e) {
            Log::error("Excepción consultando orden {$orderId}: {$e->getMessage()}");

            throw $e;
        }
    }

    /**
     * Consulta el estado y detalle de un pago en la API de Mercado Pago.
     *
     * @return array<string, mixed>
     */
    public function getPaymentDetails(string|int $paymentId): array
    {
        $id = (string) $paymentId;
        $accessToken = $this->resolveAccessToken();

        // Modo simulación cuando no hay token configurado
        if (empty($accessToken)) {
            return [
                'id' => $id,
                'status' => 'approved',
                'status_detail' => 'accredited',
                'payment_type_id' => 'credit_card',
                'transaction_amount' => 0.0,
                'external_reference' => null,
            ];
        }

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->get("{$this->baseUrl}/v1/payments/{$id}");

            if ($response->successful()) {
                return (array) $response->json();
            }

            Log::error("Error al consultar pago {$id} en Mercado Pago", [
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new RuntimeException("Error consultando pago en Mercado Pago ({$response->status()}): {$response->body()}");
        } catch (Throwable $e) {
            Log::error("Excepción consultando pago {$id}: {$e->getMessage()}");

            throw $e;
        }
    }

    /**
     * Emite un reembolso total o parcial en Mercado Pago (Orders API v1 o Payments API como respaldo).
     *
     * @return array{id: string, status: string, mode: string}
     */
    public function refundOrder(Order $order, float $amount, bool $isPartial, ?string $reason = null): array
    {
        $accessToken = $this->resolveAccessToken();

        if (empty($accessToken)) {
            return [
                'id' => 'sim_ref_' . Str::lower(Str::random(12)),
                'status' => 'refunded',
                'mode' => 'simulated',
            ];
        }

        $mpOrderId = trim((string) ($order->mercadopago_merchant_order_id ?: $order->mercadopago_preference_id ?: ''));

        if (str_starts_with($mpOrderId, 'ORD')) {
            $request = Http::withToken($accessToken)
                ->withHeaders([
                    'X-Idempotency-Key' => (string) Str::uuid(),
                ])
                ->acceptJson();

            if ($isPartial) {
                $txId = trim((string) $order->mercadopago_payment_id);
                if ($txId === '') {
                    $mpOrderDetails = $this->getOrderDetails($mpOrderId);
                    $txId = (string) ($mpOrderDetails['transactions']['payments'][0]['id'] ?? '');
                }

                if ($txId === '') {
                    throw new RuntimeException("No se encontró el ID de transacción de pago para emitir reembolso parcial de la orden {$mpOrderId}.");
                }

                $response = $request->post("{$this->baseUrl}/v1/orders/{$mpOrderId}/refund", [
                    'transactions' => [
                        [
                            'id' => $txId,
                            'amount' => number_format($amount, 2, '.', ''),
                        ],
                    ],
                ]);
            } else {
                $response = $request->withBody('{}', 'application/json')
                    ->post("{$this->baseUrl}/v1/orders/{$mpOrderId}/refund");
            }

            if ($response->successful()) {
                $data = (array) $response->json();
                $refundId = (string) ($data['transactions']['refunds'][0]['id'] ?? $data['id'] ?? ('ref_' . $mpOrderId));

                return [
                    'id' => $refundId,
                    'status' => (string) ($data['status'] ?? 'refunded'),
                    'mode' => 'orders_v1',
                ];
            }

            Log::error("Error al reembolsar orden {$mpOrderId} en Mercado Pago Orders API", [
                'order_number' => $order->order_number,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new RuntimeException("Mercado Pago rechazó el reembolso ({$response->status()}): {$response->body()}");
        }

        $paymentId = trim((string) $order->mercadopago_payment_id);
        if ($paymentId === '') {
            throw new RuntimeException('La orden no tiene un ID de orden ni de pago de Mercado Pago para reembolsar en línea.');
        }

        $payload = $isPartial ? ['amount' => round($amount, 2)] : new \stdClass();

        $response = Http::withToken($accessToken)
            ->withHeaders([
                'X-Idempotency-Key' => (string) Str::uuid(),
            ])
            ->acceptJson()
            ->post("{$this->baseUrl}/v1/payments/{$paymentId}/refunds", $payload);

        if ($response->successful()) {
            $data = (array) $response->json();

            return [
                'id' => (string) ($data['id'] ?? ('ref_' . $paymentId)),
                'status' => (string) ($data['status'] ?? 'approved'),
                'mode' => 'payments_legacy',
            ];
        }

        Log::error("Error al reembolsar pago {$paymentId} en Mercado Pago", [
            'order_number' => $order->order_number,
            'status' => $response->status(),
            'response' => $response->body(),
        ]);

        throw new RuntimeException("Mercado Pago rechazó el reembolso ({$response->status()}): {$response->body()}");
    }
}
