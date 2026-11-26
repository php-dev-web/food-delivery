<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mobile_app_builds', function (Blueprint $table): void {
            $table->string('build_type', 16)->default('preview')->after('platform');
        });
    }

    public function down(): void
    {
        Schema::table('mobile_app_builds', function (Blueprint $table): void {
            $table->dropColumn('build_type');
        });
    }
};
