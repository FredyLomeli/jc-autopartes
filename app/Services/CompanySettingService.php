<?php

namespace App\Services;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;

class CompanySettingService
{
    public const KEY_MP_MSI_ENABLED = 'mp_msi_enabled';

    public const KEY_MP_MSI_MAX_INSTALLMENTS = 'mp_msi_max_installments';

    public const KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS = 'ml_auto_publish_new_products';

    public const KEY_ML_DEFAULT_LISTING_TYPE = 'ml_default_listing_type';

    public const KEY_COMPANY_YOUTUBE_URL = 'company_youtube_url';

    public const ML_LISTING_TYPE_CLASSIC = 'gold_special';

    public const ML_LISTING_TYPE_PREMIUM = 'gold_pro';

    private const CACHE_KEY = 'jc_site_settings_all';
    private const CACHE_TTL = 3600; // 1 hora en segundos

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
        $configured = trim((string) $this->get('contact_whatsapp_1', ''));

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
