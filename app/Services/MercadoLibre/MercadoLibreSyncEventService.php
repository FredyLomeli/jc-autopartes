<?php

namespace App\Services\MercadoLibre;

use App\Models\MercadoLibreSyncEvent;
use App\Models\Product;
use Illuminate\Support\Str;
use Throwable;

/**
 * Registra y consulta eventos ligeros de sincronización bidireccional Web ↔ Mercado Libre.
 */
class MercadoLibreSyncEventService
{
    public const DIRECTION_WEB_TO_ML = 'web_to_ml';

    public const DIRECTION_ML_TO_WEB = 'ml_to_web';

    /**
     * Registra un evento de sincronización sin interrumpir el flujo principal si falla el guardado.
     *
     * @param  array<string, mixed>|null  $payloadExcerpt
     */
    public function record(
        ?int $productId,
        ?string $mercadolibreId,
        string $direction,
        string $trigger,
        string $event,
        string $summary,
        ?array $payloadExcerpt = null,
    ): void {
        try {
            MercadoLibreSyncEvent::query()->create([
                'product_id' => $productId,
                'mercadolibre_id' => $mercadolibreId !== null && trim($mercadolibreId) !== ''
                    ? Str::limit(strtoupper(trim($mercadolibreId)), 32, '')
                    : null,
                'direction' => Str::limit(trim($direction), 16, ''),
                'trigger' => Str::limit(trim($trigger), 24, ''),
                'event' => Str::limit(trim($event), 32, ''),
                'summary' => Str::limit(trim($summary), 500, '...'),
                'payload_excerpt' => $payloadExcerpt,
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Silencioso en pruebas unitarias sin migración o fallos no críticos de bitácora
        }
    }

    /**
     * Devuelve los últimos eventos formateados para mostrarlos en la ficha del artículo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecentForProduct(Product $product, int $limit = 10): array
    {
        try {
            $query = MercadoLibreSyncEvent::query()->where('product_id', $product->id);

            if (! empty($product->mercadolibre_id)) {
                $mlId = strtoupper(trim((string) $product->mercadolibre_id));
                $query->orWhere('mercadolibre_id', $mlId);
            }

            return $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(fn (MercadoLibreSyncEvent $ev): array => [
                    'id' => $ev->id,
                    'mercadolibre_id' => $ev->mercadolibre_id,
                    'direction' => $ev->direction,
                    'direction_label' => $ev->direction === self::DIRECTION_WEB_TO_ML ? 'Web → ML' : 'ML → Web',
                    'trigger' => $ev->trigger,
                    'trigger_label' => $this->triggerLabel($ev->trigger),
                    'event' => $ev->event,
                    'event_label' => $this->eventLabel($ev->event),
                    'summary' => $ev->summary,
                    'created_at' => $ev->created_at?->timezone('America/Mexico_City')->format('d/m/Y H:i:s') ?? '',
                ])
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Depura eventos antiguos para mantener la tabla ligera.
     */
    public function pruneOld(int $days = 90): int
    {
        return MercadoLibreSyncEvent::query()
            ->where('created_at', '<', now()->subDays(max(1, $days)))
            ->delete();
    }

    private function triggerLabel(string $trigger): string
    {
        return match ($trigger) {
            'webhook' => 'Webhook',
            'cron' => 'Conciliación 2 AM',
            'checkout' => 'Pedido / Venta',
            'audit' => 'Auditoría Medidas',
            'manual' => 'Panel Admin',
            default => $trigger,
        };
    }

    private function eventLabel(string $event): string
    {
        return match ($event) {
            'created' => 'Creado',
            'updated' => 'Actualizado',
            'paused' => 'Pausado',
            'closed' => 'Finalizado',
            'stock_sync' => 'Existencias',
            'dimensions_sync' => 'Medidas / Peso',
            'unlinked' => 'Desvinculado',
            'error' => 'Error',
            default => $event,
        };
    }
}
