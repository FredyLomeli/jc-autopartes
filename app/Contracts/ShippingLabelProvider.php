<?php

namespace App\Contracts;

use App\Models\Order;

/**
 * Contrato para emisión, descarga PDF, cancelación y recolección de guías de envío.
 */
interface ShippingLabelProvider
{
    /**
     * Valida credenciales de autenticación para emisión de guías/recolecciones sin crear envíos.
     *
     * @return array<string, mixed>
     */
    public function testRadLogin(?string $envOverride = null): array;

    /**
     * Genera una guía / Carta Porte para un pedido de envío.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createShipment(Order $order, array $payload = []): array;

    /**
     * Descarga la Carta Porte en formato PDF tamaño hoja carta.
     *
     * @return array<string, mixed>
     */
    public function downloadLabelPdf(string $trackingNumber, ?string $envOverride = null): array;

    /**
     * Cancela una guía activa que aún no haya sido recolectada.
     *
     * @return array<string, mixed>
     */
    public function cancelShipment(string $trackingNumber, ?string $envOverride = null): array;

    /**
     * Programa una orden de recolección a domicilio (RAD) para una guía activa.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function schedulePickup(string $trackingNumber, int $packageCount, array $options = []): array;

    /**
     * Consulta el historial de trazabilidad (Tracking v3) de una guía de Paquetexpress.
     *
     * @return array<string, mixed>
     */
    public function fetchTrackingHistory(string $trackingNumber, ?string $envOverride = null, bool $forceRefresh = false): array;
}
