<?php

namespace App\Services\Shipping;

use App\Contracts\ShippingLabelProvider;
use App\Models\Order;
use App\Services\CompanySettingService;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Integración RAD de Paquetexpress: Login JWT (30s), Carta Porte/Guía, PDF Hoja Carta,
 * Cancelación y Orden de Recolección (RAD).
 */
class PaquetexpressShipmentService implements ShippingLabelProvider
{
    private const LOGIN_ENDPOINT = '/RadRestFul/api/rad/loginv1/login';

    private const CREATE_GUIA_ENDPOINT = '/RadRestFul/api/rad/v1/guia';

    private const CANCEL_GUIA_ENDPOINT = '/RadRestFul/api/rad/v1/cancelguia';

    private const ORDER_PICKUP_ENDPOINT = '/RadRestFul/api/rad/v1/order';

    private const PDF_REPORT_ENDPOINT = '/wsReportPaquetexpress/GenCartaPorte';

    private const TRACKING_HISTORY_ENDPOINT = '/ptxws/rest/api/v3/guia/historico';

    /** @var array<string, string> */
    public const PACKAGING_OPTIONS = [
        'PACKETS' => 'Caja (PACKETS)',
        'PAQUETE' => 'Paquete',
        'TARIMA' => 'Tarima',
        'PALLET' => 'Pallet',
        'HUACAL' => 'Huacal',
        'PIEZA' => 'Pieza',
        'BULTO' => 'Bulto',
        'ATADO' => 'Atado',
        'BOLSA' => 'Bolsa',
    ];

    public function __construct(
        private readonly CompanySettingService $settingService,
    ) {}

