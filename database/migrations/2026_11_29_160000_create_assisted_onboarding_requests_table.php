<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('assisted_onboarding_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('onboarding_package_id')->nullable()->index();
            $table->string('package_name_snapshot', 80);
            $table->decimal('setup_fee_snapshot', 12, 2);
            $table->char('currency_snapshot', 3);
            $table->string('contact_name', 120);
            $table->string('business_name', 160);
            $table->string('email', 255)->index();
            $table->string('phone', 40);
            $table->string('business_type', 60);
            $table->text('requirements')->nullable();
            $table->boolean('consent_to_contact')->default(false);
            $table->string('status', 24)->default('requested')->index();
            $table->string('payment_status', 24)->default('pending')->index();
            $table->text('internal_notes')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assisted_onboarding_requests');
    }
};
