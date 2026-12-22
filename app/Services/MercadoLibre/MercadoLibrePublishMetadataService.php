<?php

namespace App\Services\MercadoLibre;

use App\Contracts\MarketplaceClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resuelve categorías hoja sugeridas y atributos obligatorios de Mercado Libre
 * para publicar artículos nuevos desde el panel administrativo.
 */
class MercadoLibrePublishMetadataService
{
    /**
     * Atributos que se autocompletan desde los campos principales de Product.
     *
     * @var array<int, string>
     */
    private const AUTO_FILLED_ATTRIBUTE_IDS = [
        'BRAND',
        'MODEL',
        'SELLER_SKU',
        'OEM_NUMBER',
        'ITEM_CONDITION',
        'SELLER_PACKAGE_WEIGHT',
        'SELLER_PACKAGE_HEIGHT',
        'SELLER_PACKAGE_WIDTH',
        'SELLER_PACKAGE_LENGTH',
    ];

    public function __construct(
        private readonly MarketplaceClient $client,
        private readonly MercadoLibreCategoryResolver $categoryResolver,
    ) {}

    /**
     * Sugiere categorías hoja de Mercado Libre combinando el predictor oficial y el árbol local.
     *
     * @return array<int, array{category_id: string, category_name: string, path: string, source: string}>
     */
    public function suggestCategories(string $query, int $limit = 8): array
    {
        $cleanQuery = trim($query);
        if ($cleanQuery === '') {
            return $this->categoryResolver->searchLocalCategories('', $limit);
        }

        $cacheKey = 'ml_cat_suggest_' . md5(mb_strtolower($cleanQuery) . '|' . $limit);

        return Cache::remember($cacheKey, now()->addMinutes(15), function () use ($cleanQuery, $limit): array {
            $suggestions = [];
            $seen = [];

            try {
                $predicted = $this->client->predictCategories($cleanQuery, min(6, $limit));
                foreach ($predicted as $item) {
                    $catId = trim((string) ($item['category_id'] ?? ''));
                    if ($catId === '' || isset($seen[$catId])) {
                        continue;
                    }

                    $localPath = $this->categoryResolver->findCategoryPath($catId);
                    $catName = trim((string) ($item['category_name'] ?? $item['domain_name'] ?? $catId));

                    $suggestions[] = [
                        'category_id' => $catId,
                        'category_name' => $catName,
                        'path' => $localPath ?: $catName,
                        'source' => 'mercadolibre',
                    ];
                    $seen[$catId] = true;
                }
            } catch (Throwable $e) {
                Log::info('[MLMetadata] Predictor remoto omitido; usando árbol local.', [
                    'query' => $cleanQuery,
                    'error' => $e->getMessage(),
                ]);
            }

            if (count($suggestions) < $limit) {
                $localMatches = $this->categoryResolver->searchLocalCategories($cleanQuery, $limit);
                foreach ($localMatches as $local) {
                    $catId = $local['category_id'];
                    if (isset($seen[$catId])) {
                        continue;
                    }
                    $suggestions[] = $local;
                    $seen[$catId] = true;

                    if (count($suggestions) >= $limit) {
                        break;
                    }
                }
            }

            return array_slice($suggestions, 0, $limit);
        });
    }

    /**
     * Obtiene los atributos obligatorios para una categoría ML que requieren captura manual.
     *
     * @return array<int, array{id: string, name: string, value_type: string, required: bool, fixed: bool, auto_default: ?string, linked_field: ?string, default_unit: ?string, allowed_units: array<int, array{id: string, name: string}>, hint: ?string, values: array<int, array{id: string, name: string}>}>
     */
    public function getRequiredAttributes(string $categoryId): array
    {
        $cleanId = strtoupper(trim($categoryId));
        if ($cleanId === '') {
            return [];
        }

        $cacheKey = "ml_cat_attrs_v3_{$cleanId}";

        return Cache::remember($cacheKey, now()->addMinutes(60), function () use ($cleanId): array {
            $rawAttributes = $this->client->fetchCategoryAttributes($cleanId);
            $required = [];

            foreach ($rawAttributes as $attr) {
                if (! is_array($attr)) {
                    continue;
                }

                $id = strtoupper(trim((string) ($attr['id'] ?? '')));
                if ($id === '' || in_array($id, self::AUTO_FILLED_ATTRIBUTE_IDS, true)) {
                    continue;
                }

                $tags = (array) ($attr['tags'] ?? []);
                if (! empty($tags['read_only']) || ! empty($tags['hidden'])) {
                    continue;
                }

                $isRequired = ! empty($tags['required'])
                    || ! empty($tags['catalog_required'])
                    || ! empty($tags['conditional_required']);
                if (! $isRequired) {
                    continue;
                }

                $values = [];
                foreach ((array) ($attr['values'] ?? []) as $val) {
                    if (! is_array($val) || empty($val['name'])) {
                        continue;
                    }
                    $values[] = [
                        'id' => (string) ($val['id'] ?? ''),
                        'name' => (string) $val['name'],
                    ];
                }

                $allowedUnits = [];
                foreach ((array) ($attr['allowed_units'] ?? []) as $unit) {
                    if (! is_array($unit)) {
                        continue;
                    }
                    $unitId = trim((string) ($unit['id'] ?? $unit['name'] ?? ''));
                    $unitName = trim((string) ($unit['name'] ?? $unit['id'] ?? ''));
                    if ($unitId === '' && $unitName === '') {
                        continue;
                    }
                    $allowedUnits[] = [
                        'id' => $unitId !== '' ? $unitId : $unitName,
                        'name' => $unitName !== '' ? $unitName : $unitId,
                    ];
                }

                $defaultUnit = ! empty($attr['default_unit'])
                    ? trim((string) $attr['default_unit'])
                    : ($allowedUnits[0]['name'] ?? null);

                $isFixed = ! empty($tags['fixed']);
                $autoDefault = ($isFixed && count($values) === 1)
                    ? $values[0]['name']
                    : null;

                $required[] = [
                    'id' => $id,
                    'name' => (string) ($attr['name'] ?? $id),
                    'value_type' => (string) ($attr['value_type'] ?? 'string'),
                    'required' => true,
                    'fixed' => $isFixed,
                    'auto_default' => $autoDefault,
                    'linked_field' => $id === 'PART_NUMBER' ? 'part_number' : null,
                    'default_unit' => $defaultUnit,
                    'allowed_units' => $allowedUnits,
                    'hint' => ! empty($attr['hint']) ? (string) $attr['hint'] : null,
                    'values' => array_slice($values, 0, 100),
                ];
            }

            return $required;
        });
    }
}
