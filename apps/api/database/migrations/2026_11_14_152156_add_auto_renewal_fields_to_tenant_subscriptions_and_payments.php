<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->boolean('auto_renew_enabled')->default(false);
            $table->text('auto_renew_payment_method_id')->nullable();
            $table->timestamp('auto_renew_consent_at')->nullable();
            $table->foreignId('auto_renew_consented_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('auto_renew_consent_snapshot')->nullable();
        });

        Schema::table('billing_payments', function (Blueprint $table): void {
            $table->text('provider_payment_method_id')->nullable();
            $table->string('renewal_key', 100)->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table): void {
            $table->dropUnique(['renewal_key']);
            $table->dropColumn(['renewal_key', 'provider_payment_method_id']);
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('auto_renew_consented_by');
            $table->dropColumn([
                'auto_renew_enabled',
                'auto_renew_payment_method_id',
                'auto_renew_consent_at',
                'auto_renew_consent_snapshot',
            ]);
        });
    }
};
