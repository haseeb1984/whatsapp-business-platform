<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE staff_working_hours DROP CONSTRAINT IF EXISTS staff_working_hours_valid_time_range_check');
            DB::statement('ALTER TABLE staff_working_hours ADD CONSTRAINT staff_working_hours_valid_time_range_check CHECK ((is_closed AND opens_at IS NULL AND closes_at IS NULL) OR (NOT is_closed AND opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at <> closes_at))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE staff_working_hours DROP CONSTRAINT IF EXISTS staff_working_hours_valid_time_range_check');
            DB::statement('ALTER TABLE staff_working_hours ADD CONSTRAINT staff_working_hours_valid_time_range_check CHECK ((is_closed AND opens_at IS NULL AND closes_at IS NULL) OR (NOT is_closed AND opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at < closes_at))');
        }
    }
};
