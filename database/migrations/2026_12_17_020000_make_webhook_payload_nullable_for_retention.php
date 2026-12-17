<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->text('payload')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Purged payloads cannot be reconstructed. Keep the column nullable on rollback.
    }
};
