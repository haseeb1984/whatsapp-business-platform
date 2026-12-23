<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatusNotification;
use App\Services\Billing\FeatureEntitlement;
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
            $tenant = app(TenantContext::class)->tenant();
            if (! app(SubscriptionEntitlement::class)->hasPaidAccess($tenant)) {
                return;
            }

            if (! app(FeatureEntitlement::class)->allows($tenant, 'commerce')) {
                $this->persistProcessingOutcome($this->notificationId, [
                    'status' => 'needs_staff_action',
                    'failure_reason' => 'feature_not_enabled',
                ], ['pending']);

                return;
            }

            $notification = DB::transaction(function (): ?OrderStatusNotification {
                // Customer deletion locks the customer before notification rows.
                // Use the same order so a queued worker cannot recreate PII afterward.
                $snapshot = OrderStatusNotification::query()->find($this->notificationId);
                if (! $snapshot || $snapshot->status !== 'pending') {
                    return null;
                }

                $orderSnapshot = Order::query()->find($snapshot->order_id);
                $customer = $orderSnapshot?->customer_id
                    ? Customer::query()
                        ->where('tenant_id', $this->tenantId)
                        ->whereKey($orderSnapshot->customer_id)
                        ->lockForUpdate()
                        ->first()
                    : null;

                $record = OrderStatusNotification::query()->lockForUpdate()->find($this->notificationId);
                if (! $record || $record->status !== 'pending') {
                    return null;
                }

                if (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                    $record->forceFill([
                        'status' => 'not_applicable',
                        'failure_reason' => 'customer_deleted',
                    ])->save();

                    return null;
                }

                $order = Order::query()->lockForUpdate()->find($record->order_id);
                if (! $order || $order->customer_id !== $customer->id) {
                    $record->forceFill([
                        'status' => 'not_applicable',
                        'failure_reason' => 'customer_unavailable',
                    ])->save();

                    return null;
                }

                $record->forceFill(['status' => 'processing'])->save();

                return $record->setRelation('order', $order);
            });

            if (! $notification || ! $notification->order) {
                return;
            }

            $outcome = $notification->event === 'delivery_fee_confirmed'
                ? $notifier->notifyDeliveryFeeConfirmed($notification->order, $notification->id)
                : $notifier->notify($notification->order, $notification->id, $notification->event);
            $this->persistProcessingOutcome($notification->id, [
                'status' => $outcome,
                'failure_reason' => $outcome === 'queued' || $outcome === 'not_applicable' ? null : $outcome,
            ]);
        });
    }

    private function persistProcessingOutcome(string $notificationId, array $attributes, array $allowedStatuses = ['processing']): void
    {
        DB::transaction(function () use ($notificationId, $attributes, $allowedStatuses): void {
            $snapshot = OrderStatusNotification::query()->find($notificationId);
            if (! $snapshot) {
                return;
            }

            $order = Order::query()->find($snapshot->order_id);
            $customer = $order?->customer_id
                ? Customer::query()
                    ->where('tenant_id', $this->tenantId)
                    ->whereKey($order->customer_id)
                    ->lockForUpdate()
                    ->first()
                : null;
            $record = OrderStatusNotification::query()->lockForUpdate()->find($notificationId);
            if (! $record || ! in_array($record->status, $allowedStatuses, true)) {
                return;
            }

            if (! $order) {
                $record->forceFill([
                    'status' => 'not_applicable',
                    'failure_reason' => 'customer_unavailable',
                ])->save();

                return;
            }

            if ($order->customer_id !== null
                && (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-'))) {
                $record->forceFill([
                    'status' => 'not_applicable',
                    'failure_reason' => 'customer_deleted',
                ])->save();

                return;
            }

            $record->forceFill($attributes)->save();
        });
    }

    public function failed(Throwable $exception): void
    {
        TenantContext::runForTenant($this->tenantId, function (): void {
            $this->persistProcessingOutcome($this->notificationId, [
                'status' => 'needs_staff_action',
                'failure_reason' => 'notification_job_failed',
            ]);
        });

        report($exception);
    }
}
