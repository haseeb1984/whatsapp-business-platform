<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_packages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80);
            $table->string('slug', 100)->unique();
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2);
            $table->char('currency', 3)->default('PKR');
            $table->jsonb('features')->default('[]');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        DB::table('onboarding_packages')->insert([
            ['id' => (string) Str::uuid(), 'name' => 'Basic', 'slug' => 'basic', 'description' => 'Business profile, approved FAQs, Groq connection and basic automation setup.', 'price' => 2000, 'currency' => 'PKR', 'features' => json_encode(['Business profile', 'Approved FAQs and knowledge', 'Groq connection', 'Basic automation']), 'is_active' => true, 'sort_order' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'name' => 'Standard', 'slug' => 'standard', 'description' => 'Basic setup plus email, calendar and WhatsApp connection assistance.', 'price' => 3500, 'currency' => 'PKR', 'features' => json_encode(['Everything in Basic', 'SMTP setup', 'Google Calendar setup', 'WhatsApp connection setup and verification']), 'is_active' => true, 'sort_order' => 20, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'name' => 'Complete', 'slug' => 'complete', 'description' => 'Standard setup plus catalog, workflows, staff and end-to-end testing.', 'price' => 5000, 'currency' => 'PKR', 'features' => json_encode(['Everything in Standard', 'Products or services catalog', 'Workflow configuration', 'Staff setup', 'End-to-end testing']), 'is_active' => true, 'sort_order' => 30, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_packages');
    }
};
