<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 32)->default('admin')->index()->after('email');
            $table->string('area', 32)->default('administracion')->index()->after('role');
            $table->boolean('is_active')->default(true)->index()->after('area');
            $table->boolean('available_for_crm')->default(true)->index()->after('is_active');
            $table->timestamp('last_assigned_crm_at')->nullable()->index()->after('available_for_crm');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropIndex(['area']);
            $table->dropIndex(['is_active']);
            $table->dropIndex(['available_for_crm']);
            $table->dropIndex(['last_assigned_crm_at']);
            $table->dropColumn([
                'role',
                'area',
                'is_active',
                'available_for_crm',
                'last_assigned_crm_at',
            ]);
        });
    }
};
