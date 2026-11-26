<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->uuid('request_key')->nullable();
            $table->char('request_fingerprint', 64)->nullable();
            $table->unique(['tenant_id', 'request_key'], 'orders_tenant_request_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique('orders_tenant_request_key_unique');
            $table->dropColumn(['request_key', 'request_fingerprint']);
        });
    }
};
