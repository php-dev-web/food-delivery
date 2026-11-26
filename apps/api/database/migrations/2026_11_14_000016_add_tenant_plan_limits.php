<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->unsignedInteger('max_products')->nullable();
            $table->unsignedInteger('max_branches')->nullable();
            $table->unsignedInteger('max_domains')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['max_products', 'max_branches', 'max_domains']);
        });
    }
};
