<?php

namespace Tests\Unit;

use App\Services\MercadoLibre\MercadoLibreErrorFormatter;
use PHPUnit\Framework\TestCase;

class MercadoLibreErrorFormatterTest extends TestCase
{
    public function test_formats_package_dimensions_too_small_error(): void
    {
        $raw = 'Error al actualizar publicación MLM3889883374 en Mercado Libre (HTTP 400): Validation error — The packaging attributes [seller_package_height] are too small for the product dimensions';

        $formatted = MercadoLibreErrorFormatter::format($raw);

        $this->assertStringContainsString('Alto del paquete (seller_package_height)', $formatted);
        $this->assertStringContainsString('demasiado pequeña', $formatted);
        $this->assertTrue(MercadoLibreErrorFormatter::isValidationError($raw));
    }

    public function test_formats_package_dimensions_non_integer_error(): void
    {
        $raw = 'Error al actualizar publicación MLM3029957971 en Mercado Libre (HTTP 400): Validation error — The attributes [seller_package_width] are in the wrong format - Only integers are accepted for dimensions and weight';

        $formatted = MercadoLibreErrorFormatter::format($raw);

        $this->assertStringContainsString('medidas enteras sin decimales', $formatted);
        $this->assertStringContainsString('Ancho del paquete (seller_package_width)', $formatted);
        $this->assertTrue(MercadoLibreErrorFormatter::isValidationError($raw));
    }

    public function test_formats_invalid_unit_attribute_error(): void
    {
        $raw = 'Error al crear publicación en Mercado Libre (HTTP 400): Validation error — Attribute RIM_DIAMETER with value 18 is required and was omitted. The provided unit is not valid.';

        $formatted = MercadoLibreErrorFormatter::format($raw);

        $this->assertStringContainsString('Diámetro del rin', $formatted);
        $this->assertStringContainsString('RIM_DIAMETER', $formatted);
        $this->assertStringContainsString('18', $formatted);
        $this->assertStringContainsString('pulgadas', $formatted);
    }

    public function test_formats_missing_required_attributes_error(): void
    {
        $raw1 = 'Error al crear publicación (HTTP 400): Validation error — The attributes [PART_NUMBER] are required for category MLM158318.';
        $raw2 = 'Error al crear publicación (HTTP 400): Validation error: missing required attribute POSITION';

        $this->assertStringContainsString('Número de parte (PART_NUMBER)', MercadoLibreErrorFormatter::format($raw1));
        $this->assertStringContainsString('Posición (POSITION)', MercadoLibreErrorFormatter::format($raw2));
    }

    public function test_formats_invalid_category_auth_and_rate_limit_errors(): void
    {
        $catErr = 'Error al crear publicación (HTTP 400): body.invalid_field_types — invalid property type: [category_id] expected Alphanumeric String';
        $authErr = 'Error al actualizar publicación (HTTP 401): invalid_token';
        $rateErr = 'Error al actualizar publicación (HTTP 429 - Límite de velocidad alcanzado, reintento en 30s): Too many requests';

        $this->assertStringContainsString('categoría de Mercado Libre no es válida', MercadoLibreErrorFormatter::format($catErr));
        $this->assertStringContainsString('Ajustes → Mercado Libre', MercadoLibreErrorFormatter::format($authErr));
        $this->assertStringContainsString('reintentará automáticamente', MercadoLibreErrorFormatter::format($rateErr));
        $this->assertFalse(MercadoLibreErrorFormatter::isValidationError($rateErr));
        $this->assertFalse(MercadoLibreErrorFormatter::isValidationError('cURL error 28: Operation timed out'));
    }
}
