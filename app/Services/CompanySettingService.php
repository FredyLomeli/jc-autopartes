<?php

namespace App\Services;

use App\Models\SiteSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class CompanySettingService
{
    public const KEY_MP_MSI_ENABLED = 'mp_msi_enabled';

    public const KEY_MP_MSI_MAX_INSTALLMENTS = 'mp_msi_max_installments';

    public const KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS = 'ml_auto_publish_new_products';

    public const KEY_ML_DEFAULT_LISTING_TYPE = 'ml_default_listing_type';

    public const KEY_COMPANY_YOUTUBE_URL = 'company_youtube_url';

    public const KEY_WHATSAPP_MODE = 'whatsapp_mode';

    public const KEY_WHATSAPP_PHONE_NUMBER_ID = 'whatsapp_phone_number_id';

    public const KEY_WHATSAPP_WABA_ID = 'whatsapp_waba_id';

    public const KEY_WHATSAPP_AFTER_HOURS_ENABLED = 'whatsapp_after_hours_enabled';

    public const KEY_WHATSAPP_BUSINESS_DAYS = 'whatsapp_business_days';

    public const KEY_WHATSAPP_HOURS_START = 'whatsapp_hours_start';

    public const KEY_WHATSAPP_HOURS_END = 'whatsapp_hours_end';

    public const KEY_WHATSAPP_SAT_END = 'whatsapp_sat_end';

    public const KEY_WHATSAPP_AFTER_HOURS_MESSAGE = 'whatsapp_after_hours_message';

    public const WHATSAPP_MODE_SIMULATED = 'simulated';

    public const WHATSAPP_MODE_META_CLOUD = 'meta_cloud';

    public const KEY_SHIPPING_MODE = 'shipping_mode';

    public const KEY_PAQUETEXPRESS_ENV = 'paquetexpress_env';

    public const KEY_PAQUETEXPRESS_ORIGIN_ZIP = 'paquetexpress_origin_zip';

    public const KEY_PAQUETEXPRESS_ORIGIN_COLONY = 'paquetexpress_origin_colony';

    public const KEY_PAQUETEXPRESS_ORIGIN_STREET = 'paquetexpress_origin_street';

    public const KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER = 'paquetexpress_origin_ext_number';

    public const KEY_PAQUETEXPRESS_ORIGIN_CITY = 'paquetexpress_origin_city';

    public const KEY_PAQUETEXPRESS_ORIGIN_STATE = 'paquetexpress_origin_state';

    public const KEY_PAQUETEXPRESS_DEFAULT_SAT_KEY = 'paquetexpress_default_sat_key';

    public const KEY_PAQUETEXPRESS_DEFAULT_PACKAGING = 'paquetexpress_default_packaging';

    public const KEY_PAQUETEXPRESS_INSURANCE_ENABLED = 'paquetexpress_insurance_enabled';

    public const KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED = 'paquetexpress_auto_mark_delivered';

    public const SHIPPING_MODE_SIMULATED = 'simulated';

    public const SHIPPING_MODE_PAQUETEXPRESS = 'paquetexpress';

    public const PAQUETEXPRESS_ENV_QA = 'qa';

    public const PAQUETEXPRESS_ENV_PRODUCTION = 'production';

    public const ML_LISTING_TYPE_CLASSIC = 'gold_special';

    public const ML_LISTING_TYPE_PREMIUM = 'gold_pro';

    private const CACHE_KEY = 'jc_site_settings_all';
    private const CACHE_TTL = 3600; // 1 hora en segundos

    /**
     * Valida que una URL pública use esquema http/https (o ruta relativa interna si se permite).
     */
    public static function isSafePublicUrl(string $url, bool $allowRelative = false): bool
    {
        $clean = trim($url);
        if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            return false;
        }

        if ($allowRelative && str_starts_with($clean, '/')) {
            return ! str_starts_with($clean, '//') && ! str_contains($clean, '\\');
        }

        $parsed = parse_url($clean);
        if (! is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = trim((string) ($parsed['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        return filter_var($clean, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Valida que una URL de mapa embebido pertenezca a un host oficial de Google Maps sobre HTTPS.
     */
    public static function isSafeGoogleMapsEmbedUrl(string $url): bool
    {
        $clean = trim($url);
        if ($clean === '' || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            return false;
        }

        if (filter_var($clean, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parsed = parse_url($clean);
        if (! is_array($parsed)) {
            return false;
        }

        if (strtolower((string) ($parsed['scheme'] ?? '')) !== 'https') {
            return false;
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $host = strtolower((string) ($parsed['host'] ?? ''));
        $allowedHosts = [
            'maps.google.com',
            'maps.google.com.mx',
            'google.com',
            'www.google.com',
            'google.com.mx',
            'www.google.com.mx',
        ];

        if (! in_array($host, $allowedHosts, true)) {
            return false;
        }

        $path = (string) ($parsed['path'] ?? '');
        if (str_starts_with($path, '/maps/embed')) {
            return true;
        }

        if (str_starts_with($path, '/maps')) {
            $queryParams = [];
            if (! empty($parsed['query'])) {
                parse_str((string) $parsed['query'], $queryParams);
            }

            return strtolower((string) ($queryParams['output'] ?? '')) === 'embed';
        }

        return false;
    }

    public static function sanitizePublicUrl(?string $url, bool $allowRelative = false, ?string $fallback = null): ?string
    {
        $clean = trim((string) ($url ?? ''));
        if ($clean !== '' && self::isSafePublicUrl($clean, $allowRelative)) {
            return $clean;
        }

        if ($fallback !== null && self::isSafePublicUrl($fallback, $allowRelative)) {
            return $fallback;
        }

        return null;
    }

    public static function sanitizeGoogleMapsEmbedUrl(?string $url, ?string $fallback = null): ?string
    {
        $clean = trim((string) ($url ?? ''));
        if ($clean !== '' && self::isSafeGoogleMapsEmbedUrl($clean)) {
            return $clean;
        }

        if ($fallback !== null && self::isSafeGoogleMapsEmbedUrl($fallback)) {
            return $fallback;
        }

        return null;
    }

    /**
     * Obtiene todos los ajustes organizados en un array asociativo llave => valor.
     */
    public function getAll(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            return SiteSetting::query()
                ->pluck('value', 'key')
                ->toArray();
        });
    }

    /**
     * Obtiene todos los registros con su metadata (grupo, tipo, label) para el panel admin.
     */
    public function getAllStructured(): array
    {
        return SiteSetting::query()
            ->orderBy('id')
            ->get()
            ->groupBy('group')
            ->toArray();
    }

    /**
     * Obtiene un valor individual con valor por defecto.
     */
    /**
     * Obtiene un valor individual con valor por defecto.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->getAll();

        return $all[$key] ?? $default;
    }

    /**
     * Obtiene el número de WhatsApp principal visible en tienda (editable en /admin/ajustes).
     */
    public function getPrimaryWhatsappDisplay(): string
    {
        try {
            $configured = trim((string) $this->get('contact_whatsapp_1', ''));
        } catch (\Throwable) {
            $configured = '';
        }

        if ($configured !== '') {
            return $configured;
        }

        return (string) config('business.whatsapp_display', '378 145 5737');
    }

    /**
     * Obtiene el número de WhatsApp principal normalizado para URL wa.me (con lada 52).
     */
    public function getPrimaryWhatsappNumber(): string
    {
        $digits = preg_replace('/\D+/', '', $this->getPrimaryWhatsappDisplay()) ?? '';

        if ($digits === '') {
            $digits = preg_replace('/\D+/', '', (string) config('business.whatsapp_number', '523781455737')) ?? '523781455737';
        }

        return strlen($digits) === 10 ? '52' . $digits : $digits;
    }

    /**
     * Construye un enlace directo wa.me usando la línea de WhatsApp editable en Ajustes.
     */
    public function buildPrimaryWhatsappUrl(?string $message = null): string
    {
        $url = 'https://wa.me/' . $this->getPrimaryWhatsappNumber();

        if ($message !== null && $message !== '') {
            $url .= '?text=' . urlencode($message);
        }

        return $url;
    }

    /**
     * Obtiene el perfil comercial dinámico combinando `site_settings` (BD) con respaldos de `config('business')`.
     *
     * @return array<string, mixed>
     */
    public function getBusinessProfile(): array
    {
        try {
            $all = $this->getAll();
        } catch (\Throwable) {
            $all = [];
        }

        $fallback = (array) config('business', []);
        $setting = static function (string $key, mixed $default = '') use ($all): string {
            $val = trim((string) ($all[$key] ?? ''));

            return $val !== '' ? $val : trim((string) $default);
        };

        $name = $setting('company_name', $fallback['name'] ?? 'JC Autopartes');
        $tagline = $setting('company_slogan', $fallback['tagline'] ?? 'Refacciones y Autopartes Originales Usadas con Garantía Escrita');
        $branch = $setting('contact_branch', 'Matriz Tepatitlán');

        $street = trim((string) ($all['contact_address'] ?? ''));
        $colony = trim((string) ($all['contact_colony'] ?? ''));
        $zip = trim((string) ($all['contact_zip'] ?? ''));
        $city = $setting('contact_city', $fallback['city'] ?? 'Tepatitlán de Morelos, Jalisco');

        if ($street !== '') {
            $parts = [$street];
            if ($colony !== '') {
                $parts[] = 'Col. ' . $colony;
            }
            if ($zip !== '') {
                $parts[] = 'C.P. ' . $zip;
            }
            if ($city !== '') {
                $parts[] = $city;
            }
            $address = implode(', ', $parts);
        } else {
            $address = (string) ($fallback['address'] ?? 'Tepatitlán de Morelos, Jalisco');
        }

        $whatsappDisplay = $this->getPrimaryWhatsappDisplay();
        $whatsappNumber = $this->getPrimaryWhatsappNumber();

        $phoneDisplay = $setting('contact_phone_office', $fallback['phone_display'] ?? '');
        $phoneDigits = preg_replace('/\D+/', '', $phoneDisplay) ?? '';
        $phoneLink = $phoneDigits !== ''
            ? (strlen($phoneDigits) === 10 ? '+52' . $phoneDigits : '+' . $phoneDigits)
            : (string) ($fallback['phone_link'] ?? '');

        $email = $setting('contact_email', $fallback['email'] ?? '');

        $weekdays = $setting('schedule_weekday', $fallback['hours']['weekdays'] ?? '');
        $saturday = $setting('schedule_saturday', $fallback['hours']['saturday'] ?? '');
        $sunday = (string) ($fallback['hours']['sunday'] ?? 'Domingos: Cerrado');

        return [
            ...$fallback,
            'name' => $name,
            'tagline' => $tagline,
            'branch' => $branch,
            'address' => $address,
            'city' => $city,
            'postal_code' => $zip !== '' ? $zip : (string) ($fallback['postal_code'] ?? ''),
            'whatsapp_display' => $whatsappDisplay,
            'whatsapp_number' => $whatsappNumber,
            'whatsapp_url' => $this->buildPrimaryWhatsappUrl(),
            'whatsapp_secondary_display' => $setting('contact_whatsapp_2', ''),
            'whatsapp_secondary_url' => self::sanitizePublicUrl($setting('contact_whatsapp_2_url', ''), false, '') ?? '',
            'phone_display' => $phoneDisplay,
            'phone_link' => $phoneLink,
            'email' => $email,
            'maps_url' => self::sanitizePublicUrl($setting('contact_maps_url', ''), false, '') ?? '',
            'maps_embed' => self::sanitizeGoogleMapsEmbedUrl($setting('contact_maps_embed', ''), '') ?? '',
            'hours' => [
                'weekdays' => $weekdays,
                'saturday' => $saturday,
                'sunday' => $sunday,
            ],
        ];
    }

    /**
     * Obtiene la configuración activa de Meses Sin Intereses (MSI) para Mercado Pago.
     *
     * @return array{enabled: bool, max_installments: int, selected_plan_months: int}
     */
    public function getMercadoPagoMsiConfig(): array
    {
        try {
            $all = $this->getAll();
        } catch (\Throwable) {
            $all = [];
        }

        $enabled = filter_var($all[self::KEY_MP_MSI_ENABLED] ?? '0', FILTER_VALIDATE_BOOL);
        $rawMax = (int) ($all[self::KEY_MP_MSI_MAX_INSTALLMENTS] ?? config('mercadopago.default_max_installments', 6));
        $selectedMonths = in_array($rawMax, [3, 6], true) ? $rawMax : 6;

        return [
            'enabled' => $enabled,
            'max_installments' => $enabled ? $selectedMonths : 1,
            'selected_plan_months' => $selectedMonths,
        ];
    }

    /**
     * Obtiene la configuración global para publicar artículos nuevos Web -> Mercado Libre.
     *
     * @return array{auto_publish_new_products: bool, default_listing_type: string}
     */
    public function getMercadoLibrePublishConfig(): array
    {
        try {
            $all = $this->getAll();
        } catch (\Throwable) {
            $all = [];
        }

        $autoPublishRaw = $all[self::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS] ?? '1';
        $autoPublish = filter_var($autoPublishRaw, FILTER_VALIDATE_BOOL);

        $rawListingType = trim((string) ($all[self::KEY_ML_DEFAULT_LISTING_TYPE] ?? self::ML_LISTING_TYPE_CLASSIC));
        $listingType = in_array($rawListingType, [self::ML_LISTING_TYPE_CLASSIC, self::ML_LISTING_TYPE_PREMIUM], true)
            ? $rawListingType
            : self::ML_LISTING_TYPE_CLASSIC;

        return [
            'auto_publish_new_products' => $autoPublish,
            'default_listing_type' => $listingType,
        ];
    }

    /**
     * Extrae el ID de 11 caracteres de una liga de YouTube (watch, youtu.be, shorts, live o embed).
     */
    public function extractYoutubeVideoId(?string $url = null): ?string
    {
        $raw = trim((string) ($url ?? $this->get(self::KEY_COMPANY_YOUTUBE_URL, '')));
        if ($raw === '') {
            return null;
        }

        $parsed = parse_url($raw);
        if (! is_array($parsed) || empty($parsed['host'])) {
            return null;
        }

        $host = strtolower((string) $parsed['host']);
        $allowedHosts = [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'youtu.be',
            'www.youtu.be',
            'youtube-nocookie.com',
            'www.youtube-nocookie.com',
        ];

        if (! in_array($host, $allowedHosts, true)) {
            return null;
        }

        $path = trim((string) ($parsed['path'] ?? ''), '/');

        if (str_contains($host, 'youtu.be')) {
            $candidate = explode('/', $path)[0] ?? '';

            return preg_match('/^[A-Za-z0-9_-]{11}$/', $candidate) ? $candidate : null;
        }

        if (! empty($parsed['query'])) {
            parse_str((string) $parsed['query'], $queryParams);
            $v = trim((string) ($queryParams['v'] ?? ''));
            if (preg_match('/^[A-Za-z0-9_-]{11}$/', $v)) {
                return $v;
            }
        }

        if (preg_match('#^(?:embed|shorts|live|v)/([A-Za-z0-9_-]{11})(?:[/?]|$)#', $path, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Devuelve la URL segura de embed para YouTube, o null si no hay video configurado.
     */
    public function getYoutubeEmbedUrl(?string $url = null): ?string
    {
        $videoId = $this->extractYoutubeVideoId($url);

        return $videoId !== null
            ? "https://www.youtube.com/embed/{$videoId}?rel=0"
            : null;
    }

    /**
     * Actualiza o crea múltiples configuraciones y limpia la caché.
     */
    public function updateMany(array $settings): void
    {
        foreach ($settings as $key => $value) {
            SiteSetting::where('key', $key)->update([
                'value' => is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) ($value ?? ''),
            ]);
        }

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Obtiene la configuración activa de WhatsApp Cloud API (modo simulado vs Meta real).
     *
     * @return array{
     *     mode: string,
     *     is_simulated: bool,
     *     phone_number_id: string,
     *     waba_id: string,
     *     graph_version: string,
     *     access_token: string,
     *     app_secret: string,
     *     verify_token: string,
     *     has_credentials: bool,
     *     has_app_secret: bool,
     *     has_verify_token: bool,
     *     webhook_url: string
     * }
     */
    public function getWhatsAppConfig(): array
    {
        try {
            $all = $this->getAll();
        } catch (\Throwable) {
            $all = [];
        }

        $envDriver = (string) config('services.whatsapp.driver', self::WHATSAPP_MODE_SIMULATED);
        $rawMode = trim((string) ($all[self::KEY_WHATSAPP_MODE] ?? $envDriver));
        $mode = in_array($rawMode, [self::WHATSAPP_MODE_SIMULATED, self::WHATSAPP_MODE_META_CLOUD], true)
            ? $rawMode
            : self::WHATSAPP_MODE_SIMULATED;

        $phoneNumberId = trim((string) (($all[self::KEY_WHATSAPP_PHONE_NUMBER_ID] ?? '') !== ''
            ? $all[self::KEY_WHATSAPP_PHONE_NUMBER_ID]
            : config('services.whatsapp.phone_number_id', '')));

        $wabaId = trim((string) (($all[self::KEY_WHATSAPP_WABA_ID] ?? '') !== ''
            ? $all[self::KEY_WHATSAPP_WABA_ID]
            : config('services.whatsapp.business_account_id', '')));

        $accessToken = trim((string) config('services.whatsapp.access_token', ''));
        $appSecret = trim((string) config('services.whatsapp.app_secret', ''));
        $verifyToken = trim((string) config('services.whatsapp.verify_token', ''));
        $graphVersion = trim((string) config('services.whatsapp.graph_version', 'v21.0')) ?: 'v21.0';

        $hasCredentials = $phoneNumberId !== '' && $accessToken !== '';

        return [
            'mode' => $mode,
            'is_simulated' => $mode !== self::WHATSAPP_MODE_META_CLOUD || ! $hasCredentials,
            'phone_number_id' => $phoneNumberId,
            'waba_id' => $wabaId,
            'graph_version' => $graphVersion,
            'access_token' => $accessToken,
            'app_secret' => $appSecret,
            'verify_token' => $verifyToken,
            'has_credentials' => $hasCredentials,
            'has_app_secret' => $appSecret !== '',
            'has_verify_token' => $verifyToken !== '',
            'webhook_url' => url('/api/webhooks/whatsapp'),
        ];
    }

    /**
     * Obtiene configuración de horario laboral y auto-respuesta fuera de horario en CRM WhatsApp.
     *
     * @return array{
     *     enabled: bool,
     *     days: list<int>,
     *     start: string,
     *     end: string,
     *     sat_end: string,
     *     message: string
     * }
     */
    public function getWhatsAppBusinessHoursConfig(): array
    {
        try {
            $all = $this->getAll();
        } catch (\Throwable) {
            $all = [];
        }

        $enabled = filter_var($all[self::KEY_WHATSAPP_AFTER_HOURS_ENABLED] ?? '1', FILTER_VALIDATE_BOOL);

        $rawDays = trim((string) ($all[self::KEY_WHATSAPP_BUSINESS_DAYS] ?? '1,2,3,4,5,6'));
        $days = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $rawDays)),
            fn (int $day) => $day >= 1 && $day <= 7
        )));
        if ($days === []) {
            $days = [1, 2, 3, 4, 5, 6];
        }

        $start = $this->sanitizeTimeString($all[self::KEY_WHATSAPP_HOURS_START] ?? '09:00', '09:00');
        $end = $this->sanitizeTimeString($all[self::KEY_WHATSAPP_HOURS_END] ?? '18:30', '18:30');
        $satEnd = $this->sanitizeTimeString($all[self::KEY_WHATSAPP_SAT_END] ?? '14:00', '14:00');

        $defaultMessage = "¡Hola! Gracias por escribir a JC Autopartes.\n"
            ."Nuestro horario de atención es de Lunes a Viernes de {$start} a {$end} hrs y Sábados de {$start} a {$satEnd} hrs.\n"
            ."Tu consulta ya quedó registrada para un asesor y te responderemos a primera hora.\n"
            ."Mientras tanto puedes consultar piezas disponibles en: {catalog_url}";

        $message = trim((string) ($all[self::KEY_WHATSAPP_AFTER_HOURS_MESSAGE] ?? ''));

        return [
            'enabled' => $enabled,
            'days' => $days,
            'start' => $start,
            'end' => $end,
            'sat_end' => $satEnd,
            'message' => $message !== '' ? $message : $defaultMessage,
        ];
    }

    /**
     * Evalúa si la fecha/hora dada (America/Mexico_City) cae dentro del horario laboral configurado.
     */
    public function isWithinWhatsAppBusinessHours(?Carbon $at = null): bool
    {
        $config = $this->getWhatsAppBusinessHoursConfig();
        $local = ($at ?? now())->copy()->timezone('America/Mexico_City');
        $dayOfWeek = (int) $local->dayOfWeekIso; // 1 = Lunes .. 7 = Domingo

        if (! in_array($dayOfWeek, $config['days'], true)) {
            return false;
        }

        $currentMinutes = ((int) $local->format('H') * 60) + (int) $local->format('i');
        $startMinutes = $this->timeToMinutes($config['start']);
        $endTime = $dayOfWeek === 6 ? $config['sat_end'] : $config['end'];
        $endMinutes = $this->timeToMinutes($endTime);

        return $currentMinutes >= $startMinutes && $currentMinutes <= $endMinutes;
    }

    private function sanitizeTimeString(mixed $value, string $fallback): string
    {
        $clean = trim((string) $value);

        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $clean) ? $clean : $fallback;
    }

    private function timeToMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return ($h * 60) + $m;
    }

    /**
     * Obtiene la configuración efectiva de envíos y Paquetexpress (BD + .env sin exponer secretos en UI).
     *
     * @return array{
     *     mode: string,
     *     env: string,
     *     is_simulated: bool,
     *     base_url: string,
     *     timeout: int,
     *     cache_ttl: int,
     *     origin_zip: string,
     *     origin_colony: string,
     *     origin_street: string,
     *     origin_ext_number: string,
     *     origin_city: string,
     *     origin_state: string,
     *     origin_name: string,
     *     origin_phone: string,
     *     origin_email: string,
     *     default_sat_key: string,
     *     default_packaging: string,
     *     insurance_enabled: bool,
     *     quoter_user: string,
     *     quoter_password: string,
     *     quoter_type: int,
     *     quoter_token: string,
     *     rad_user: string,
     *     rad_password_base64: string,
     *     client_id: string,
     *     has_quoter_credentials: bool,
     *     has_rad_credentials: bool,
     *     tracking_token: string,
     *     tracking_cache_ttl: int,
     *     has_dedicated_tracking_token: bool,
     *     has_tracking_credentials: bool,
     *     auto_mark_delivered: bool
     * }
     */
    public function getPaquetexpressConfig(): array
    {
        try {
            $all = $this->getAll();
        } catch (\Throwable) {
            $all = [];
        }

        $rawMode = trim((string) ($all[self::KEY_SHIPPING_MODE] ?? self::SHIPPING_MODE_SIMULATED));
        $mode = in_array($rawMode, [self::SHIPPING_MODE_SIMULATED, self::SHIPPING_MODE_PAQUETEXPRESS], true)
            ? $rawMode
            : self::SHIPPING_MODE_SIMULATED;

        $dbEnv = strtolower(trim((string) ($all[self::KEY_PAQUETEXPRESS_ENV] ?? '')));
        $defaultEnv = strtolower(trim((string) config('services.paquetexpress.env', self::PAQUETEXPRESS_ENV_QA)));
        $envCandidate = in_array($dbEnv, [self::PAQUETEXPRESS_ENV_QA, self::PAQUETEXPRESS_ENV_PRODUCTION], true)
            ? $dbEnv
            : $defaultEnv;
        $env = $envCandidate === self::PAQUETEXPRESS_ENV_PRODUCTION
            ? self::PAQUETEXPRESS_ENV_PRODUCTION
            : self::PAQUETEXPRESS_ENV_QA;

        $baseUrl = $env === self::PAQUETEXPRESS_ENV_PRODUCTION
            ? (string) config('services.paquetexpress.base_url_prod', 'https://cc.paquetexpress.com.mx')
            : (string) config('services.paquetexpress.base_url_qa', 'https://qaglp.paquetexpress.com.mx');
        $baseUrl = rtrim(trim($baseUrl), '/');

        $rawZip = preg_replace('/\D+/', '', (string) ($all[self::KEY_PAQUETEXPRESS_ORIGIN_ZIP] ?? '')) ?? '';
        if (! preg_match('/^[0-9]{5}$/', $rawZip)) {
            $fallbackZip = preg_replace('/\D+/', '', (string) ($all['contact_zip'] ?? '')) ?? '';
            $rawZip = preg_match('/^[0-9]{5}$/', $fallbackZip) ? $fallbackZip : '47656';
        }

        $originColony = mb_strtoupper(trim((string) ($all[self::KEY_PAQUETEXPRESS_ORIGIN_COLONY] ?? '')));
        if ($originColony === '') {
            $fallbackColony = mb_strtoupper(trim((string) ($all['contact_colony'] ?? '')));
            $originColony = $fallbackColony !== '' ? $fallbackColony : 'LOS ADOBES';
        }

        $originStreet = mb_strtoupper(trim((string) ($all[self::KEY_PAQUETEXPRESS_ORIGIN_STREET] ?? '')));
        if ($originStreet === '') {
            $originStreet = 'BERTHA PADILLA GUTIERREZ';
        }

        $originExtNumber = mb_strtoupper(trim((string) ($all[self::KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER] ?? '')));
        if ($originExtNumber === '') {
            $originExtNumber = '2020';
        }

        $originCity = mb_strtoupper(trim((string) ($all[self::KEY_PAQUETEXPRESS_ORIGIN_CITY] ?? '')));
        if ($originCity === '') {
            $originCity = 'TEPATITLAN DE MORELOS';
        }

        $originState = mb_strtoupper(trim((string) ($all[self::KEY_PAQUETEXPRESS_ORIGIN_STATE] ?? '')));
        if ($originState === '') {
            $originState = 'JALISCO';
        }

        $originName = mb_strtoupper(trim((string) ($all['company_name'] ?? '')));
        if ($originName === '') {
            $originName = 'JC AUTOPARTES';
        }

        $rawPhone = preg_replace('/\D+/', '', (string) (($all['contact_phone_office'] ?? '') !== '' ? $all['contact_phone_office'] : ($all['contact_whatsapp_1'] ?? ''))) ?? '';
        $originPhone = strlen($rawPhone) >= 10 ? substr($rawPhone, -10) : '3781455737';

        $originEmail = trim((string) ($all['contact_email'] ?? ''));
        if ($originEmail === '' || ! filter_var($originEmail, FILTER_VALIDATE_EMAIL)) {
            $originEmail = 'contacto@jc-autopartes.com';
        }

        $rawSatKey = preg_replace('/\D+/', '', (string) ($all[self::KEY_PAQUETEXPRESS_DEFAULT_SAT_KEY] ?? '')) ?? '';
        $defaultSatKey = strlen($rawSatKey) === 8 ? $rawSatKey : '01010101';

        $defaultPackaging = mb_strtoupper(trim((string) ($all[self::KEY_PAQUETEXPRESS_DEFAULT_PACKAGING] ?? '')));
        if ($defaultPackaging === '') {
            $defaultPackaging = 'PACKETS';
        }

        $insuranceEnabled = filter_var($all[self::KEY_PAQUETEXPRESS_INSURANCE_ENABLED] ?? '0', FILTER_VALIDATE_BOOL);

        $quoterUser = trim((string) config('services.paquetexpress.quoter.user', ''));
        $quoterPassword = (string) config('services.paquetexpress.quoter.password', '');
        $quoterType = (int) config('services.paquetexpress.quoter.type', 1);
        $quoterToken = trim((string) config('services.paquetexpress.quoter.token', ''));

        $radUser = trim((string) config('services.paquetexpress.rad.user', ''));
        $radPasswordBase64 = trim((string) config('services.paquetexpress.rad.password_base64', ''));
        $clientId = trim((string) config('services.paquetexpress.rad.client_id', ''));

        $hasQuoterCredentials = $quoterUser !== '' && $quoterPassword !== '' && $quoterToken !== '';
        $hasRadCredentials = $radUser !== '' && $radPasswordBase64 !== '' && $clientId !== '';

        $trackingToken = trim((string) config('services.paquetexpress.tracking.token', ''));
        $trackingCacheTtl = max(0, (int) config('services.paquetexpress.tracking.cache_ttl', 300));
        $hasDedicatedTrackingToken = $trackingToken !== '';
        $hasTrackingCredentials = $hasDedicatedTrackingToken || $hasRadCredentials;
        $autoMarkDelivered = filter_var($all[self::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED] ?? '0', FILTER_VALIDATE_BOOL);

        return [
            'mode' => $mode,
            'env' => $env,
            'is_simulated' => $mode !== self::SHIPPING_MODE_PAQUETEXPRESS || ! $hasQuoterCredentials,
            'base_url' => $baseUrl,
            'timeout' => max(3, (int) config('services.paquetexpress.timeout', 12)),
            'cache_ttl' => max(0, (int) config('services.paquetexpress.cache_ttl', 300)),
            'origin_zip' => $rawZip,
            'origin_colony' => $originColony,
            'origin_street' => $originStreet,
            'origin_ext_number' => $originExtNumber,
            'origin_city' => $originCity,
            'origin_state' => $originState,
            'origin_name' => $originName,
            'origin_phone' => $originPhone,
            'origin_email' => $originEmail,
            'default_sat_key' => $defaultSatKey,
            'default_packaging' => $defaultPackaging,
            'insurance_enabled' => $insuranceEnabled,
            'quoter_user' => $quoterUser,
            'quoter_password' => $quoterPassword,
            'quoter_type' => $quoterType,
            'quoter_token' => $quoterToken,
            'rad_user' => $radUser,
            'rad_password_base64' => $radPasswordBase64,
            'client_id' => $clientId,
            'has_quoter_credentials' => $hasQuoterCredentials,
            'has_rad_credentials' => $hasRadCredentials,
            'tracking_token' => $trackingToken,
            'tracking_cache_ttl' => $trackingCacheTtl,
            'has_dedicated_tracking_token' => $hasDedicatedTrackingToken,
            'has_tracking_credentials' => $hasTrackingCredentials,
            'auto_mark_delivered' => $autoMarkDelivered,
        ];
    }

    /**
     * Crea o actualiza un ajuste individual y limpia la caché.
     *
     * @param  array<string, string>  $meta
     */
    public function set(string $key, ?string $value, array $meta = []): void
    {
        SiteSetting::updateOrCreate(
            ['key' => $key],
            array_merge([
                'value' => (string) ($value ?? ''),
            ], $meta)
        );

        Cache::forget(self::CACHE_KEY);
    }
}
