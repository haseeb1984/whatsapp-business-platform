<?php

namespace App\\Services\\Commerce;

use App\\Models\\Order;
use App\\Notifications\\OrderActivityNotification;
use App\\Support\\Tenancy\\TenantContext;

class OrderActivityNotificationService
{
    public function notifyBusinessTeam(Order $order, string $event): void
    {
        $tenant = app(TenantContext::class)->tenant();

        $recipients = $tenant->users()
            ->wherePivot('status', 'active')
            ->wherePivotIn('role', ['business_admin', 'manager'])
            ->get();

        foreach ($recipients as $recipient) {
            $recipient->notify(new OrderActivityNotification(
                $tenant->id,
                $order->id,
                $order->order_number,
                $event,
                $order->status,
            ));
        }
    }
}
