<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('booking_policies', function (Blueprint $table): void {
            $table->unsignedSmallInteger('restaurant_reservation_duration_minutes')->default(90);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE booking_policies ADD CONSTRAINT booking_policies_restaurant_duration_check CHECK (restaurant_reservation_duration_minutes BETWEEN 30 AND 360)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE booking_policies DROP CONSTRAINT IF EXISTS booking_policies_restaurant_duration_check');
        }

        Schema::table('booking_policies', function (Blueprint $table): void {
            $table->dropColumn('restaurant_reservation_duration_minutes');
        });
    }
};
