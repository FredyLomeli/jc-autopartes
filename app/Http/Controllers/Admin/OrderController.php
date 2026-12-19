<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\AdminOrderService;
use App\Services\CompanySettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function show(Order $order): Response
    {
        $orderDetails = $this->adminOrderService->getOrderDetails($order);

        return Inertia::render('Admin/Orders/Show', [
            'order' => $orderDetails,
            'business' => app(CompanySettingService::class)->getBusinessProfile(),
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

    public function confirmCashPayment(Order $order): RedirectResponse
    {
        $this->adminOrderService->confirmCashPickupPayment($order);

        return redirect()->back()->with('success', 'Cobro en efectivo confirmado correctamente. El pedido quedó acreditado como pagado.');
    }

    public function refund(Request $request, Order $order): RedirectResponse
    {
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
}
