<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_hours', function (Blueprint $table): void {
            $table->unsignedTinyInteger('interval_index')->default(0)->after('weekday');
            $table->dropUnique(['tenant_id', 'weekday']);
            $table->unique(['tenant_id', 'weekday', 'interval_index'], 'business_hours_tenant_weekday_interval_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE business_hours DROP CONSTRAINT IF EXISTS business_hours_valid_time_range_check');
            DB::statement('ALTER TABLE business_hours ADD CONSTRAINT business_hours_valid_time_range_check CHECK ((is_closed AND opens_at IS NULL AND closes_at IS NULL) OR (NOT is_closed AND opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at <> closes_at))');
        }
    }

    public function down(): void
    {
        Schema::table('business_hours', function (Blueprint $table): void {
            $table->dropUnique('business_hours_tenant_weekday_interval_unique');
            $table->dropColumn('interval_index');
            $table->unique(['tenant_id', 'weekday']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE business_hours DROP CONSTRAINT IF EXISTS business_hours_valid_time_range_check');
            DB::statement('ALTER TABLE business_hours ADD CONSTRAINT business_hours_valid_time_range_check CHECK ((is_closed AND opens_at IS NULL AND closes_at IS NULL) OR (NOT is_closed AND opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at < closes_at))');
        }
    }
};
