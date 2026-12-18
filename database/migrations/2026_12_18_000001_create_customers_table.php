<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->string('email', 255)->nullable()->index();
            $table->string('phone', 32)->nullable();
            $table->string('normalized_phone', 24)->nullable()->unique();
            $table->string('mercadolibre_buyer_id', 32)->nullable()->unique();
            $table->string('mercadolibre_nickname', 120)->nullable()->index();
            $table->string('rfc', 20)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('state', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('source', 32)->default('web')->index();
            $table->timestamp('last_order_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('customer_id')
                ->nullable()
                ->after('order_number')
                ->constrained('customers')
                ->nullOnDelete();
        });

        Schema::table('mercadolibre_orders', function (Blueprint $table) {
            $table->foreignId('customer_id')
                ->nullable()
                ->after('external_order_id')
                ->constrained('customers')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mercadolibre_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
        });

        Schema::dropIfExists('customers');
    }
};
