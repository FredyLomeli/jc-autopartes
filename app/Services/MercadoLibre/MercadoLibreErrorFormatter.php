<?php

namespace App\Services\MercadoLibre;

/**
 * Traduce errores técnicos de la API de Mercado Libre a mensajes claros y accionables en español
 * para los operadores del panel administrativo, conservando códigos técnicos entre paréntesis.
 */
class MercadoLibreErrorFormatter
{
    /**
     * @var array<string, string>
     */
    private const ATTRIBUTE_LABELS = [
        'seller_package_height' => 'Alto del paquete',
        'seller_package_width' => 'Ancho del paquete',
        'seller_package_length' => 'Largo / Profundidad del paquete',
        'seller_package_weight' => 'Peso del paquete',
        'RIM_DIAMETER' => 'Diámetro del rin',
        'RIM_WIDTH' => 'Ancho del rin',
        'OFFSET' => 'Offset',
        'WEIGHT' => 'Peso',
        'PART_NUMBER' => 'Número de parte',
        'BRAND' => 'Marca',
        'MODEL' => 'Modelo',
        'SIDE' => 'Lado',
        'POSITION' => 'Posición',
        'OEM' => 'Código OEM',
        'VEHICLE_TYPE' => 'Tipo de vehículo',
    ];

    /**
     * Indica si el error corresponde a una validación de datos (HTTP 400/422) que no debe reintentarse en cola.
     */
    public static function isValidationError(string $rawMessage): bool
    {
        return preg_match('/(HTTP\s*(400|422))|validation error|body\.invalid/i', $rawMessage) === 1;
    }

    /**
     * Convierte un mensaje técnico de error de Mercado Libre en un texto explícito en español.
     */
    public static function format(string $rawMessage): string
    {
        $clean = trim($rawMessage);
        if ($clean === '') {
            return 'Mercado Libre rechazó la operación sin devolver detalle adicional.';
        }

        // 1. Medidas de paquete demasiado pequeñas
        if (preg_match('/packaging attributes\s*\[([^\]]+)\]\s*are too small/i', $clean, $m) === 1) {
            $labels = self::formatAttributeList($m[1]);

            return "Mercado Libre rechazó la medida de {$labels} por ser demasiado pequeña para este tipo de pieza. Aumenta esa medida en cm y vuelve a guardar.";
        }

        // 2. Medidas de paquete demasiado grandes / exceden el máximo
        if (
            preg_match('/packaging attributes\s*\[([^\]]+)\]/i', $clean, $m) === 1
            && preg_match('/too large|exceed|maximum|greater than/i', $clean) === 1
        ) {
            $labels = self::formatAttributeList($m[1]);

            return "Mercado Libre rechazó la medida de {$labels} por exceder el máximo permitido para envío. Revisa las dimensiones reales del paquete y vuelve a guardar.";
        }

        // 3. Medidas de paquete no enteras o con formato inválido
        if (
            stripos($clean, 'only integers are accepted') !== false
            || preg_match('/attributes\s*\[(seller_package_[^\]]+)\].*wrong format/i', $clean) === 1
        ) {
            $labels = preg_match('/attributes\s*\[([^\]]+)\]/i', $clean, $m) === 1
                ? self::formatAttributeList($m[1])
                : 'dimensiones y peso del paquete';

            return "Mercado Libre exige medidas enteras sin decimales (cm para largo/ancho/alto y gramos para peso) en {$labels}.";
        }

        // 4. Unidad inválida en atributo number_unit (ej. RIM_DIAMETER)
        if (preg_match('/Attribute\s+([A-Z0-9_]+)\s+with value\s+(.+?)\s+is required and was omitted.*unit is not valid/i', $clean, $m) === 1) {
            $attrId = strtoupper($m[1]);
            $value = trim($m[2]);
            $label = self::ATTRIBUTE_LABELS[$attrId] ?? $attrId;

            return "El atributo obligatorio «{$label}» ({$attrId}) recibió «{$value}» sin unidad válida. Indica el número seguido de su unidad (ej. {$value} \" o {$value} pulgadas) y vuelve a guardar.";
        }

        // 5. Atributos obligatorios faltantes
        if (preg_match('/attributes\s*\[([^\]]+)\]\s*are required/i', $clean, $m) === 1) {
            $labels = self::formatAttributeList($m[1]);

            return "Faltan atributos obligatorios requeridos por Mercado Libre para esta categoría: {$labels}. Complétalos en la ficha y vuelve a guardar.";
        }
        if (preg_match('/missing required attribute\s+([A-Z0-9_]+)/i', $clean, $m) === 1) {
            $labels = self::formatAttributeList($m[1]);

            return "Faltan atributos obligatorios requeridos por Mercado Libre para esta categoría: {$labels}. Complétalos en la ficha y vuelve a guardar.";
        }

        // 6. Categoría inválida o no hoja
        if (
            preg_match('/invalid property type:\s*\[category_id\]/i', $clean) === 1
            || preg_match('/category_id.*not_leaf|invalid.*category/i', $clean) === 1
        ) {
            return 'La categoría de Mercado Libre no es válida o no es una categoría final (hoja). Usa el botón «Sugerir» para elegir una categoría válida (ej. MLM22582).';
        }

        // 7. Autenticación / permisos
        if (preg_match('/HTTP\s*(401|403)|invalid_token|unauthorized/i', $clean) === 1) {
            return 'La sesión con Mercado Libre expiró o no tiene permisos suficientes. Reconecta tu cuenta en Ajustes → Mercado Libre.';
        }

        // 8. Límite de peticiones (HTTP 429)
        if (preg_match('/HTTP\s*429/i', $clean) === 1) {
            return 'Mercado Libre limitó temporalmente las peticiones; el sistema reintentará automáticamente en unos segundos.';
        }

        // 9. Respaldo conciso conservando el detalle técnico
        if (preg_match('/\(HTTP\s*[45]\d{2}[^)]*\):\s*(.+)$/is', $clean, $m) === 1) {
            $detail = trim($m[1]);

            return "Mercado Libre rechazó la operación: {$detail}";
        }

        return $clean;
    }

    private static function formatAttributeList(string $rawList): string
    {
        $parts = array_filter(array_map('trim', explode(',', $rawList)));
        $formatted = [];

        foreach ($parts as $part) {
            $lower = strtolower($part);
            $upper = strtoupper($part);
            $label = self::ATTRIBUTE_LABELS[$lower] ?? self::ATTRIBUTE_LABELS[$upper] ?? null;

            $formatted[] = $label !== null ? "{$label} ({$part})" : $part;
        }

        return implode(', ', $formatted);
    }
}
