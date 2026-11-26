<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->uuid('iiko_submission_key')->nullable()->after('public_id')->unique();
        });

        DB::table('orders')->whereNull('iiko_submission_key')->update([
            'iiko_submission_key' => DB::raw('public_id'),
        ]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['iiko_submission_key']);
            $table->dropColumn('iiko_submission_key');
        });
    }
};
