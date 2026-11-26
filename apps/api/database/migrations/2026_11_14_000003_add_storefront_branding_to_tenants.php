<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('storefront_name', 160)->nullable();
            $table->string('tagline', 160)->nullable();
            $table->string('hero_title', 160)->nullable();
            $table->string('hero_description', 500)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('primary_color', 7)->default('#d9ef69');
            $table->string('accent_color', 7)->default('#f36f45');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['storefront_name', 'tagline', 'hero_title', 'hero_description', 'phone', 'address', 'primary_color', 'accent_color']);
        });
    }
};
