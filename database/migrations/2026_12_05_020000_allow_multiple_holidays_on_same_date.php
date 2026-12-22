<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_holidays', function (Blueprint $table): void {
            $table->dropUnique('business_holidays_tenant_id_date_unique');
            $table->index(['tenant_id', 'date'], 'business_holidays_tenant_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('business_holidays', function (Blueprint $table): void {
            $table->dropIndex('business_holidays_tenant_date_index');
            $table->unique(['tenant_id', 'date'], 'business_holidays_tenant_id_date_unique');
        });
    }
};
