<?php

namespace App\Services\Notifications;

use App\Contracts\WebPushChannel;
use App\Jobs\SendCrmPushNotificationJob;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WhatsAppConversation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class WebPushNotificationService
{
    public function __construct(
        private readonly WebPushChannel $channel,
    ) {}

    public function isConfigured(): bool
    {
        return $this->channel->isConfigured();
    }

    public function getPublicKey(): string
    {
        return $this->channel->getPublicKey();
    }

    /**
     * Valida que el endpoint push sea HTTPS público (mitigación anti-SSRF).
     */
    public static function isSafePushEndpoint(string $endpoint): bool
    {
        $clean = trim($endpoint);
        if ($clean === '' || strlen($clean) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            return false;
        }

        if (filter_var($clean, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parsed = parse_url($clean);
        if (! is_array($parsed)) {
            return false;
        }

        if (strtolower((string) ($parsed['scheme'] ?? '')) !== 'https') {
            return false;
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parsed['host'] ?? ''), '.'));
        if ($host === '' || ! str_contains($host, '.')) {
            return false;
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return true;
    }

    /**
     * @param  array{endpoint: string, public_key: string, auth_token: string, content_encoding?: ?string, device_label?: ?string}  $data
     */
    public function upsertSubscription(User $user, array $data): PushSubscription
    {
        $endpoint = trim((string) $data['endpoint']);
        if (! self::isSafePushEndpoint($endpoint)) {
            throw new \InvalidArgumentException('El endpoint de notificaciones Push no es una URL HTTPS pública válida.');
        }

        $encoding = trim((string) ($data['content_encoding'] ?? 'aes128gcm'));
        if (! in_array($encoding, ['aes128gcm', 'aesgcm'], true)) {
            $encoding = 'aes128gcm';
        }

        $deviceLabel = trim((string) ($data['device_label'] ?? ''));

        return PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => hash('sha256', $endpoint)],
            [
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'public_key' => trim((string) $data['public_key']),
                'auth_token' => trim((string) $data['auth_token']),
                'content_encoding' => $encoding,
                'device_label' => $deviceLabel !== '' ? Str::limit($deviceLabel, 117, '') : null,
            ]
        );
    }

    public function deleteSubscription(User $user, string $endpoint): bool
    {
        $clean = trim($endpoint);
        if ($clean === '') {
            return false;
        }

        return PushSubscription::query()
            ->where('user_id', $user->id)
            ->where('endpoint_hash', hash('sha256', $clean))
            ->delete() > 0;
    }

    /**
     * Resuelve los destinatarios de un mensaje entrante respetando SEG-16.
     *
     * @return Collection<int, User>
     */
    public function resolveRecipientsForInbound(WhatsAppConversation $conversation): Collection
    {
        if ($conversation->assigned_user_id) {
            $assigned = User::query()
                ->where('id', $conversation->assigned_user_id)
                ->where('is_active', true)
                ->first();

            if ($assigned && $assigned->canAccessModule('crm')) {
                return new Collection([$assigned]);
            }

            return new Collection;
        }

        return User::query()
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->where('available_for_crm', true)
                    ->orWhere('role', User::ROLE_ADMIN);
            })
            ->get()
            ->filter(fn (User $candidate) => $candidate->canAccessModule('crm'))
            ->values();
    }

    public function dispatchInboundNotification(WhatsAppConversation $conversation, string $messageBody): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $recipients = $this->resolveRecipientsForInbound($conversation);
        if ($recipients->isEmpty()) {
            return;
        }

        $userIds = PushSubscription::query()
            ->whereIn('user_id', $recipients->pluck('id')->all())
            ->distinct()
            ->pluck('user_id')
            ->map(fn (mixed $id) => (int) $id)
            ->values()
            ->all();

        if ($userIds === []) {
            return;
        }

        $conversation->loadMissing('customer');
        $customerName = trim((string) ($conversation->customer?->name ?: $conversation->phone));

        $payload = [
            'title' => "WhatsApp CRM · {$customerName}",
            'body' => Str::limit(trim($messageBody), 140),
            'tag' => "crm-conv-{$conversation->id}",
            'url' => route('admin.crm.index', ['conversation' => $conversation->id]),
            'conversation_id' => $conversation->id,
            'type' => 'inbound',
        ];

        SendCrmPushNotificationJob::dispatch($userIds, $payload)->afterCommit();
    }

    public function dispatchAssignmentNotification(
        WhatsAppConversation $conversation,
        User $assignee,
        ?User $actor = null
    ): void {
        if (! $this->isConfigured()) {
            return;
        }

        if ($actor && (int) $actor->id === (int) $assignee->id) {
            return;
        }

        if ($assignee->is_active === false || ! $assignee->canAccessModule('crm')) {
            return;
        }

        $hasSubscriptions = PushSubscription::query()
            ->where('user_id', $assignee->id)
            ->exists();

        if (! $hasSubscriptions) {
            return;
        }

        $conversation->loadMissing('customer');
        $customerName = trim((string) ($conversation->customer?->name ?: $conversation->phone));

        $payload = [
            'title' => 'Chat asignado · WhatsApp CRM',
            'body' => "Se te asignó la conversación de {$customerName}.",
            'tag' => "crm-assign-{$conversation->id}",
            'url' => route('admin.crm.index', ['conversation' => $conversation->id]),
            'conversation_id' => $conversation->id,
            'type' => 'assignment',
        ];

        SendCrmPushNotificationJob::dispatch([(int) $assignee->id], $payload)->afterCommit();
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $payload
     * @return array{sent: int, failed: int, expired_removed: int}
     */
    public function sendToUsers(array $userIds, array $payload): array
    {
        $summary = ['sent' => 0, 'failed' => 0, 'expired_removed' => 0];
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));

        if ($cleanIds === [] || ! $this->isConfigured()) {
            return $summary;
        }

        $subscriptions = PushSubscription::query()
            ->whereIn('user_id', $cleanIds)
            ->get();

        foreach ($subscriptions as $subscription) {
            $result = $this->channel->sendNotification([
                'endpoint' => $subscription->endpoint,
                'public_key' => $subscription->public_key,
                'auth_token' => $subscription->auth_token,
                'content_encoding' => $subscription->content_encoding ?: 'aes128gcm',
            ], $payload);

            if (! empty($result['ok'])) {
                $subscription->forceFill(['last_used_at' => now()])->saveQuietly();
                $summary['sent']++;
            } elseif (! empty($result['expired'])) {
                $subscription->delete();
                $summary['expired_removed']++;
            } else {
                $summary['failed']++;
            }
        }

        return $summary;
    }

    /**
     * @return array{ok: bool, message: string, sent?: int, failed?: int, expired_removed?: int}
     */
    public function sendTestNotification(User $user): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'message' => 'Faltan las llaves VAPID en el servidor (.env). Genera las llaves con php artisan push:generate-vapid-keys.',
            ];
        }

        $hasSubscriptions = PushSubscription::query()
            ->where('user_id', $user->id)
            ->exists();

        if (! $hasSubscriptions) {
            return [
                'ok' => false,
                'message' => 'No tienes dispositivos suscritos todavía. Activa las alertas Push en este navegador primero.',
            ];
        }

        $summary = $this->sendToUsers([(int) $user->id], [
            'title' => 'JC Autopartes · Alerta de prueba',
            'body' => 'Las notificaciones Push del CRM WhatsApp están activas en este dispositivo.',
            'tag' => 'crm-push-test',
            'url' => route('admin.crm.index'),
            'type' => 'test',
        ]);

        if ($summary['sent'] === 0) {
            return [
                'ok' => false,
                'message' => $summary['expired_removed'] > 0
                    ? 'Tu suscripción previa había expirado y se eliminó. Vuelve a activar Push en este dispositivo.'
                    : 'No se pudo entregar la notificación de prueba al navegador.',
                ...$summary,
            ];
        }

        return [
            'ok' => true,
            'message' => $summary['sent'] === 1
                ? 'Notificación de prueba enviada a tu dispositivo.'
                : "Notificación de prueba enviada a {$summary['sent']} dispositivos.",
            ...$summary,
        ];
    }
}
