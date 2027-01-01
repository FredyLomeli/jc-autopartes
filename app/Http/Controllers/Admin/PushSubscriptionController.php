<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\Notifications\WebPushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function __construct(
        private readonly WebPushNotificationService $pushNotifications,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'in:aes128gcm,aesgcm'],
            'device_label' => ['nullable', 'string', 'max:120'],
        ], [
            'endpoint.required' => 'Falta el endpoint de suscripción Push.',
            'keys.p256dh.required' => 'Falta la llave pública del navegador (p256dh).',
            'keys.auth.required' => 'Falta el token de autenticación del navegador (auth).',
        ]);

        try {
            $this->pushNotifications->upsertSubscription($request->user(), [
                'endpoint' => $validated['endpoint'],
                'public_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
                'content_encoding' => $validated['content_encoding'] ?? 'aes128gcm',
                'device_label' => $validated['device_label'] ?? null,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $count = PushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->count();

        return response()->json([
            'ok' => true,
            'message' => 'Alertas Push activadas en este dispositivo.',
            'subscribed_devices_count' => $count,
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048'],
        ]);

        $deleted = $this->pushNotifications->deleteSubscription(
            $request->user(),
            $validated['endpoint']
        );

        $count = PushSubscription::query()
            ->where('user_id', $request->user()->id)
            ->count();

        return response()->json([
            'ok' => true,
            'deleted' => $deleted,
            'message' => $deleted
                ? 'Alertas Push desactivadas en este dispositivo.'
                : 'Este dispositivo no tenía una suscripción activa para tu usuario.',
            'subscribed_devices_count' => $count,
        ]);
    }

    public function test(Request $request): JsonResponse
    {
        $result = $this->pushNotifications->sendTestNotification($request->user());

        if (empty($result['ok'])) {
            return response()->json($result, 422);
        }

        return response()->json($result);
    }
}
