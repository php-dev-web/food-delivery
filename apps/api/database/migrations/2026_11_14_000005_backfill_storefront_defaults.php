<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('tenants') || !Schema::hasColumn('tenants', 'storefront_name')) {
            return;
        }

        DB::table('tenants')->whereNull('storefront_name')->update(['storefront_name' => DB::raw('name')]);
        DB::table('tenants')->whereNull('tagline')->update(['tagline' => 'Свежая еда с доставкой']);
        DB::table('tenants')->whereNull('hero_title')->update(['hero_title' => 'Закажите любимые блюда']);
        DB::table('tenants')->whereNull('hero_description')->update(['hero_description' => 'Выберите блюда из меню и оформите заказ онлайн.']);
    }

    public function down(): void
    {
        // Keep populated storefront content when rolling back application code.
    }
};
