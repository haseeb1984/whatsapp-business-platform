<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('commerce_order_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->string('state', 32)->default('awaiting_product');
            $table->uuid('product_id')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->text('shipping_address')->nullable();
            $table->uuid('order_id')->nullable();
            $table->string('last_inbound_message_id', 191)->nullable();
            $table->text('last_reply')->nullable();
            $table->timestampTz('expires_at');
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'conversation_id'])->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['tenant_id', 'order_id'])->references(['tenant_id', 'id'])->on('orders')->restrictOnDelete();
            $table->unique(['tenant_id', 'conversation_id']);
            $table->index(['tenant_id', 'state', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_order_sessions');
    }
};
