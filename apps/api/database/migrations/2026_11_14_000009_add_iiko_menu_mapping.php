<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('iiko_external_menu_id', 80)->nullable();
            $table->string('iiko_price_category_id', 80)->nullable();
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->string('iiko_size_id', 80)->nullable();
            $table->string('image_url', 2048)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['iiko_external_menu_id', 'iiko_price_category_id']);
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['iiko_size_id', 'image_url']);
        });
    }
};
