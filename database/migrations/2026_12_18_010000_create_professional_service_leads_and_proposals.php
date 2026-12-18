<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('professional_service_leads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('customer_id');
            $table->uuid('conversation_id')->nullable();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 180)->nullable();
            $table->string('service_interest', 180)->nullable();
            $table->text('scope_summary')->nullable();
            $table->string('budget_currency', 3)->nullable();
            $table->decimal('budget_amount', 12, 2)->nullable();
            $table->string('preferred_timeline', 120)->nullable();
            $table->text('qualification_data')->nullable();
            $table->string('status', 32)->default('new');
            $table->timestampTz('qualified_at')->nullable();
            $table->timestampTz('converted_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->unique(['tenant_id', 'id'], 'professional_leads_tenant_id_unique');
            $table->foreign('conversation_id')->references('id')->on('conversations')->nullOnDelete();
            $table->index(['tenant_id', 'status', 'updated_at'], 'professional_leads_status_lookup');
            $table->index(['tenant_id', 'customer_id', 'created_at'], 'professional_leads_customer_lookup');
        });

        Schema::create('professional_service_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('lead_id');
            $table->unsignedInteger('revision');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 180);
            $table->text('scope_summary');
            $table->text('line_items');
            $table->decimal('subtotal_amount', 12, 2);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->string('currency', 3);
            $table->string('status', 24)->default('draft');
            $table->timestampTz('valid_until')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('declined_at')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'lead_id'])->references(['tenant_id', 'id'])->on('professional_service_leads')->cascadeOnDelete();
            $table->unique(['tenant_id', 'lead_id', 'revision'], 'professional_proposal_revision_unique');
            $table->index(['tenant_id', 'status', 'updated_at'], 'professional_proposals_status_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('professional_service_proposals');
        Schema::dropIfExists('professional_service_leads');
    }
};
