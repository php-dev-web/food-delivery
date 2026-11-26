<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iiko_webhook_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('organization_id', 80)->unique();
            $table->char('auth_token_hash', 64)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iiko_webhook_subscriptions');
    }
};
