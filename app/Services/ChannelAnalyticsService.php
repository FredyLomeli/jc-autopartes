<?php

namespace App\Services;

use App\Models\MercadoLibreOrder;
use App\Models\Order;
use Carbon\Carbon;
use Throwable;

/**
 * Analítica comparativa entre canales (Tienda Web vs. Mercado Libre)
 * desglosada en las 10 categorías oficiales del catálogo y márgenes post-comisión.
 */
class ChannelAnalyticsService
{
    public const VALID_PERIODS = ['7d', '30d', '90d', 'month', 'all'];

    /** @var float Tasa referencial Mercado Pago México Checkout Pro (3.49% + $4 MXN) + 16% IVA sobre comisión */
    private const MP_PERCENT_FEE = 0.0349;

    private const MP_FIXED_FEE_MXN = 4.00;

    private const MP_COMMISSION_IVA = 1.16;

    public function __construct(
        private readonly PriceService $priceService,
    ) {}

    /**
     * Construye el reporte comparativo completo por canal y 10 categorías.
     *
     * @return array<string, mixed>
     */
    public function getComparisonReport(string $period = '30d'): array
    {
        $normalizedPeriod = in_array($period, self::VALID_PERIODS, true) ? $period : '30d';
        [$startAt, $periodLabel] = $this->resolvePeriodRange($normalizedPeriod);

        $officialCategories = array_keys((array) config('catalog.categories', []));
        $categoryBuckets = [];
        foreach ($officialCategories as $catName) {
            $categoryBuckets[$catName] = [
                'category' => $catName,
                'web_revenue' => 0.0,
                'web_units' => 0,
                'ml_revenue' => 0.0,
                'ml_units' => 0,
                'ml_fees' => 0.0,
                'ml_net_revenue' => 0.0,
            ];
        }

        // 1. Ventas Tienda Web (órdenes pagadas o parcialmente reembolsadas, descontando reembolsos)
        $webOrdersCount = 0;
        $webGrossRevenue = 0.0;
        $webRefundedTotal = 0.0;
        $webNetCollected = 0.0;
        $webUnitsSold = 0;
        $webEstimatedFees = 0.0;
        $webCashOrdersCount = 0;

        try {
            $webOrders = Order::query()
                ->with(['items.product:id,category', 'refunds'])
                ->whereIn('payment_status', [Order::PAYMENT_PAID, Order::PAYMENT_PARTIALLY_REFUNDED])
                ->when($startAt !== null, function ($q) use ($startAt) {
                    $q->whereRaw('COALESCE(paid_at, created_at) >= ?', [$startAt->toDateTimeString()]);
                })
                ->get();

            foreach ($webOrders as $order) {
                $webOrdersCount++;
                $refunded = $order->refundedAmount();
                $collected = max(0.0, (float) $order->total - $refunded);
                $webGrossRevenue += (float) $order->total;
                $webRefundedTotal += $refunded;
                $webNetCollected += $collected;

                if ($order->isCashOnPickup()) {
                    $webCashOrdersCount++;
                } elseif ($collected > 0) {
                    $feeBeforeIva = ($collected * self::MP_PERCENT_FEE) + self::MP_FIXED_FEE_MXN;
                    $webEstimatedFees += round($feeBeforeIva * self::MP_COMMISSION_IVA, 2);
                }

                // Prorratear factor neto tras reembolso sobre partidas para reflejar ventas reales por categoría
                $orderRatio = (float) $order->total > 0 ? ($collected / (float) $order->total) : 1.0;

                foreach ($order->items as $item) {
                    $qty = (int) $item->quantity;
                    $webUnitsSold += $qty;
                    $catName = $this->normalizeOfficialCategory(
                        $item->product?->category,
                        $officialCategories
                    );

                    if (! isset($categoryBuckets[$catName])) {
                        $categoryBuckets[$catName] = [
                            'category' => $catName,
                            'web_revenue' => 0.0,
                            'web_units' => 0,
                            'ml_revenue' => 0.0,
                            'ml_units' => 0,
                            'ml_fees' => 0.0,
                            'ml_net_revenue' => 0.0,
                        ];
                    }

                    $categoryBuckets[$catName]['web_revenue'] += round((float) $item->subtotal * $orderRatio, 2);
                    $categoryBuckets[$catName]['web_units'] += $qty;
                }
            }
        } catch (Throwable) {
            // Resiliente en entornos sin tablas de órdenes
        }

        // 2. Ventas Mercado Libre (órdenes pagadas sincronizadas desde API /orders/search y webhooks)
        $mlOrdersCount = 0;
        $mlGrossRevenue = 0.0;
        $mlFeesTotal = 0.0;
        $mlUnitsSold = 0;
        $mlLastSyncedAt = null;

        try {
            $mlOrders = MercadoLibreOrder::query()
                ->with('items')
                ->where('status', 'paid')
                ->when($startAt !== null, function ($q) use ($startAt) {
                    $q->whereRaw('COALESCE(date_closed, date_created) >= ?', [$startAt->toDateTimeString()]);
                })
                ->get();

            foreach ($mlOrders as $mlOrder) {
                $mlOrdersCount++;
                $mlGrossRevenue += (float) $mlOrder->total_amount;
                $mlFeesTotal += (float) $mlOrder->sale_fee_total;

                foreach ($mlOrder->items as $mlItem) {
                    $qty = (int) $mlItem->quantity;
                    $mlUnitsSold += $qty;
                    $catName = $this->normalizeOfficialCategory($mlItem->category, $officialCategories);

                    if (! isset($categoryBuckets[$catName])) {
                        $categoryBuckets[$catName] = [
                            'category' => $catName,
                            'web_revenue' => 0.0,
                            'web_units' => 0,
                            'ml_revenue' => 0.0,
                            'ml_units' => 0,
                            'ml_fees' => 0.0,
                            'ml_net_revenue' => 0.0,
                        ];
                    }

                    $lineRevenue = (float) $mlItem->subtotal;
                    $lineFee = (float) $mlItem->sale_fee;
                    $categoryBuckets[$catName]['ml_revenue'] += $lineRevenue;
                    $categoryBuckets[$catName]['ml_units'] += $qty;
                    $categoryBuckets[$catName]['ml_fees'] += $lineFee;
                    $categoryBuckets[$catName]['ml_net_revenue'] += max(0.0, $lineRevenue - $lineFee);
                }
            }

            $latestUpdated = MercadoLibreOrder::query()->max('updated_at');
            $mlLastSyncedAt = $latestUpdated ? Carbon::parse((string) $latestUpdated)->toIso8601String() : null;
        } catch (Throwable) {
            // Resiliente si aún no existen tablas o registros de ML
        }

        $webNetAfterGateway = round(max(0.0, $webNetCollected - $webEstimatedFees), 2);
        $mlNetRevenue = round(max(0.0, $mlGrossRevenue - $mlFeesTotal), 2);

        $combinedRevenue = round($webNetCollected + $mlGrossRevenue, 2);
        $combinedUnits = $webUnitsSold + $mlUnitsSold;

        $categoryRows = [];
        foreach ($categoryBuckets as $bucket) {
            $catWebRev = round($bucket['web_revenue'], 2);
            $catMlRev = round($bucket['ml_revenue'], 2);
            $catMlFees = round($bucket['ml_fees'], 2);
            $catMlNet = round($bucket['ml_net_revenue'], 2);
            $catTotalRev = round($catWebRev + $catMlRev, 2);
            $catTotalUnits = $bucket['web_units'] + $bucket['ml_units'];

            $categoryRows[] = [
                'category' => $bucket['category'],
                'web_revenue' => $catWebRev,
                'formatted_web_revenue' => $this->priceService->format($catWebRev),
                'web_units' => $bucket['web_units'],
                'web_share_pct' => $webNetCollected > 0 ? round(($catWebRev / $webNetCollected) * 100, 1) : 0.0,
                'ml_revenue' => $catMlRev,
                'formatted_ml_revenue' => $this->priceService->format($catMlRev),
                'ml_units' => $bucket['ml_units'],
                'ml_fees' => $catMlFees,
                'formatted_ml_fees' => $this->priceService->format($catMlFees),
                'ml_net_revenue' => $catMlNet,
                'formatted_ml_net_revenue' => $this->priceService->format($catMlNet),
                'ml_share_pct' => $mlGrossRevenue > 0 ? round(($catMlRev / $mlGrossRevenue) * 100, 1) : 0.0,
                'total_revenue' => $catTotalRev,
                'formatted_total_revenue' => $this->priceService->format($catTotalRev),
                'total_units' => $catTotalUnits,
                'total_share_pct' => $combinedRevenue > 0 ? round(($catTotalRev / $combinedRevenue) * 100, 1) : 0.0,
            ];
        }

        // Ordenar categorías de mayor ingreso total a menor (manteniendo las 10 oficiales visibles)
        usort($categoryRows, static function (array $a, array $b): int {
            if ($b['total_revenue'] !== $a['total_revenue']) {
                return $b['total_revenue'] <=> $a['total_revenue'];
            }

            return $b['total_units'] <=> $a['total_units'];
        });

        return [
            'period' => $normalizedPeriod,
            'period_label' => $periodLabel,
            'web' => [
                'orders_count' => $webOrdersCount,
                'cash_orders_count' => $webCashOrdersCount,
                'units_sold' => $webUnitsSold,
                'gross_revenue' => round($webGrossRevenue, 2),
                'refunded_total' => round($webRefundedTotal, 2),
                'collected_revenue' => round($webNetCollected, 2),
                'formatted_collected_revenue' => $this->priceService->format($webNetCollected),
                'estimated_gateway_fees' => round($webEstimatedFees, 2),
                'formatted_estimated_gateway_fees' => $this->priceService->format($webEstimatedFees),
                'net_revenue' => $webNetAfterGateway,
                'formatted_net_revenue' => $this->priceService->format($webNetAfterGateway),
                'average_ticket' => $webOrdersCount > 0 ? round($webNetCollected / $webOrdersCount, 2) : 0.0,
                'formatted_average_ticket' => $this->priceService->format($webOrdersCount > 0 ? ($webNetCollected / $webOrdersCount) : 0.0),
                'share_pct' => $combinedRevenue > 0 ? round(($webNetCollected / $combinedRevenue) * 100, 1) : 0.0,
            ],
            'mercadolibre' => [
                'orders_count' => $mlOrdersCount,
                'units_sold' => $mlUnitsSold,
                'gross_revenue' => round($mlGrossRevenue, 2),
                'formatted_gross_revenue' => $this->priceService->format($mlGrossRevenue),
                'marketplace_fees' => round($mlFeesTotal, 2),
                'formatted_marketplace_fees' => $this->priceService->format($mlFeesTotal),
                'fee_pct' => $mlGrossRevenue > 0 ? round(($mlFeesTotal / $mlGrossRevenue) * 100, 1) : 0.0,
                'net_revenue' => $mlNetRevenue,
                'formatted_net_revenue' => $this->priceService->format($mlNetRevenue),
                'average_ticket' => $mlOrdersCount > 0 ? round($mlGrossRevenue / $mlOrdersCount, 2) : 0.0,
                'formatted_average_ticket' => $this->priceService->format($mlOrdersCount > 0 ? ($mlGrossRevenue / $mlOrdersCount) : 0.0),
                'share_pct' => $combinedRevenue > 0 ? round(($mlGrossRevenue / $combinedRevenue) * 100, 1) : 0.0,
                'last_synced_at' => $mlLastSyncedAt,
            ],
            'combined' => [
                'orders_count' => $webOrdersCount + $mlOrdersCount,
                'units_sold' => $combinedUnits,
                'gross_revenue' => $combinedRevenue,
                'formatted_gross_revenue' => $this->priceService->format($combinedRevenue),
                'net_revenue' => round($webNetAfterGateway + $mlNetRevenue, 2),
                'formatted_net_revenue' => $this->priceService->format($webNetAfterGateway + $mlNetRevenue),
                'estimated_fee_savings_web' => round(
                    max(0.0, ($mlGrossRevenue > 0 ? ($webNetCollected * ($mlFeesTotal / $mlGrossRevenue)) : ($webNetCollected * 0.165)) - $webEstimatedFees),
                    2
                ),
            ],
            'categories' => $categoryRows,
        ];
    }

    /**
     * @return array{0: ?Carbon, 1: string}
     */
    private function resolvePeriodRange(string $period): array
    {
        return match ($period) {
            '7d' => [now()->subDays(7)->startOfDay(), 'Últimos 7 días'],
            '30d' => [now()->subDays(30)->startOfDay(), 'Últimos 30 días'],
            '90d' => [now()->subDays(90)->startOfDay(), 'Últimos 90 días'],
            'month' => [now()->startOfMonth(), 'Mes en curso'],
            default => [null, 'Histórico acumulado'],
        };
    }

    /**
     * @param  array<int, string>  $officialCategories
     */
    private function normalizeOfficialCategory(?string $rawCategory, array $officialCategories): string
    {
        $clean = trim((string) $rawCategory);
        if ($clean !== '' && in_array($clean, $officialCategories, true)) {
            return $clean;
        }

        $aliases = (array) config('catalog.category_aliases', []);
        if ($clean !== '' && isset($aliases[$clean]) && in_array($aliases[$clean], $officialCategories, true)) {
            return (string) $aliases[$clean];
        }

        return $officialCategories[0] ?? 'Carrocería y Colisión';
    }
}
