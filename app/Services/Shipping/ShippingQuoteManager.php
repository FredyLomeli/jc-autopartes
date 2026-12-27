<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingQuoteProvider;
use App\Services\CompanySettingService;

/**
 * Gestor dinámico que alterna entre el cotizador simulado y la API real de Paquetexpress
 * según la configuración de /admin/ajustes y la presencia de credenciales en .env.
 */
class ShippingQuoteManager implements ShippingQuoteProvider
{
    public function __construct(
        private readonly CompanySettingService $settingService,
        private readonly SimulatedPaquetexpressQuoteProvider $simulatedProvider,
        private readonly PaquetexpressQuoteProvider $paquetexpressProvider,
    ) {}

    public function activeProvider(): ShippingQuoteProvider
    {
        $config = $this->settingService->getPaquetexpressConfig();

        if (! $config['is_simulated']) {
            return $this->paquetexpressProvider;
        }

        return $this->simulatedProvider;
    }

    /**
     * @param  array<int, array<string, float|int>>  $packages
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function quote(
        string $destinationPostalCode,
        array $packages,
        string $deliveryVariant = 'domicilio',
        array $options = []
    ): array {
        return $this->activeProvider()->quote(
            $destinationPostalCode,
            $packages,
            $deliveryVariant,
            $options
        );
    }
}
