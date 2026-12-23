<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_packages', function (Blueprint $table): void {
            $table->jsonb('feature_entitlements')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_packages', function (Blueprint $table): void {
            $table->dropColumn('feature_entitlements');
        });
    }
};
