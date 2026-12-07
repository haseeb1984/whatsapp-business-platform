<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('staff_availability_exceptions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('interval_index')->default(0)->after('date');
            $table->dropUnique('staff_availability_exceptions_tenant_id_staff_id_date_unique');
            $table->unique(['tenant_id', 'staff_id', 'date', 'interval_index'], 'staff_availability_exceptions_date_interval_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE staff_availability_exceptions DROP CONSTRAINT IF EXISTS staff_availability_exceptions_valid_hours_check');
            DB::statement('ALTER TABLE staff_availability_exceptions ADD CONSTRAINT staff_availability_exceptions_valid_hours_check CHECK ((is_closed AND opens_at IS NULL AND closes_at IS NULL) OR (NOT is_closed AND opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at <> closes_at))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE staff_availability_exceptions DROP CONSTRAINT IF EXISTS staff_availability_exceptions_valid_hours_check');
            DB::statement('ALTER TABLE staff_availability_exceptions ADD CONSTRAINT staff_availability_exceptions_valid_hours_check CHECK ((is_closed AND opens_at IS NULL AND closes_at IS NULL) OR (NOT is_closed AND opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at < closes_at))');
        }

        Schema::table('staff_availability_exceptions', function (Blueprint $table): void {
            $table->dropUnique('staff_availability_exceptions_date_interval_unique');
            $table->dropColumn('interval_index');
            $table->unique(['tenant_id', 'staff_id', 'date']);
        });
    }
};
