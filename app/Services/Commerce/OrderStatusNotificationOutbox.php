<?php

namespace App\Services\Commerce;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderStatusNotificationOutbox
{
    public function record(Order $order, string $event): void
    {
        if (! in_array($event, ['confirmed', 'processing', 'ready', 'shipped', 'fulfilled', 'cancelled', 'delivery_fee_confirmed'], true)) {
            return;
        }

        $now = now();
        DB::table('order_status_notifications')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'event' => $event,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
