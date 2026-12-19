<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mercadolibre_sync_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('mercadolibre_id', 32)->nullable()->index();
            $table->string('direction', 16)->index(); // web_to_ml | ml_to_web
            $table->string('trigger', 24); // webhook | cron | manual | checkout | audit
            $table->string('event', 32)->index(); // created | updated | paused | closed | stock_sync | dimensions_sync | unlinked | error
            $table->string('summary', 500);
            $table->json('payload_excerpt')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['product_id', 'created_at'], 'ml_sync_events_product_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mercadolibre_sync_events');
    }
};
