<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mercadolibre_orders', function (Blueprint $table) {
            $table->id();
            $table->string('external_order_id', 64)->unique();
            $table->string('seller_id', 32)->nullable();
            $table->string('status', 32)->default('paid')->index();
            $table->timestamp('date_created')->nullable();
            $table->timestamp('date_closed')->nullable()->index();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('sale_fee_total', 12, 2)->default(0);
            $table->string('currency_id', 8)->default('MXN');
            $table->string('buyer_nickname', 120)->nullable();
            $table->unsignedInteger('items_count')->default(0);
            $table->json('raw_payload')->nullable();
            $table->timestamps();
        });

        Schema::create('mercadolibre_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mercadolibre_order_id')->constrained('mercadolibre_orders')->onDelete('cascade');
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('external_item_id', 32)->nullable()->index();
            $table->string('title', 255);
            $table->string('category', 120)->index();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('sale_fee', 12, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mercadolibre_order_items');
        Schema::dropIfExists('mercadolibre_orders');
    }
};
