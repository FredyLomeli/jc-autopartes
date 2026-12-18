<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppChannel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Implementación simulada de WhatsAppChannel para operar y probar el CRM
 * antes de activar credenciales y plantillas oficiales en Meta Cloud API.
 */
class SimulatedWhatsAppChannel implements WhatsAppChannel
{
    /**
     * @var array{external_message_id: ?string, simulated: bool, error: ?string, payload: array<string, mixed>}
     */
    private array $lastMetadata = [
        'external_message_id' => null,
        'simulated' => true,
        'error' => null,
        'payload' => [],
    ];

    public function sendTextMessage(string $recipientPhone, string $message): bool
    {
        if (trim($recipientPhone) === '' || trim($message) === '') {
            $this->lastMetadata = [
                'external_message_id' => null,
                'simulated' => true,
                'error' => 'Teléfono o mensaje vacío en envío simulado.',
                'payload' => [],
            ];

            return false;
        }

        $wamid = 'sim_out_'.Str::uuid();
        $this->lastMetadata = [
            'external_message_id' => $wamid,
            'simulated' => true,
            'error' => null,
            'payload' => ['mode' => 'simulated', 'type' => 'text'],
        ];

        Log::info('WhatsApp CRM (simulado): mensaje de texto saliente', [
            'recipient_phone' => $recipientPhone,
            'message_length' => mb_strlen($message),
            'external_message_id' => $wamid,
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function sendTemplateMessage(string $recipientPhone, string $templateName, array $parameters = []): bool
    {
        if (trim($recipientPhone) === '' || trim($templateName) === '') {
            $this->lastMetadata = [
                'external_message_id' => null,
                'simulated' => true,
                'error' => 'Teléfono o plantilla vacía en envío simulado.',
                'payload' => [],
            ];

            return false;
        }

        $wamid = 'sim_tpl_'.Str::uuid();
        $this->lastMetadata = [
            'external_message_id' => $wamid,
            'simulated' => true,
            'error' => null,
            'payload' => ['mode' => 'simulated', 'type' => 'template', 'template' => $templateName],
        ];

        Log::info('WhatsApp CRM (simulado): plantilla saliente', [
            'recipient_phone' => $recipientPhone,
            'template_name' => $templateName,
            'parameters' => $parameters,
            'external_message_id' => $wamid,
        ]);

        return true;
    }

    /**
     * @return array{external_message_id: ?string, simulated: bool, error: ?string, payload: array<string, mixed>}
     */
    public function lastDispatchMetadata(): array
    {
        return $this->lastMetadata;
    }
}
