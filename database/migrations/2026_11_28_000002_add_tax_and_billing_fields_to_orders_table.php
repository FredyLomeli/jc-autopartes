<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('discount_amount', 10, 2)->default(0.00)->after('items_subtotal');
            $table->boolean('requires_invoice')->default(false)->after('discount_amount');
            $table->decimal('tax_rate', 5, 4)->default(0.0000)->after('requires_invoice');
            $table->decimal('tax_amount', 10, 2)->default(0.00)->after('tax_rate');
            $table->string('billing_rfc', 13)->nullable()->after('tax_amount');
            $table->string('billing_name', 255)->nullable()->after('billing_rfc');
            $table->string('billing_tax_regime', 10)->nullable()->after('billing_name');
            $table->string('billing_cfdi_use', 10)->nullable()->after('billing_tax_regime');
            $table->string('billing_postal_code', 10)->nullable()->after('billing_cfdi_use');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'discount_amount',
                'requires_invoice',
                'tax_rate',
                'tax_amount',
                'billing_rfc',
                'billing_name',
                'billing_tax_regime',
                'billing_cfdi_use',
                'billing_postal_code',
            ]);
        });
    }
};
