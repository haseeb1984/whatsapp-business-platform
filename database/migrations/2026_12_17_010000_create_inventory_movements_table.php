<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('product_id');
            $table->uuid('order_id')->nullable();
            $table->uuid('order_item_id')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('movement_type', 32);
            $table->string('variant_id', 64)->nullable();
            $table->integer('quantity_delta');
            $table->unsignedInteger('stock_before');
            $table->unsignedInteger('stock_after');
            $table->string('reason', 500);
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['tenant_id', 'order_id'])->references(['tenant_id', 'id'])->on('orders')->nullOnDelete();
            $table->foreign(['tenant_id', 'order_item_id'])->references(['tenant_id', 'id'])->on('order_items')->nullOnDelete();
            $table->index(['tenant_id', 'product_id', 'created_at'], 'inventory_movements_product_history');
            $table->index(['tenant_id', 'order_id'], 'inventory_movements_order_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
    }
};
