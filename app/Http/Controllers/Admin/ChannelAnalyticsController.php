<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ChannelAnalyticsService;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreOrdersSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ChannelAnalyticsController extends Controller
{
    public function __construct(
        private readonly ChannelAnalyticsService $analyticsService,
        private readonly MercadoLibreOAuthService $meliOAuthService,
        private readonly MercadoLibreOrdersSyncService $meliOrdersSyncService,
    ) {}

    public function index(Request $request): Response
    {
        $period = (string) $request->query('period', '30d');
        $report = $this->analyticsService->getComparisonReport($period);

        return Inertia::render('Admin/Reports/Index', [
            'report' => $report,
            'periods' => [
                ['key' => '7d', 'label' => '7 días'],
                ['key' => '30d', 'label' => '30 días'],
                ['key' => '90d', 'label' => '90 días'],
                ['key' => 'month', 'label' => 'Este mes'],
                ['key' => 'all', 'label' => 'Todo'],
            ],
            'mercadolibreConnected' => $this->meliOAuthService->isConnected(),
            'webhookUrl' => url('/api/webhooks/mercadolibre'),
        ]);
    }

    public function syncMercadoLibreOrders(): RedirectResponse
    {
        if (! $this->meliOAuthService->isConnected()) {
            return back()->with('error', 'Conecta primero tu cuenta de Mercado Libre en Ajustes para consultar sus ventas.');
        }

        $cooldownKey = 'ml-orders-manual-sync';
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = max(1, (int) RateLimiter::availableIn($cooldownKey));

            return back()->with(
                'error',
                "Las ventas de Mercado Libre se actualizaron hace unos segundos. Espera {$seconds}s antes de consultar de nuevo."
            );
        }

        RateLimiter::hit($cooldownKey, 30);

        try {
            $result = $this->meliOrdersSyncService->syncRecentOrders(
                maxPages: 4,
                limit: 50,
                status: 'paid',
                dateFromIso: now()->subDays(90)->startOfDay()->toIso8601String(),
            );

            return back()->with(
                'success',
                "Órdenes de Mercado Libre actualizadas: {$result['synced_orders']} ventas procesadas."
            );
        } catch (Throwable $e) {
            Log::error('Error al sincronizar ventas de Mercado Libre desde Reportes', [
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'No se pudieron consultar las ventas de Mercado Libre. Verifica la conexión OAuth e intenta de nuevo.');
        }
    }
}
