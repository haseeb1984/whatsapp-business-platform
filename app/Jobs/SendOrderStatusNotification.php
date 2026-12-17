<?php

namespace App\Jobs;

use App\Models\OrderStatusNotification;
use App\Services\Billing\SubscriptionEntitlement;
use App\Services\Commerce\OrderCustomerStatusNotificationService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendOrderStatusNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // Once claimed, delivery may have reached Meta even if the worker crashes.
    // Do not retry an uncertain external side effect automatically.
    public int $tries = 1;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $notificationId,
    ) {
    }

    public function handle(OrderCustomerStatusNotificationService $notifier): void
    {
        TenantContext::runForTenant($this->tenantId, function () use ($notifier): void {
            if (! app(SubscriptionEntitlement::class)->hasPaidAccess(app(TenantContext::class)->tenant())) {
                return;
            }

            $notification = DB::transaction(function (): ?OrderStatusNotification {
                $record = OrderStatusNotification::query()->lockForUpdate()->find($this->notificationId);
                if (! $record || $record->status !== 'pending') {
                    return null;
                }

                $record->forceFill(['status' => 'processing'])->save();

                return $record->load('order');
            });

            if (! $notification || ! $notification->order) {
                return;
            }

            $outcome = $notification->event === 'delivery_fee_confirmed'
                ? $notifier->notifyDeliveryFeeConfirmed($notification->order)
                : $notifier->notify($notification->order, $notification->event);
            $notification->forceFill([
                'status' => $outcome,
                'failure_reason' => $outcome === 'queued' || $outcome === 'not_applicable' ? null : $outcome,
            ])->save();
        });
    }

    public function failed(Throwable $exception): void
    {
        TenantContext::runForTenant($this->tenantId, function (): void {
            $notification = OrderStatusNotification::query()->find($this->notificationId);
            if ($notification && $notification->status === 'processing') {
                $notification->forceFill([
                    'status' => 'needs_staff_action',
                    'failure_reason' => 'notification_job_failed',
                ])->save();
            }
        });

        report($exception);
    }
}
