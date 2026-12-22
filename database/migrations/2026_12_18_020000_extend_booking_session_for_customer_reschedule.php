<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;

        DB::statement('ALTER TABLE conversation_booking_sessions DROP CONSTRAINT IF EXISTS conversation_booking_sessions_state_check');
        DB::statement("ALTER TABLE conversation_booking_sessions ADD CONSTRAINT conversation_booking_sessions_state_check CHECK (state IN ('awaiting_service', 'awaiting_date', 'awaiting_staff', 'awaiting_slot', 'awaiting_reschedule_date', 'awaiting_reschedule_slot', 'hold_created', 'cancelled', 'expired'))");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') return;

        DB::statement('ALTER TABLE conversation_booking_sessions DROP CONSTRAINT IF EXISTS conversation_booking_sessions_state_check');
        DB::statement("ALTER TABLE conversation_booking_sessions ADD CONSTRAINT conversation_booking_sessions_state_check CHECK (state IN ('awaiting_service', 'awaiting_date', 'awaiting_staff', 'awaiting_slot', 'hold_created', 'cancelled', 'expired'))");
    }
};
