<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('order_status_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('order_id');
            $table->string('event', 24);
            $table->string('status', 32)->default('pending');
            $table->string('failure_reason', 80)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'order_id', 'event'], 'order_status_notification_once');
            $table->foreign(['tenant_id', 'order_id'])
                ->references(['tenant_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index(['tenant_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE order_status_notifications ADD CONSTRAINT order_status_notifications_event_check CHECK (event IN ('confirmed', 'processing', 'ready', 'shipped', 'fulfilled', 'cancelled', 'delivery_fee_confirmed'))");
            DB::statement("ALTER TABLE order_status_notifications ADD CONSTRAINT order_status_notifications_status_check CHECK (status IN ('pending', 'processing', 'queued', 'template_required', 'needs_staff_action', 'not_applicable'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_notifications');
    }
};
