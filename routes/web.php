<?php

use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\BrandLogoController;
use App\Http\Controllers\Admin\ChannelAnalyticsController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FaqController;
use App\Http\Controllers\Admin\MercadoLibreAuthController;
use App\Http\Controllers\Admin\MercadoLibreSyncController;
use App\Http\Controllers\Admin\MercadoPagoAuthController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductDimensionsAuditController;
use App\Http\Controllers\Admin\PromotionController;
use App\Http\Controllers\Admin\PushSubscriptionController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\TeamMemberController;
use App\Http\Controllers\Admin\WhatsAppCrmController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Public\CartController;
use App\Http\Controllers\Public\CatalogController;
use App\Http\Controllers\Public\CheckoutController;
use App\Http\Controllers\Public\HomeController;
use App\Http\Controllers\Public\OrderTrackingController;
use App\Http\Controllers\Public\PageController;
use App\Http\Controllers\Public\SitemapController;
use Illuminate\Support\Facades\Route;

// Rutas Públicas (Blade + Tailwind + Alpine.js — Renderizado en Servidor por SEO)
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/refacciones', [CatalogController::class, 'index'])->name('catalog.index');
Route::get('/refacciones/lote', [CatalogController::class, 'batch'])->name('catalog.batch');
Route::get('/refacciones/{slug}', [CatalogController::class, 'show'])->name('catalog.show');

// Carrito en sesión del servidor y Checkout visual
Route::get('/carrito', [CartController::class, 'index'])->name('cart.index');
Route::post('/carrito/agregar', [CartController::class, 'add'])->name('cart.add');
Route::delete('/carrito', [CartController::class, 'clear'])->name('cart.clear');
Route::post('/carrito/cupon', [CartController::class, 'applyCoupon'])->middleware('throttle:10,1,cart-coupon')->name('cart.coupon.apply');
Route::delete('/carrito/cupon', [CartController::class, 'removeCoupon'])->name('cart.coupon.remove');
Route::patch('/carrito/{product}', [CartController::class, 'update'])->whereNumber('product')->name('cart.update');
Route::delete('/carrito/{product}', [CartController::class, 'remove'])->whereNumber('product')->name('cart.remove');

Route::get('/checkout', [CheckoutController::class, 'index'])->name('checkout.index');
Route::post('/checkout/cotizar-envio', [CheckoutController::class, 'quoteShipping'])->middleware('throttle:15,1,checkout-quote')->name('checkout.quote-shipping');
Route::post('/checkout', [CheckoutController::class, 'store'])->middleware('throttle:5,1,checkout-store')->name('checkout.store');
Route::get('/checkout/exito', [CheckoutController::class, 'success'])->name('checkout.success');
Route::get('/checkout/fallo', [CheckoutController::class, 'failure'])->name('checkout.failure');
Route::get('/checkout/pendiente', [CheckoutController::class, 'pending'])->name('checkout.pending');

// Rastreo público de pedidos
Route::get('/rastreo', [OrderTrackingController::class, 'index'])->name('public.tracking.index');
Route::post('/rastreo', [OrderTrackingController::class, 'lookup'])->middleware('throttle:20,1')->name('public.tracking.lookup');

// Páginas informativas y legales
Route::get('/contacto', [PageController::class, 'contact'])->name('pages.contact');
Route::get('/preguntas-frecuentes', [PageController::class, 'faqs'])->name('pages.faqs');
Route::get('/garantia', [PageController::class, 'warranty'])->name('pages.warranty');
Route::get('/garantia/documento.pdf', [PageController::class, 'warrantyPdf'])->name('pages.warranty.pdf');
Route::get('/aviso-de-privacidad', [PageController::class, 'privacy'])->name('pages.privacy');
Route::get('/aviso-de-privacidad/documento.pdf', [PageController::class, 'privacyPdf'])->name('pages.privacy.pdf');
Route::get('/terminos-y-condiciones', [PageController::class, 'terms'])->name('pages.terms');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');

// Redirección de compatibilidad /dashboard -> /admin
Route::get('/dashboard', fn () => redirect()->route('admin.dashboard'))
    ->middleware(['auth', 'active'])
    ->name('dashboard');

