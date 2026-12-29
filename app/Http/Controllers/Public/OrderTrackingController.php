<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\AdminOrderService;
use App\Services\CompanySettingService;
use App\Services\Shipping\PaquetexpressTrackingCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Throwable;

class OrderTrackingController extends Controller
{
    public const ORDER_MAX_ATTEMPTS = 5;

    public const ORDER_DECAY_SECONDS = 900;

    public function __construct(
        private readonly AdminOrderService $adminOrderService,
        private readonly CompanySettingService $settingService,
    ) {}

    public function index(Request $request): View
    {
        $trackingOrder = null;
        $orderNumberParam = strtoupper(trim((string) $request->query('order', '')));

        if ($orderNumberParam !== '' && $request->hasValidSignature()) {
            $order = Order::query()
                ->where('order_number', $orderNumberParam)
                ->first();

            if ($order !== null) {
                $trackingOrder = $this->buildPublicOrderTrackingPayload($order);
            }
        }

        return view('public.tracking.index', [
            'trackingOrder' => $trackingOrder,
            'prefillOrderNumber' => $orderNumberParam,
            'business' => $this->settingService->getBusinessProfile(),
        ]);
    }

    public function lookup(Request $request): View|RedirectResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:40'],
            'verification' => ['required', 'string', 'max:120'],
        ], [
            'order_number.required' => 'Ingresa tu número de folio (ej. JC-2026-00012).',
            'verification.required' => 'Ingresa el correo electrónico de compra o los últimos 4 dígitos de tu teléfono.',
        ]);

        $orderNumber = strtoupper(trim($validated['order_number']));
        $verification = trim($validated['verification']);
        $orderRateKey = 'tracking-order:' . strtolower($orderNumber);

        if (RateLimiter::tooManyAttempts($orderRateKey, self::ORDER_MAX_ATTEMPTS)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($orderRateKey) / 60));

            return redirect()
                ->route('public.tracking.index')
                ->withInput($request->only('order_number'))
                ->withErrors(['lookup' => "Demasiados intentos fallidos para este folio. Intenta nuevamente en {$minutes} minuto(s)."]);
        }

        $order = Order::query()
            ->where('order_number', $orderNumber)
            ->first();

        if ($order === null || ! $this->matchesVerification($order, $verification)) {
            RateLimiter::hit($orderRateKey, self::ORDER_DECAY_SECONDS);

            return redirect()
                ->route('public.tracking.index')
                ->withInput($request->only('order_number'))
                ->withErrors(['lookup' => 'No encontramos un pedido que coincida con ese folio y dato de verificación. Revisa tu folio e inténtalo de nuevo.']);
        }

        RateLimiter::clear($orderRateKey);

        return view('public.tracking.index', [
            'trackingOrder' => $this->buildPublicOrderTrackingPayload($order),
            'prefillOrderNumber' => $order->order_number,
            'business' => $this->settingService->getBusinessProfile(),
        ]);
    }

    private function matchesVerification(Order $order, string $verification): bool
    {
        $cleanInput = mb_strtolower(trim($verification));
        $orderEmail = mb_strtolower(trim((string) ($order->customer_email ?? '')));

        if ($cleanInput !== '' && $orderEmail !== '' && hash_equals($orderEmail, $cleanInput)) {
            return true;
        }

        $inputDigits = preg_replace('/\D+/', '', $verification) ?? '';
        $phoneDigits = preg_replace('/\D+/', '', (string) ($order->customer_phone ?? '')) ?? '';

        if (strlen($inputDigits) === 4 && strlen($phoneDigits) >= 4) {
            return hash_equals(substr($phoneDigits, -4), $inputDigits);
        }

        return false;
    }

    /**
     * Construye un payload seguro para cliente sin exponer calle, teléfono, correo ni códigos internos.
     *
     * @return array<string, mixed>
     */
    private function buildPublicOrderTrackingPayload(Order $order): array
    {
        $storedTracking = is_array($order->metadata['paquetexpress_tracking'] ?? null)
            ? $order->metadata['paquetexpress_tracking']
            : null;

        $pqxConfig = $this->settingService->getPaquetexpressConfig();
        if (
            $this->adminOrderService->resolveTrackablePaquetexpressNumber($order) !== null
            && $pqxConfig['has_tracking_credentials']
        ) {
            try {
                $refresh = $this->adminOrderService->refreshPaquetexpressTracking(
                    $order,
                    forceRefresh: false,
                    allowAutoMarkDelivered: false,
                );
                if (! empty($refresh['ok']) && is_array($refresh['tracking'] ?? null)) {
                    $storedTracking = $refresh['tracking'];
                }
            } catch (Throwable) {
                // Fallback silencioso al último snapshot guardado en metadata
            }
        }

        $publicEvents = [];
        $fullSummary = [];
        $checkedAtFormatted = null;

        if (is_array($storedTracking)) {
            $fullSummary = is_array($storedTracking['summary'] ?? null) ? $storedTracking['summary'] : [];
            $checkedAtFormatted = $storedTracking['checked_at_formatted'] ?? null;

            foreach ((array) ($storedTracking['events'] ?? []) as $event) {
                if (! is_array($event) || empty($event['public_visible'])) {
                    continue;
                }

                $publicEvents[] = [
                    'code' => (string) ($event['code'] ?? ''),
                    'label' => (string) ($event['label'] ?? ''),
                    'description' => (string) ($event['description'] ?? ''),
                    'category' => (string) ($event['category'] ?? 'normal'),
                    'step' => (int) ($event['step'] ?? 0),
                    'date' => (string) ($event['date'] ?? ''),
                    'time' => (string) ($event['time'] ?? ''),
                    'city' => (string) ($event['city'] ?? ''),
                    'branch' => (string) ($event['branch'] ?? ''),
                    'promise_date' => (string) ($event['promise_date'] ?? ''),
                    'epoch_ms' => (int) ($event['epoch_ms'] ?? 0),
                ];
            }
        }

        $publicSummary = PaquetexpressTrackingCatalog::summarizeHistory($publicEvents);

        $city = trim((string) ($order->shipping_city ?? ''));
        $state = trim((string) ($order->shipping_state ?? ''));
        $destinationSummary = implode(', ', array_filter([$city, $state]));

        $publicTracking = null;
        if (is_array($storedTracking)) {
            $publicTracking = [
                'events' => $publicEvents,
                'summary' => [
                    'latest_label' => $publicSummary['latest_label'],
                    'latest_category' => $publicSummary['latest_category'],
                    'progress_step' => $publicSummary['progress_step'],
                    'promise_date' => $publicSummary['promise_date'] ?: ($fullSummary['promise_date'] ?? null),
                    'is_delivered' => $publicSummary['is_delivered'],
                    'checked_at_formatted' => $checkedAtFormatted,
                ],
            ];
        }

        return [
            'order_number' => $order->order_number,
            'order_status' => $order->order_status,
            'order_status_label' => $order->orderStatusLabel(),
            'delivery_method' => $order->delivery_method,
            'delivery_method_label' => $order->deliveryMethodLabel(),
            'delivery_variant' => $order->deliveryVariant(),
            'destination_summary' => $destinationSummary !== '' ? $destinationSummary : null,
            'tracking_carrier' => $order->trackingCarrier(),
            'tracking_number' => $order->trackingNumber(),
            'created_at_formatted' => $order->created_at?->format('d/m/Y H:i'),
            'tracking' => $publicTracking,
        ];
    }
}
