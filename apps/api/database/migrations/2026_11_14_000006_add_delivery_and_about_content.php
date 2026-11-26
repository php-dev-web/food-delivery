<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedSmallInteger('delivery_min_minutes')->nullable();
            $table->unsignedSmallInteger('delivery_max_minutes')->nullable();
            $table->decimal('free_delivery_minimum', 10, 2)->nullable();
            $table->string('opening_hours', 120)->nullable();
            $table->string('about_title', 160)->nullable();
            $table->text('about_text')->nullable();
        });

        DB::table('tenants')->whereNull('delivery_min_minutes')->update(['delivery_min_minutes' => 35]);
        DB::table('tenants')->whereNull('delivery_max_minutes')->update(['delivery_max_minutes' => 55]);
        DB::table('tenants')->whereNull('free_delivery_minimum')->update(['free_delivery_minimum' => 1500]);
        DB::table('tenants')->whereNull('opening_hours')->update(['opening_hours' => 'Ежедневно, 11:00–23:00']);
        DB::table('tenants')->whereNull('about_title')->update(['about_title' => 'Еда, которая собирает вместе']);
        DB::table('tenants')->whereNull('about_text')->update(['about_text' => 'Расскажите гостям о вашей кухне, команде и том, что делает вашу доставку особенной.']);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['delivery_min_minutes', 'delivery_max_minutes', 'free_delivery_minimum', 'opening_hours', 'about_title', 'about_text']);
        });
    }
};
