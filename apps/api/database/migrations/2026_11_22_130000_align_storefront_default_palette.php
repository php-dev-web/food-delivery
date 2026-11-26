<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        DB::table('tenants')->where('primary_color', '#d9ef69')->update(['primary_color' => '#fff0df']);
        DB::table('tenants')->where('accent_color', '#f36f45')->update(['accent_color' => '#f08300']);

        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('primary_color', 7)->default('#fff0df')->change();
            $table->string('accent_color', 7)->default('#f08300')->change();
        });
    }

    public function down(): void
    {
        DB::table('tenants')->where('primary_color', '#fff0df')->update(['primary_color' => '#d9ef69']);
        DB::table('tenants')->where('accent_color', '#f08300')->update(['accent_color' => '#f36f45']);

        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('primary_color', 7)->default('#d9ef69')->change();
            $table->string('accent_color', 7)->default('#f36f45')->change();
        });
    }
};
