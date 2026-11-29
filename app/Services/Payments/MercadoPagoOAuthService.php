<?php

namespace App\Services\Payments;

use App\Models\MarketplaceToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MercadoPagoOAuthService
{
    private readonly string $clientId;

    private readonly string $clientSecret;

    private readonly string $redirectUri;

    private readonly string $authBaseUrl;

    private readonly string $apiBaseUrl;

    public function __construct()
    {
        $this->clientId = trim((string) config('mercadopago.client_id', ''));
        $this->clientSecret = trim((string) config('mercadopago.client_secret', ''));
        $this->redirectUri = trim((string) config('mercadopago.redirect_uri', ''));
        $this->authBaseUrl = rtrim((string) config('mercadopago.auth_base_url', 'https://auth.mercadopago.com.mx'), '/');
        $this->apiBaseUrl = rtrim((string) config('mercadopago.base_url', 'https://api.mercadopago.com'), '/');
    }

    public function hasCredentials(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '';
    }

    public function getRedirectUri(): string
    {
        if ($this->redirectUri !== '') {
            return $this->redirectUri;
        }

        try {
            return route('admin.mercadopago.callback');
        } catch (Throwable) {
            return url('/admin/mercadopago/callback');
        }
    }

    public function getAuthorizationUrl(?string $state = null): string
    {
        if (! $this->hasCredentials()) {
            throw new RuntimeException('Las credenciales de aplicación Mercado Pago (MERCADOPAGO_CLIENT_ID y MERCADOPAGO_CLIENT_SECRET) no están configuradas.');
        }

        $params = http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'platform_id' => 'mp',
            'redirect_uri' => $this->getRedirectUri(),
            'state' => $state ?? Str::random(40),
        ]);

        return "{$this->authBaseUrl}/authorization?{$params}";
    }

    public function handleCallback(string $code): MarketplaceToken
    {
        if (! $this->hasCredentials()) {
            throw new RuntimeException('Credenciales de Mercado Pago faltantes en la configuración.');
        }

        $response = Http::asForm()
            ->acceptJson()
            ->post("{$this->apiBaseUrl}/oauth/token", [
                'client_secret' => $this->clientSecret,
                'client_id' => $this->clientId,
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->getRedirectUri(),
            ]);

        if ($response->failed()) {
            $errorDetail = $response->json('message') ?? $response->json('error_description') ?? $response->body();
            throw new RuntimeException("Error al autenticar con Mercado Pago: {$errorDetail}");
        }

        $data = (array) $response->json();
        $expiresIn = max(300, (int) ($data['expires_in'] ?? 15552000));

        return MarketplaceToken::updateOrCreate(
            ['marketplace' => 'mercadopago'],
            [
                'user_id' => (string) ($data['user_id'] ?? ''),
                'access_token' => (string) ($data['access_token'] ?? ''),
                'refresh_token' => (string) ($data['refresh_token'] ?? ''),
                'token_type' => (string) ($data['token_type'] ?? 'Bearer'),
                'scope' => isset($data['scope']) ? (string) $data['scope'] : 'offline_access',
                'expires_at' => now()->addSeconds($expiresIn),
            ]
        );
    }

    public function refreshToken(MarketplaceToken $token): MarketplaceToken
    {
        if (! $this->hasCredentials()) {
            throw new RuntimeException('Credenciales de Mercado Pago faltantes para renovar el token.');
        }

        if (empty($token->refresh_token)) {
            throw new RuntimeException('El token de Mercado Pago no cuenta con refresh_token.');
        }

        $response = Http::asForm()
            ->acceptJson()
            ->post("{$this->apiBaseUrl}/oauth/token", [
                'client_secret' => $this->clientSecret,
                'client_id' => $this->clientId,
                'grant_type' => 'refresh_token',
                'refresh_token' => $token->refresh_token,
            ]);

        if ($response->failed()) {
            $errorDetail = $response->json('message') ?? $response->json('error_description') ?? $response->body();
            throw new RuntimeException("Error al renovar el token de Mercado Pago: {$errorDetail}");
        }

        $data = (array) $response->json();
        $expiresIn = max(300, (int) ($data['expires_in'] ?? 15552000));

        $token->update([
            'user_id' => (string) ($data['user_id'] ?? $token->user_id),
            'access_token' => (string) ($data['access_token'] ?? $token->access_token),
            'refresh_token' => (string) ($data['refresh_token'] ?? $token->refresh_token),
            'scope' => isset($data['scope']) ? (string) $data['scope'] : $token->scope,
            'expires_at' => now()->addSeconds($expiresIn),
        ]);

        return $token->fresh();
    }

    public function getActiveToken(): ?MarketplaceToken
    {
        return MarketplaceToken::query()
            ->where('marketplace', 'mercadopago')
            ->first();
    }

    public function getValidAccessToken(): ?string
    {
        $token = $this->getActiveToken();
        if (! $token || empty($token->access_token)) {
            return null;
        }

        if ($token->willExpireSoon(15) && ! empty($token->refresh_token)) {
            $token = $this->refreshToken($token);
        }

        return $token->access_token;
    }

    public function isConnected(): bool
    {
        $token = $this->getActiveToken();

        return $token !== null && ! empty($token->access_token);
    }

    public function disconnect(): void
    {
        MarketplaceToken::query()
            ->where('marketplace', 'mercadopago')
            ->delete();
    }

    /**
     * @return array{
     *     has_credentials: bool,
     *     has_env_token: bool,
     *     connected: bool,
     *     user_id: ?string,
     *     expires_at_formatted: ?string,
     *     is_expired: bool,
     *     sandbox: bool,
     *     redirect_uri: string,
     *     webhook_url: string
     * }
     */
    public function getConnectionStatus(): array
    {
        try {
            $token = $this->getActiveToken();
        } catch (Throwable) {
            $token = null;
        }

        try {
            $webhookUrl = route('api.webhooks.mercadopago');
        } catch (Throwable) {
            $webhookUrl = url('/api/webhooks/mercadopago');
        }

        return [
            'has_credentials' => $this->hasCredentials(),
            'has_env_token' => trim((string) config('mercadopago.access_token', '')) !== '',
            'connected' => $token !== null && ! empty($token->access_token),
            'user_id' => $token?->user_id,
            'expires_at_formatted' => $token?->expires_at?->format('d/m/Y H:i'),
            'is_expired' => $token ? $token->isExpired() : false,
            'sandbox' => (bool) config('mercadopago.sandbox', true),
            'redirect_uri' => $this->getRedirectUri(),
            'webhook_url' => $webhookUrl,
        ];
    }
}
