<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assisted_onboarding_requests', function (Blueprint $table): void {
            $table->jsonb('feature_scope_snapshot')->default('{}');
            $table->jsonb('feature_entitlements_snapshot')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('assisted_onboarding_requests', function (Blueprint $table): void {
            $table->dropColumn(['feature_scope_snapshot', 'feature_entitlements_snapshot']);
        });
    }
};