// Administración (/admin — Vue 3 + Inertia + Vite, protegido por sesión autenticada)
Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', 'active'])
    ->group(function () {
        Route::get('/', [DashboardController::class, 'index'])
            ->middleware('module:dashboard')
            ->name('dashboard');

        // CRUD de Artículos (/admin/articulos)
        Route::middleware('module:products')->group(function () {
            Route::get('/articulos', [ProductController::class, 'index'])->name('products.index');
            Route::get('/articulos/auditoria-medidas', [ProductDimensionsAuditController::class, 'index'])->name('products.dimensions-audit');
            Route::get('/articulos/auditoria-medidas/exportar', [ProductDimensionsAuditController::class, 'export'])->name('products.dimensions-audit.export');
            Route::patch('/articulos/{product}/dimensiones', [ProductDimensionsAuditController::class, 'update'])->name('products.dimensions.update');
            Route::get('/articulos/crear', [ProductController::class, 'create'])->name('products.create');
            Route::get('/articulos/ml/categorias-sugeridas', [ProductController::class, 'suggestMercadoLibreCategories'])->name('products.ml-categories');
            Route::get('/articulos/ml/categorias/{categoryId}/atributos', [ProductController::class, 'mercadoLibreCategoryAttributes'])
                ->where('categoryId', 'ML[A-Za-z][0-9]+')
                ->name('products.ml-category-attributes');
            Route::post('/articulos', [ProductController::class, 'store'])->name('products.store');
            Route::post('/articulos/sincronizar-meli', [ProductController::class, 'syncFromMercadoLibre'])->name('products.sync-meli');
            Route::post('/articulos/{product}/sincronizar-ml', [ProductController::class, 'pushToMercadoLibre'])->name('products.push-meli');
            Route::post('/articulos/{product}/desvincular-ml', [ProductController::class, 'unlinkMercadoLibre'])->name('products.unlink-meli');
            Route::post('/articulos/{product}/finalizar-ml', [ProductController::class, 'closeMercadoLibre'])->name('products.close-meli');
            Route::get('/articulos/{product}/editar', [ProductController::class, 'edit'])->name('products.edit');
            Route::put('/articulos/{product}', [ProductController::class, 'update'])->name('products.update');
            Route::delete('/articulos/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        });

        // Ajustes del Sitio y Contenido Institucional
        Route::middleware('module:settings')->group(function () {
            // Banners de Inicio (/admin/banners)
            Route::get('/banners', [BannerController::class, 'index'])->name('banners.index');
            Route::post('/banners', [BannerController::class, 'store'])->name('banners.store');
            Route::put('/banners/{banner}', [BannerController::class, 'update'])->name('banners.update');
            Route::post('/banners/{banner}/reordenar', [BannerController::class, 'reorder'])->name('banners.reorder');
            Route::delete('/banners/{banner}', [BannerController::class, 'destroy'])->name('banners.destroy');

            // Logotipos de Marcas (/admin/marcas)
            Route::get('/marcas', [BrandLogoController::class, 'index'])->name('brand-logos.index');
            Route::post('/marcas', [BrandLogoController::class, 'store'])->name('brand-logos.store');
            Route::put('/marcas/{brandLogo}', [BrandLogoController::class, 'update'])->name('brand-logos.update');
            Route::post('/marcas/{brandLogo}/reordenar', [BrandLogoController::class, 'reorder'])->name('brand-logos.reorder');
            Route::delete('/marcas/{brandLogo}', [BrandLogoController::class, 'destroy'])->name('brand-logos.destroy');

            // Preguntas Frecuentes (/admin/faqs)
            Route::get('/faqs', [FaqController::class, 'index'])->name('faqs.index');
            Route::post('/faqs', [FaqController::class, 'store'])->name('faqs.store');
            Route::put('/faqs/{faq}', [FaqController::class, 'update'])->name('faqs.update');
            Route::post('/faqs/{faq}/reordenar', [FaqController::class, 'reorder'])->name('faqs.reorder');
            Route::delete('/faqs/{faq}', [FaqController::class, 'destroy'])->name('faqs.destroy');

            // Campañas de Promoción y Cupones (/admin/promociones)
            Route::get('/promociones', [PromotionController::class, 'index'])->name('promotions.index');
            Route::post('/promociones', [PromotionController::class, 'storePromotion'])->name('promotions.store');
            Route::put('/promociones/{promotion}', [PromotionController::class, 'updatePromotion'])->name('promotions.update');
            Route::delete('/promociones/{promotion}', [PromotionController::class, 'destroyPromotion'])->name('promotions.destroy');
            Route::post('/cupones', [PromotionController::class, 'storeCoupon'])->name('coupons.store');
            Route::delete('/cupones/{coupon}', [PromotionController::class, 'destroyCoupon'])->name('coupons.destroy');

            // Ajustes de Empresa (/admin/ajustes)
            Route::get('/ajustes', [SettingController::class, 'index'])->name('settings.index');
            Route::put('/ajustes', [SettingController::class, 'update'])->name('settings.update');
            Route::post('/ajustes/recalcular-precios-web', [SettingController::class, 'recalculateWebPrices'])->name('settings.recalculate-web-prices');
            Route::post('/ajustes/paquetexpress/probar-cotizacion', [SettingController::class, 'testPaquetexpressQuote'])->name('settings.paquetexpress.test-quote');
            Route::post('/ajustes/paquetexpress/probar-rad-login', [SettingController::class, 'testPaquetexpressRadLogin'])->name('settings.paquetexpress.test-rad-login');
            Route::post('/ajustes/whatsapp/probar-conexion', [SettingController::class, 'testWhatsAppConnection'])->name('settings.whatsapp.test-connection');
            Route::post('/ajustes/logo', [SettingController::class, 'uploadLogo'])->name('settings.logo.upload');
            Route::delete('/ajustes/logo', [SettingController::class, 'destroyLogo'])->name('settings.logo.destroy');
            Route::post('/ajustes/garantia-pdf', [SettingController::class, 'uploadWarrantyPdf'])->name('settings.warranty-pdf.upload');
            Route::delete('/ajustes/garantia-pdf', [SettingController::class, 'destroyWarrantyPdf'])->name('settings.warranty-pdf.destroy');
            Route::post('/ajustes/privacidad-pdf', [SettingController::class, 'uploadPrivacyPdf'])->name('settings.privacy-pdf.upload');
            Route::delete('/ajustes/privacidad-pdf', [SettingController::class, 'destroyPrivacyPdf'])->name('settings.privacy-pdf.destroy');
            Route::get('/configuracion', [SettingController::class, 'index'])->name('settings.legacy');
        });

        // Pedidos (/admin/pedidos)
        Route::middleware('module:orders')->group(function () {
            Route::get('/pedidos', [OrderController::class, 'index'])->name('orders.index');
            Route::get('/pedidos/{order}', [OrderController::class, 'show'])->name('orders.show');
            Route::patch('/pedidos/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.update-status');
            Route::post('/pedidos/{order}/confirmar-efectivo', [OrderController::class, 'confirmCashPayment'])
                ->middleware('role:admin,sales')
                ->name('orders.confirm-cash-payment');
            Route::post('/pedidos/{order}/reembolsar', [OrderController::class, 'refund'])
                ->middleware('role:admin')
                ->name('orders.refund');
            Route::post('/pedidos/{order}/paquetexpress/guia', [OrderController::class, 'generatePaquetexpressGuide'])
                ->middleware('role:admin,warehouse')
                ->name('orders.paquetexpress.create');
            Route::get('/pedidos/{order}/paquetexpress/pdf', [OrderController::class, 'downloadPaquetexpressPdf'])
                ->middleware('role:admin,warehouse')
                ->name('orders.paquetexpress.pdf');
            Route::post('/pedidos/{order}/paquetexpress/cancelar', [OrderController::class, 'cancelPaquetexpressGuide'])
                ->middleware('role:admin,warehouse')
                ->name('orders.paquetexpress.cancel');
            Route::post('/pedidos/{order}/paquetexpress/recoleccion', [OrderController::class, 'schedulePaquetexpressPickup'])
                ->middleware('role:admin,warehouse')
                ->name('orders.paquetexpress.pickup');
            Route::post('/pedidos/{order}/paquetexpress/rastreo', [OrderController::class, 'refreshPaquetexpressTracking'])->name('orders.paquetexpress.tracking');
        });

        // Reportes (/admin/reportes)
        Route::middleware('module:reports')->group(function () {
            Route::get('/reportes', [ChannelAnalyticsController::class, 'index'])->name('reports.index');
            Route::post('/reportes/sincronizar-ml', [ChannelAnalyticsController::class, 'syncMercadoLibreOrders'])->name('reports.sync-ml');
        });

        // Clientes (/admin/clientes)
        Route::middleware('module:customers')->group(function () {
            Route::get('/clientes', [CustomerController::class, 'index'])->name('customers.index');
            Route::post('/clientes', [CustomerController::class, 'store'])->name('customers.store');
            Route::get('/clientes/{customer}', [CustomerController::class, 'show'])->name('customers.show');
            Route::put('/clientes/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        });

        // Bandeja CRM WhatsApp (/admin/crm)
        Route::prefix('crm')->name('crm.')->middleware('module:crm')->group(function () {
            Route::get('/', [WhatsAppCrmController::class, 'index'])->name('index');
            Route::get('/estado-notificaciones', [WhatsAppCrmController::class, 'notificationState'])
                ->middleware('throttle:60,1,crm-poll')
                ->name('notification-state');
            Route::post('/push/suscribir', [PushSubscriptionController::class, 'store'])
                ->middleware('throttle:30,1,crm-push')
                ->name('push.subscribe');
            Route::delete('/push/suscribir', [PushSubscriptionController::class, 'destroy'])
                ->middleware('throttle:30,1,crm-push')
                ->name('push.unsubscribe');
            Route::post('/push/probar', [PushSubscriptionController::class, 'test'])
                ->middleware('throttle:10,1,crm-push-test')
                ->name('push.test');
            Route::post('/clientes/{customer}/abrir', [WhatsAppCrmController::class, 'openForCustomer'])->name('open-customer');
            Route::post('/simular-entrante', [WhatsAppCrmController::class, 'simulateInbound'])
                ->middleware('role:admin')
                ->name('simulate-inbound');
            Route::post('/conversaciones/{conversation}/mensajes', [WhatsAppCrmController::class, 'sendMessage'])->name('send-message');
            Route::patch('/conversaciones/{conversation}/asignacion', [WhatsAppCrmController::class, 'updateAssignment'])
                ->middleware('role:admin')
                ->name('update-assignment');
            Route::post('/conversaciones/{conversation}/leer', [WhatsAppCrmController::class, 'markRead'])->name('mark-read');
        });

        // Equipo y Roles (/admin/equipo)
        Route::middleware('module:team')->group(function () {
            Route::get('/equipo', [TeamMemberController::class, 'index'])->name('team.index');
            Route::post('/equipo', [TeamMemberController::class, 'store'])->name('team.store');
            Route::put('/equipo/{member}', [TeamMemberController::class, 'update'])->name('team.update');
        });

        // Integración con Mercado Libre (/admin/integraciones/mercadolibre)
        Route::prefix('integraciones/mercadolibre')->name('mercadolibre.')->middleware('module:integrations')->group(function () {
            Route::get('/conectar', [MercadoLibreAuthController::class, 'redirect'])->name('connect');
            Route::get('/callback', [MercadoLibreAuthController::class, 'callback'])->name('callback');
            Route::delete('/desconectar', [MercadoLibreAuthController::class, 'disconnect'])->name('disconnect');
            Route::post('/sincronizar-lote', [MercadoLibreSyncController::class, 'processChunk'])->name('sync-chunk');
            Route::get('/reporte', [MercadoLibreSyncController::class, 'report'])->name('sync-report');
            Route::post('/reiniciar-reporte', [MercadoLibreSyncController::class, 'reset'])->name('sync-reset');
        });

        // Integración con Mercado Pago OAuth (/admin/mercadopago)
        Route::prefix('mercadopago')->name('mercadopago.')->middleware('module:integrations')->group(function () {
            Route::get('/conectar', [MercadoPagoAuthController::class, 'redirect'])->name('connect');
            Route::get('/callback', [MercadoPagoAuthController::class, 'callback'])->name('callback');
            Route::delete('/desconectar', [MercadoPagoAuthController::class, 'disconnect'])->name('disconnect');
        });
    });

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
