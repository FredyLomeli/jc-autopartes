<?php

namespace App\Http\Controllers\Webhooks;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class MercadoPagoWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentGateway $paymentGateway,
        private readonly OrderService $orderService,
    ) {}

    /**
     * Procesa notificaciones Webhook / IPN de Mercado Pago.
     * Endpoint: POST /api/webhooks/mercadopago
     */
    public function handle(Request $request): JsonResponse
    {
        $headers = $request->headers->all();
        $rawBody = (string) $request->getContent();

        // 1. Verificación criptográfica de firma (HMAC-SHA256)
        if (! $this->paymentGateway->verifyWebhookSignature($headers, $rawBody, $request->query())) {
            Log::warning('Webhook Mercado Pago rechazado: firma HMAC inválida', [
                'x_signature_present' => $request->headers->has('x-signature'),
                'x_request_id' => $request->header('x-request-id'),
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Firma criptográfica inválida o no autorizada.',
            ], 401);
        }

        // 2. Extraer ID del recurso notificado (incluye data_id por conversión de "." en PHP)
        $type = $request->input('type') ?? $request->input('topic') ?? $request->query('topic');
        $dataId = $request->input('data.id')
            ?? $request->input('id')
            ?? $request->query('data.id')
            ?? $request->query('data_id')
            ?? $request->query('id');

        if (empty($dataId) && ! empty($rawBody)) {
            $json = json_decode($rawBody, true) ?? [];
            $dataId = $json['data']['id'] ?? $json['id'] ?? null;
            $type = $type ?? $json['type'] ?? $json['topic'] ?? null;
        }

        Log::info('Webhook Mercado Pago recibido', [
            'type' => $type,
            'data_id' => $dataId,
        ]);

        if (empty($dataId)) {
            return response()->json([
                'status' => 'acknowledged',
                'message' => 'Notificación sin ID de recurso, omitida.',
            ], 200);
        }

        // 3. Procesar eventos de Orders API (`type: order` / `ORD...`) o Payments (`payment`)
        try {
            $isOrderEvent = strtolower((string) $type) === 'order' || str_starts_with((string) $dataId, 'ORD');

            if ($isOrderEvent && method_exists($this->paymentGateway, 'getOrderDetails')) {
                /** @var array<string, mixed> $orderDetails */
                $orderDetails = $this->paymentGateway->getOrderDetails((string) $dataId);
                $orderNumber = $orderDetails['external_reference'] ?? null;
                $mpOrderStatus = strtolower((string) ($orderDetails['status'] ?? ''));
                $firstPayment = (array) ($orderDetails['transactions']['payments'][0] ?? []);
                $txStatus = strtolower((string) ($firstPayment['status'] ?? ''));

                if ($orderNumber && ($mpOrderStatus === 'refunded' || strtolower((string) ($orderDetails['status_detail'] ?? '')) === 'partially_refunded')) {
                    $this->syncExternalRefundByNumber(
                        (string) $orderNumber,
                        $mpOrderStatus === 'refunded',
                        (string) ($orderDetails['id'] ?? $dataId)
                    );
                } elseif ($orderNumber && ($mpOrderStatus === 'processed' || in_array($txStatus, ['processed', 'approved'], true))) {
                    $this->creditOrderByNumber((string) $orderNumber, orderDetails: $orderDetails);
                }
            } else {
                $paymentDetails = $this->paymentGateway->getPaymentDetails((string) $dataId);

                $orderNumber = $paymentDetails['external_reference'] ?? null;
                $status = $paymentDetails['status'] ?? null;

                if ($orderNumber && $status === 'approved') {
                    $this->creditOrderByNumber((string) $orderNumber, paymentDetails: $paymentDetails);
                }
            }
        } catch (Throwable $e) {
            Log::error('Error al procesar evento de webhook Mercado Pago', [
                'error' => $e->getMessage(),
                'data_id' => $dataId,
            ]);

            // Respondemos 200 para evitar que Mercado Pago reintente en bucle si es un error interno no recuperable
            return response()->json([
                'status' => 'error_handled',
                'message' => 'Error interno al procesar la notificación.',
            ], 200);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Notificación procesada correctamente.',
        ], 200);
    }

    /**
     * @param  array<string, mixed>|null  $orderDetails
     * @param  array<string, mixed>|null  $paymentDetails
     */
    private function creditOrderByNumber(string $orderNumber, ?array $orderDetails = null, ?array $paymentDetails = null): void
    {
        try {
            $order = Order::query()->where('order_number', $orderNumber)->first();

            if (! $order) {
                Log::warning("Orden {$orderNumber} no encontrada para acreditar pago MP");

                return;
            }

            if ($orderDetails !== null) {
                $verification = $this->orderService->verifyMercadoPagoOrderPayload($order, $orderDetails);
            } elseif ($paymentDetails !== null) {
                $verification = $this->orderService->verifyMercadoPagoPaymentPayload($order, $paymentDetails);
            } else {
                return;
            }

            if ($verification['verified'] !== true) {
                Log::warning("Orden {$orderNumber} rechazada en acreditación Webhook MP", [
                    'reason' => $verification['reason'],
                ]);

                return;
            }

            $this->orderService->markOrderAsPaid($order, $verification['payment_data']);

            Log::info("Orden {$orderNumber} acreditada exitosamente vía Webhook MP", [
                'payment_id' => $verification['payment_data']['payment_id'] ?? null,
            ]);
        } catch (Throwable $dbEx) {
            Log::warning('No se pudo consultar orden en base de datos durante webhook', [
                'error' => $dbEx->getMessage(),
            ]);
        }
    }

    private function syncExternalRefundByNumber(string $orderNumber, bool $isFullRefund, string $mpOrderId): void
    {
        try {
            $order = Order::query()->where('order_number', $orderNumber)->first();
            if (! $order || $order->isRefunded()) {
                return;
            }

            $targetStatus = $isFullRefund ? Order::PAYMENT_REFUNDED : Order::PAYMENT_PARTIALLY_REFUNDED;
            if ($order->payment_status !== $targetStatus) {
                $metadata = $order->metadata ?? [];
                $metadata['external_mp_refund_synced_at'] = now()->toIso8601String();
                $order->payment_status = $targetStatus;
                $order->metadata = $metadata;
                $order->save();

                Log::info("Estado de reembolso sincronizado desde Webhook MP para {$orderNumber}", [
                    'mp_order_id' => $mpOrderId,
                    'payment_status' => $targetStatus,
                ]);
            }
        } catch (Throwable $dbEx) {
            Log::warning('No se pudo sincronizar reembolso externo desde webhook', [
                'error' => $dbEx->getMessage(),
            ]);
        }
    }
}
