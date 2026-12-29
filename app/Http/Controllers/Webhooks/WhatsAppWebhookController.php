<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\CompanySettingService;
use App\Services\WhatsApp\WhatsAppCrmService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly CompanySettingService $settings,
        private readonly WhatsAppCrmService $crmService,
    ) {}

    /**
     * Verificación inicial del Webhook en Meta for Developers (GET /api/webhooks/whatsapp).
     */
    public function verify(Request $request): Response
    {
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');

        $expectedToken = $this->settings->getWhatsAppConfig()['verify_token'];

        if ($mode === 'subscribe' && $expectedToken !== '' && hash_equals($expectedToken, $token)) {
            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        Log::warning('Verificación de webhook WhatsApp rechazada', [
            'mode' => $mode,
            'has_expected_token' => $expectedToken !== '',
        ]);

        return response('Verify token inválido.', 403);
    }

    /**
     * Recepción de mensajes entrantes y confirmaciones de estado desde Meta Cloud API (POST /api/webhooks/whatsapp).
     */
    public function handle(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $config = $this->settings->getWhatsAppConfig();

        if (! $config['has_app_secret']) {
            Log::warning('Webhook WhatsApp rechazado: WHATSAPP_APP_SECRET no configurado.', [
                'mode' => $config['mode'],
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Webhook WhatsApp no configurado de forma segura.',
            ], 503);
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256='.hash_hmac('sha256', $rawBody, $config['app_secret']);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            Log::warning('Webhook WhatsApp rechazado: firma X-Hub-Signature-256 inválida', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Firma X-Hub-Signature-256 inválida.',
            ], 401);
        }

        $payload = $request->json()->all();
        if ($payload === [] && $rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        $processedMessages = 0;
        $processedStatuses = 0;

        try {
            foreach ((array) ($payload['entry'] ?? []) as $entry) {
                foreach ((array) ($entry['changes'] ?? []) as $change) {
                    if (($change['field'] ?? '') !== 'messages') {
                        continue;
                    }

                    $value = (array) ($change['value'] ?? []);
                    $contactsByWaId = [];
                    foreach ((array) ($value['contacts'] ?? []) as $contact) {
                        $waId = (string) ($contact['wa_id'] ?? '');
                        $name = trim((string) ($contact['profile']['name'] ?? ''));
                        if ($waId !== '' && $name !== '') {
                            $contactsByWaId[$waId] = $name;
                        }
                    }

                    foreach ((array) ($value['messages'] ?? []) as $message) {
                        $from = trim((string) ($message['from'] ?? ''));
                        $wamid = trim((string) ($message['id'] ?? ''));
                        if ($from === '') {
                            continue;
                        }

                        $body = $this->extractMessageBody((array) $message);
                        if ($body === '') {
                            continue;
                        }

                        $receivedAt = ! empty($message['timestamp'])
                            ? Carbon::createFromTimestamp((int) $message['timestamp'])
                            : now();

                        $this->crmService->receiveInboundMessage(
                            $from,
                            $body,
                            $contactsByWaId[$from] ?? null,
                            null,
                            false,
                            (array) $message,
                            $wamid !== '' ? $wamid : null,
                            $receivedAt
                        );

                        $processedMessages++;
                    }

                    foreach ((array) ($value['statuses'] ?? []) as $statusItem) {
                        $wamid = trim((string) ($statusItem['id'] ?? ''));
                        $status = trim((string) ($statusItem['status'] ?? ''));
                        if ($wamid !== '' && $status !== '') {
                            $this->crmService->updateMessageStatusFromWebhook($wamid, $status, (array) $statusItem);
                            $processedStatuses++;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            Log::error('Error procesando webhook de WhatsApp Cloud API', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Error interno procesando notificación.',
            ], 500);
        }

        return response()->json([
            'status' => 'ok',
            'processed_messages' => $processedMessages,
            'processed_statuses' => $processedStatuses,
        ], 200);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function extractMessageBody(array $message): string
    {
        $type = (string) ($message['type'] ?? 'text');

        return match ($type) {
            'text' => trim((string) ($message['text']['body'] ?? '')),
            'button' => trim((string) ($message['button']['text'] ?? '[Botón]')),
            'interactive' => trim((string) (
                $message['interactive']['button_reply']['title']
                ?? $message['interactive']['list_reply']['title']
                ?? '[Respuesta interactiva]'
            )),
            'image', 'video', 'document', 'audio', 'sticker' => $this->formatMediaPlaceholder($type, (array) ($message[$type] ?? [])),
            'location' => '[Ubicación compartida]',
            'contacts' => '[Contacto compartido]',
            default => "[Mensaje tipo {$type}]",
        };
    }

    /**
     * @param  array<string, mixed>  $media
     */
    private function formatMediaPlaceholder(string $type, array $media): string
    {
        $labels = [
            'image' => 'Imagen',
            'video' => 'Video',
            'document' => 'Documento',
            'audio' => 'Audio',
            'sticker' => 'Sticker',
        ];
        $caption = trim((string) ($media['caption'] ?? ''));
        $label = $labels[$type] ?? ucfirst($type);

        return $caption !== '' ? "[{$label}] {$caption}" : "[{$label} recibido por WhatsApp]";
    }
}
