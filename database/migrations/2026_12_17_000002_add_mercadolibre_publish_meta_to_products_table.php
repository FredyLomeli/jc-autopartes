<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('mercadolibre_category_id', 40)
                ->nullable()
                ->after('mercadolibre_permalink');
            $table->string('mercadolibre_listing_type', 32)
                ->nullable()
                ->after('mercadolibre_category_id');
            $table->json('mercadolibre_publish_attributes')
                ->nullable()
                ->after('mercadolibre_listing_type');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'mercadolibre_category_id',
                'mercadolibre_listing_type',
                'mercadolibre_publish_attributes',
            ]);
        });
    }
};
