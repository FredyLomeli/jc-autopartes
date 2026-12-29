<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMercadoLibreWebhookJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MercadoLibreWebhookController extends Controller
{
    /**
     * Recibe notificaciones oficiales de Mercado Libre (`items`, `orders_v2`).
     * Responde 200 OK de inmediato y delega el procesamiento a la cola.
     * Endpoint: POST /api/webhooks/mercadolibre
     */
    public function handle(Request $request): JsonResponse
    {
        $configuredAppId = trim((string) config('mercadolibre.app_id', ''));
        if ($configuredAppId === '') {
            Log::error('Webhook Mercado Libre rechazado: MELI_APP_ID no está configurado.', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Webhook Mercado Libre no configurado.',
            ], 503);
        }

        $payloadAppId = trim((string) ($request->input('application_id') ?? ''));

        if ($payloadAppId === '' || ! hash_equals($configuredAppId, $payloadAppId)) {
            Log::warning('Webhook Mercado Libre rechazado: application_id faltante o inválido.', [
                'payload_app_id' => $payloadAppId,
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'application_id faltante o no autorizado.',
            ], 401);
        }

        $topic = strtolower(trim((string) ($request->input('topic') ?? $request->query('topic', ''))));
        $resource = trim((string) ($request->input('resource') ?? $request->query('resource', '')));
        $userId = $request->input('user_id') ?? $request->query('user_id');

        Log::info('Webhook Mercado Libre recibido', [
            'topic' => $topic,
            'resource' => $resource,
            'user_id' => $userId,
        ]);

        if ($topic === '' || $resource === '') {
            return response()->json([
                'status' => 'acknowledged',
                'message' => 'Notificación sin tópico o recurso válido.',
            ], 200);
        }

        if (in_array($topic, ['items', 'orders_v2', 'orders'], true)) {
            if (ProcessMercadoLibreWebhookJob::extractValidResourceId($topic, $resource) === null) {
                Log::warning('Webhook Mercado Libre rechazado: formato de recurso inválido.', [
                    'topic' => $topic,
                    'resource' => $resource,
                    'ip' => $request->ip(),
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Formato de recurso inválido.',
                ], 422);
            }

            ProcessMercadoLibreWebhookJob::dispatch(
                topic: $topic,
                resource: $resource,
                userId: $userId !== null ? (string) $userId : null,
            );
        }

        return response()->json([
            'status' => 'accepted',
            'topic' => $topic,
            'resource' => $resource,
        ], 200);
    }
}
