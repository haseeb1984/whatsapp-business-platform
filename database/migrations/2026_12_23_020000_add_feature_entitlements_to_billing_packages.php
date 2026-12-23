<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
