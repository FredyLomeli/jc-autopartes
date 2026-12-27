<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingQuoteProvider;
use App\Services\CompanySettingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Proveedor real de cotización contra la API REST v2 de Paquetexpress.
 * Endpoint: POST /WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation
 */
class PaquetexpressQuoteProvider implements ShippingQuoteProvider
{
    private const QUOTATION_ENDPOINT = '/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation';

    private const DEFAULT_WEIGHT_KG = 4.0;

    private const DEFAULT_LENGTH_CM = 35.0;

    private const DEFAULT_WIDTH_CM = 30.0;

    private const DEFAULT_HEIGHT_CM = 25.0;

    private const MAX_SHIPMENT_LINES = 6;

    private const HEAVY_WEIGHT_THRESHOLD_KG = 61.0;

    private const HEAVY_VOLUME_THRESHOLD_M3 = 0.32;

    public function __construct(
        private readonly CompanySettingService $settingService,
    ) {}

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
        $variant = in_array($deliveryVariant, ['domicilio', 'ocurre', 'pickup'], true)
            ? $deliveryVariant
            : 'domicilio';

        $config = $this->settingService->getPaquetexpressConfig();

        if ($variant === 'pickup') {
            return [
                'valid' => true,
                'postal_code' => $config['origin_zip'],
                'delivery_variant' => 'pickup',
                'carrier' => 'Matriz JC Autopartes (Mostrador)',
                'service_id' => 'PICKUP',
                'service_name' => 'Recolección en Mostrador',
                'zone_label' => 'Los Adobes, Tepatitlán de Morelos, Jalisco',
                'billable_weight_kg' => 0.0,
                'cost' => 0.0,
                'formatted_cost' => '$0.00 MXN',
                'tax_included' => true,
                'estimated_days' => 'Entrega en mostrador el mismo día hábil',
                'is_simulated' => false,
                'extended_zone' => false,
                'insurance_applied' => false,
                'notice' => 'Recolección directa en tienda sin costo de paquetería.',
            ];
        }

        $cleanCp = preg_replace('/\D+/', '', trim($destinationPostalCode)) ?? '';
        if (! preg_match('/^[0-9]{5}$/', $cleanCp)) {
            return [
                'valid' => false,
                'message' => 'Ingresa un Código Postal válido de 5 dígitos numéricos.',
            ];
        }

        if (! $config['has_quoter_credentials']) {
            return [
                'valid' => false,
                'error_code' => 'MISSING_CREDENTIALS',
                'message' => 'Las credenciales del cotizador de Paquetexpress no están configuradas en el servidor (.env).',
            ];
        }

        $envOverride = strtolower(trim((string) ($options['env'] ?? '')));
        $env = in_array($envOverride, [CompanySettingService::PAQUETEXPRESS_ENV_QA, CompanySettingService::PAQUETEXPRESS_ENV_PRODUCTION], true)
            ? $envOverride
            : $config['env'];

        $baseUrl = $env === CompanySettingService::PAQUETEXPRESS_ENV_PRODUCTION
            ? (string) config('services.paquetexpress.base_url_prod', 'https://cc.paquetexpress.com.mx')
            : (string) config('services.paquetexpress.base_url_qa', 'https://qaglp.paquetexpress.com.mx');
        $baseUrl = rtrim(trim($baseUrl), '/');

        $shipments = $this->buildShipmentsPayload($packages);
        $billableWeight = $this->calculateBillableWeight($packages);

        $rawColony = mb_strtoupper(trim((string) ($options['colony_name'] ?? '')));
        $destColony = ($rawColony === '' || $rawColony === 'SERVICIO OCURRE') ? 'CENTRO' : $rawColony;

        $declaredValue = round(max(0.0, (float) ($options['declared_value'] ?? 0.0)), 2);
        $wantInsurance = array_key_exists('insurance_enabled', $options)
            ? filter_var($options['insurance_enabled'], FILTER_VALIDATE_BOOL)
            : (bool) $config['insurance_enabled'];
        $applyInsurance = $wantInsurance && $declaredValue > 0.0;

