<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_reservation_notifications', function (Blueprint $table): void {
            $table->foreign(['tenant_id', 'message_id'], 'restaurant_reservation_notification_message_tenant_fk')
                ->references(['tenant_id', 'id'])
                ->on('messages')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_reservation_notifications', function (Blueprint $table): void {
            $table->dropForeign('restaurant_reservation_notification_message_tenant_fk');
        });
    }
};
