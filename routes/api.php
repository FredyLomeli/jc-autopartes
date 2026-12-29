<?php

use App\Http\Controllers\Webhooks\MercadoLibreWebhookController;
use App\Http\Controllers\Webhooks\MercadoPagoWebhookController;
use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Rutas API sin middleware web ni validación de token CSRF.
|
*/

Route::middleware('throttle:120,1,webhooks')->group(function () {
    Route::post('/webhooks/mercadopago', [MercadoPagoWebhookController::class, 'handle'])
        ->name('api.webhooks.mercadopago');

    Route::post('/webhooks/mercadolibre', [MercadoLibreWebhookController::class, 'handle'])
        ->name('api.webhooks.mercadolibre');

    Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
        ->name('api.webhooks.whatsapp.verify');

    Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
        ->name('api.webhooks.whatsapp');
});
