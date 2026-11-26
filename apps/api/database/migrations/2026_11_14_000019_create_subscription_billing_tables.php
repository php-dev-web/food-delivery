<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('subscription_plans')) {
            Schema::create('subscription_plans', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 80);
                $table->string('slug', 80)->unique();
                $table->decimal('amount', 10, 2);
                $table->char('currency', 3)->default('RUB');
                $table->unsignedSmallInteger('duration_days');
                $table->unsignedInteger('max_products')->nullable();
                $table->unsignedInteger('max_branches')->nullable();
                $table->unsignedInteger('max_domains')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index(['is_active', 'amount']);
            });
        }

        if (!Schema::hasTable('tenant_subscriptions')) {
            throw new RuntimeException('The tenant_subscriptions table must exist before subscription billing is enabled.');
        }
        if (!Schema::hasColumn('tenant_subscriptions', 'subscription_plan_id')) {
            Schema::table('tenant_subscriptions', function (Blueprint $table): void {
                $table->foreignId('subscription_plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
            });
        }

        if (!Schema::hasTable('billing_payments')) {
            Schema::create('billing_payments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
                $table->foreignId('subscription_plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
                $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('provider_payment_id', 100)->nullable()->unique();
                $table->uuid('idempotence_key')->unique();
                $table->string('status', 24)->default('creating');
                $table->decimal('amount', 10, 2);
                $table->char('currency', 3)->default('RUB');
                $table->json('plan_snapshot');
                $table->text('confirmation_url')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'created_at']);
                $table->index(['status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        // This migration file was renamed after deployment. If both its legacy
        // and canonical entries are recorded, rolling back the rename must not
        // remove existing subscription or payment data.
        if (Schema::hasTable('migrations') && DB::table('migrations')
            ->where('migration', 'like', '2026_11_14_000019_create%_billing_tables')
            ->count() > 1) {
            return;
        }

        Schema::dropIfExists('billing_payments');
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('subscription_plan_id');
        });
        Schema::dropIfExists('subscription_plans');
    }
};
