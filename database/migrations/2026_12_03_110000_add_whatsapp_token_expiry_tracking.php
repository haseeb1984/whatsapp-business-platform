<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table): void {
            $table->timestampTz('access_token_expires_at')->nullable();
            $table->timestampTz('token_refresh_failed_at')->nullable();
            $table->index(['status', 'access_token_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table): void {
            $table->dropIndex(['status', 'access_token_expires_at']);
            $table->dropColumn(['access_token_expires_at', 'token_refresh_failed_at']);
        });
    }
};
