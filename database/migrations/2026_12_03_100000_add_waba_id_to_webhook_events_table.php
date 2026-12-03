<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->string('waba_id', 64)->nullable()->after('phone_number_id');
            $table->index(['waba_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->dropIndex(['waba_id', 'status']);
            $table->dropColumn('waba_id');
        });
    }
};
