<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('mercadolibre_sync_status', 32)->nullable()->after('last_synced_at');
            $table->text('mercadolibre_sync_error')->nullable()->after('mercadolibre_sync_status');
            $table->timestamp('mercadolibre_pushed_at')->nullable()->after('mercadolibre_sync_error');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'mercadolibre_sync_status',
                'mercadolibre_sync_error',
                'mercadolibre_pushed_at',
            ]);
        });
    }
};
