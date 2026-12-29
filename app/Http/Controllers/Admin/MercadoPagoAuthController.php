<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Payments\MercadoPagoOAuthService;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MercadoPagoAuthController extends Controller
{
    public function __construct(
        private readonly MercadoPagoOAuthService $oauthService,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->oauthService->hasCredentials()) {
            return redirect()
                ->route('admin.settings.index')
                ->with('error', 'La aplicación Marketplace de Mercado Pago aún no está configurada en el servidor.');
        }

        $state = Str::random(40);
        $request->session()->put('mp_oauth_state', $state);

        return redirect()->away($this->oauthService->getAuthorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        if ($request->has('error')) {
            $errorDetail = $request->get('error_description') ?? $request->get('error');

            return redirect()
                ->route('admin.settings.index')
                ->with('error', "Mercado Pago rechazó la vinculación: {$errorDetail}");
        }

        $expectedState = $request->session()->pull('mp_oauth_state');
        $receivedState = $request->query('state');

        if (
            ! is_string($expectedState)
            || $expectedState === ''
            || ! is_string($receivedState)
            || $receivedState === ''
            || ! hash_equals($expectedState, $receivedState)
        ) {
            return redirect()
                ->route('admin.settings.index')
                ->with('error', 'Error de seguridad en la respuesta de Mercado Pago (State faltante o no coincide). Intenta nuevamente.');
        }

        $code = (string) $request->get('code');
        if ($code === '') {
            return redirect()
                ->route('admin.settings.index')
                ->with('error', 'No se recibió el código de autorización desde Mercado Pago.');
        }

        try {
            $token = $this->oauthService->handleCallback($code);

            return redirect()
                ->route('admin.settings.index')
                ->with('success', "¡Cuenta de Mercado Pago (ID: {$token->user_id}) vinculada exitosamente! Los cobros en línea usarán esta cuenta.");
        } catch (Exception $e) {
            Log::error('Error en callback OAuth de Mercado Pago', ['error' => $e->getMessage()]);

            return redirect()
                ->route('admin.settings.index')
                ->with('error', 'No se pudo completar la vinculación con Mercado Pago. Intenta nuevamente.');
        }
    }

    public function disconnect(): RedirectResponse
    {
        $this->oauthService->disconnect();

        return redirect()
            ->route('admin.settings.index')
            ->with('success', 'Se ha desvinculado la cuenta de Mercado Pago.');
    }
}
