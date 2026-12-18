<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppChannel;
use App\Services\CompanySettingService;

/**
 * Resuelve dinámicamente entre canal simulado y Meta WhatsApp Cloud API real
 * según la configuración activa en /admin/ajustes y .env.
 */
class WhatsAppChannelManager implements WhatsAppChannel
{
    private ?WhatsAppChannel $lastDriver = null;

    public function __construct(
        private readonly CompanySettingService $settings,
        private readonly SimulatedWhatsAppChannel $simulatedChannel,
        private readonly MetaWhatsAppCloudChannel $metaChannel,
    ) {}

    public function sendTextMessage(string $recipientPhone, string $message): bool
    {
        $driver = $this->resolveDriver();

        return $driver->sendTextMessage($recipientPhone, $message);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function sendTemplateMessage(string $recipientPhone, string $templateName, array $parameters = []): bool
    {
        $driver = $this->resolveDriver();

        return $driver->sendTemplateMessage($recipientPhone, $templateName, $parameters);
    }

    /**
     * @return array{external_message_id: ?string, simulated: bool, error: ?string, payload: array<string, mixed>}
     */
    public function lastDispatchMetadata(): array
    {
        $driver = $this->lastDriver ?? $this->resolveDriver();

        return $driver->lastDispatchMetadata();
    }

    public function isSimulatedMode(): bool
    {
        return $this->settings->getWhatsAppConfig()['is_simulated'];
    }

    private function resolveDriver(): WhatsAppChannel
    {
        $driver = $this->isSimulatedMode()
            ? $this->simulatedChannel
            : $this->metaChannel;

        $this->lastDriver = $driver;

        return $driver;
    }
}
