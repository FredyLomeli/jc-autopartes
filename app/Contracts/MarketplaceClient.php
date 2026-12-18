<?php

namespace App\Contracts;

/**
 * Contrato base para clientes de marketplace (Mercado Libre en Fases B y E).
 */
interface MarketplaceClient
{
    /**
     * Obtiene el detalle de una publicación remota por su identificador.
     *
     * @return array<string, mixed>
     */
    public function fetchListing(string $externalId): array;

    /**
     * Obtiene en bloque (multi-get) el detalle de múltiples publicaciones.
     *
     * @param  array<int, string>  $externalIds
     * @return array<int, array<string, mixed>>
     */
    public function fetchListings(array $externalIds): array;

    /**
     * Busca las publicaciones asociadas al vendedor en el marketplace.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function searchListings(string $userId, array $params = []): array;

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
    ): array;

    /**
     * Sincroniza la existencia disponible (y opcionalmente el estado active/paused) hacia el marketplace.
     */
    public function updateAvailableStock(string $externalId, int $availableQuantity, ?string $status = null): bool;

    /**
     * Actualiza atributos, precio, existencias o estado de una publicación en el marketplace.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateListing(string $externalId, array $payload): array;

    /**
     * Actualiza el texto plano de descripción de una publicación remota.
     */
    public function updateListingDescription(string $externalId, string $plainText): bool;

    /**
     * Crea una nueva publicación en el marketplace (POST /items).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createListing(array $payload): array;

    /**
     * Crea la descripción en texto plano de una publicación recién creada.
     */
    public function createListingDescription(string $externalId, string $plainText): bool;

    /**
     * Sube una imagen local al repositorio de imágenes del marketplace.
     *
     * @return array{id: string, url: ?string}
     */
    public function uploadPicture(string $localFilePath): array;

    /**
     * Predice categorías hoja sugeridas a partir del título del producto.
     *
     * @return array<int, array<string, mixed>>
     */
    public function predictCategories(string $title, int $limit = 6): array;

    /**
     * Consulta los atributos definidos por el marketplace para una categoría hoja.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchCategoryAttributes(string $categoryId): array;

    /**
     * Obtiene el detalle de una orden remota por su identificador.
     *
     * @return array<string, mixed>
     */
    public function fetchOrder(string $orderId): array;

    /**
     * Consulta las órdenes de venta del vendedor con paginación y filtros.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function searchSellerOrders(string $sellerId, array $params = []): array;

    /**
     * Consulta el perfil del vendedor autenticado (/users/me o /users/{id}).
     *
     * @return array<string, mixed>
     */
    public function getUserProfile(string $userId = 'me'): array;
}
