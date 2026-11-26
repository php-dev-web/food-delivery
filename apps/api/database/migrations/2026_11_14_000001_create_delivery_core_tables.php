<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('slug')->unique(); $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('branches', function (Blueprint $table): void {
            $table->id(); $table->foreignId('tenant_id')->constrained()->cascadeOnDelete(); $table->string('name'); $table->boolean('is_active')->default(true); $table->timestamps();
            $table->index(['tenant_id', 'is_active']);
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id(); $table->foreignId('tenant_id')->constrained()->cascadeOnDelete(); $table->string('name'); $table->text('description')->nullable();
            $table->string('category')->default('Меню'); $table->decimal('price', 10, 2); $table->string('emoji', 16)->nullable(); $table->boolean('is_available')->default(true);
            $table->string('iiko_product_id')->nullable(); $table->timestamps(); $table->index(['tenant_id', 'is_available']);
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id(); $table->foreignId('tenant_id')->constrained()->cascadeOnDelete(); $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('public_id')->unique(); $table->string('customer_phone', 40); $table->string('address', 500); $table->string('status', 32)->default('new');
            $table->string('sync_status', 32)->default('pending'); $table->decimal('subtotal', 10, 2); $table->decimal('total', 10, 2);
            $table->string('iiko_correlation_id')->nullable(); $table->string('iiko_order_id')->nullable(); $table->timestamps();
            $table->index(['tenant_id', 'created_at']); $table->index(['tenant_id', 'sync_status']);
        });
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id(); $table->foreignId('order_id')->constrained()->cascadeOnDelete(); $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name_snapshot'); $table->decimal('unit_price', 10, 2); $table->unsignedSmallInteger('quantity'); $table->decimal('line_total', 10, 2); $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items'); Schema::dropIfExists('orders'); Schema::dropIfExists('products'); Schema::dropIfExists('branches'); Schema::dropIfExists('tenants');
    }
};
