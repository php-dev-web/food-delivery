<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('mobile_app_id', 160)->nullable()->unique();
            $table->string('mobile_app_name', 80)->nullable();
        });

        DB::table('tenants')->orderBy('id')->get(['id', 'name', 'storefront_name'])->each(function ($tenant): void {
            DB::table('tenants')->where('id', $tenant->id)->update([
                'mobile_app_id' => 'com.eda.company'.$tenant->id,
                'mobile_app_name' => mb_substr((string) ($tenant->storefront_name ?: $tenant->name), 0, 80),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropUnique(['mobile_app_id']);
            $table->dropColumn(['mobile_app_id', 'mobile_app_name']);
        });
    }
};

