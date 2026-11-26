<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('pos_adapter', 16)->default('fake');
            $table->text('iiko_api_key')->nullable();
            $table->string('iiko_organization_id', 80)->nullable();
            $table->string('iiko_terminal_group_id', 80)->nullable();
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('iiko_terminal_group_id', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['pos_adapter', 'iiko_api_key', 'iiko_organization_id', 'iiko_terminal_group_id']);
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn('iiko_terminal_group_id');
        });
    }
};
