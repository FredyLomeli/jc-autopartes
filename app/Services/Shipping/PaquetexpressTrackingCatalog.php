<?php

namespace App\Services\Shipping;

/**
 * Catálogo oficial de los 30 estatus de trazabilidad de Paquetexpress
 * (basado en StatusList_Tracking v4.9.xlsx).
 */
class PaquetexpressTrackingCatalog
{
    /**
     * @var array<string, array{label: string, description: string, category: string, step: int, public_visible: bool}>
     */
    public const STATUSES = [
        // Ciclo normal (1..5)
        'SWB' => [
            'label' => 'Documentación Web',
            'description' => 'Guía electrónica generada en Paquetexpress.',
            'category' => 'normal',
            'step' => 1,
            'public_visible' => true,
        ],
        'HCP' => [
            'label' => 'Recolección programada',
            'description' => 'Programación de recolección a domicilio registrada.',
            'category' => 'normal',
            'step' => 1,
            'public_visible' => true,
        ],
        'HCM' => [
            'label' => 'Recolección realizada',
            'description' => 'Mercancía escaneada y recolectada por Paquetexpress.',
            'category' => 'normal',
            'step' => 2,
            'public_visible' => true,
        ],
        'HCA' => [
            'label' => 'Confirmación en almacén origen',
            'description' => 'El envío ingresó al almacén de origen de Paquetexpress.',
            'category' => 'normal',
            'step' => 2,
            'public_visible' => true,
        ],
        'TRN' => [
            'label' => 'En tránsito',
            'description' => 'El paquete viaja entre centros de distribución de Paquetexpress.',
            'category' => 'normal',
            'step' => 3,
            'public_visible' => true,
        ],
        'WHU' => [
            'label' => 'Recibida en sucursal',
            'description' => 'El paquete llegó a una sucursal o centro de distribución de Paquetexpress.',
            'category' => 'normal',
            'step' => 3,
            'public_visible' => true,
        ],
        'OTN' => [
            'label' => 'Entregada a operador logístico',
            'description' => 'El envío fue canalizado a operador logístico nacional para entrega en zona extendida.',
            'category' => 'normal',
            'step' => 3,
            'public_visible' => true,
        ],
        'HTC' => [
            'label' => 'En ruta de entrega a domicilio',
            'description' => 'La unidad de reparto salió hacia el domicilio del destinatario.',
            'category' => 'normal',
            'step' => 4,
            'public_visible' => true,
        ],
        'HDC' => [
            'label' => 'Entregada a domicilio',
            'description' => 'Mercancía entregada en el domicilio del destinatario.',
            'category' => 'delivered',
            'step' => 5,
            'public_visible' => true,
        ],
        'BDL' => [
            'label' => 'Entregada en sucursal (Ocurre)',
            'description' => 'Mercancía entregada al destinatario en sucursal Paquetexpress.',
            'category' => 'delivered',
            'step' => 5,
            'public_visible' => true,
        ],

        // Alerta tarifaria (interna)
        'CRT' => [
            'label' => 'Validación de tarifas por peso/medidas distintas',
            'description' => 'Paquetexpress detectó peso y/o dimensiones distintas a las documentadas y ajustó la tarifa.',
            'category' => 'rate_alert',
            'step' => 0,
            'public_visible' => false,
        ],

        // Excepciones / devoluciones
        'HNR' => [
            'label' => 'Recolección no realizada',
            'description' => 'Visita de recolección programada no concretada.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => false,
        ],
        'HDR' => [
            'label' => 'Intento de entrega fallido / Devolución EAD',
            'description' => 'No fue posible entregar el paquete en el domicilio del destinatario.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => true,
        ],
        'EXL' => [
            'label' => 'Eventualidad en ruta / Excepción',
            'description' => 'Se registró una eventualidad operativa durante el traslado del envío.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => true,
        ],
        'BSR' => [
            'label' => 'Bloqueo de paquete',
            'description' => 'Paquete bloqueado para proceso subsecuente de devolución al origen.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => false,
        ],
        'NRC' => [
            'label' => 'Mercancía no recibida en sucursal',
            'description' => 'Mercancía no escaneada al arribar al almacén de destino.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => false,
        ],
        'RGR' => [
            'label' => 'Solicitud de retorno a origen',
            'description' => 'Se solicitó la devolución del envío a la dirección de origen.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => true,
        ],
        'RGS' => [
            'label' => 'Reexpedición de mercancía',
            'description' => 'Se solicitó reexpedir la mercancía hacia otra ciudad.',
            'category' => 'exception',
            'step' => 0,
            'public_visible' => true,
        ],

        // Cancelaciones / reversiones
        'CWB' => [
            'label' => 'Guía cancelada sin recolección',
            'description' => 'Cancelación de guía electrónica sin recolección efectuada.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'CBK' => [
            'label' => 'Guía cancelada con recolección',
            'description' => 'Cancelación de guía en WMS Paquetexpress con recolección efectuada.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'HCC' => [
            'label' => 'Recolección cancelada',
            'description' => 'Cancelación de la programación de recolección a domicilio.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'CBD' => [
            'label' => 'Cancelación de entrega ocurre',
            'description' => 'Se canceló la entrega registrada en sucursal.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => true,
        ],
        'HCE' => [
            'label' => 'Reversión de entrega a domicilio',
            'description' => 'Entrega registrada por error en dispositivo móvil que fue revertida.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => true,
        ],
        'CDG' => [
            'label' => 'Cancelación extemporánea (daño)',
            'description' => 'Estatus interno para cancelación extemporánea por daño.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'CGS' => [
            'label' => 'Cancelación extemporánea (no enviado)',
            'description' => 'Estatus interno para cancelación extemporánea (mercancía no enviada).',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'CLS' => [
            'label' => 'Cancelación extemporánea (extravío)',
            'description' => 'Estatus interno para cancelación extemporánea por extravío.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'DEC' => [
            'label' => 'Cancelación (decomiso)',
            'description' => 'Estatus interno para cancelación extemporánea por decomiso de autoridad.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'EOP' => [
            'label' => 'Cancelación extemporánea (error operativo)',
            'description' => 'Estatus interno para cancelación extemporánea por error operativo.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'ERS' => [
            'label' => 'Cancelación extemporánea (error de sistema)',
            'description' => 'Estatus interno para cancelación extemporánea por error de sistema.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
        'SIN' => [
            'label' => 'Cancelación (siniestro)',
            'description' => 'Estatus interno para cancelación extemporánea por siniestro.',
            'category' => 'cancelled',
            'step' => 0,
            'public_visible' => false,
        ],
    ];

    /**
     * Traduce y normaliza un evento de Paquetexpress limpiando valores "null".
     *
     * @return array{code: string, label: string, description: string, category: string, step: int, public_visible: bool}
     */
    public static function describeEvent(string $code, ?string $rawStatus = null, ?string $rawDescription = null): array
    {
        $normalizedCode = mb_strtoupper(trim($code));
        $cleanRawStatus = self::cleanString($rawStatus);
        $cleanRawDescription = self::cleanString($rawDescription);

        $meta = self::STATUSES[$normalizedCode] ?? null;

        if ($meta !== null) {
            // Para entregas, conservar el texto de Paquetexpress si trae el nombre de quien recibió
            $label = $meta['label'];
            if (in_array($normalizedCode, ['HDC', 'BDL'], true) && $cleanRawStatus !== '' && stripos($cleanRawStatus, 'recibi') !== false) {
                $label = $cleanRawStatus;
            }

            $description = $cleanRawDescription !== '' ? $cleanRawDescription : $meta['description'];

            return [
                'code' => $normalizedCode,
                'label' => $label,
                'description' => $description,
                'category' => $meta['category'],
                'step' => $meta['step'],
                'public_visible' => $meta['public_visible'],
            ];
        }

        return [
            'code' => $normalizedCode !== '' ? $normalizedCode : 'UNKNOWN',
            'label' => $cleanRawStatus !== '' ? $cleanRawStatus : ($normalizedCode !== '' ? "Estatus {$normalizedCode}" : 'Actualización de envío'),
            'description' => $cleanRawDescription,
            'category' => 'normal',
            'step' => 0,
            'public_visible' => true,
        ];
    }

    /**
     * Genera un resumen cronológico a partir del arreglo de eventos normalizados.
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public static function summarizeHistory(array $events): array
    {
        if (empty($events)) {
            return [
                'events_count' => 0,
                'latest_code' => null,
                'latest_label' => null,
                'latest_category' => null,
                'latest_date' => null,
                'latest_time' => null,
                'latest_location' => null,
                'latest_description' => null,
                'progress_step' => 0,
                'is_delivered' => false,
                'is_cancelled' => false,
                'has_exception' => false,
                'has_rate_adjustment' => false,
                'promise_date' => null,
                'delivery_type' => null,
                'origin_branch' => null,
                'destination_city' => null,
                'folio_guide' => null,
            ];
        }

        // Ordenar de más antiguo a más reciente preservando orden relativo ante empate
        $indexed = [];
        foreach (array_values($events) as $idx => $event) {
            $indexed[] = ['idx' => $idx, 'event' => $event];
        }

        usort($indexed, static function (array $a, array $b): int {
            $ea = (int) ($a['event']['epoch_ms'] ?? 0);
            $eb = (int) ($b['event']['epoch_ms'] ?? 0);

            if ($ea === $eb) {
                return $a['idx'] <=> $b['idx'];
            }

            return $ea <=> $eb;
        });

        $chronological = array_column($indexed, 'event');
        $latest = end($chronological);
        $hasRateAdjustment = false;
        $highestNormalStep = 0;
        $promiseDate = null;
        $deliveryType = null;
        $originBranch = null;
        $destinationCity = null;
        $folioGuide = null;

        foreach ($chronological as $event) {
            $code = (string) ($event['code'] ?? '');
            $step = (int) ($event['step'] ?? 0);

            if ($code === 'CRT') {
                $hasRateAdjustment = true;
            }

            if ($step > $highestNormalStep) {
                $highestNormalStep = $step;
            }

            $eventPromise = self::cleanString($event['promise_date'] ?? null);
            if ($eventPromise !== '') {
                $promiseDate = $eventPromise;
            }

            $rawType = mb_strtoupper(self::cleanString($event['delivery_type'] ?? null));
            if ($rawType === 'ENT_OCU') {
                $deliveryType = 'ocurre';
            } elseif ($rawType === 'ENT_EAD') {
                $deliveryType = 'domicilio';
            }

            $eventOrigin = self::cleanString($event['origin_branch'] ?? null);
            if ($eventOrigin !== '') {
                $originBranch = $eventOrigin;
            }

            $eventDest = self::cleanString($event['destination_city'] ?? null);
            if ($eventDest !== '') {
                $destinationCity = $eventDest;
            }

            $eventGuide = self::cleanString($event['guide'] ?? null);
            if ($eventGuide !== '') {
                $folioGuide = $eventGuide;
            }
        }

        $latestCode = (string) ($latest['code'] ?? '');
        $latestCategory = (string) ($latest['category'] ?? 'normal');
        $isDelivered = in_array($latestCode, ['HDC', 'BDL'], true);
        $isCancelled = $latestCategory === 'cancelled';
        $hasException = $latestCategory === 'exception';

        $progressStep = $isDelivered ? 5 : $highestNormalStep;
        // Si hubo reversión de entrega (HCE/CBD), retroceder al paso 4 (en reparto/sucursal) o 3
        if (! $isDelivered && in_array($latestCode, ['HCE', 'CBD'], true) && $progressStep >= 5) {
            $progressStep = $latestCode === 'HCE' ? 4 : 3;
        }

        $location = self::cleanString($latest['city'] ?? null);
        if ($location === '') {
            $location = self::cleanString($latest['branch'] ?? null);
        }

        return [
            'events_count' => count($chronological),
            'latest_code' => $latestCode !== '' ? $latestCode : null,
            'latest_label' => self::cleanString($latest['label'] ?? null) ?: null,
            'latest_category' => $latestCategory,
            'latest_date' => self::cleanString($latest['date'] ?? null) ?: null,
            'latest_time' => self::cleanString($latest['time'] ?? null) ?: null,
            'latest_location' => $location !== '' ? $location : null,
            'latest_description' => self::cleanString($latest['description'] ?? null) ?: null,
            'progress_step' => $progressStep,
            'is_delivered' => $isDelivered,
            'is_cancelled' => $isCancelled,
            'has_exception' => $hasException,
            'has_rate_adjustment' => $hasRateAdjustment,
            'promise_date' => $promiseDate,
            'delivery_type' => $deliveryType,
            'origin_branch' => $originBranch,
            'destination_city' => $destinationCity,
            'folio_guide' => $folioGuide,
        ];
    }

    private static function cleanString(mixed $value): string
    {
        $text = preg_replace('/\s+/', ' ', trim((string) ($value ?? ''))) ?? '';

        return strcasecmp($text, 'null') === 0 ? '' : $text;
    }
}