    /**
     * Separa de forma segura calle y número exterior a partir de una cadena combinada.
     *
     * @return array{street: string, ext_number: string}
     */
    public static function splitStreetAndNumber(?string $rawAddress): array
    {
        $clean = trim((string) $rawAddress);
        if ($clean === '') {
            return ['street' => '', 'ext_number' => 'S/N'];
        }

        // Busca patrones como "Calle Hidalgo #2020", "Av. Juárez No. 123-A", "Madero 45 B", "Calle X S/N"
        if (preg_match('/^(.*?)\s+(?:#|no\.?|núm\.?|num\.?|n°)?\s*(\d+[a-zA-Z0-9\-\/]*|s\/n)\s*$/iu', $clean, $matches)) {
            $street = trim($matches[1], " ,.-");
            $number = mb_strtoupper(trim($matches[2]));

            if ($street !== '') {
                return [
                    'street' => $street,
                    'ext_number' => $number,
                ];
            }
        }

        return [
            'street' => $clean,
            'ext_number' => 'S/N',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function testRadLogin(?string $envOverride = null): array
    {
        $config = $this->settingService->getPaquetexpressConfig();
        [$env, $baseUrl] = $this->resolveEnvironment($config, $envOverride);

        if (! $config['has_rad_credentials']) {
            return [
                'ok' => false,
                'env' => $env,
                'error_code' => 'MISSING_CREDENTIALS',
                'message' => 'Las credenciales RAD de Paquetexpress no están configuradas en el servidor (.env).',
            ];
        }

        $auth = $this->authenticate($config, $baseUrl, $env);
        if (! $auth['ok']) {
            return $auth;
        }

        return [
            'ok' => true,
            'env' => $env,
            'base_url' => $baseUrl,
            'latency' => $auth['latency'] ?? null,
            'message' => 'Autenticación RAD exitosa (' . strtoupper($env) . '). Token JWT recibido (vigencia 30 s).',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createShipment(Order $order, array $payload = []): array
    {
        if ($order->isPickup()) {
            return [
                'ok' => false,
                'error_code' => 'INVALID_DELIVERY_METHOD',
                'message' => 'No se puede generar guía de paquetería para un pedido de recolección en mostrador.',
            ];
        }

        $config = $this->settingService->getPaquetexpressConfig();
        [$env, $baseUrl] = $this->resolveEnvironment($config, $payload['env'] ?? null);

        if (! $config['has_rad_credentials']) {
            return [
                'ok' => false,
                'error_code' => 'MISSING_CREDENTIALS',
                'message' => 'Las credenciales RAD de Paquetexpress no están configuradas en el servidor (.env).',
            ];
        }

        $auth = $this->authenticate($config, $baseUrl, $env);
        if (! $auth['ok']) {
            return $auth;
        }

        $deliveryVariant = $order->deliveryVariant() === 'ocurre' ? 'ocurre' : 'domicilio';
        $destInput = is_array($payload['destination'] ?? null) ? $payload['destination'] : [];
        $parsedAddress = self::splitStreetAndNumber((string) ($destInput['street'] ?? $order->shipping_address ?? ''));

        $destStreet = $this->cleanText($destInput['street'] ?? $parsedAddress['street'], 80);
        if ($destStreet === '') {
            $destStreet = $this->cleanText($order->shipping_address, 80);
        }

        $destExtNumber = $this->cleanText($destInput['ext_number'] ?? $parsedAddress['ext_number'], 15);
        if ($destExtNumber === '') {
            $destExtNumber = 'S/N';
        }

        $destColony = $this->cleanText($destInput['neighborhood'] ?? $order->shipping_neighborhood, 60) ?: 'CENTRO';
        $destCity = $this->cleanText($destInput['city'] ?? $order->shipping_city, 60) ?: ' ';
        $destState = $this->cleanText($destInput['state'] ?? $order->shipping_state, 60) ?: ' ';
        $destZip = preg_replace('/\D+/', '', (string) ($destInput['postal_code'] ?? $order->shipping_postal_code)) ?? '';
        $destPhone = $this->sanitizePhone($destInput['phone'] ?? $order->customer_phone);
        $destName = $this->cleanText($destInput['contact_name'] ?? $order->customer_name, 100) ?: 'DESTINATARIO';
        $destEmail = trim((string) ($destInput['email'] ?? $order->customer_email)) ?: 'sin-correo@jc-autopartes.com';
        $comments = $this->cleanText($destInput['notes'] ?? $order->shipping_notes ?? '', 200);

        $packagesInput = is_array($payload['packages'] ?? null) ? $payload['packages'] : [];
        $srvcItems = $this->buildGuideItemsPayload($packagesInput, $config);

        if ($srvcItems === []) {
            return [
                'ok' => false,
                'error_code' => 'EMPTY_PACKAGES',
                'message' => 'Agrega al menos un bulto con peso y medidas para emitir la guía.',
            ];
        }

        $declaredValue = round(max(0.0, (float) ($payload['declared_value'] ?? 0.0)), 2);
        $insuranceEnabled = filter_var($payload['insurance_enabled'] ?? false, FILTER_VALIDATE_BOOL);
        $applyInsurance = $insuranceEnabled && $declaredValue > 0.0;

        $listSrvcItemDTO = [];
        if ($deliveryVariant !== 'ocurre') {
            $listSrvcItemDTO[] = [
                'srvcId' => 'EAD',
                'value1' => '',
            ];
        }
        $listSrvcItemDTO[] = [
            'srvcId' => 'RAD',
            'value1' => '',
        ];
        if ($applyInsurance) {
            $listSrvcItemDTO[] = [
                'srvcId' => 'INV',
                'value1' => number_format($declaredValue, 2, '.', ''),
            ];
        }

        $requestBody = [
            'header' => [
                'security' => [
                    'user' => $config['rad_user'],
                    'type' => 0,
                    'token' => $auth['token'],
                ],
                'device' => [
                    'appName' => 'Customer',
                    'type' => 'Web',
                    'ip' => '',
                    'idDevice' => '',
                ],
                'target' => null,
                'output' => null,
                'language' => null,
            ],
            'body' => [
                'request' => [
                    'data' => [
                        [
                            'billRad' => 'REQUEST',
                            'billClntId' => (string) $config['client_id'],
                            'pymtMode' => 'PAID',
                            'pymtType' => 'C',
                            'comt' => $comments !== '' ? $comments : 'Refacciones automotrices',
                            'radGuiaAddrDTOList' => [
                                [
                                    'addrLin1' => 'MEXICO',
                                    'addrLin3' => $config['origin_state'],
                                    'addrLin4' => $config['origin_city'],
                                    'addrLin5' => $config['origin_city'],
                                    'addrLin6' => $config['origin_colony'],
                                    'zipCode' => $config['origin_zip'],
                                    'strtName' => $config['origin_street'],
                                    'drnr' => $config['origin_ext_number'],
                                    'phno1' => $config['origin_phone'],
                                    'mbno' => $config['origin_phone'],
                                    'clntName' => $config['origin_name'],
                                    'email' => $config['origin_email'],
                                    'contacto' => $this->cleanText($config['origin_name'], 50),
                                    'addrType' => 'ORIGIN',
                                ],
                                [
                                    'addrLin1' => 'MEXICO',
                                    'addrLin3' => $destState,
                                    'addrLin4' => $destCity,
                                    'addrLin5' => $destCity,
                                    'addrLin6' => $destColony,
                                    'zipCode' => $destZip,
                                    'strtName' => $destStreet,
                                    'drnr' => $destExtNumber,
                                    'phno1' => $destPhone,
                                    'mbno' => $destPhone,
                                    'clntName' => $destName,
                                    'email' => $destEmail,
                                    'contacto' => $this->cleanText($destName, 50),
                                    'addrType' => 'DESTINATION',
                                ],
                            ],
                            'radSrvcItemDTOList' => $srvcItems,
                            'listSrvcItemDTO' => $listSrvcItemDTO,
                            'typeSrvcId' => 'STD-T',
                            'listRefs' => [
                                [
                                    'grGuiaRefr' => (string) $order->order_number,
                                ],
                            ],
                        ],
                    ],
                    'objectDTO' => null,
                ],
                'response' => null,
            ],
        ];

        $url = $baseUrl . self::CREATE_GUIA_ENDPOINT;

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->acceptJson()
                ->asJson()
                ->post($url, $requestBody);
        } catch (ConnectionException $e) {
            Log::warning('Paquetexpress createGuia connection error', [
                'env' => $env,
                'order_number' => $order->order_number,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Paquetexpress para generar la guía. Intenta nuevamente.',
            ];
        } catch (Throwable $e) {
            Log::warning('Paquetexpress createGuia unexpected error', [
                'env' => $env,
                'order_number' => $order->order_number,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'HTTP_ERROR',
                'message' => 'Error inesperado al generar la guía en Paquetexpress.',
            ];
        }

        $json = $response->json();
        $resBlock = is_array($json) ? ($json['body']['response'] ?? []) : [];
        $messages = $this->extractMessages($resBlock['messages'] ?? null);
        $trackingNumber = trim((string) ($resBlock['data'] ?? ''));

        if (! $response->successful() || empty($resBlock['success']) || $trackingNumber === '') {
            $errorMsg = $this->formatApiError($messages, 'No fue posible generar la guía en Paquetexpress.');

            Log::warning('Paquetexpress createGuia error', [
                'env' => $env,
                'http_status' => $response->status(),
                'order_number' => $order->order_number,
                'messages' => $messages,
            ]);

            return [
                'ok' => false,
                'error_code' => $messages[0]['code'] ?? ('HTTP_' . $response->status()),
                'message' => $errorMsg,
                'api_messages' => $messages,
            ];
        }

        $rawObjectDto = trim((string) ($resBlock['objectDTO'] ?? ''));
        $folioLetterPorte = preg_replace('/^folioLetterPorte\s*:\s*/i', '', $rawObjectDto) ?? $rawObjectDto;
        $additionalData = is_array($resBlock['additionalData'] ?? null) ? $resBlock['additionalData'] : [];
        $totalPackages = array_sum(array_map(fn (array $item) => max(1, (int) $item['qunt']), $srvcItems));

        return [
            'ok' => true,
            'env' => $env,
            'tracking_number' => $trackingNumber,
            'folio_letter_porte' => trim($folioLetterPorte),
            'delivery_variant' => $deliveryVariant,
            'insurance_applied' => $applyInsurance,
            'declared_value' => $applyInsurance ? $declaredValue : 0.0,
            'packages_count' => $totalPackages,
            'packages' => $srvcItems,
            'additional_data' => [
                'credit_amount' => isset($additionalData['creditAmnt']) ? (float) $additionalData['creditAmnt'] : null,
                'subtotal_amount' => isset($additionalData['subTotlAmnt']) ? (float) $additionalData['subTotlAmnt'] : null,
                'total_amount' => isset($additionalData['totalAmnt']) ? (float) $additionalData['totalAmnt'] : null,
            ],
            'latency' => $resBlock['time'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function downloadLabelPdf(string $trackingNumber, ?string $envOverride = null): array
    {
        $cleanTracking = preg_replace('/[^A-Za-z0-9\-]/', '', trim($trackingNumber)) ?? '';
        if ($cleanTracking === '') {
            return [
                'ok' => false,
                'error_code' => 'INVALID_TRACKING',
                'message' => 'Número de rastreo inválido para descargar la Carta Porte.',
            ];
        }

        $config = $this->settingService->getPaquetexpressConfig();
        [$env, $baseUrl] = $this->resolveEnvironment($config, $envOverride);

        // Formato Hoja Carta (sin parámetro measure=4x6)
        $url = $baseUrl . self::PDF_REPORT_ENDPOINT . '?trackingNoGen=' . urlencode($cleanTracking);

        try {
            $response = Http::timeout((int) $config['timeout'])->get($url);
        } catch (Throwable $e) {
            Log::warning('Paquetexpress PDF download error', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Paquetexpress para descargar el PDF de la Carta Porte.',
            ];
        }

        $body = $response->body();
        $contentType = strtolower((string) $response->header('Content-Type', ''));
        $isPdf = str_starts_with($body, '%PDF') || str_contains($contentType, 'application/pdf');

        if (! $response->successful() || $body === '' || ! $isPdf) {
            Log::warning('Paquetexpress PDF invalid response', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'http_status' => $response->status(),
                'content_type' => $contentType,
            ]);

            return [
                'ok' => false,
                'error_code' => 'PDF_ERROR',
                'message' => 'Paquetexpress no devolvió un PDF válido para esta guía. Intenta nuevamente en unos momentos.',
            ];
        }

        $safeTrackingFilename = preg_replace('/[^A-Za-z0-9._-]/', '', $cleanTracking) ?: 'guia';

        return [
            'ok' => true,
            'env' => $env,
            'content' => $body,
            'filename' => "CartaPorte-{$safeTrackingFilename}.pdf",
            'content_type' => 'application/pdf',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelShipment(string $trackingNumber, ?string $envOverride = null): array
    {
        $cleanTracking = trim($trackingNumber);
        if ($cleanTracking === '') {
            return [
                'ok' => false,
                'error_code' => 'INVALID_TRACKING',
                'message' => 'No se encontró número de rastreo para cancelar.',
            ];
        }

        $config = $this->settingService->getPaquetexpressConfig();
        [$env, $baseUrl] = $this->resolveEnvironment($config, $envOverride);

        if (! $config['has_rad_credentials']) {
            return [
                'ok' => false,
                'error_code' => 'MISSING_CREDENTIALS',
                'message' => 'Las credenciales RAD de Paquetexpress no están configuradas en el servidor (.env).',
            ];
        }

        $auth = $this->authenticate($config, $baseUrl, $env);
        if (! $auth['ok']) {
            return $auth;
        }

        $url = $baseUrl . self::CANCEL_GUIA_ENDPOINT;
        $requestBody = [
            'header' => [
                'security' => [
                    'user' => $config['rad_user'],
                    'token' => $auth['token'],
                ],
            ],
            'body' => [
                'request' => [
                    'data' => [$cleanTracking],
                ],
            ],
        ];

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->acceptJson()
                ->asJson()
                ->post($url, $requestBody);
        } catch (Throwable $e) {
            Log::warning('Paquetexpress cancelGuia error', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Paquetexpress para cancelar la guía.',
            ];
        }

        $json = $response->json();
        $resBlock = is_array($json) ? ($json['body']['response'] ?? []) : [];
        $messages = $this->extractMessages($resBlock['messages'] ?? null);

        if (! $response->successful() || empty($resBlock['success'])) {
            Log::warning('Paquetexpress cancelGuia rejected', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'http_status' => $response->status(),
                'messages' => $messages,
            ]);

            return [
                'ok' => false,
                'error_code' => $messages[0]['code'] ?? ('HTTP_' . $response->status()),
                'message' => $this->formatApiError($messages, 'No fue posible cancelar la guía en Paquetexpress (verifica que no haya sido recolectada).'),
                'api_messages' => $messages,
            ];
        }

        return [
            'ok' => true,
            'env' => $env,
            'message' => trim((string) ($resBlock['data'] ?? 'Cancelación exitosa')),
            'latency' => $resBlock['time'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function schedulePickup(string $trackingNumber, int $packageCount, array $options = []): array
    {
        $cleanTracking = trim($trackingNumber);
        if ($cleanTracking === '') {
            return [
                'ok' => false,
                'error_code' => 'INVALID_TRACKING',
                'message' => 'No se encontró número de rastreo para programar la recolección.',
            ];
        }

        $config = $this->settingService->getPaquetexpressConfig();
        [$env, $baseUrl] = $this->resolveEnvironment($config, $options['env'] ?? null);

        if (! $config['has_rad_credentials']) {
            return [
                'ok' => false,
                'error_code' => 'MISSING_CREDENTIALS',
                'message' => 'Las credenciales RAD de Paquetexpress no están configuradas en el servidor (.env).',
            ];
        }

        $pickupDate = trim((string) ($options['pickup_date'] ?? now('America/Mexico_City')->format('Y-m-d')));
        $hourFrom = trim((string) ($options['hour_from'] ?? '11:00'));
        $hourTo = trim((string) ($options['hour_to'] ?? '14:00'));

        $nowMx = now('America/Mexico_City');
        $pickupStart = Carbon::createFromFormat('Y-m-d H:i', "{$pickupDate} {$hourFrom}", 'America/Mexico_City');
        $pickupEnd = Carbon::createFromFormat('Y-m-d H:i', "{$pickupDate} {$hourTo}", 'America/Mexico_City');

        if ($pickupEnd->lessThanOrEqualTo($nowMx->copy()->addMinutes(5))) {
            return [
                'ok' => false,
                'error_code' => 'PAST_PICKUP_WINDOW',
                'message' => 'El horario de recolección seleccionado ya pasó o está por vencer. Elige una hora posterior o la fecha de mañana.',
            ];
        }

        if ($pickupStart->lessThanOrEqualTo($nowMx)) {
            $effectivePlanDate = $nowMx->copy()->addMinutes(2);
            $effectiveHourFrom = $effectivePlanDate->format('H:i');
        } else {
            $effectivePlanDate = $pickupStart;
            $effectiveHourFrom = $hourFrom;
        }

        $auth = $this->authenticate($config, $baseUrl, $env);
        if (! $auth['ok']) {
            return $auth;
        }

        $planCollDateMs = $effectivePlanDate->getTimestampMs();
        $hourFromMs = $this->timeToMilliseconds($effectiveHourFrom);
        $hourToMs = $this->timeToMilliseconds($hourTo);

        $url = $baseUrl . self::ORDER_PICKUP_ENDPOINT;
        $requestBody = [
            'header' => [
                'security' => [
                    'user' => $config['rad_user'],
                    'password' => null,
                    'type' => 0,
                    'token' => $auth['token'],
                ],
                'device' => null,
                'target' => null,
                'output' => null,
                'language' => null,
            ],
            'body' => [
                'request' => [
                    'data' => [
                        [
                            'numbPack' => (string) max(1, $packageCount),
                            'planCollDate' => $planCollDateMs,
                            'hourFrom' => $hourFromMs,
                            'hourTo' => $hourToMs,
                            'guiaNo' => $cleanTracking,
                            'radGuiaAddrDTOList' => [],
                        ],
                    ],
                ],
            ],
        ];

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->acceptJson()
                ->asJson()
                ->post($url, $requestBody);
        } catch (Throwable $e) {
            Log::warning('Paquetexpress schedulePickup error', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Paquetexpress para programar la recolección.',
            ];
        }

        $json = $response->json();
        $resBlock = is_array($json) ? ($json['body']['response'] ?? []) : [];
        $messages = $this->extractMessages($resBlock['messages'] ?? null);
        $pickupOrder = trim((string) ($resBlock['data'] ?? ''));

        if (! $response->successful() || empty($resBlock['success']) || $pickupOrder === '') {
            Log::warning('Paquetexpress schedulePickup rejected', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'http_status' => $response->status(),
                'messages' => $messages,
            ]);

            return [
                'ok' => false,
                'error_code' => $messages[0]['code'] ?? ('HTTP_' . $response->status()),
                'message' => $this->formatApiError($messages, 'No fue posible programar la orden de recolección en Paquetexpress.'),
                'api_messages' => $messages,
            ];
        }

        return [
            'ok' => true,
            'env' => $env,
            'pickup_order_number' => $pickupOrder,
            'pickup_date' => $pickupDate,
            'hour_from' => $effectiveHourFrom,
            'hour_to' => $hourTo,
            'latency' => $resBlock['time'] ?? null,
        ];
    }

    /**
     * Consulta la trazabilidad completa de un envío vía Paquetexpress Tracking v3.
     * Usa PAQUETEXPRESS_TRACKING_TOKEN si existe; en caso contrario cae al JWT de login RAD.
     *
     * @return array<string, mixed>
     */
    public function fetchTrackingHistory(string $trackingNumber, ?string $envOverride = null, bool $forceRefresh = false): array
    {
        $cleanTracking = preg_replace('/[^A-Za-z0-9\-]/', '', trim($trackingNumber)) ?? '';
        if ($cleanTracking === '') {
            return [
                'ok' => false,
                'error_code' => 'INVALID_TRACKING',
                'message' => 'Número de rastreo inválido para consultar trazabilidad.',
            ];
        }

        $config = $this->settingService->getPaquetexpressConfig();
        [$env, $baseUrl] = $this->resolveEnvironment($config, $envOverride);
        $cacheTtl = (int) ($config['tracking_cache_ttl'] ?? 300);
        $cacheKey = "pqx_tracking_v3:{$env}:{$cleanTracking}";

        if (! $forceRefresh && $cacheTtl > 0) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && ! empty($cached['ok'])) {
                $cached['from_cache'] = true;

                return $cached;
            }
        }

        $token = trim((string) ($config['tracking_token'] ?? ''));
        $authMode = 'dedicated_token';

        if ($token === '') {
            if (! $config['has_rad_credentials']) {
                return [
                    'ok' => false,
                    'error_code' => 'MISSING_CREDENTIALS',
                    'message' => 'Configura PAQUETEXPRESS_TRACKING_TOKEN (o las credenciales RAD) en .env para consultar el rastreo.',
                ];
            }

            $auth = $this->authenticate($config, $baseUrl, $env);
            if (! $auth['ok']) {
                return $auth;
            }

            $token = (string) $auth['token'];
            $authMode = 'rad_login_jwt';
        }

        $url = $baseUrl . self::TRACKING_HISTORY_ENDPOINT . '/' . rawurlencode($cleanTracking) . '/' . rawurlencode($token);

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->acceptJson()
                ->get($url);
        } catch (ConnectionException $e) {
            Log::warning('Paquetexpress tracking timeout/connection error', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Paquetexpress para consultar el rastreo. Intenta nuevamente.',
            ];
        } catch (Throwable $e) {
            Log::warning('Paquetexpress tracking unexpected error', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'HTTP_ERROR',
                'message' => 'Ocurrió un error inesperado al consultar la trazabilidad en Paquetexpress.',
            ];
        }

        $json = $response->json();
        $resBlock = is_array($json) ? ($json['body']['response'] ?? []) : [];
        $messages = $this->extractMessages($resBlock['messages'] ?? null);

        if (! $response->successful() || empty($resBlock['success'])) {
            Log::warning('Paquetexpress tracking rejected', [
                'env' => $env,
                'tracking_number' => $cleanTracking,
                'http_status' => $response->status(),
                'auth_mode' => $authMode,
                'messages' => $messages,
            ]);

            return [
                'ok' => false,
                'error_code' => $messages[0]['code'] ?? ('HTTP_' . $response->status()),
                'message' => $this->formatApiError($messages, 'Paquetexpress no devolvió información de rastreo para esta guía.'),
                'api_messages' => $messages,
            ];
        }

        $rawEvents = is_array($resBlock['data'] ?? null) ? $resBlock['data'] : [];
        $events = [];

        foreach ($rawEvents as $idx => $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $code = trim((string) ($raw['eventoId'] ?? ''));
            $rawStatus = isset($raw['status']) ? (string) $raw['status'] : null;
            $rawDesc = isset($raw['eventoDescripcion']) ? (string) $raw['eventoDescripcion'] : null;
            $meta = PaquetexpressTrackingCatalog::describeEvent($code, $rawStatus, $rawDesc);

            $epochMs = isset($raw['fechahora']) && is_numeric($raw['fechahora'])
                ? (int) $raw['fechahora']
                : 0;

            $events[] = [
                'seq' => $idx,
                'code' => $meta['code'],
                'label' => $meta['label'],
                'description' => $meta['description'],
                'category' => $meta['category'],
                'step' => $meta['step'],
                'public_visible' => $meta['public_visible'],
                'date' => $this->cleanText($raw['fecha'] ?? '', 80),
                'time' => $this->cleanText($raw['hora'] ?? '', 30),
                'branch' => $this->cleanText($raw['sucursal'] ?? '', 80),
                'origin_branch' => $this->cleanText($raw['sucursalOrigen'] ?? '', 40),
                'destination_branch' => $this->cleanText($raw['sucursalDestino'] ?? '', 40),
                'city' => $this->cleanText($raw['ciudadEvento'] ?? '', 120),
                'destination_city' => $this->cleanText($raw['ciudadDestino'] ?? '', 120),
                'promise_date' => $this->cleanText($raw['promesa'] ?? '', 80),
                'guide' => $this->cleanText($raw['guia'] ?? '', 60),
                'tracking_number' => $this->cleanText($raw['rastreo'] ?? $cleanTracking, 60),
                'reference' => $this->cleanText($raw['referencia'] ?? '', 80),
                'delivery_type' => $this->cleanText($raw['tipoEntrega'] ?? '', 30),
                'epoch_ms' => $epochMs,
            ];
        }

        // Ordenar más reciente primero para la línea de tiempo
        usort($events, static function (array $a, array $b): int {
            if ($a['epoch_ms'] === $b['epoch_ms']) {
                return $b['seq'] <=> $a['seq'];
            }

            return $b['epoch_ms'] <=> $a['epoch_ms'];
        });

        $summary = PaquetexpressTrackingCatalog::summarizeHistory($events);
        $nowMx = now('America/Mexico_City');

        $result = [
            'ok' => true,
            'env' => $env,
            'tracking_number' => $cleanTracking,
            'events' => array_map(static function (array $e): array {
                unset($e['seq']);

                return $e;
            }, $events),
            'summary' => $summary,
            'checked_at' => $nowMx->toIso8601String(),
            'checked_at_formatted' => $nowMx->format('d/m/Y H:i'),
            'latency' => $resBlock['time'] ?? null,
            'from_cache' => false,
            'auth_mode' => $authMode,
        ];

        if ($cacheTtl > 0) {
            Cache::put($cacheKey, $result, $cacheTtl);
        }

        return $result;
    }

    /**
     * Solicita un JWT fresco de 30 segundos en el endpoint RAD de Paquetexpress.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function authenticate(array $config, string $baseUrl, string $env): array
    {
        $url = $baseUrl . self::LOGIN_ENDPOINT;
        $payload = [
            'header' => [
                'security' => [
                    'user' => $config['rad_user'],
                    'password' => $config['rad_password_base64'],
                ],
            ],
        ];

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);
        } catch (Throwable $e) {
            Log::warning('Paquetexpress RAD login connection error', [
                'env' => $env,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar al servidor de autenticación RAD de Paquetexpress.',
            ];
        }

        $json = $response->json();
        $resBlock = is_array($json) ? ($json['body']['response'] ?? []) : [];
        $messages = $this->extractMessages($resBlock['messages'] ?? null);
        $token = trim((string) ($resBlock['data']['token'] ?? ''));

        if (! $response->successful() || empty($resBlock['success']) || $token === '') {
            Log::warning('Paquetexpress RAD login failed', [
                'env' => $env,
                'http_status' => $response->status(),
                'messages' => $messages,
            ]);

            return [
                'ok' => false,
                'error_code' => $messages[0]['code'] ?? 'AUTH_FAILED',
                'message' => $this->formatApiError($messages, 'No se pudo autenticar en RAD de Paquetexpress. Verifica usuario y contraseña Base64 en .env.'),
            ];
        }

        return [
            'ok' => true,
            'token' => $token,
            'latency' => $resBlock['time'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: string, 1: string}
     */
    private function resolveEnvironment(array $config, mixed $envOverride): array
    {
        $candidate = strtolower(trim((string) $envOverride));
        $env = in_array($candidate, [CompanySettingService::PAQUETEXPRESS_ENV_QA, CompanySettingService::PAQUETEXPRESS_ENV_PRODUCTION], true)
            ? $candidate
            : (string) $config['env'];

        $baseUrl = $env === CompanySettingService::PAQUETEXPRESS_ENV_PRODUCTION
            ? (string) config('services.paquetexpress.base_url_prod', 'https://cc.paquetexpress.com.mx')
            : (string) config('services.paquetexpress.base_url_qa', 'https://qaglp.paquetexpress.com.mx');

        return [$env, rtrim(trim($baseUrl), '/')];
    }

    /**
     * @param  array<int, array<string, mixed>>  $packages
     * @param  array<string, mixed>  $config
     * @return array<int, array<string, string>>
     */
    private function buildGuideItemsPayload(array $packages, array $config): array
    {
        $items = [];
        $defaultSat = (string) ($config['default_sat_key'] ?? '01010101');
        $defaultPkg = (string) ($config['default_packaging'] ?? 'PACKETS');

        foreach ($packages as $pkg) {
            if (! is_array($pkg)) {
                continue;
            }

            $srvcId = mb_strtoupper(trim((string) ($pkg['srvc_id'] ?? $defaultPkg)));
            if (! array_key_exists($srvcId, self::PACKAGING_OPTIONS)) {
                $srvcId = $defaultPkg;
            }

            $rawSat = preg_replace('/\D+/', '', (string) ($pkg['product_id_sat'] ?? $defaultSat)) ?? '';
            $satKey = strlen($rawSat) === 8 ? $rawSat : $defaultSat;

            $weight = max(0.1, round((float) ($pkg['weight_kg'] ?? 4.0), 3));
            $length = max(1, (int) ceil((float) ($pkg['length_cm'] ?? 35)));
            $width = max(1, (int) ceil((float) ($pkg['width_cm'] ?? 30)));
            $height = max(1, (int) ceil((float) ($pkg['height_cm'] ?? 25)));
            $qty = max(1, (int) ($pkg['quantity'] ?? 1));
            $content = $this->cleanText($pkg['content'] ?? 'Refacciones automotrices', 100) ?: 'Refacciones automotrices';

            // La API RAD de Paquetexpress recibe peso, dimensiones y cantidad como strings
            $items[] = [
                'srvcId' => $srvcId,
                'productIdSAT' => $satKey,
                'weight' => (string) $weight,
                'volL' => (string) $length,
                'volW' => (string) $width,
                'volH' => (string) $height,
                'cont' => $content,
                'qunt' => (string) $qty,
            ];
        }

        return $items;
    }

    private function timeToMilliseconds(string $hhmm): int
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hhmm, $m)) {
            return 11 * 3600 * 1000;
        }

        return (((int) $m[1] * 3600) + ((int) $m[2] * 60)) * 1000;
    }

    private function sanitizePhone(mixed $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

        return strlen($digits) >= 10 ? substr($digits, -10) : '3781455737';
    }

    private function cleanText(mixed $value, int $maxLength): string
    {
        $text = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';

        return mb_substr($text, 0, $maxLength);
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
    private function formatApiError(array $messages, string $fallback): string
    {
        foreach ($messages as $msg) {
            if ($msg['description'] !== '') {
                return 'Paquetexpress indicó: ' . $msg['description'];
            }
        }

        return $fallback;
    }
}
