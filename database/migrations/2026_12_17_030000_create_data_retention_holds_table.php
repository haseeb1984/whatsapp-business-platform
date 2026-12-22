<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('data_retention_holds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('record_type', 32);
            $table->uuid('record_id');
            $table->text('reason');
            $table->foreignId('placed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->foreignId('released_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'record_type', 'record_id', 'released_at'], 'retention_holds_record_lookup');
            $table->index(['tenant_id', 'expires_at'], 'retention_holds_expiry_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_retention_holds');
    }
};