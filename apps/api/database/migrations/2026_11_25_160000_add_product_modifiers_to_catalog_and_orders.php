<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->json('modifier_groups')->nullable();
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->json('modifiers_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('modifiers_snapshot');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('modifier_groups');
        });
    }
};
