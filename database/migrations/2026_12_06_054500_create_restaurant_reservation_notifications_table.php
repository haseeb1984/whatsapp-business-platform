<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('restaurant_reservation_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('restaurant_reservation_id');
            $table->string('event', 24);
            $table->string('status', 32)->default('pending');
            $table->uuid('message_id')->nullable();
            $table->string('failure_reason', 80)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'restaurant_reservation_id', 'event'], 'restaurant_reservation_notification_once');
            $table->foreign(['tenant_id', 'restaurant_reservation_id'])
                ->references(['tenant_id', 'id'])->on('restaurant_reservations')->cascadeOnDelete();
            $table->index(['tenant_id', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE restaurant_reservation_notifications ADD CONSTRAINT restaurant_reservation_notifications_event_check CHECK (event IN ('confirmed', 'cancelled'))");
            DB::statement("ALTER TABLE restaurant_reservation_notifications ADD CONSTRAINT restaurant_reservation_notifications_status_check CHECK (status IN ('pending', 'processing', 'queued', 'sent', 'template_required', 'needs_staff_action', 'not_applicable'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_reservation_notifications');
    }
};
