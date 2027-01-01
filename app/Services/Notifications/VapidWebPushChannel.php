<?php

namespace App\Services\Notifications;

use App\Contracts\WebPushChannel;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

class VapidWebPushChannel implements WebPushChannel
{
    public function isConfigured(): bool
    {
        return $this->getPublicKey() !== '' && $this->getPrivateKey() !== '';
    }

    public function getPublicKey(): string
    {
        return trim((string) config('services.webpush.public_key', ''));
    }

    /**
     * @param  array{endpoint: string, public_key: string, auth_token: string, content_encoding?: string}  $subscription
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, expired: bool, status_code: ?int, reason: ?string}
     */
    public function sendNotification(array $subscription, array $payload): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'expired' => false,
                'status_code' => null,
                'reason' => 'Llaves VAPID no configuradas en el servidor.',
            ];
        }

        try {
            $subject = trim((string) config('services.webpush.subject', 'mailto:contacto@jc-autopartes-tepa.com'));
            if ($subject === '') {
                $subject = 'mailto:contacto@jc-autopartes-tepa.com';
            }

            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => $subject,
                    'publicKey' => $this->getPublicKey(),
                    'privateKey' => $this->getPrivateKey(),
                ],
            ]);

            $sub = Subscription::create([
                'endpoint' => (string) $subscription['endpoint'],
                'publicKey' => (string) $subscription['public_key'],
                'authToken' => (string) $subscription['auth_token'],
                'contentEncoding' => (string) ($subscription['content_encoding'] ?? 'aes128gcm'),
            ]);

            $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $report = $webPush->sendOneNotification($sub, $encodedPayload, [
                'TTL' => 3600,
                'urgency' => 'high',
            ]);

            $response = $report->getResponse();
            $statusCode = $response?->getStatusCode();

            if ($report->isSuccess()) {
                return [
                    'ok' => true,
                    'expired' => false,
                    'status_code' => $statusCode,
                    'reason' => null,
                ];
            }

            $expired = $report->isSubscriptionExpired() || in_array($statusCode, [404, 410], true);
            $reason = trim((string) $report->getReason());

            Log::warning('Web Push no entregado', [
                'status_code' => $statusCode,
                'expired' => $expired,
                'reason' => $reason,
            ]);

            return [
                'ok' => false,
                'expired' => $expired,
                'status_code' => $statusCode,
                'reason' => $reason !== '' ? $reason : 'Error al enviar notificación Web Push.',
            ];
        } catch (Throwable $e) {
            Log::warning('Excepción enviando Web Push', [
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'expired' => false,
                'status_code' => null,
                'reason' => $e->getMessage(),
            ];
        }
    }

    private function getPrivateKey(): string
    {
        return trim((string) config('services.webpush.private_key', ''));
    }
}
