<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\CatalogService;
use App\Services\CompanySettingService;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\Payments\MercadoPagoOAuthService;
use App\Contracts\ShippingLabelProvider;
use App\Services\PriceService;
use App\Services\Shipping\PaquetexpressQuoteProvider;
use App\Services\Shipping\PaquetexpressShipmentService;
use App\Services\WhatsApp\MetaWhatsAppCloudChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    private const LOGO_KEY = 'company_logo_path';

    private const WARRANTY_PDF_KEY = 'warranty_policy_pdf_path';

    private const PRIVACY_PDF_KEY = 'privacy_policy_pdf_path';

    private const ML_DISCOUNT_KEY = 'ml_web_discount_percentage';

    private const ML_COMMISSION_KEY = 'ml_commission_percentage';

    private readonly MercadoLibreOAuthService $meliOAuthService;

    private readonly MercadoPagoOAuthService $mpOAuthService;

    private readonly PriceService $priceService;

    public function __construct(
        protected CompanySettingService $settingService,
        ?MercadoLibreOAuthService $meliOAuthService = null,
        ?PriceService $priceService = null,
        ?MercadoPagoOAuthService $mpOAuthService = null,
    ) {
        $this->meliOAuthService = $meliOAuthService ?? app(MercadoLibreOAuthService::class);
        $this->priceService = $priceService ?? app(PriceService::class);
        $this->mpOAuthService = $mpOAuthService ?? app(MercadoPagoOAuthService::class);
    }

    /**
     * Muestra la pantalla de administración de ajustes.
     */
    public function index(): Response
    {
        $settings = $this->settingService->getAll();
        $discountPct = $this->priceService->getMercadoLibreWebDiscountPercentage();
        $commissionPct = $this->priceService->getMercadoLibreCommissionPercentage();
        $settings[self::ML_DISCOUNT_KEY] = (string) ($settings[self::ML_DISCOUNT_KEY] ?? $discountPct);
        $settings[self::ML_COMMISSION_KEY] = (string) ($settings[self::ML_COMMISSION_KEY] ?? $commissionPct);

        $msiConfig = $this->settingService->getMercadoPagoMsiConfig();
        $settings[CompanySettingService::KEY_MP_MSI_ENABLED] = $msiConfig['enabled'] ? '1' : '0';
        $settings[CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS] = (string) $msiConfig['selected_plan_months'];

        $mlPublishConfig = $this->settingService->getMercadoLibrePublishConfig();
        $settings[CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS] = $mlPublishConfig['auto_publish_new_products'] ? '1' : '0';
        $settings[CompanySettingService::KEY_ML_DEFAULT_LISTING_TYPE] = $mlPublishConfig['default_listing_type'];
        $settings[CompanySettingService::KEY_COMPANY_YOUTUBE_URL] = (string) ($settings[CompanySettingService::KEY_COMPANY_YOUTUBE_URL] ?? '');

        $whatsappConfig = $this->settingService->getWhatsAppConfig();
        $whatsappHours = $this->settingService->getWhatsAppBusinessHoursConfig();
        $settings[CompanySettingService::KEY_WHATSAPP_MODE] = $whatsappConfig['mode'];
        $settings[CompanySettingService::KEY_WHATSAPP_PHONE_NUMBER_ID] = $whatsappConfig['phone_number_id'];
        $settings[CompanySettingService::KEY_WHATSAPP_WABA_ID] = $whatsappConfig['waba_id'];
        $settings[CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_ENABLED] = $whatsappHours['enabled'] ? '1' : '0';
        $settings[CompanySettingService::KEY_WHATSAPP_BUSINESS_DAYS] = implode(',', $whatsappHours['days']);
        $settings[CompanySettingService::KEY_WHATSAPP_HOURS_START] = $whatsappHours['start'];
        $settings[CompanySettingService::KEY_WHATSAPP_HOURS_END] = $whatsappHours['end'];
        $settings[CompanySettingService::KEY_WHATSAPP_SAT_END] = $whatsappHours['sat_end'];
        $settings[CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_MESSAGE] = $whatsappHours['message'];

        $pqxConfig = $this->settingService->getPaquetexpressConfig();
        $settings[CompanySettingService::KEY_SHIPPING_MODE] = $pqxConfig['mode'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ENV] = $pqxConfig['env'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_ZIP] = $pqxConfig['origin_zip'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_COLONY] = $pqxConfig['origin_colony'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STREET] = $pqxConfig['origin_street'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER] = $pqxConfig['origin_ext_number'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_CITY] = $pqxConfig['origin_city'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STATE] = $pqxConfig['origin_state'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_SAT_KEY] = $pqxConfig['default_sat_key'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_PACKAGING] = $pqxConfig['default_packaging'];
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_INSURANCE_ENABLED] = $pqxConfig['insurance_enabled'] ? '1' : '0';
        $settings[CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED] = $pqxConfig['auto_mark_delivered'] ? '1' : '0';

        $meliStatus = $this->meliOAuthService->getConnectionStatus();
        $mpStatus = $this->mpOAuthService->getConnectionStatus();

        $activeFullSync = Cache::get(MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY);
        $heartbeatAt = Cache::get(MercadoLibreCatalogSyncService::WORKER_HEARTBEAT_CACHE_KEY);
        $diagnosticReport = app(MercadoLibreCatalogSyncService::class)->getDiagnosticReport();

        $mlSyncedPricingCount = Product::query()
            ->whereNotNull('mercadolibre_price')
            ->where('mercadolibre_price', '>', 0)
            ->count();

        return Inertia::render('Admin/Settings/Index', [
            'settings' => $settings,
            'structured' => $this->settingService->getAllStructured(),
            'brandLogo' => $this->buildLogoMeta($settings),
            'warrantyPdf' => $this->buildPdfMeta($settings, self::WARRANTY_PDF_KEY, 'pages.warranty.pdf'),
            'privacyPdf' => $this->buildPdfMeta($settings, self::PRIVACY_PDF_KEY, 'pages.privacy.pdf'),
            'pricingStats' => [
                'ml_synced_count' => $mlSyncedPricingCount,
                'discount_percentage' => $discountPct,
                'commission_percentage' => $commissionPct,
            ],
            'mercadolibreStatus' => [
                'has_credentials' => (bool) ($meliStatus['has_credentials'] ?? false),
                'connected' => (bool) ($meliStatus['connected'] ?? false),
                'user_id' => $meliStatus['user_id'] ?? null,
            ],
            'mercadolibreSyncState' => [
                'auto_sync_enabled' => true,
                'worker_active' => ! empty($heartbeatAt),
                'last_heartbeat_at' => $heartbeatAt,
                'running_job' => is_array($activeFullSync) && ($activeFullSync['source'] ?? '') === 'job',
                'last_report_at' => $diagnosticReport['fecha_actualizacion'] ?? null,
                'last_processed_count' => (int) ($diagnosticReport['resumen']['total_procesados_acumulados'] ?? 0),
            ],
            'mercadopagoStatus' => $mpStatus,
            'whatsappStatus' => [
                'mode' => $whatsappConfig['mode'],
                'is_simulated' => $whatsappConfig['is_simulated'],
                'has_credentials' => $whatsappConfig['has_credentials'],
                'has_app_secret' => $whatsappConfig['has_app_secret'],
                'has_verify_token' => $whatsappConfig['has_verify_token'],
                'graph_version' => $whatsappConfig['graph_version'],
                'webhook_url' => $whatsappConfig['webhook_url'],
                'within_business_hours' => $this->settingService->isWithinWhatsAppBusinessHours(),
            ],
            'paquetexpressStatus' => [
                'mode' => $pqxConfig['mode'],
                'env' => $pqxConfig['env'],
                'is_simulated' => $pqxConfig['is_simulated'],
                'base_url' => $pqxConfig['base_url'],
                'origin_zip' => $pqxConfig['origin_zip'],
                'origin_colony' => $pqxConfig['origin_colony'],
                'default_sat_key' => $pqxConfig['default_sat_key'],
                'default_packaging' => $pqxConfig['default_packaging'],
                'packaging_options' => PaquetexpressShipmentService::PACKAGING_OPTIONS,
                'insurance_enabled' => $pqxConfig['insurance_enabled'],
                'auto_mark_delivered' => $pqxConfig['auto_mark_delivered'],
                'has_quoter_credentials' => $pqxConfig['has_quoter_credentials'],
                'has_rad_credentials' => $pqxConfig['has_rad_credentials'],
                'has_dedicated_tracking_token' => $pqxConfig['has_dedicated_tracking_token'],
                'has_tracking_credentials' => $pqxConfig['has_tracking_credentials'],
            ],
        ]);
    }

    /**
     * Actualiza los ajustes enviados desde el formulario.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array'],
            'settings.*' => ['nullable'],
            'settings.' . self::ML_DISCOUNT_KEY => ['nullable', 'numeric', 'min:0', 'max:90'],
            'settings.' . self::ML_COMMISSION_KEY => ['nullable', 'numeric', 'min:0', 'max:90'],
            'settings.' . CompanySettingService::KEY_MP_MSI_ENABLED => ['nullable'],
            'settings.' . CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS => ['nullable', 'in:3,6'],
            'settings.' . CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS => ['nullable'],
            'settings.' . CompanySettingService::KEY_ML_DEFAULT_LISTING_TYPE => ['nullable', 'in:gold_special,gold_pro'],
            'settings.' . CompanySettingService::KEY_COMPANY_YOUTUBE_URL => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && $this->settingService->extractYoutubeVideoId($clean) === null) {
                        $fail('Ingresa una liga válida de YouTube (ej. youtube.com/watch?v=... o youtu.be/...).');
                    }
                },
            ],
            'settings.contact_maps_url' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafePublicUrl($clean, false)) {
                        $fail('El enlace de Google Maps debe iniciar con https:// o http://.');
                    }
                },
            ],
            'settings.contact_maps_embed' => [
                'nullable',
                'string',
                'max:1000',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafeGoogleMapsEmbedUrl($clean)) {
                        $fail('La URL de mapa embebido debe pertenecer a Google Maps sobre HTTPS (ej. https://www.google.com/maps/embed?...).');
                    }
                },
            ],
            'settings.contact_whatsapp_1_url' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafePublicUrl($clean, false)) {
                        $fail('El enlace de WhatsApp Línea 1 debe iniciar con https:// o http://.');
                    }
                },
            ],
            'settings.contact_whatsapp_2_url' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafePublicUrl($clean, false)) {
                        $fail('El enlace de WhatsApp Línea 2 debe iniciar con https:// o http://.');
                    }
                },
            ],
            'settings.social_mercadolibre' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafePublicUrl($clean, false)) {
                        $fail('El enlace de Mercado Libre debe iniciar con https:// o http://.');
                    }
                },
            ],
            'settings.social_facebook' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafePublicUrl($clean, false)) {
                        $fail('El enlace de Facebook debe iniciar con https:// o http://.');
                    }
                },
            ],
            'settings.social_instagram' => [
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean !== '' && ! CompanySettingService::isSafePublicUrl($clean, false)) {
                        $fail('El enlace de Instagram debe iniciar con https:// o http://.');
                    }
                },
            ],
            'settings.' . CompanySettingService::KEY_WHATSAPP_MODE => ['nullable', 'in:simulated,meta_cloud'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_PHONE_NUMBER_ID => ['nullable', 'string', 'max:80'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_WABA_ID => ['nullable', 'string', 'max:80'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_ENABLED => ['nullable'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_BUSINESS_DAYS => ['nullable', 'string', 'max:40'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_HOURS_START => ['nullable', 'date_format:H:i'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_HOURS_END => ['nullable', 'date_format:H:i'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_SAT_END => ['nullable', 'date_format:H:i'],
            'settings.' . CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_MESSAGE => ['nullable', 'string', 'max:1200'],
            'settings.' . CompanySettingService::KEY_SHIPPING_MODE => ['nullable', 'in:simulated,paquetexpress'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ENV => ['nullable', 'in:qa,production'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_ZIP => ['nullable', 'regex:/^[0-9]{5}$/'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_COLONY => ['nullable', 'string', 'max:80'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STREET => ['nullable', 'string', 'max:80'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER => ['nullable', 'string', 'max:15'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_CITY => ['nullable', 'string', 'max:60'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STATE => ['nullable', 'string', 'max:60'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_SAT_KEY => ['nullable', 'regex:/^[0-9]{8}$/'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_PACKAGING => ['nullable', 'string', 'max:20'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_INSURANCE_ENABLED => ['nullable'],
            'settings.' . CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED => ['nullable'],
        ]);

        $settings = $validated['settings'] ?? [];
        unset($settings[self::LOGO_KEY], $settings[self::WARRANTY_PDF_KEY], $settings[self::PRIVACY_PDF_KEY]);

        if (array_key_exists(self::ML_DISCOUNT_KEY, $settings)) {
            $pct = round(max(0.0, min(90.0, (float) ($settings[self::ML_DISCOUNT_KEY] ?? PriceService::DEFAULT_ML_WEB_DISCOUNT_PCT))), 2);
            $this->settingService->set(self::ML_DISCOUNT_KEY, (string) $pct, [
                'group' => 'social',
                'type' => 'number',
                'label' => 'Descuento web respecto a Mercado Libre sin IVA (%)',
            ]);
            unset($settings[self::ML_DISCOUNT_KEY]);
        }

        if (array_key_exists(self::ML_COMMISSION_KEY, $settings)) {
            $commPct = round(max(0.0, min(90.0, (float) ($settings[self::ML_COMMISSION_KEY] ?? PriceService::DEFAULT_ML_COMMISSION_PCT))), 2);
            $this->settingService->set(self::ML_COMMISSION_KEY, (string) $commPct, [
                'group' => 'social',
                'type' => 'number',
                'label' => 'Comisión estimada de Mercado Libre para cálculo inverso (%)',
            ]);
            unset($settings[self::ML_COMMISSION_KEY]);
        }

        if (array_key_exists(CompanySettingService::KEY_MP_MSI_ENABLED, $settings)) {
            $msiEnabled = filter_var($settings[CompanySettingService::KEY_MP_MSI_ENABLED], FILTER_VALIDATE_BOOL);
            $this->settingService->set(CompanySettingService::KEY_MP_MSI_ENABLED, $msiEnabled ? '1' : '0', [
                'group' => 'payments',
                'type' => 'boolean',
                'label' => 'Habilitar Meses Sin Intereses (MSI) en Mercado Pago',
            ]);
            unset($settings[CompanySettingService::KEY_MP_MSI_ENABLED]);
        }

        if (array_key_exists(CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS, $settings)) {
            $rawMonths = (int) ($settings[CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS] ?? 6);
            $months = in_array($rawMonths, [3, 6], true) ? $rawMonths : 6;
            $this->settingService->set(CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS, (string) $months, [
                'group' => 'payments',
                'type' => 'number',
                'label' => 'Plazo máximo de MSI en Mercado Pago (3 o 6 meses)',
            ]);
            unset($settings[CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS]);
        }

        if (array_key_exists(CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS, $settings)) {
            $autoPublish = filter_var($settings[CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS], FILTER_VALIDATE_BOOL);
            $this->settingService->set(CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS, $autoPublish ? '1' : '0', [
                'group' => 'social',
                'type' => 'boolean',
                'label' => 'Publicar automáticamente artículos nuevos en Mercado Libre',
            ]);
            unset($settings[CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS]);
        }

        if (array_key_exists(CompanySettingService::KEY_ML_DEFAULT_LISTING_TYPE, $settings)) {
            $rawListingType = trim((string) ($settings[CompanySettingService::KEY_ML_DEFAULT_LISTING_TYPE] ?? CompanySettingService::ML_LISTING_TYPE_CLASSIC));
            $listingType = in_array($rawListingType, [CompanySettingService::ML_LISTING_TYPE_CLASSIC, CompanySettingService::ML_LISTING_TYPE_PREMIUM], true)
                ? $rawListingType
                : CompanySettingService::ML_LISTING_TYPE_CLASSIC;
            $this->settingService->set(CompanySettingService::KEY_ML_DEFAULT_LISTING_TYPE, $listingType, [
                'group' => 'social',
                'type' => 'string',
                'label' => 'Tipo de publicación predeterminada en Mercado Libre',
            ]);
            unset($settings[CompanySettingService::KEY_ML_DEFAULT_LISTING_TYPE]);
        }

        if (array_key_exists(CompanySettingService::KEY_COMPANY_YOUTUBE_URL, $settings)) {
            $youtubeUrl = trim((string) ($settings[CompanySettingService::KEY_COMPANY_YOUTUBE_URL] ?? ''));
            $this->settingService->set(CompanySettingService::KEY_COMPANY_YOUTUBE_URL, $youtubeUrl, [
                'group' => 'philosophy',
                'type' => 'string',
                'label' => 'Video Institucional de YouTube (Portada)',
            ]);
            unset($settings[CompanySettingService::KEY_COMPANY_YOUTUBE_URL]);
        }

        $this->persistWhatsAppSettings($settings);
        $this->persistPaquetexpressSettings($settings);

        $this->settingService->updateMany($settings);

        return back()->with('success', 'Los datos e información de la empresa se actualizaron correctamente.');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function persistWhatsAppSettings(array &$settings): void
    {
        $defs = [
            CompanySettingService::KEY_WHATSAPP_MODE => ['string', 'Modo de operación CRM WhatsApp'],
            CompanySettingService::KEY_WHATSAPP_PHONE_NUMBER_ID => ['string', 'Phone Number ID de Meta Cloud API'],
            CompanySettingService::KEY_WHATSAPP_WABA_ID => ['string', 'WhatsApp Business Account ID (WABA)'],
            CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_ENABLED => ['boolean', 'Auto-respuesta fuera de horario CRM'],
            CompanySettingService::KEY_WHATSAPP_BUSINESS_DAYS => ['string', 'Días laborales CRM WhatsApp'],
            CompanySettingService::KEY_WHATSAPP_HOURS_START => ['string', 'Hora apertura CRM WhatsApp'],
            CompanySettingService::KEY_WHATSAPP_HOURS_END => ['string', 'Hora cierre Lun-Vie CRM WhatsApp'],
            CompanySettingService::KEY_WHATSAPP_SAT_END => ['string', 'Hora cierre Sábado CRM WhatsApp'],
            CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_MESSAGE => ['textarea', 'Mensaje automático fuera de horario CRM'],
        ];

        foreach ($defs as $key => [$type, $label]) {
            if (! array_key_exists($key, $settings)) {
                continue;
            }

            $val = $key === CompanySettingService::KEY_WHATSAPP_AFTER_HOURS_ENABLED
                ? (filter_var($settings[$key], FILTER_VALIDATE_BOOL) ? '1' : '0')
                : trim((string) ($settings[$key] ?? ''));

            $this->settingService->set($key, $val, [
                'group' => 'whatsapp',
                'type' => $type,
                'label' => $label,
            ]);

            unset($settings[$key]);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function persistPaquetexpressSettings(array &$settings): void
    {
        $defs = [
            CompanySettingService::KEY_SHIPPING_MODE => ['string', 'Modo de operación de envíos (simulado / Paquetexpress)'],
            CompanySettingService::KEY_PAQUETEXPRESS_ENV => ['string', 'Ambiente API Paquetexpress (qa / production)'],
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_ZIP => ['string', 'Código Postal de origen Paquetexpress'],
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_COLONY => ['string', 'Colonia de origen Paquetexpress'],
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STREET => ['string', 'Calle de origen Paquetexpress (Carta Porte)'],
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER => ['string', 'Número exterior de origen Paquetexpress'],
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_CITY => ['string', 'Ciudad / Municipio de origen Paquetexpress'],
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STATE => ['string', 'Estado de origen Paquetexpress'],
            CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_SAT_KEY => ['string', 'Clave SAT por defecto (productIdSAT)'],
            CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_PACKAGING => ['string', 'Embalaje por defecto Carta Porte'],
            CompanySettingService::KEY_PAQUETEXPRESS_INSURANCE_ENABLED => ['boolean', 'Activar seguro de cobertura amplia en Paquetexpress'],
            CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED => ['boolean', 'Marcar pedido como Entregado automáticamente al confirmar entrega en Paquetexpress'],
        ];

        $upperKeys = [
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_COLONY,
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STREET,
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER,
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_CITY,
            CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STATE,
            CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_PACKAGING,
        ];

        foreach ($defs as $key => [$type, $label]) {
            if (! array_key_exists($key, $settings)) {
                continue;
            }

            if (in_array($key, [
                CompanySettingService::KEY_PAQUETEXPRESS_INSURANCE_ENABLED,
                CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED,
            ], true)) {
                $val = filter_var($settings[$key], FILTER_VALIDATE_BOOL) ? '1' : '0';
            } elseif (in_array($key, $upperKeys, true)) {
                $val = mb_strtoupper(trim((string) ($settings[$key] ?? '')));
            } else {
                $val = trim((string) ($settings[$key] ?? ''));
            }

            $this->settingService->set($key, $val, [
                'group' => 'shipping',
                'type' => $type,
                'label' => $label,
            ]);

            unset($settings[$key]);
        }
    }

    /**
     * Valida conectividad y credenciales de Meta WhatsApp Cloud API (solo lectura, sin enviar mensajes).
     */
    public function testWhatsAppConnection(Request $request, MetaWhatsAppCloudChannel $metaChannel): JsonResponse
    {
        $validated = $request->validate([
            'phone_number_id' => ['nullable', 'string', 'max:80', 'regex:/^[0-9]+$/'],
        ], [
            'phone_number_id.regex' => 'El Phone Number ID debe contener únicamente dígitos.',
        ]);

        $result = $metaChannel->testConnection($validated['phone_number_id'] ?? null);

        if (empty($result['ok'])) {
            return response()->json($result, 422);
        }

        return response()->json($result);
    }

    /**
     * Valida autenticación RAD (loginv1/login) sin emitir guías ni afectar pedidos.
     */
    public function testPaquetexpressRadLogin(Request $request, ShippingLabelProvider $labelProvider): JsonResponse
    {
        $validated = $request->validate([
            'env' => ['nullable', 'in:qa,production'],
        ]);

        $result = $labelProvider->testRadLogin($validated['env'] ?? null);

        if (empty($result['ok'])) {
            return response()->json([
                'ok' => false,
                'message' => $result['message'] ?? 'No se pudo autenticar en RAD de Paquetexpress.',
                'error_code' => $result['error_code'] ?? null,
            ], 422);
        }

        return response()->json($result);
    }

    /**
     * Prueba una cotización directa contra Paquetexpress (QA o Producción) sin alterar el modo público.
     */
    public function testPaquetexpressQuote(Request $request, PaquetexpressQuoteProvider $provider): JsonResponse
    {
        $validated = $request->validate([
            'postal_code' => ['required', 'regex:/^[0-9]{5}$/'],
            'colony_name' => ['nullable', 'string', 'max:80'],
            'delivery_variant' => ['required', 'in:domicilio,ocurre'],
            'weight_kg' => ['required', 'numeric', 'min:0.1', 'max:2000'],
            'length_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'width_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'height_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'declared_value' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'insurance_enabled' => ['nullable', 'boolean'],
            'env' => ['nullable', 'in:qa,production'],
        ], [
            'postal_code.required' => 'Ingresa un Código Postal destino de 5 dígitos.',
            'postal_code.regex' => 'El Código Postal destino debe tener exactamente 5 dígitos numéricos.',
        ]);

        $options = [
            'colony_name' => (string) ($validated['colony_name'] ?? 'CENTRO'),
            'declared_value' => (float) ($validated['declared_value'] ?? 0.0),
            'insurance_enabled' => filter_var($validated['insurance_enabled'] ?? false, FILTER_VALIDATE_BOOL),
            'bypass_cache' => true,
        ];

        if (! empty($validated['env'])) {
            $options['env'] = (string) $validated['env'];
        }

        $quote = $provider->quote(
            (string) $validated['postal_code'],
            [[
                'quantity' => 1,
                'weight_kg' => (float) $validated['weight_kg'],
                'length_cm' => (float) $validated['length_cm'],
                'width_cm' => (float) $validated['width_cm'],
                'height_cm' => (float) $validated['height_cm'],
            ]],
            (string) $validated['delivery_variant'],
            $options
        );

        if (empty($quote['valid'])) {
            return response()->json([
                'ok' => false,
                'message' => $quote['message'] ?? 'No fue posible obtener cotización de Paquetexpress.',
                'error_code' => $quote['error_code'] ?? null,
                'api_messages' => $quote['api_messages'] ?? [],
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'quote' => $quote,
        ]);
    }

    /**
     * Recalcula los precios web sin IVA de todos los artículos con `mercadolibre_price`.
     */
    public function recalculateWebPrices(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:90'],
        ]);

        $pct = array_key_exists('discount_percentage', $validated) && $validated['discount_percentage'] !== null
            ? round((float) $validated['discount_percentage'], 2)
            : $this->priceService->getMercadoLibreWebDiscountPercentage();

        $this->settingService->set(self::ML_DISCOUNT_KEY, (string) $pct, [
            'group' => 'social',
            'type' => 'number',
            'label' => 'Descuento web respecto a Mercado Libre sin IVA (%)',
        ]);

        $result = $this->priceService->recalculateWebPricesFromMercadoLibre($pct);
        app(CatalogService::class)->clearFilterOptionsCache();

        return back()->with(
            'success',
            "Precios recalculados correctamente: {$result['updated']} artículos actualizados con {$result['discount_percentage']}% de descuento sobre precio Mercado Libre sin IVA."
        );
    }

    /**
     * Sube o reemplaza el logotipo oficial mostrado en la barra superior del sitio público.
     */
    public function uploadLogo(Request $request): RedirectResponse
    {
        return $this->uploadSettingFile(
            $request,
            'logo',
            self::LOGO_KEY,
            'brand',
            ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            [
                'logo.required' => 'Selecciona un archivo de imagen para el logotipo.',
                'logo.image' => 'El logotipo debe ser una imagen válida (JPG, PNG o WEBP).',
                'logo.mimes' => 'El logotipo debe estar en formato JPG, PNG o WEBP.',
                'logo.max' => 'El logotipo no debe superar los 4 MB.',
            ],
            'Logotipo oficial de la empresa',
            'El logotipo oficial se actualizó correctamente.'
        );
    }

    /**
     * Elimina el logotipo personalizado y restaura el logotipo predeterminado.
     */
    public function destroyLogo(): RedirectResponse
    {
        return $this->destroySettingFile(
            self::LOGO_KEY,
            'Logotipo oficial de la empresa',
            'Se restauró el logotipo predeterminado del sitio.'
        );
    }

    /**
     * Sube o reemplaza el archivo PDF oficial de la Política de Garantía.
     */
    public function uploadWarrantyPdf(Request $request): RedirectResponse
    {
        return $this->uploadLegalPdf(
            $request,
            'warranty_pdf',
            self::WARRANTY_PDF_KEY,
            'Archivo PDF de Política de Garantía',
            'La Política de Garantía en PDF se subió y publicó correctamente.'
        );
    }

    /**
     * Elimina el archivo PDF de la Política de Garantía.
     */
    public function destroyWarrantyPdf(): RedirectResponse
    {
        return $this->destroySettingFile(
            self::WARRANTY_PDF_KEY,
            'Archivo PDF de Política de Garantía',
            'Se eliminó el PDF de la Política de Garantía.'
        );
    }

    /**
     * Sube o reemplaza el archivo PDF oficial del Aviso de Privacidad.
     */
    public function uploadPrivacyPdf(Request $request): RedirectResponse
    {
        return $this->uploadLegalPdf(
            $request,
            'privacy_pdf',
            self::PRIVACY_PDF_KEY,
            'Archivo PDF del Aviso de Privacidad',
            'El Aviso de Privacidad en PDF se subió y publicó correctamente.'
        );
    }

    /**
     * Elimina el archivo PDF del Aviso de Privacidad y vuelve al aviso textual.
     */
    public function destroyPrivacyPdf(): RedirectResponse
    {
        return $this->destroySettingFile(
            self::PRIVACY_PDF_KEY,
            'Archivo PDF del Aviso de Privacidad',
            'Se eliminó el PDF del Aviso de Privacidad.'
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{is_custom: bool, filename: string, url: string}
     */
    private function buildLogoMeta(array $settings): array
    {
        $path = (string) ($settings[self::LOGO_KEY] ?? '');
        $exists = $path !== '' && Storage::disk('public')->exists($path);

        return [
            'is_custom' => $exists,
            'filename' => $exists ? basename($path) : 'logo.jpg (predeterminado)',
            'url' => $exists ? asset('storage/' . ltrim($path, '/')) : asset('imagenes/brand/logo.jpg'),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{exists: bool, filename: ?string, url: ?string}
     */
    private function buildPdfMeta(array $settings, string $key, string $routeName): array
    {
        $path = (string) ($settings[$key] ?? '');
        $exists = $path !== '' && Storage::disk('public')->exists($path);

        return [
            'exists' => $exists,
            'filename' => $exists ? basename($path) : null,
            'url' => $exists ? route($routeName) : null,
        ];
    }

    private function uploadLegalPdf(
        Request $request,
        string $inputName,
        string $settingKey,
        string $label,
        string $successMessage
    ): RedirectResponse {
        return $this->uploadSettingFile(
            $request,
            $inputName,
            $settingKey,
            'legal',
            ['required', 'file', 'mimes:pdf', 'max:10240'],
            [
                "{$inputName}.required" => 'Selecciona un archivo PDF válido.',
                "{$inputName}.mimes" => 'El archivo debe estar en formato PDF (.pdf).',
                "{$inputName}.max" => 'El archivo PDF no debe superar los 10 MB.',
            ],
            $label,
            $successMessage
        );
    }

    /**
     * @param  array<int, string>  $rules
     * @param  array<string, string>  $messages
     */
    private function uploadSettingFile(
        Request $request,
        string $inputName,
        string $settingKey,
        string $directory,
        array $rules,
        array $messages,
        string $label,
        string $successMessage
    ): RedirectResponse {
        $request->validate([$inputName => $rules], $messages);

        $currentPath = (string) $this->settingService->get($settingKey, '');
        if ($currentPath !== '' && Storage::disk('public')->exists($currentPath)) {
            Storage::disk('public')->delete($currentPath);
        }

        $storedPath = $request->file($inputName)->store($directory, 'public');

        $this->settingService->set($settingKey, $storedPath, [
            'group' => 'general',
            'type' => 'file',
            'label' => $label,
        ]);

        return back()->with('success', $successMessage);
    }

    private function destroySettingFile(string $settingKey, string $label, string $successMessage): RedirectResponse
    {
        $currentPath = (string) $this->settingService->get($settingKey, '');
        if ($currentPath !== '' && Storage::disk('public')->exists($currentPath)) {
            Storage::disk('public')->delete($currentPath);
        }

        $this->settingService->set($settingKey, '', [
            'group' => 'general',
            'type' => 'file',
            'label' => $label,
        ]);

        return back()->with('success', $successMessage);
    }
}
