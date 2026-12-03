<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table): void {
            $table->string('meta_account_event', 80)->nullable();
            $table->timestamp('meta_account_event_at')->nullable();
            $table->boolean('meta_account_attention')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_connections', function (Blueprint $table): void {
            $table->dropColumn([
                'meta_account_event',
                'meta_account_event_at',
                'meta_account_attention',
            ]);
        });
    }
};
