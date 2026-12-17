<?php

use App\Http\Controllers\Webhooks\MercadoLibreWebhookController;
use App\Http\Controllers\Webhooks\MercadoPagoWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Rutas API sin middleware web ni validación de token CSRF.
|
*/

Route::post('/webhooks/mercadopago', [MercadoPagoWebhookController::class, 'handle'])
    ->name('api.webhooks.mercadopago');

Route::post('/webhooks/mercadolibre', [MercadoLibreWebhookController::class, 'handle'])
    ->name('api.webhooks.mercadolibre');
