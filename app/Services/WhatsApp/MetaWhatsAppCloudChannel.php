<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppChannel;
use App\Services\CompanySettingService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cliente oficial de Meta WhatsApp Cloud API (Graph API).
 */
class MetaWhatsAppCloudChannel implements WhatsAppChannel
{
    /**
     * @var array{external_message_id: ?string, simulated: bool, error: ?string, payload: array<string, mixed>}
     */
    private array $lastMetadata = [
        'external_message_id' => null,
        'simulated' => false,
        'error' => null,
        'payload' => [],
    ];

    public function __construct(
        private readonly CompanySettingService $settings,
    ) {}

    public function sendTextMessage(string $recipientPhone, string $message): bool
    {
        $cleanBody = trim($message);
        if (trim($recipientPhone) === '' || $cleanBody === '') {
            return $this->failDispatch('Teléfono o mensaje vacío para envío por Meta Cloud API.');
        }

        return $this->dispatchPayload($recipientPhone, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->sanitizeRecipient($recipientPhone),
            'type' => 'text',
            'text' => [
                'preview_url' => true,
                'body' => $cleanBody,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function sendTemplateMessage(string $recipientPhone, string $templateName, array $parameters = []): bool
    {
        $cleanTemplate = trim($templateName);
        if (trim($recipientPhone) === '' || $cleanTemplate === '') {
            return $this->failDispatch('Teléfono o plantilla vacía para envío por Meta Cloud API.');
        }

        $languageCode = trim((string) ($parameters['language'] ?? 'es_MX')) ?: 'es_MX';
        $templatePayload = [
            'name' => $cleanTemplate,
            'language' => ['code' => $languageCode],
        ];

        if (! empty($parameters['components']) && is_array($parameters['components'])) {
            $templatePayload['components'] = $parameters['components'];
        } elseif (! empty($parameters['variables']) && is_array($parameters['variables'])) {
            $templatePayload['components'] = [[
                'type' => 'body',
                'parameters' => array_map(
                    fn (mixed $val) => ['type' => 'text', 'text' => (string) $val],
                    array_values($parameters['variables'])
                ),
            ]];
        }

        return $this->dispatchPayload($recipientPhone, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->sanitizeRecipient($recipientPhone),
            'type' => 'template',
            'template' => $templatePayload,
        ]);
    }

    /**
     * @return array{external_message_id: ?string, simulated: bool, error: ?string, payload: array<string, mixed>}
     */
    public function lastDispatchMetadata(): array
    {
        return $this->lastMetadata;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchPayload(string $recipientPhone, array $payload): bool
    {
        $config = $this->settings->getWhatsAppConfig();
        if (! $config['has_credentials']) {
            return $this->failDispatch('Faltan credenciales de Meta Cloud API (Phone Number ID y Access Token).');
        }

        $endpoint = sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            $config['graph_version'],
            $config['phone_number_id']
        );

        try {
            $response = Http::withToken($config['access_token'])
                ->acceptJson()
                ->timeout(15)
                ->post($endpoint, $payload);

            $json = $response->json();
            $body = is_array($json) ? $json : [];

            if (! $response->successful()) {
                $errorMsg = (string) ($body['error']['message'] ?? "HTTP {$response->status()} al enviar por Meta Cloud API.");
                Log::warning('Meta WhatsApp Cloud API rechazó envío', [
                    'recipient' => $recipientPhone,
                    'status' => $response->status(),
                    'response' => $body,
                ]);

                return $this->failDispatch($errorMsg, $body);
            }

            $wamid = isset($body['messages'][0]['id']) ? (string) $body['messages'][0]['id'] : null;

            $this->lastMetadata = [
                'external_message_id' => $wamid,
                'simulated' => false,
                'error' => null,
                'payload' => $body,
            ];

            return true;
        } catch (Throwable $e) {
            Log::error('Excepción al conectar con Meta WhatsApp Cloud API', [
                'recipient' => $recipientPhone,
                'error' => $e->getMessage(),
            ]);

            return $this->failDispatch('Error de conexión con Meta Cloud API: '.$e->getMessage());
        }
    }

    private function sanitizeRecipient(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? $phone;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function failDispatch(string $message, array $payload = []): bool
    {
        $this->lastMetadata = [
            'external_message_id' => null,
            'simulated' => false,
            'error' => $message,
            'payload' => $payload,
        ];

        return false;
    }
}
