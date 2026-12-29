<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\AdminOrderService;
use App\Services\CompanySettingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Actualiza periódicamente el historial de rastreo (Tracking v3) de los pedidos
 * de envío que se encuentran en tránsito con Paquetexpress.
 */
class SyncPaquetexpressTrackingJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public int $limit = 30,
    ) {}

    public function handle(CompanySettingService $settingService, AdminOrderService $adminOrderService): void
    {
        $config = $settingService->getPaquetexpressConfig();
        if (! $config['has_tracking_credentials']) {
            return;
        }

        $orders = Order::query()
            ->where('delivery_method', Order::DELIVERY_SHIPPING)
            ->where('order_status', Order::STATUS_SHIPPED)
            ->where('created_at', '>=', now()->subDays(45))
            ->orderBy('id')
            ->limit(max(1, $this->limit))
            ->get();

        foreach ($orders as $order) {
            if ($adminOrderService->resolveTrackablePaquetexpressNumber($order) === null) {
                continue;
            }

            try {
                $adminOrderService->refreshPaquetexpressTracking(
                    $order,
                    forceRefresh: false,
                    allowAutoMarkDelivered: true,
                );
            } catch (Throwable $e) {
                Log::warning('SyncPaquetexpressTrackingJob failed for order', [
                    'order_number' => $order->order_number,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
