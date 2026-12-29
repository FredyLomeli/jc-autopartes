<?php

namespace App\Services\MercadoLibre;

use App\Contracts\MarketplaceClient;
use App\Exceptions\MercadoLibreNotFoundException;
use App\Exceptions\MercadoLibreRateLimitException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MercadoLibreClient implements MarketplaceClient
{
    private const FETCH_LISTINGS_CONCURRENCY = 4;

    private readonly string $apiBaseUrl;

    public function __construct(
        private readonly MercadoLibreOAuthService $oauthService
    ) {
        $this->apiBaseUrl = rtrim((string) config('mercadolibre.api_base_url', 'https://api.mercadolibre.com'), '/');
    }

    /**
     * Obtiene el detalle completo de una publicación en Mercado Libre (/items/{id}).
     *
     * @return array<string, mixed>
     */
    public function fetchListing(string $externalId): array
    {
        $response = $this->authenticatedRequest()->get("{$this->apiBaseUrl}/items/{$externalId}");

        if ($response->failed()) {
            $this->handleApiError($response, "Error al consultar la publicación {$externalId} en Mercado Libre");
        }

        return (array) $response->json();
    }

    /**
     * Obtiene el detalle de múltiples publicaciones en paralelo controlado (GET /items/{id}).
     * Mercado Libre retiró el endpoint multi-get (/items?ids=...) con HTTP 410 Gone.
     *
     * @param  array<int, string>  $externalIds
     * @return array<int, array<string, mixed>>
     */
    public function fetchListings(array $externalIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => trim((string) $id), $externalIds),
            static fn (string $id): bool => $id !== ''
        )));

        if ($uniqueIds === []) {
            return [];
        }

        $accessToken = $this->oauthService->getValidAccessToken();
        if (empty($accessToken)) {
            throw new RuntimeException('No hay una sesión activa de Mercado Libre o el token no pudo ser renovado. Vincula la cuenta en Configuración.');
        }

        $allListings = [];
        $throttled = false;

        foreach (array_chunk($uniqueIds, self::FETCH_LISTINGS_CONCURRENCY) as $chunk) {
            if ($throttled) {
                foreach ($chunk as $singleId) {
                    try {
                        $allListings[] = $this->fetchListing($singleId);
                    } catch (MercadoLibreRateLimitException $e) {
                        throw $e;
                    } catch (\Throwable) {
                        // Se omiten ítems individuales con error para registrarlos en el reporte
                    }
                }
                continue;
            }

            $rateLimitedIds = [];
            $retryAfterSeconds = 5;

            $responses = Http::pool(function (Pool $pool) use ($chunk, $accessToken): array {
                $requests = [];
                foreach ($chunk as $singleId) {
                    $requests[] = $pool->as($singleId)
                        ->withToken($accessToken)
                        ->acceptJson()
                        ->timeout(20)
                        ->get("{$this->apiBaseUrl}/items/{$singleId}");
                }

                return $requests;
            });

            foreach ($chunk as $singleId) {
                $response = $responses[$singleId] ?? null;
                if (! $response instanceof Response) {
                    continue;
                }

                if ($response->successful()) {
                    $data = $response->json();
                    if (is_array($data)) {
                        $allListings[] = $data;
                    }
                    continue;
                }

                if ($response->status() === 429) {
                    $throttled = true;
                    $rateLimitedIds[] = $singleId;
                    $retryAfterSeconds = max(
                        $retryAfterSeconds,
                        min(30, max(2, (int) ($response->header('Retry-After') ?: 5)))
                    );
                }
            }

            if ($rateLimitedIds !== []) {
                if (! app()->runningUnitTests()) {
                    sleep($retryAfterSeconds);
                }

                foreach ($rateLimitedIds as $singleId) {
                    try {
                        $allListings[] = $this->fetchListing($singleId);
                    } catch (MercadoLibreRateLimitException $e) {
                        throw $e;
                    } catch (\Throwable) {
                        // Se omiten ítems individuales con error para registrarlos en el reporte
                    }
                }
            }
        }

        return $allListings;
    }

    /**
     * Busca los IDs de publicaciones del usuario vendedor (/users/{user_id}/items/search).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function searchListings(string $userId, array $params = []): array
    {
        $defaultParams = [
            'status' => 'active',
            'limit' => 50,
            'offset' => 0,
        ];

        $mergedParams = array_merge($defaultParams, $params);

        $response = $this->authenticatedRequest()
            ->get("{$this->apiBaseUrl}/users/{$userId}/items/search", $mergedParams);

        if ($response->failed()) {
            $this->handleApiError($response, "Error al listar publicaciones del vendedor {$userId}");
        }

        return (array) $response->json();
    }

    /**
     * Busca publicaciones usando el cursor scroll_id para cuentas masivas (12,000+ productos).
     *
     * @return array{results: array<int, string>, scroll_id: ?string, total: int}
     */
    public function searchListingsWithScroll(
        string $userId,
        ?string $scrollId = null,
        int $limit = 50,
        string $status = 'active'
    ): array {
        $params = [
            'status' => $status,
            'search_type' => 'scan',
            'limit' => min(100, max(1, $limit)),
        ];

        if (! empty($scrollId)) {
            $params['scroll_id'] = $scrollId;
        }

        $response = $this->authenticatedRequest()
            ->get("{$this->apiBaseUrl}/users/{$userId}/items/search", $params);

        if ($response->failed()) {
            $this->handleApiError($response, "Error al escanear publicaciones masivas del vendedor {$userId}");
        }

        $data = (array) $response->json();

        return [
            'results' => (array) ($data['results'] ?? []),
            'scroll_id' => $data['scroll_id'] ?? null,
            'total' => (int) ($data['paging']['total'] ?? count($data['results'] ?? [])),
        ];
    }

    /**
     * Actualiza la existencia disponible (y opcionalmente el estado active/paused) en Mercado Libre.
     */
    public function updateAvailableStock(string $externalId, int $availableQuantity, ?string $status = null): bool
    {
        $payload = [
            'available_quantity' => max(0, $availableQuantity),
        ];

        if ($status !== null && in_array($status, ['active', 'paused'], true)) {
            $payload['status'] = $status;
        }

        try {
            $this->updateListing($externalId, $payload);
        } catch (MercadoLibreNotFoundException|MercadoLibreRateLimitException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $msg = strtolower($e->getMessage());
            $isZeroStockPauseError = $availableQuantity <= 0
                && $status === 'paused'
                && (str_contains($msg, 'more than 0') || str_contains($msg, 'available_quantity'));

            if (! $isZeroStockPauseError) {
                throw $e;
            }

            $this->updateListing($externalId, ['status' => 'paused']);
        }

        return true;
    }

    /**
     * Actualiza los campos permitidos de una publicación en Mercado Libre (PUT /items/{id}).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateListing(string $externalId, array $payload): array
    {
        $response = $this->authenticatedRequest()
            ->put("{$this->apiBaseUrl}/items/{$externalId}", $payload);

        if ($response->failed()) {
            $this->handleApiError($response, "Error al actualizar publicación {$externalId} en Mercado Libre");
        }

        return (array) $response->json();
    }

    /**
     * Actualiza la descripción en texto plano de una publicación (PUT /items/{id}/description).
     */
    public function updateListingDescription(string $externalId, string $plainText): bool
    {
        $response = $this->authenticatedRequest()
            ->put("{$this->apiBaseUrl}/items/{$externalId}/description", [
                'plain_text' => trim($plainText),
            ]);

        if ($response->failed()) {
            $this->handleApiError($response, "Error al actualizar descripción de {$externalId} en Mercado Libre");
        }

        return $response->successful();
    }

    /**
     * Crea una nueva publicación en Mercado Libre (POST /items).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createListing(array $payload): array
    {
        $response = $this->authenticatedRequest(25)
            ->post("{$this->apiBaseUrl}/items", $payload);

        if ($response->failed()) {
            $this->handleApiError($response, 'Error al crear publicación en Mercado Libre');
        }

        return (array) $response->json();
    }

    /**
     * Crea la descripción en texto plano de una publicación nueva (POST /items/{id}/description).
     */
    public function createListingDescription(string $externalId, string $plainText): bool
    {
        $response = $this->authenticatedRequest()
            ->post("{$this->apiBaseUrl}/items/{$externalId}/description", [
                'plain_text' => trim($plainText),
            ]);

        if ($response->failed()) {
            $this->handleApiError($response, "Error al crear descripción de {$externalId} en Mercado Libre");
        }

        return $response->successful();
    }

    /**
     * Sube una imagen local al repositorio de imágenes de Mercado Libre (POST /pictures/items/upload).
     *
     * @return array{id: string, url: ?string}
     */
    public function uploadPicture(string $localFilePath): array
    {
        $safePath = MercadoLibreProductPushService::resolveSafeLocalImageFile($localFilePath);
        if ($safePath === null) {
            throw new RuntimeException('La ruta de fotografía local no está permitida o no es una imagen válida.');
        }

        $contents = file_get_contents($safePath);
        if ($contents === false) {
            throw new RuntimeException("No fue posible leer los bytes de la fotografía: {$safePath}");
        }

        $response = $this->authenticatedRequest(30)
            ->attach('file', $contents, basename($safePath))
            ->post("{$this->apiBaseUrl}/pictures/items/upload");

        if ($response->failed()) {
            $this->handleApiError($response, 'Error al subir fotografía a Mercado Libre');
        }

        $data = (array) $response->json();
        $id = trim((string) ($data['id'] ?? ''));

        if ($id === '') {
            throw new RuntimeException('Mercado Libre no devolvió el ID de la fotografía subida.');
        }

        $url = $data['variations'][0]['secure_url']
            ?? $data['variations'][0]['url']
            ?? $data['secure_url']
            ?? $data['url']
            ?? null;

        return [
            'id' => $id,
            'url' => $url ? (string) $url : null,
        ];
    }

    /**
     * Predice categorías hoja sugeridas en Mercado Libre a partir del título.
     *
     * @return array<int, array<string, mixed>>
     */
    public function predictCategories(string $title, int $limit = 6): array
    {
        $countryId = (string) config('mercadolibre.country_id', 'MLM');

        $response = $this->optionalAuthenticatedRequest()
            ->get("{$this->apiBaseUrl}/sites/{$countryId}/domain_discovery/search", [
                'q' => trim($title),
                'limit' => max(1, min(10, $limit)),
            ]);

        if ($response->failed()) {
            $this->handleApiError($response, 'Error al predecir categorías en Mercado Libre');
        }

        $data = $response->json();

        return is_array($data) ? array_values($data) : [];
    }

    /**
     * Consulta los atributos definidos para una categoría hoja en Mercado Libre.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchCategoryAttributes(string $categoryId): array
    {
        $cleanId = strtoupper(trim($categoryId));

        $response = $this->optionalAuthenticatedRequest()
            ->get("{$this->apiBaseUrl}/categories/{$cleanId}/attributes");

        if ($response->failed()) {
            $this->handleApiError($response, "Error al consultar atributos de la categoría {$cleanId}");
        }

        $data = $response->json();

        return is_array($data) ? array_values($data) : [];
    }

    /**
     * Consulta una orden específica de Mercado Libre (/orders/{id}).
     *
     * @return array<string, mixed>
     */
    public function fetchOrder(string $orderId): array
    {
        $response = $this->authenticatedRequest()
            ->get("{$this->apiBaseUrl}/orders/{$orderId}");

        if ($response->failed()) {
            $this->handleApiError($response, "Error al consultar la orden {$orderId} en Mercado Libre");
        }

        return (array) $response->json();
    }

    /**
     * Consulta las órdenes del vendedor autenticado (/orders/search).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function searchSellerOrders(string $sellerId, array $params = []): array
    {
        $query = array_merge([
            'seller' => $sellerId,
            'sort' => 'date_desc',
            'limit' => 50,
            'offset' => 0,
        ], $params);

        $response = $this->authenticatedRequest()
            ->get("{$this->apiBaseUrl}/orders/search", $query);

        if ($response->failed()) {
            $this->handleApiError($response, "Error al consultar órdenes de venta del vendedor {$sellerId}");
        }

        return (array) $response->json();
    }

    /**
     * Consulta el perfil del vendedor autenticado (/users/me o /users/{id}).
     *
     * @return array<string, mixed>
     */
    public function getUserProfile(string $userId = 'me'): array
    {
        $response = $this->authenticatedRequest()->get("{$this->apiBaseUrl}/users/{$userId}");

        if ($response->failed()) {
            $this->handleApiError($response, "Error al consultar perfil de usuario {$userId}");
        }

        return (array) $response->json();
    }

    /**
     * Cliente HTTP preparado con cabecera de autorización Bearer.
     */
    private function authenticatedRequest(int $timeout = 20)
    {
        $accessToken = $this->oauthService->getValidAccessToken();

        if (empty($accessToken)) {
            throw new RuntimeException('No hay una sesión activa de Mercado Libre o el token no pudo ser renovado. Vincula la cuenta en Configuración.');
        }

        return Http::withToken($accessToken)
            ->acceptJson()
            ->timeout($timeout);
    }

    /**
     * Cliente HTTP que adjunta token si hay sesión OAuth activa, o consulta endpoints públicos sin token.
     */
    private function optionalAuthenticatedRequest(int $timeout = 15)
    {
        $accessToken = $this->oauthService->getValidAccessToken();

        if (! empty($accessToken)) {
            return Http::withToken($accessToken)
                ->acceptJson()
                ->timeout($timeout);
        }

        return Http::acceptJson()
            ->timeout($timeout);
    }

    private function handleApiError(Response $response, string $contextMessage): void
    {
        $status = $response->status();
        $baseMessage = trim((string) ($response->json('message') ?? ''));
        $causes = $response->json('cause');
        $causeDetails = [];

        if (is_array($causes)) {
            $errorsOnly = array_values(array_filter(
                $causes,
                static fn ($c) => is_array($c) && (($c['type'] ?? 'error') === 'error')
            ));
            $sourceCauses = ! empty($errorsOnly) ? $errorsOnly : $causes;

            foreach ($sourceCauses as $cause) {
                if (is_array($cause) && ! empty($cause['message'])) {
                    $causeDetails[] = trim((string) $cause['message']);
                }
            }
        }

        if ($baseMessage === '') {
            $baseMessage = trim((string) ($response->json('error') ?? $response->body()));
        }

        $message = ! empty($causeDetails)
            ? $baseMessage . ' — ' . implode(' | ', array_unique($causeDetails))
            : $baseMessage;

        if ($status === 404) {
            throw new MercadoLibreNotFoundException("{$contextMessage} (HTTP 404): {$message}");
        }

        if ($status === 429) {
            $retryAfter = max(5, min(180, (int) ($response->header('Retry-After') ?: 30)));

            throw new MercadoLibreRateLimitException(
                "{$contextMessage} (HTTP 429 - Límite de velocidad alcanzado, reintento en {$retryAfter}s): {$message}",
                $retryAfter
            );
        }

        throw new RuntimeException("{$contextMessage} (HTTP {$status}): {$message}");
    }
}
