<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('customer_id');
            $table->uuid('restaurant_table_id')->nullable();
            $table->unsignedSmallInteger('party_size');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('hold_expires_at')->nullable();
            $table->string('status', 24)->default('pending_confirmation');
            $table->string('source', 24)->default('whatsapp');
            $table->string('idempotency_key', 128);
            $table->text('customer_note')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->foreign(['tenant_id', 'customer_id'])
                ->references(['tenant_id', 'id'])->on('customers')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'restaurant_table_id'])
                ->references(['tenant_id', 'id'])->on('restaurant_tables')->restrictOnDelete();
            $table->index(['tenant_id', 'restaurant_table_id', 'starts_at', 'ends_at', 'status'], 'restaurant_reservations_table_slot_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_reservations');
    }
};
