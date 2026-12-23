<?php

namespace App\Services\Commerce;

use App\Enums\MessageActor;
use App\Models\Conversation;
use App\Models\Order;
use App\Services\Messaging\WhatsAppMessageService;
use Illuminate\Validation\ValidationException;

class OrderCustomerStatusNotificationService
{
    /**
     * Queue a customer-facing update only when an open automated conversation
     * can accept a free-form message. WhatsAppMessageService enforces Meta's
     * 24-hour service window and the tenant's active WABA connection.
     */
    public function notifyDeliveryFeeConfirmed(Order $order, string $notificationId): string
    {
        if (! $order->customer_id) {
            return 'not_applicable';
        }

        $conversation = Conversation::query()
            ->where('customer_id', $order->customer_id)
            ->where('status', 'open')
            ->where('automation_state', 'AUTO_ACTIVE')
            ->orderByDesc('last_message_at')
            ->first();

        if (! $conversation) {
            return 'needs_staff_action';
        }

        $message = 'The delivery fee for order '.$order->order_number.' has been confirmed at '.$order->shipping_amount.' '.$order->currency.'. Your updated order total is '.$order->total_amount.' '.$order->currency.'. No payment has been collected in this chat.';

        try {
            app(WhatsAppMessageService::class)->sendText(
                $conversation,
                $message,
                MessageActor::Automation,
                null,
                null,
                null,
                ['commerce_notification_id' => $notificationId],
            );
            return 'queued';
        } catch (ValidationException $exception) {
            return $this->validationFailureOutcome($exception);
        }
    }

    public function notify(Order $order, string $notificationId, ?string $event = null): string
    {
        if (! $order->customer_id) {
            return 'not_applicable';
        }

        $conversation = Conversation::query()
            ->where('customer_id', $order->customer_id)
            ->where('status', 'open')
            ->where('automation_state', 'AUTO_ACTIVE')
            ->orderByDesc('last_message_at')
            ->first();

        if (! $conversation) {
            return 'needs_staff_action';
        }

        $event ??= $order->status;
        $message = match ($event) {
            'confirmed' => 'Good news! Your order '.$order->order_number.' has been confirmed by the business.',
            'processing' => 'Your order '.$order->order_number.' is now being prepared.',
            'ready' => 'Your order '.$order->order_number.' is ready for pickup or dispatch.',
            'shipped' => 'Your order '.$order->order_number.' is out for delivery.',
            'fulfilled' => 'Your order '.$order->order_number.' has been marked as completed. Thank you for shopping with us!',
            'cancelled' => 'Your order '.$order->order_number.' has been cancelled. Please contact the business team if you need assistance.',
            default => null,
        };

        if ($message === null) {
            return 'not_applicable';
        }

        try {
            app(WhatsAppMessageService::class)->sendText(
                $conversation,
                $message,
                MessageActor::Automation,
                null,
                null,
                null,
                ['commerce_notification_id' => $notificationId],
            );
            return 'queued';
        } catch (ValidationException $exception) {
            return $this->validationFailureOutcome($exception);
        }
    }
    private function validationFailureOutcome(ValidationException $exception): string
    {
        $messages = collect($exception->errors())->flatten()->implode(' ');

        return str_contains(strtolower($messages), '24-hour')
            ? 'template_required'
            : 'needs_staff_action';
    }

}
