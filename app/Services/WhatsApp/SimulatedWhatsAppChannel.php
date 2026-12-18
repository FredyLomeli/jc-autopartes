<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppChannel;
use Illuminate\Support\Facades\Log;

/**
 * Implementación simulada de WhatsAppChannel para operar y probar el CRM
 * antes de activar credenciales y plantillas oficiales en Meta Cloud API (Slice 3).
 */
class SimulatedWhatsAppChannel implements WhatsAppChannel
{
    public function sendTextMessage(string $recipientPhone, string $message): bool
    {
        if (trim($recipientPhone) === '' || trim($message) === '') {
            return false;
        }

        Log::info('WhatsApp CRM (simulado): mensaje de texto saliente', [
            'recipient_phone' => $recipientPhone,
            'message_length' => mb_strlen($message),
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function sendTemplateMessage(string $recipientPhone, string $templateName, array $parameters = []): bool
    {
        if (trim($recipientPhone) === '' || trim($templateName) === '') {
            return false;
        }

        Log::info('WhatsApp CRM (simulado): plantilla saliente', [
            'recipient_phone' => $recipientPhone,
            'template_name' => $templateName,
            'parameters' => $parameters,
        ]);

        return true;
    }
}
