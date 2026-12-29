<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\AdminOrderService;
use App\Services\CompanySettingService;
use App\Services\Shipping\PaquetexpressShipmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly AdminOrderService $adminOrderService,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->only(['q', 'payment_status', 'order_status', 'delivery_method']);
        $orders = $this->adminOrderService->getPaginatedOrders($filters);
        $stats = $this->adminOrderService->getOrderStats();
        $canViewFinancialTotals = (bool) $request->user()?->isAdmin();

        if (! $canViewFinancialTotals) {
            unset($stats['total_revenue'], $stats['formatted_total_revenue']);
        }

        return Inertia::render('Admin/Orders/Index', [
            'orders' => $orders,
            'filters' => [
                'q' => $filters['q'] ?? '',
                'payment_status' => $filters['payment_status'] ?? 'all',
                'order_status' => $filters['order_status'] ?? 'all',
                'delivery_method' => $filters['delivery_method'] ?? 'all',
            ],
            'stats' => $stats,
            'canViewFinancialTotals' => $canViewFinancialTotals,
        ]);
    }

    public function show(Request $request, Order $order): Response
    {
        $orderDetails = $this->adminOrderService->getOrderDetails($order);
        $pqxConfig = app(CompanySettingService::class)->getPaquetexpressConfig();
        $user = $request->user();

        return Inertia::render('Admin/Orders/Show', [
            'order' => $orderDetails,
            'business' => app(CompanySettingService::class)->getBusinessProfile(),
            'orderPermissions' => [
                'can_refund' => (bool) $user?->canRefundOrders(),
                'can_confirm_cash_payment' => (bool) $user?->canConfirmCashPayments(),
                'can_manage_paquetexpress' => (bool) $user?->canManagePaquetexpressGuides(),
            ],
            'paquetexpressMeta' => [
                'env' => $pqxConfig['env'],
                'has_rad_credentials' => $pqxConfig['has_rad_credentials'],
                'has_tracking_credentials' => $pqxConfig['has_tracking_credentials'],
                'auto_mark_delivered' => $pqxConfig['auto_mark_delivered'],
                'default_sat_key' => $pqxConfig['default_sat_key'],
                'default_packaging' => $pqxConfig['default_packaging'],
                'insurance_enabled' => $pqxConfig['insurance_enabled'],
                'packaging_options' => PaquetexpressShipmentService::PACKAGING_OPTIONS,
            ],
        ]);
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'order_status' => ['required', 'string', Rule::in($order->allowedOrderStatuses())],
            'notes' => ['nullable', 'string', 'max:500'],
            'tracking_carrier' => ['nullable', 'string', 'max:80'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'notify_customer' => ['nullable', 'boolean'],
        ]);

        $notifyCustomer = $request->boolean('notify_customer', true);

        $this->adminOrderService->updateOrderStatus(
            $order,
            $validated['order_status'],
            $validated['notes'] ?? null,
            $validated['tracking_carrier'] ?? null,
            $validated['tracking_number'] ?? null,
            $notifyCustomer,
        );

        return redirect()->back()->with('success', 'El estado del pedido fue actualizado correctamente.');
    }

    public function confirmCashPayment(Request $request, Order $order): RedirectResponse
    {
        abort_unless((bool) $request->user()?->canConfirmCashPayments(), 403);

        $this->adminOrderService->confirmCashPickupPayment($order);

        return redirect()->back()->with('success', 'Cobro en efectivo confirmado correctamente. El pedido quedó acreditado como pagado.');
    }

    public function refund(Request $request, Order $order): RedirectResponse
    {
        abort_unless((bool) $request->user()?->canRefundOrders(), 403);

        $validated = $request->validate([
            'refund_type' => ['required', 'string', 'in:full,partial'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'restock_items' => ['nullable', 'boolean'],
        ], [
            'reason.required' => 'El motivo de la devolución o reembolso es obligatorio.',
            'reason.min' => 'Describe el motivo de la devolución en al menos 5 caracteres.',
            'amount.min' => 'El monto a reembolsar debe ser mayor a cero.',
        ]);

        $amount = $validated['refund_type'] === 'full'
            ? $order->refundableRemaining()
            : (float) ($validated['amount'] ?? 0.0);

        try {
            $this->adminOrderService->refundOrder(
                $order,
                $amount,
                $validated['reason'],
                $request->boolean('restock_items', false),
                $request->user()?->id,
            );

            return redirect()->back()->with('success', 'Reembolso procesado correctamente y notificación enviada al comprador.');
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return redirect()->back()->withErrors(['refund' => $e->getMessage()]);
        }
    }

    public function generatePaquetexpressGuide(Request $request, Order $order): RedirectResponse
    {
        abort_unless((bool) $request->user()?->canManagePaquetexpressGuides(), 403);

        $validated = $request->validate([
            'destination.street' => ['required', 'string', 'max:80'],
            'destination.ext_number' => ['required', 'string', 'max:15'],
            'destination.neighborhood' => ['required', 'string', 'max:60'],
            'destination.city' => ['required', 'string', 'max:60'],
            'destination.state' => ['required', 'string', 'max:60'],
            'destination.postal_code' => ['required', 'regex:/^[0-9]{5}$/'],
            'destination.contact_name' => ['required', 'string', 'max:100'],
            'destination.phone' => ['required', 'string', 'min:10', 'max:20'],
            'destination.email' => ['nullable', 'email', 'max:100'],
            'destination.notes' => ['nullable', 'string', 'max:200'],
            'packages' => ['required', 'array', 'min:1', 'max:20'],
            'packages.*.srvc_id' => ['required', 'string', Rule::in(array_keys(PaquetexpressShipmentService::PACKAGING_OPTIONS))],
            'packages.*.product_id_sat' => ['required', 'regex:/^[0-9]{8}$/'],
            'packages.*.weight_kg' => ['required', 'numeric', 'min:0.1', 'max:9999'],
            'packages.*.length_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'packages.*.width_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'packages.*.height_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'packages.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'packages.*.content' => ['required', 'string', 'max:100'],
            'insurance_enabled' => ['nullable', 'boolean'],
            'declared_value' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'mark_as_shipped' => ['nullable', 'boolean'],
            'notify_customer' => ['nullable', 'boolean'],
        ], [
            'destination.street.required' => 'La calle destino es obligatoria.',
            'destination.ext_number.required' => 'El número exterior es obligatorio (usa S/N si no aplica).',
            'destination.postal_code.regex' => 'El Código Postal destino debe tener 5 dígitos.',
            'packages.*.product_id_sat.regex' => 'Cada clave SAT (productIdSAT) debe constar exactamente de 8 dígitos.',
        ]);

        $markAsShipped = $request->boolean('mark_as_shipped', false);
        $notifyCustomer = $markAsShipped && $request->boolean('notify_customer', false);

        $result = $this->adminOrderService->generatePaquetexpressShipment(
            $order,
            [
                'destination' => $validated['destination'],
                'packages' => $validated['packages'],
                'insurance_enabled' => $request->boolean('insurance_enabled', false),
                'declared_value' => (float) ($validated['declared_value'] ?? 0.0),
            ],
            $markAsShipped,
            $notifyCustomer,
        );

        if (empty($result['ok'])) {
            return redirect()->back()->withErrors(['paquetexpress' => $result['message'] ?? 'No fue posible generar la guía de Paquetexpress.']);
        }

        $tracking = $result['shipment']['tracking_number'] ?? '';
        $extraMsg = $markAsShipped
            ? ' y el pedido se marcó como Enviado'
            : ' (el pedido sigue en preparación hasta que entregues el paquete al chofer)';

        return redirect()->back()->with('success', "Guía Paquetexpress generada correctamente: {$tracking}{$extraMsg}.");
    }

    public function downloadPaquetexpressPdf(Request $request, Order $order): HttpResponse|RedirectResponse
    {
        abort_unless((bool) $request->user()?->canManagePaquetexpressGuides(), 403);

        $result = $this->adminOrderService->downloadPaquetexpressLabelPdf($order);

        if (empty($result['ok'])) {
            return redirect()->back()->withErrors(['paquetexpress' => $result['message'] ?? 'No se pudo descargar el PDF de la Carta Porte.']);
        }

        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '', (string) ($result['filename'] ?? 'CartaPorte.pdf')) ?: 'CartaPorte.pdf';

        return response($result['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $safeFilename . '"',
        ]);
    }

    public function cancelPaquetexpressGuide(Request $request, Order $order): RedirectResponse
    {
        abort_unless((bool) $request->user()?->canManagePaquetexpressGuides(), 403);

        $result = $this->adminOrderService->cancelPaquetexpressShipment($order);

        if (empty($result['ok'])) {
            return redirect()->back()->withErrors(['paquetexpress' => $result['message'] ?? 'No fue posible cancelar la guía de Paquetexpress.']);
        }

        return redirect()->back()->with('success', $result['message'] ?? 'Guía cancelada correctamente. Ya puedes emitir una nueva si lo necesitas.');
    }

    public function schedulePaquetexpressPickup(Request $request, Order $order): RedirectResponse
    {
        abort_unless((bool) $request->user()?->canManagePaquetexpressGuides(), 403);

        $validated = $request->validate([
            'pickup_date' => ['required', 'date_format:Y-m-d'],
            'hour_from' => ['required', 'date_format:H:i'],
            'hour_to' => ['required', 'date_format:H:i', 'after:hour_from'],
        ], [
            'pickup_date.required' => 'Selecciona la fecha de recolección.',
            'hour_to.after' => 'La hora final debe ser posterior a la hora inicial.',
        ]);

        $result = $this->adminOrderService->schedulePaquetexpressPickup($order, $validated);

        if (empty($result['ok'])) {
            return redirect()->back()->withErrors(['paquetexpress' => $result['message'] ?? 'No fue posible programar la recolección.']);
        }

        $folio = $result['pickup_order']['order_number'] ?? '';

        return redirect()->back()->with('success', "Orden de recolección programada correctamente: {$folio}.");
    }

    public function refreshPaquetexpressTracking(Order $order): RedirectResponse
    {
        $result = $this->adminOrderService->refreshPaquetexpressTracking(
            $order,
            forceRefresh: true,
            allowAutoMarkDelivered: false,
        );

        if (empty($result['ok'])) {
            return redirect()->back()->withErrors(['paquetexpress' => $result['message'] ?? 'No fue posible actualizar la trazabilidad del envío.']);
        }

        $count = (int) ($result['tracking']['summary']['events_count'] ?? 0);
        $latest = (string) ($result['tracking']['summary']['latest_label'] ?? '');
        $msg = $count > 0
            ? "Rastreo actualizado ({$count} evento(s)). Último estatus: {$latest}."
            : 'Rastreo consultado correctamente. Paquetexpress aún no registra movimientos para esta guía.';

        return redirect()->back()->with('success', $msg);
    }
}
