<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_holidays', function (Blueprint $table): void {
            $table->boolean('recurs_annually')->default(false)->after('name');
            $table->index(['tenant_id', 'recurs_annually', 'date'], 'business_holidays_annual_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::table('business_holidays', function (Blueprint $table): void {
            $table->dropIndex('business_holidays_annual_lookup_index');
            $table->dropColumn('recurs_annually');
        });
    }
};
