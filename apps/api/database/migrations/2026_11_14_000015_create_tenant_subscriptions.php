<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tenant_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('plan_name', 80)->default('Пилот');
            $table->string('status', 24)->default('active');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
            $table->index(['status', 'ends_on']);
        });

        DB::table('tenants')->orderBy('id')->get(['id'])->each(function (object $tenant): void {
            DB::table('tenant_subscriptions')->insert([
                'tenant_id' => $tenant->id,
                'plan_name' => 'Пилот',
                'status' => 'active',
                'starts_on' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_subscriptions');
    }
};
