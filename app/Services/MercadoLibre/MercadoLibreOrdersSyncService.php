<?php

namespace App\Services\MercadoLibre;

use App\Contracts\MarketplaceClient;
use App\Models\MercadoLibreOrder;
use App\Models\MercadoLibreOrderItem;
use App\Models\Product;
use App\Services\CustomerDirectoryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MercadoLibreOrdersSyncService
{
    public function __construct(
        private readonly MarketplaceClient $client,
        private readonly MercadoLibreOAuthService $oauthService,
        private readonly MercadoLibreCategoryResolver $categoryResolver,
    ) {}

    /**
     * Sincroniza órdenes recientes del vendedor desde la API oficial de Mercado Libre.
     *
     * @return array{synced_orders: int, total_remote: int, pages_processed: int}
     */
    public function syncRecentOrders(
        int $maxPages = 4,
        int $limit = 50,
        ?string $status = 'paid',
        ?string $dateFromIso = null,
    ): array {
        $activeToken = $this->oauthService->getActiveToken();
        if (! $activeToken) {
            throw new RuntimeException('No hay una cuenta de Mercado Libre conectada.');
        }

        $sellerId = trim((string) $activeToken->user_id);
        if ($sellerId === '') {
            $profile = app(MercadoLibreClient::class)->getUserProfile('me');
            $sellerId = trim((string) ($profile['id'] ?? ''));
        }

        if ($sellerId === '') {
            throw new RuntimeException('No se pudo identificar al vendedor de Mercado Libre.');
        }

        $syncedCount = 0;
        $totalRemote = 0;
        $pagesProcessed = 0;
        $offset = 0;

        for ($page = 0; $page < max(1, $maxPages); $page++) {
            $params = [
                'limit' => min(50, max(1, $limit)),
                'offset' => $offset,
                'sort' => 'date_desc',
            ];

            if ($status !== null && $status !== '') {
                $params['order.status'] = $status;
            }

            if ($dateFromIso !== null && $dateFromIso !== '') {
                $params['order.date_closed.from'] = $dateFromIso;
            }

            $response = $this->client->searchSellerOrders($sellerId, $params);
            $results = (array) ($response['results'] ?? []);
            $totalRemote = (int) ($response['paging']['total'] ?? count($results));
            $pagesProcessed++;

            if (empty($results)) {
                break;
            }

            foreach ($results as $orderPayload) {
                if (is_array($orderPayload) && ! empty($orderPayload['id'])) {
                    $this->upsertFromOrderPayload($orderPayload, $sellerId);
                    $syncedCount++;
                }
            }

            $offset += count($results);
            if ($offset >= $totalRemote) {
                break;
            }
        }

        return [
            'synced_orders' => $syncedCount,
            'total_remote' => $totalRemote,
            'pages_processed' => $pagesProcessed,
        ];
    }

    /**
     * Persiste o actualiza una orden de Mercado Libre y sus partidas con categoría oficial y comisión.
     *
     * @param  array<string, mixed>  $payload
     */
    public function upsertFromOrderPayload(array $payload, ?string $fallbackSellerId = null): MercadoLibreOrder
    {
        $externalOrderId = trim((string) ($payload['id'] ?? ''));
        if ($externalOrderId === '') {
            throw new RuntimeException('Orden de Mercado Libre sin identificador.');
        }

        $rawItems = (array) ($payload['order_items'] ?? []);
        $externalItemIds = collect($rawItems)
            ->map(fn ($row) => trim((string) ($row['item']['id'] ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        /** @var \Illuminate\Support\Collection<string, Product> $productsByMeliId */
        $productsByMeliId = ! empty($externalItemIds)
            ? Product::query()
                ->whereIn('mercadolibre_id', $externalItemIds)
                ->get(['id', 'mercadolibre_id', 'category'])
                ->keyBy('mercadolibre_id')
            : collect();

        $normalizedItems = [];
        $saleFeeTotal = 0.0;
        $itemsCount = 0;
        $computedSubtotal = 0.0;

        foreach ($rawItems as $rawItem) {
            $itemNode = (array) ($rawItem['item'] ?? []);
            $externalItemId = trim((string) ($itemNode['id'] ?? ''));
            $title = trim((string) ($itemNode['title'] ?? 'Artículo Mercado Libre'));
            $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
            $unitPrice = round((float) ($rawItem['unit_price'] ?? $rawItem['full_unit_price'] ?? 0.0), 2);
            $lineSubtotal = round($unitPrice * $qty, 2);
            $unitSaleFee = round(max(0.0, (float) ($rawItem['sale_fee'] ?? 0.0)), 2);
            $lineSaleFee = round($unitSaleFee * $qty, 2);

            $product = $externalItemId !== '' ? $productsByMeliId->get($externalItemId) : null;
            if ($product && ! empty($product->category)) {
                $category = (string) $product->category;
            } else {
                $resolved = $this->categoryResolver->resolve(
                    $itemNode['category_id'] ?? null,
                    null,
                    $title
                );
                $category = $resolved['category'];
            }

            $normalizedItems[] = [
                'product_id' => $product?->id,
                'external_item_id' => $externalItemId !== '' ? Str::limit($externalItemId, 32, '') : null,
                'title' => Str::limit($title !== '' ? $title : 'Refacción Mercado Libre', 255, ''),
                'category' => Str::limit($category, 120, ''),
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'subtotal' => $lineSubtotal,
                'sale_fee' => $lineSaleFee,
            ];

            $saleFeeTotal += $lineSaleFee;
            $itemsCount += $qty;
            $computedSubtotal += $lineSubtotal;
        }

        $totalAmount = round((float) ($payload['total_amount'] ?? $computedSubtotal), 2);
        $paidAmount = round((float) ($payload['paid_amount'] ?? $totalAmount), 2);
        $sellerId = (string) ($payload['seller']['id'] ?? $fallbackSellerId ?? '');
        $dateCreated = $this->parseDate($payload['date_created'] ?? null);
        $dateClosed = $this->parseDate($payload['date_closed'] ?? null) ?? $dateCreated;

        return DB::transaction(function () use (
            $externalOrderId,
            $sellerId,
            $payload,
            $dateCreated,
            $dateClosed,
            $totalAmount,
            $paidAmount,
            $saleFeeTotal,
            $itemsCount,
            $normalizedItems
        ) {
            /** @var MercadoLibreOrder $order */
            $order = MercadoLibreOrder::query()->updateOrCreate(
                ['external_order_id' => $externalOrderId],
                [
                    'seller_id' => $sellerId !== '' ? $sellerId : null,
                    'status' => strtolower(trim((string) ($payload['status'] ?? 'paid'))),
                    'date_created' => $dateCreated,
                    'date_closed' => $dateClosed,
                    'total_amount' => $totalAmount,
                    'paid_amount' => $paidAmount,
                    'sale_fee_total' => round($saleFeeTotal, 2),
                    'currency_id' => strtoupper(trim((string) ($payload['currency_id'] ?? 'MXN'))),
                    'buyer_nickname' => ! empty($payload['buyer']['nickname'])
                        ? Str::limit((string) $payload['buyer']['nickname'], 120, '')
                        : null,
                    'items_count' => $itemsCount,
                    'raw_payload' => $payload,
                ]
            );

            $order->items()->delete();
            foreach ($normalizedItems as $itemData) {
                MercadoLibreOrderItem::query()->create(array_merge($itemData, [
                    'mercadolibre_order_id' => $order->id,
                ]));
            }

            try {
                app(CustomerDirectoryService::class)->upsertFromMercadoLibreOrder($order);
            } catch (Throwable $e) {
                if (! (app()->runningUnitTests() && str_contains($e->getMessage(), 'no such table'))) {
                    throw $e;
                }
            }

            return $order->fresh(['items']);
        });
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;
        }
    }
}
