<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_deletion_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('customer_id');
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->string('status', 20)->default('scheduled');
            $table->timestampTz('requested_at');
            $table->timestampTz('scheduled_for');
            $table->timestampTz('advance_notified_at')->nullable();
            $table->timestampTz('hold_notified_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->index(['tenant_id', 'status', 'scheduled_for'], 'customer_deletion_due_lookup');
            $table->index(['tenant_id', 'customer_id', 'status'], 'customer_deletion_active_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_deletion_requests');
    }
};