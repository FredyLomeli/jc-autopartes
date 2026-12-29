<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductRequest;
use App\Models\Product;
use App\Services\AdminProductService;
use App\Services\CompanySettingService;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreErrorFormatter;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibrePublishMetadataService;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use App\Services\PriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    private readonly MercadoLibreOAuthService $meliOAuthService;

    private readonly PriceService $priceService;

    public function __construct(
        private readonly AdminProductService $adminProductService,
        ?MercadoLibreOAuthService $meliOAuthService = null,
        ?PriceService $priceService = null,
    ) {
        $this->meliOAuthService = $meliOAuthService ?? app(MercadoLibreOAuthService::class);
        $this->priceService = $priceService ?? app(PriceService::class);
    }

    public function syncFromMercadoLibre(MercadoLibreCatalogSyncService $syncService): RedirectResponse
    {
        try {
            $result = $syncService->sync();
            $message = "Sincronización con Mercado Libre exitosa: {$result['created']} artículos importados y {$result['updated']} actualizados de un total de {$result['total']} publicaciones.";

            return redirect()
                ->route('admin.products.index')
                ->with('success', $message);
        } catch (\Throwable $e) {
            return redirect()
                ->route('admin.products.index')
                ->with('error', "Error al sincronizar con Mercado Libre: {$e->getMessage()}");
        }
    }

    public function index(Request $request): Response
    {
        $filters = [
            'q' => (string) $request->query('q', ''),
            'category' => (string) $request->query('category', ''),
            'status' => (string) $request->query('status', ''),
        ];

        return Inertia::render('Admin/Products/Index', [
            'products' => $this->adminProductService->getPaginatedProducts($filters, 12),
            'filters' => $filters,
            'options' => $this->adminProductService->getFilterAndFormOptions(),
            'mercadolibreConnected' => $this->meliOAuthService->isConnected(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Admin/Products/Form', [
            'mode' => 'create',
            'product' => null,
            'options' => $this->adminProductService->getFilterAndFormOptions(),
            'pricingConfig' => [
                'ml_commission_percentage' => $this->priceService->getMercadoLibreCommissionPercentage(),
                'ml_web_discount_percentage' => $this->priceService->getMercadoLibreWebDiscountPercentage(),
            ],
            'mercadolibreConnected' => $this->meliOAuthService->isConnected(),
            'mlPublishConfig' => app(CompanySettingService::class)->getMercadoLibrePublishConfig(),
        ]);
    }

    public function store(SaveProductRequest $request): RedirectResponse
    {
        $product = $this->adminProductService->createProduct(
            $request->validated(),
            $request->file('photos', [])
        );

        return redirect()
            ->route('admin.products.index')
            ->with('success', "Artículo «{$product->title}» (SKU: {$product->sku}) creado correctamente.");
    }

    public function edit(Product $product): Response
    {
        $cooldownKey = "ml-manual-push:{$product->id}";
        $cooldownRemaining = RateLimiter::tooManyAttempts($cooldownKey, 1)
            ? max(1, (int) RateLimiter::availableIn($cooldownKey))
            : 0;

        return Inertia::render('Admin/Products/Form', [
            'mode' => 'edit',
            'product' => $this->adminProductService->formatProductForForm($product),
            'options' => $this->adminProductService->getFilterAndFormOptions(),
            'pricingConfig' => [
                'ml_commission_percentage' => $this->priceService->getMercadoLibreCommissionPercentage(),
                'ml_web_discount_percentage' => $this->priceService->getMercadoLibreWebDiscountPercentage(),
            ],
            'mercadolibreConnected' => $this->meliOAuthService->isConnected(),
            'mlPublishConfig' => app(CompanySettingService::class)->getMercadoLibrePublishConfig(),
            'mlPushCooldownRemaining' => $cooldownRemaining,
        ]);
    }

    public function suggestMercadoLibreCategories(Request $request, MercadoLibrePublishMetadataService $metadataService): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $suggestions = $metadataService->suggestCategories($query, 8);

        return response()->json([
            'ok' => true,
            'categories' => $suggestions,
        ]);
    }

    public function mercadoLibreCategoryAttributes(string $categoryId, MercadoLibrePublishMetadataService $metadataService): JsonResponse
    {
        $normalizedCategoryId = strtoupper(trim($categoryId));
        if (! preg_match('/^ML[A-Z]\d+$/', $normalizedCategoryId)) {
            return response()->json([
                'ok' => false,
                'message' => 'El identificador de categoría de Mercado Libre no tiene un formato válido.',
                'attributes' => [],
            ], 422);
        }

        try {
            $attributes = $metadataService->getRequiredAttributes($normalizedCategoryId);

            return response()->json([
                'ok' => true,
                'category_id' => $normalizedCategoryId,
                'attributes' => $attributes,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'attributes' => [],
            ], 422);
        }
    }

    public function pushToMercadoLibre(Product $product, MercadoLibreProductPushService $pushService): RedirectResponse
    {
        if (! $this->meliOAuthService->isConnected()) {
            $msg = 'Conecta primero tu cuenta de Mercado Libre en Ajustes para enviar o publicar artículos.';
            if (empty($product->mercadolibre_id)) {
                $product->update([
                    'mercadolibre_sync_status' => 'error',
                    'mercadolibre_sync_error' => $msg,
                ]);
            }

            return back()->with('error', $msg);
        }

        $cooldownKey = "ml-manual-push:{$product->id}";
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = max(1, (int) RateLimiter::availableIn($cooldownKey));

            return back()->with(
                'error',
                "Ya se envió una actualización para «{$product->sku}» hace unos segundos. Espera {$seconds}s para evitar bloqueos de Mercado Libre."
            );
        }

        RateLimiter::hit($cooldownKey, 20);

        try {
            if (empty($product->mercadolibre_id)) {
                $result = $pushService->publishNewProduct($product, $product->status !== 'published');
            } else {
                $result = $pushService->pushProduct($product, MercadoLibreProductPushService::MODE_FULL);
            }

            $flashType = ($result['status'] ?? '') === 'error' ? 'error' : 'success';

            return back()->with($flashType, $result['message']);
        } catch (\Throwable $e) {
            return back()->with('error', 'No se pudo sincronizar con Mercado Libre: ' . MercadoLibreErrorFormatter::format($e->getMessage()));
        }
    }

    public function update(SaveProductRequest $request, Product $product): RedirectResponse
    {
        $updated = $this->adminProductService->updateProduct(
            $product,
            $request->validated(),
            $request->file('photos', [])
        );

        return redirect()
            ->route('admin.products.index')
            ->with('success', "Artículo «{$updated->title}» (SKU: {$updated->sku}) actualizado correctamente.");
    }

    public function unlinkMercadoLibre(Product $product): RedirectResponse
    {
        if (empty($product->mercadolibre_id)) {
            return back()->with('error', 'Este artículo no tiene una publicación de Mercado Libre vinculada.');
        }

        $oldMlId = $product->mercadolibre_id;
        $this->adminProductService->unlinkMercadoLibre($product);

        return back()->with(
            'success',
            "Artículo «{$product->sku}» desvinculado de {$oldMlId}. Ya es independiente en la tienda web."
        );
    }

    public function closeMercadoLibre(Product $product, MercadoLibreProductPushService $pushService): RedirectResponse
    {
        if (empty($product->mercadolibre_id)) {
            return back()->with('error', 'Este artículo no tiene una publicación de Mercado Libre vinculada.');
        }

        $result = $this->adminProductService->closeMercadoLibre($product, $pushService);
        $flashType = ($result['status'] ?? '') === 'error' ? 'error' : 'success';

        return back()->with($flashType, $result['message']);
    }

    public function destroy(Product $product): RedirectResponse
    {
        if (! empty($product->mercadolibre_id)) {
            return back()->with(
                'error',
                "No se puede eliminar «{$product->sku}» porque está vinculado a Mercado Libre ({$product->mercadolibre_id}). Cámbialo a Borrador para pausarlo en ambos canales, o desvincúlalo primero si ya fue finalizado en ML."
            );
        }

        $title = $product->title;
        $sku = $product->sku;

        $this->adminProductService->deleteProduct($product);

        return redirect()
            ->route('admin.products.index')
            ->with('success', "Artículo «{$title}» (SKU: {$sku}) eliminado del catálogo.");
    }
}
