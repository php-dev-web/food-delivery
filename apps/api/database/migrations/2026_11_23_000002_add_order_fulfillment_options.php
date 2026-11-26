<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->boolean('accepts_delivery')->default(true);
            $table->boolean('accepts_pickup')->default(false);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('fulfillment_type', 16)->default('delivery');
            $table->string('address', 500)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('orders')->whereNull('address')->update(['address' => 'Самовывоз']);
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('address', 500)->nullable(false)->change();
            $table->dropColumn('fulfillment_type');
        });
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['accepts_delivery', 'accepts_pickup']);
        });
    }
};
