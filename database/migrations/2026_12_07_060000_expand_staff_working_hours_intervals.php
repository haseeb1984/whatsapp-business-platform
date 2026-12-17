<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('staff_working_hours', function (Blueprint $table): void {
            $table->unsignedTinyInteger('interval_index')->default(0)->after('weekday');
            $table->dropUnique(['tenant_id', 'staff_id', 'weekday']);
            $table->unique(['tenant_id', 'staff_id', 'weekday', 'interval_index'], 'staff_hours_tenant_staff_weekday_interval_unique');
        });
    }

    public function down(): void
    {
        Schema::table('staff_working_hours', function (Blueprint $table): void {
            $table->dropUnique('staff_hours_tenant_staff_weekday_interval_unique');
            $table->dropColumn('interval_index');
            $table->unique(['tenant_id', 'staff_id', 'weekday']);
        });
    }
};
