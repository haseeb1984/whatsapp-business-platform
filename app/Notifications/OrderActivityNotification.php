<?php

namespace App\\Notifications;

use App\\Models\\Tenant;
use App\\Notifications\\Channels\\TenantMailChannel;
use Illuminate\\Bus\\Queueable;
use Illuminate\\Contracts\\Queue\\ShouldQueue;
use Illuminate\\Notifications\\Messages\\MailMessage;
use Illuminate\\Notifications\\Notification;
use Illuminate\\Support\\Facades\\DB;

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
        if (! isset($notifiable->id)) {
            return [];
        }

        $membership = DB::table('tenant_user')
            ->join('tenants', 'tenants.id', '=', 'tenant_user.tenant_id')
            ->where('tenant_user.tenant_id', $this->tenantId)
            ->where('tenant_user.user_id', $notifiable->id)
            ->where('tenant_user.status', 'active')
            ->where('tenants.status', 'active')
            ->first(['tenant_user.notification_preferences']);

        if (! $membership) {
            return [];
        }

        $channels = ['database'];
        $preferences = $membership->notification_preferences;
        if (is_string($preferences)) {
            $preferences = json_decode($preferences, true);
        }
        if (! is_array($preferences)) {
            $preferences = [];
        }

        if (! filter_var($preferences['email_order_activity'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            return $channels;
        }

        $tenant = Tenant::query()->find($this->tenantId);
        $settings = is_array($tenant?->settings) ? $tenant->settings : [];
        $smtp = is_array($settings['smtp'] ?? null) ? $settings['smtp'] : [];
        $smtpReady = is_string($smtp['host'] ?? null) && trim($smtp['host']) !== ''
            && is_string($smtp['username'] ?? null) && trim($smtp['username']) !== ''
            && is_string($smtp['from_address'] ?? null) && trim($smtp['from_address']) !== ''
            && is_string($smtp['from_name'] ?? null) && trim($smtp['from_name']) !== ''
            && is_string($smtp['password_encrypted'] ?? null) && trim($smtp['password_encrypted']) !== '';

        if ($smtpReady) {
            $channels[] = TenantMailChannel::class;
        }

        return $channels;
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'order_id' => $this->orderId,
            'order_number' => $this->orderNumber,
            'title' => $this->title(),
            'message' => $this->message(),
            'status' => $this->status,
            'url' => '/business/orders',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title().' — '.$this->orderNumber)
            ->greeting($this->title())
            ->line($this->message())
            ->line('Order: '.$this->orderNumber)
            ->line('Current status: '.str_replace('_', ' ', ucfirst($this->status)))
            ->action('View orders', route('business.orders.index'))
            ->line('You can change order email preferences in your workspace notification settings.');
    }

    private function title(): string
    {
        return match ($this->event) {
            'placed' => 'New order received',
            'cancelled' => 'Order cancelled',
            default => 'Order updated',
        };
    }

    private function message(): string
    {
        return match ($this->event) {
            'placed' => 'A new customer order has been placed.',
            'cancelled' => 'A customer order has been cancelled.',
            default => 'A customer order was updated.',
        };
    }
}
