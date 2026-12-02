<?php

namespace App\\Services\\Commerce;

use App\\Enums\\MessageActor;
use App\\Models\\Conversation;
use App\\Models\\Order;
use App\\Services\\Messaging\\WhatsAppMessageService;
use Illuminate\\Validation\\ValidationException;

class OrderCustomerStatusNotificationService
{
    /**
     * Queue a customer-facing status update only when an open, automated
     * conversation can accept a free-form message inside Meta's service window.
     * The messaging service enforces the 24-hour window and active tenant WABA.
     */
    public function notify(Order $order): void
    {
        if (! $order->customer_id) {
            return;
        }

        $conversation = Conversation::query()
            ->where('customer_id', $order->customer_id)
            ->where('status', 'open')
            ->where('automation_state', 'AUTO_ACTIVE')
            ->orderByDesc('last_message_at')
            ->first();

        if (! $conversation) {
            return;
        }

        $message = match ($order->status) {
            'confirmed' => 'Good news! Your order '.$order->order_number.' has been confirmed by the business.',
            'processing' => 'Your order '.$order->order_number.' is now being prepared.',
            'fulfilled' => 'Your order '.$order->order_number.' has been marked as completed. Thank you for shopping with us!',
            'cancelled' => 'Your order '.$order->order_number.' has been cancelled. Please contact the business team if you need assistance.',
            default => null,
        };

        if ($message === null) {
            return;
        }

        try {
            app(WhatsAppMessageService::class)->sendText(
                $conversation,
                $message,
                MessageActor::Automation,
            );
        } catch (ValidationException) {
            // A closed service window, missing WABA, or a conversation that
            // changed state must not undo the business user's order update.
            // An approved template can be sent separately when configured.
        }
    }
}
