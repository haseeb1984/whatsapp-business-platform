<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_reservation_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('reservation_id')->nullable();
            $table->string('state', 32)->default('awaiting_party_size');
            $table->unsignedSmallInteger('party_size')->nullable();
            $table->date('local_date')->nullable();
            $table->time('local_time')->nullable();
            $table->timestampTz('expires_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'conversation_id']);
            $table->foreign(['tenant_id', 'conversation_id'])
                ->references(['tenant_id', 'id'])->on('conversations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'reservation_id'])
                ->references(['tenant_id', 'id'])->on('restaurant_reservations')->restrictOnDelete();
            $table->index(['tenant_id', 'state', 'expires_at'], 'restaurant_reservation_sessions_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_reservation_sessions');
    }
};
