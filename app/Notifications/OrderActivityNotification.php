<?php

namespace App\\Notifications;

use Illuminate\\Bus\\Queueable;
use Illuminate\\Contracts\\Queue\\ShouldQueue;
use Illuminate\\Notifications\\Notification;

class OrderActivityNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 20;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $orderId,
        public readonly string $orderNumber,
        public readonly string $event,
        public readonly string $status,
    ) {
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $message = match ($this->event) {
            'placed' => 'A new customer order has been placed.',
            'cancelled' => 'A customer order has been cancelled.',
            default => 'A customer order was updated.',
        };

        return [
            'tenant_id' => $this->tenantId,
            'order_id' => $this->orderId,
            'order_number' => $this->orderNumber,
            'title' => match ($this->event) {
                'placed' => 'New order received',
                'cancelled' => 'Order cancelled',
                default => 'Order updated',
            },
            'message' => $message,
            'status' => $this->status,
            'url' => route('business.orders.index'),
        ];
    }
}
