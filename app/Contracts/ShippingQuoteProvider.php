<?php

namespace App\Contracts;

/**
 * Contrato base para cotizadores de paquetería (ej. Paquetexpress en Fase D).
 */
interface ShippingQuoteProvider
{
    /**
     * Cotiza el envío a un código postal destino según peso, dimensiones y modalidad.
     *
     * @param  array<int, array<string, float|int>>  $packages
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function quote(
        string $destinationPostalCode,
        array $packages,
        string $deliveryVariant = 'domicilio',
        array $options = []
    ): array;
}