        $bypassCache = filter_var($options['bypass_cache'] ?? false, FILTER_VALIDATE_BOOL);
        $cacheTtl = (int) $config['cache_ttl'];
        $cacheKey = 'pqx:quote:' . md5((string) json_encode([
            'env' => $env,
            'orig_zip' => $config['origin_zip'],
            'orig_col' => $config['origin_colony'],
            'dest_zip' => $cleanCp,
            'dest_col' => $destColony,
            'variant' => $variant,
            'insurance' => $applyInsurance,
            'declared' => $applyInsurance ? $declaredValue : 0.0,
            'shipments' => $shipments,
        ]));

        if (! $bypassCache && $cacheTtl > 0) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && ! empty($cached['valid'])) {
                return $cached;
            }
        }

        $result = $this->requestQuotation(
            $baseUrl,
            $env,
            $config,
            $cleanCp,
            $destColony,
            $variant,
            $shipments,
            $billableWeight,
            $applyInsurance,
            $declaredValue,
            false
        );

        if (! empty($result['valid']) && ! $bypassCache && $cacheTtl > 0) {
            Cache::put($cacheKey, $result, $cacheTtl);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<int, array<string, int|float|string>>  $shipments
     * @return array<string, mixed>
     */
    private function requestQuotation(
        string $baseUrl,
        string $env,
        array $config,
        string $destZip,
        string $destColony,
        string $variant,
        array $shipments,
        float $billableWeight,
        bool $applyInsurance,
        float $declaredValue,
        bool $isInsuranceFallback
    ): array {
        $url = $baseUrl . self::QUOTATION_ENDPOINT;

        $payload = [
            'header' => [
                'security' => [
                    'user' => $config['quoter_user'],
                    'password' => $config['quoter_password'],
                    'type' => (int) $config['quoter_type'],
                    'token' => $config['quoter_token'],
                ],
                'device' => [
                    'appName' => 'Customer',
                    'type' => 'Web',
                    'ip' => '',
                    'idDevice' => '',
                ],
                'target' => [
                    'module' => 'QUOTER',
                    'version' => '1.0',
                    'service' => 'quoter',
                    'uri' => 'quotes',
                    'event' => 'R',
                ],
                'output' => 'JSON',
                'language' => null,
            ],
            'body' => [
                'request' => [
                    'data' => [
                        'clientAddrOrig' => [
                            'zipCode' => $config['origin_zip'],
                            'colonyName' => $config['origin_colony'],
                        ],
                        'clientAddrDest' => [
                            'zipCode' => $destZip,
                            'colonyName' => $destColony,
                        ],
                        'services' => [
                            'dlvyType' => $variant === 'ocurre' ? '0' : '1',
                            'ackType' => 'N',
                            'invType' => $applyInsurance ? 'A' : 'N',
                            'totlDeclVlue' => $applyInsurance ? $declaredValue : 0,
                            'radType' => '1',
                        ],
                        'otherServices' => [
                            'otherServices' => [],
                        ],
                        'shipmentDetail' => [
                            'shipments' => $shipments,
                        ],
                        'quoteServices' => ['ST'],
                    ],
                    'objectDTO' => null,
                ],
                'response' => null,
            ],
        ];

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            Log::warning('Paquetexpress getQuotation timeout/connection error', [
                'env' => $env,
                'dest_zip' => $destZip,
                'variant' => $variant,
                'error' => $e->getMessage(),
            ]);

            return [
                'valid' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Paquetexpress en este momento. Intenta nuevamente en unos segundos.',
            ];
        } catch (Throwable $e) {
            Log::warning('Paquetexpress getQuotation unexpected error', [
                'env' => $env,
                'dest_zip' => $destZip,
                'variant' => $variant,
                'error' => $e->getMessage(),
            ]);

            return [
                'valid' => false,
                'error_code' => 'HTTP_ERROR',
                'message' => 'Ocurrió un error al consultar la tarifa de Paquetexpress. Intenta nuevamente.',
            ];
        }

        $json = $response->json();
        $responseBlock = is_array($json) ? ($json['body']['response'] ?? []) : [];
        $messages = $this->extractMessages($responseBlock['messages'] ?? null);
        $success = (bool) ($responseBlock['success'] ?? false);

        // Regla 37: operador logístico (zona extendida) no admite seguro -> reintentar 1 vez sin seguro
        if ($applyInsurance && ! $isInsuranceFallback && ! $success && $this->hasMessageCode($messages, '37')) {
            return $this->requestQuotation(
                $baseUrl,
                $env,
                $config,
                $destZip,
                $destColony,
                $variant,
                $shipments,
                $billableWeight,
                false,
                0.0,
                true
            );
        }

        $data = is_array($responseBlock['data'] ?? null) ? $responseBlock['data'] : [];
        $quotations = is_array($data['quotations'] ?? null) ? $data['quotations'] : [];

        if (! $response->successful() || ! $success || $quotations === []) {
            $errorCode = $this->firstErrorCode($messages) ?? ($response->successful() ? 'EMPTY_QUOTATION' : ('HTTP_' . $response->status()));
            $friendlyMessage = $this->formatApiError($messages, $variant);

            Log::warning('Paquetexpress getQuotation error', [
                'env' => $env,
                'http_status' => $response->status(),
                'dest_zip' => $destZip,
                'dest_colony' => $destColony,
                'variant' => $variant,
                'error_code' => $errorCode,
                'messages' => $messages,
            ]);

            return [
                'valid' => false,
                'error_code' => $errorCode,
                'message' => $friendlyMessage,
                'api_messages' => $messages,
            ];
        }

        $quotation = $this->selectStandardQuotation($quotations);
        $amount = is_array($quotation['amount'] ?? null) ? $quotation['amount'] : [];
        $cost = round((float) ($amount['totalAmnt'] ?? 0.0), 2);

        if ($cost <= 0.0) {
            return [
                'valid' => false,
                'error_code' => 'INVALID_AMOUNT',
                'message' => 'Paquetexpress devolvió una tarifa inválida para este Código Postal. Intenta nuevamente o contáctanos.',
            ];
        }

        $isExtendedZone = $this->isExtendedZone($messages);
        $destMeta = is_array($data['clientAddrDest'] ?? null) ? $data['clientAddrDest'] : [];
        $origMeta = is_array($data['clientAddrOrig'] ?? null) ? $data['clientAddrOrig'] : [];
        $branchDest = trim((string) ($destMeta['branch'] ?? ''));
        $zoneDest = trim((string) ($destMeta['zone'] ?? ''));
        $zoneParts = array_filter([
            $branchDest !== '' ? "Sucursal {$branchDest}" : '',
            $zoneDest,
        ]);
        $zoneLabel = $zoneParts !== [] ? implode(' — ', $zoneParts) : "C.P. {$destZip}";
        if ($isExtendedZone) {
            $zoneLabel .= ' (Zona Extendida)';
        }

        $estimatedDays = $this->formatEstimatedDays($quotation);
        $firstShipment = is_array($quotation['shipmentDetail']['shipments'][0] ?? null)
            ? $quotation['shipmentDetail']['shipments'][0]
            : [];
        $insuranceAmt = round((float) ($quotation['services']['invTypeAmt'] ?? 0.0), 2);

        $noticeParts = ['Tarifa oficial Paquetexpress Standard (incluye impuestos de paquetería).'];
        if ($applyInsurance) {
            $noticeParts[] = 'Incluye seguro de cobertura amplia por el valor de tu pedido.';
        } elseif ($isInsuranceFallback) {
            $noticeParts[] = 'El operador logístico de esta zona no permite seguro adicional; se cotizó sin seguro.';
        }
        if ($isExtendedZone) {
            $noticeParts[] = 'Destino clasificado como Zona Extendida.';
        }

        return [
            'valid' => true,
            'postal_code' => $destZip,
            'delivery_variant' => $variant,
            'carrier' => 'Paquetexpress',
            'service_id' => (string) ($quotation['id'] ?? 'STD-T'),
            'service_name' => (string) ($quotation['serviceName'] ?? 'Standard'),
            'zone_label' => $zoneLabel,
            'billable_weight_kg' => round($billableWeight, 2),
            'cost' => $cost,
            'formatted_cost' => '$' . number_format($cost, 2, '.', ',') . ' MXN',
            'tax_included' => true,
            'estimated_days' => $estimatedDays,
            'promise_date' => $quotation['promiseDate'] ?? null,
            'is_simulated' => false,
            'environment' => $env,
            'extended_zone' => $isExtendedZone,
            'insurance_applied' => $applyInsurance,
            'declared_value' => $applyInsurance ? $declaredValue : 0.0,
            'notice' => implode(' ', $noticeParts),
            'breakdown' => [
                'freight' => round((float) ($amount['shpAmnt'] ?? 0.0), 2),
                'discount' => round((float) ($amount['discAmnt'] ?? 0.0), 2),
                'services' => round((float) ($amount['srvcAmnt'] ?? 0.0), 2),
                'insurance' => $insuranceAmt,
                'subtotal' => round((float) ($amount['subTotlAmnt'] ?? 0.0), 2),
                'tax' => round((float) ($amount['taxAmnt'] ?? 0.0), 2),
                'tax_retention' => round((float) ($amount['taxRetAmnt'] ?? 0.0), 2),
                'total' => $cost,
                'slab_no' => $firstShipment['slabNo'] ?? null,
                'branch_orig' => $origMeta['branch'] ?? null,
                'branch_dest' => $destMeta['branch'] ?? null,
                'agreement' => ($firstShipment['convenio'] ?? null) === 'Y',
                'latency' => $responseBlock['time'] ?? null,
            ],
        ];
    }

    /**
     * Normaliza, agrupa y consolida líneas de envío a máximo 6 bultos (límite API código 15).
     *
     * @param  array<int, array<string, float|int>>  $packages
     * @return array<int, array<string, int|float|string>>
     */
    private function buildShipmentsPayload(array $packages): array
    {
        if ($packages === []) {
            $packages = [[
                'quantity' => 1,
                'weight_kg' => self::DEFAULT_WEIGHT_KG,
                'length_cm' => self::DEFAULT_LENGTH_CM,
                'width_cm' => self::DEFAULT_WIDTH_CM,
                'height_cm' => self::DEFAULT_HEIGHT_CM,
            ]];
        }

        $grouped = [];

        foreach ($packages as $pkg) {
            $qty = max(1, (int) ($pkg['quantity'] ?? 1));
            $weight = round((float) ($pkg['weight_kg'] ?? 0) > 0 ? (float) $pkg['weight_kg'] : self::DEFAULT_WEIGHT_KG, 3);
            $length = round((float) ($pkg['length_cm'] ?? 0) > 0 ? (float) $pkg['length_cm'] : self::DEFAULT_LENGTH_CM, 1);
            $width = round((float) ($pkg['width_cm'] ?? 0) > 0 ? (float) $pkg['width_cm'] : self::DEFAULT_WIDTH_CM, 1);
            $height = round((float) ($pkg['height_cm'] ?? 0) > 0 ? (float) $pkg['height_cm'] : self::DEFAULT_HEIGHT_CM, 1);

            $shpCode = $this->resolveShpCode($weight, $length, $width, $height);
            $key = "{$shpCode}|{$weight}|{$length}|{$width}|{$height}";

            if (isset($grouped[$key])) {
                $grouped[$key]['quantity'] += $qty;
            } else {
                $grouped[$key] = [
                    'quantity' => $qty,
                    'shpCode' => $shpCode,
                    'weight' => $weight,
                    'longShip' => $length,
                    'widthShip' => $width,
                    'highShip' => $height,
                ];
            }
        }

        $lines = array_values($grouped);

        if (count($lines) > self::MAX_SHIPMENT_LINES) {
            $kept = array_slice($lines, 0, self::MAX_SHIPMENT_LINES - 1);
            $overflow = array_slice($lines, self::MAX_SHIPMENT_LINES - 1);

            $totalWeight = 0.0;
            $maxLength = 1.0;
            $maxWidth = 1.0;
            $maxHeight = 1.0;
            $totalVolumeCm3 = 0.0;

            foreach ($overflow as $line) {
                $qty = (int) $line['quantity'];
                $totalWeight += ((float) $line['weight']) * $qty;
                $maxLength = max($maxLength, (float) $line['longShip']);
                $maxWidth = max($maxWidth, (float) $line['widthShip']);
                $maxHeight = max($maxHeight, (float) $line['highShip']);
                $totalVolumeCm3 += ((float) $line['longShip'] * (float) $line['widthShip'] * (float) $line['highShip']) * $qty;
            }

            $baseArea = max(1.0, $maxLength * $maxWidth);
            $consolidatedHeight = round(max($maxHeight, ceil($totalVolumeCm3 / $baseArea)), 1);
            $consolidatedWeight = round($totalWeight, 3);

            $kept[] = [
                'quantity' => 1,
                'shpCode' => $this->resolveShpCode($consolidatedWeight, $maxLength, $maxWidth, $consolidatedHeight),
                'weight' => $consolidatedWeight,
                'longShip' => $maxLength,
                'widthShip' => $maxWidth,
                'highShip' => $consolidatedHeight,
            ];

            $lines = $kept;
        }

        $payload = [];
        foreach ($lines as $idx => $line) {
            $payload[] = [
                'sequence' => $idx + 1,
                'quantity' => (int) $line['quantity'],
                'shpCode' => (string) $line['shpCode'],
                'weight' => (float) $line['weight'],
                'longShip' => (float) $line['longShip'],
                'widthShip' => (float) $line['widthShip'],
                'highShip' => (float) $line['highShip'],
            ];
        }

        return $payload;
    }

    private function resolveShpCode(float $weightKg, float $lengthCm, float $widthCm, float $heightCm): string
    {
        $volumeM3 = ($lengthCm * $widthCm * $heightCm) / 1_000_000.0;
        $isHeavy = $weightKg >= self::HEAVY_WEIGHT_THRESHOLD_KG || $volumeM3 >= self::HEAVY_VOLUME_THRESHOLD_M3;

        $code = $isHeavy
            ? (string) config('services.paquetexpress.heavy_shp_code', '2')
            : (string) config('services.paquetexpress.default_shp_code', '2');

        return trim($code) !== '' ? trim($code) : '2';
    }

    /**
     * @param  array<int, array<string, float|int>>  $packages
     */
    private function calculateBillableWeight(array $packages): float
    {
        if ($packages === []) {
            return self::DEFAULT_WEIGHT_KG;
        }

        $totalPhysical = 0.0;
        $totalVolumetric = 0.0;

        foreach ($packages as $pkg) {
            $qty = max(1, (int) ($pkg['quantity'] ?? 1));
            $weight = (float) ($pkg['weight_kg'] ?? 0);
            $length = (float) ($pkg['length_cm'] ?? 0);
            $width = (float) ($pkg['width_cm'] ?? 0);
            $height = (float) ($pkg['height_cm'] ?? 0);

            $unitPhysical = $weight > 0 ? $weight : self::DEFAULT_WEIGHT_KG;
            $l = $length > 0 ? $length : self::DEFAULT_LENGTH_CM;
            $w = $width > 0 ? $width : self::DEFAULT_WIDTH_CM;
            $h = $height > 0 ? $height : self::DEFAULT_HEIGHT_CM;

            $totalPhysical += $unitPhysical * $qty;
            $totalVolumetric += (($l * $w * $h) / 5000.0) * $qty;
        }

        return max(1.0, $totalPhysical, $totalVolumetric);
    }

    /**
     * @param  array<int, array<string, mixed>>  $quotations
     * @return array<string, mixed>
     */
    private function selectStandardQuotation(array $quotations): array
    {
        foreach ($quotations as $quote) {
            if (! is_array($quote)) {
                continue;
            }
            if (($quote['id'] ?? null) === 'STD-T' || ($quote['serviceType'] ?? null) === 'ST') {
                return $quote;
            }
        }

        return is_array($quotations[0] ?? null) ? $quotations[0] : [];
    }

    /**
     * @return array<int, array{code: string, description: string, type: string}>
     */
    private function extractMessages(mixed $rawMessages): array
    {
        if (! is_array($rawMessages)) {
            return [];
        }

        $result = [];
        foreach ($rawMessages as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $result[] = [
                'code' => trim((string) ($msg['code'] ?? '')),
                'description' => trim((string) ($msg['description'] ?? '')),
                'type' => strtoupper(trim((string) ($msg['typeError'] ?? ''))),
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, array{code: string, description: string, type: string}>  $messages
     */
    private function hasMessageCode(array $messages, string $code): bool
    {
        foreach ($messages as $msg) {
            if ($msg['code'] === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{code: string, description: string, type: string}>  $messages
     */
    private function firstErrorCode(array $messages): ?string
    {
        foreach ($messages as $msg) {
            if ($msg['code'] !== '' && $msg['type'] !== 'INFO') {
                return $msg['code'];
            }
        }

        return $messages[0]['code'] ?? null;
    }

    /**
     * @param  array<int, array{code: string, description: string, type: string}>  $messages
     */
    private function isExtendedZone(array $messages): bool
    {
        foreach ($messages as $msg) {
            if ($msg['code'] === '43') {
                return true;
            }
            if (str_contains(mb_strtoupper($msg['description']), 'ZONA EXTENDIDA')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{code: string, description: string, type: string}>  $messages
     */
    private function formatApiError(array $messages, string $variant): string
    {
        if ($this->hasMessageCode($messages, '44') || $this->hasMessageCode($messages, '45')) {
            return 'Paquetexpress no tiene cobertura o el Código Postal destino no es válido. Verifica los 5 dígitos o contáctanos por WhatsApp.';
        }

        if ($this->hasMessageCode($messages, '46')) {
            return 'Este Código Postal pertenece a zona extendida y Paquetexpress no permite entrega Ocurre ahí. Selecciona Envío a Domicilio para cotizar.';
        }

        if ($this->hasMessageCode($messages, '42')) {
            return 'Por el peso o volumen de tu pedido (carga pesada), Paquetexpress no permite envío directo a esta zona extendida. Contáctanos por WhatsApp para cotizar entrega en la sucursal más cercana.';
        }

        if ($this->hasMessageCode($messages, '23')) {
            return 'El peso del paquete excede el máximo permitido por el cotizador automático. Contáctanos por WhatsApp para cotización especial.';
        }

        if ($this->hasMessageCode($messages, '7') || $this->hasMessageCode($messages, '8')) {
            return 'No se pudo ubicar la colonia o sucursal para este Código Postal. Verifica el C.P. o ingresa tu colonia exacta.';
        }

        if ($this->hasMessageCode($messages, '5')) {
            return 'La dirección de origen en Paquetexpress requiere configuración en el convenio. Intenta más tarde o contáctanos.';
        }

        if (
            $this->hasMessageCode($messages, '1')
            || $this->hasMessageCode($messages, '2')
            || $this->hasMessageCode($messages, '34')
            || $this->hasMessageCode($messages, '35')
        ) {
            return 'Error de autenticación con el cotizador de Paquetexpress. Verifica las credenciales configuradas.';
        }

        foreach ($messages as $msg) {
            if ($msg['description'] !== '' && $msg['type'] !== 'INFO') {
                return 'Paquetexpress indicó: ' . $msg['description'];
            }
        }

        return $variant === 'ocurre'
            ? 'No fue posible cotizar Servicio Ocurre para este Código Postal en este momento.'
            : 'No fue posible cotizar el envío para ese Código Postal en este momento.';
    }

    /**
     * @param  array<string, mixed>  $quotation
     */
    private function formatEstimatedDays(array $quotation): string
    {
        $days = (int) ($quotation['promiseDateDaysQty'] ?? 0);
        $promiseDate = trim((string) ($quotation['promiseDate'] ?? ''));
        $info = trim((string) ($quotation['serviceInfoDescr'] ?? ''));

        if ($days > 0) {
            $label = $days === 1 ? '1 día hábil' : "{$days} días hábiles";

            return $promiseDate !== '' ? "{$label} (estimado: {$promiseDate})" : $label;
        }

        return $info !== '' ? $info : '2 a 5 días hábiles';
    }
}
