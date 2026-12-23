<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table): void {
            $table->json('feature_entitlements')->nullable();
        });

        Schema::table('onboarding_packages', function (Blueprint $table): void {
            $table->json('feature_scope')->nullable();
        });

        // Backfill the three existing assisted-onboarding tiers from their
        // already-published feature descriptions. This does not create or
        // alter recurring subscription plans or their commercial terms.
        DB::table('onboarding_packages')->where('slug', 'basic')->update([
            'feature_scope' => json_encode([
                'business_profile' => true,
                'faq_knowledge' => true,
                'groq_ai_configuration' => true,
                'basic_automation' => true,
            ]),
        ]);
        DB::table('onboarding_packages')->where('slug', 'standard')->update([
            'feature_scope' => json_encode([
                'business_profile' => true,
                'faq_knowledge' => true,
                'groq_ai_configuration' => true,
                'basic_automation' => true,
                'smtp_setup' => true,
                'google_calendar_setup' => true,
                'whatsapp_connection_setup' => true,
            ]),
        ]);
        DB::table('onboarding_packages')->where('slug', 'complete')->update([
            'feature_scope' => json_encode([
                'business_profile' => true,
                'faq_knowledge' => true,
                'groq_ai_configuration' => true,
                'basic_automation' => true,
                'smtp_setup' => true,
                'google_calendar_setup' => true,
                'whatsapp_connection_setup' => true,
                'catalog_configuration' => true,
                'workflow_configuration' => true,
                'staff_setup' => true,
                'end_to_end_testing' => true,
            ]),
        ]);
    }

    public function down(): void
    {
        Schema::table('onboarding_packages', function (Blueprint $table): void {
            $table->dropColumn('feature_scope');
        });

        Schema::table('subscription_plans', function (Blueprint $table): void {
            $table->dropColumn('feature_entitlements');
        });
    }
};
