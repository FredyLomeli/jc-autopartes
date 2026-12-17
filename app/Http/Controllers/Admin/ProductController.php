<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductRequest;
use App\Models\Product;
use App\Services\AdminProductService;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use App\Services\PriceService;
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
            'mlPushCooldownRemaining' => $cooldownRemaining,
        ]);
    }

    public function pushToMercadoLibre(Product $product, MercadoLibreProductPushService $pushService): RedirectResponse
    {
        if (empty($product->mercadolibre_id)) {
            return back()->with('error', 'Este artículo aún no tiene un ID de Mercado Libre vinculado.');
        }

        if (! $this->meliOAuthService->isConnected()) {
            return back()->with('error', 'Conecta primero tu cuenta de Mercado Libre en Ajustes para enviar actualizaciones.');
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
            $result = $pushService->pushProduct($product, MercadoLibreProductPushService::MODE_FULL);
            $flashType = ($result['status'] ?? '') === 'error' ? 'error' : 'success';

            return back()->with($flashType, $result['message']);
        } catch (\Throwable $e) {
            return back()->with('error', "No se pudo sincronizar con Mercado Libre: {$e->getMessage()}");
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

    public function destroy(Product $product): RedirectResponse
    {
        $title = $product->title;
        $sku = $product->sku;

        $this->adminProductService->deleteProduct($product);

        return redirect()
            ->route('admin.products.index')
            ->with('success', "Artículo «{$title}» (SKU: {$sku}) eliminado del catálogo.");
    }
}
