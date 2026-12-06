<?php

namespace App\\Console\\Commands;

use App\\Models\\RestaurantReservationNotification;
use App\\Models\\Tenant;
use App\\Support\\Tenancy\\TenantContext;
use Illuminate\\Console\\Command;
use Illuminate\\Support\\Facades\\DB;

class ReconcileStaleRestaurantReservationNotifications extends Command
{
    protected $signature = 'restaurant-reservations:reconcile-stale-processing {--tenant=}';

    protected $description = 'Flag stale reservation notifications for staff review without risking duplicate WhatsApp sends';

    public function handle(): int
    {
        $tenantId = $this->option('tenant');
        $reconciled = 0;

        $reconcileForTenant = function (string $id) use (&$reconciled): void {
            TenantContext::runForTenant($id, function () use (&$reconciled): void {
                $candidates = RestaurantReservationNotification::query()
                    ->where('status', 'processing')
                    ->where('updated_at', '<=', now()->subMinutes(10))
                    ->orderBy('updated_at')
                    ->limit(100)
                    ->get(['id']);

                foreach ($candidates as $candidate) {
                    DB::transaction(function () use ($candidate, &$reconciled): void {
                        $notification = RestaurantReservationNotification::query()
                            ->lockForUpdate()
                            ->find($candidate->id);

                        if (! $notification
                            || $notification->status !== 'processing'
                            || $notification->updated_at?->greaterThan(now()->subMinutes(10))) {
                            return;
                        }

                        // The worker may have reached Meta before it crashed. Never
                        // resend automatically: that could send a duplicate customer message.
                        $notification->forceFill([
                            'status' => 'needs_staff_action',
                            'failure_reason' => 'worker_terminated_manual_review_required',
                        ])->save();

                        $reconciled++;
                    });
                }
            });
        };

        if (is_string($tenantId) && $tenantId !== '') {
            if (! Tenant::query()->whereKey($tenantId)->where('status', 'active')->exists()) {
                $this->error('The requested tenant is not active.');

                return self::FAILURE;
            }

            $reconcileForTenant($tenantId);
        } else {
            Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($reconcileForTenant): void {
                foreach ($tenants as $tenant) {
                    $reconcileForTenant($tenant->id);
                }
            });
        }

        $this->info("Flagged {$reconciled} stale reservation notification(s) for staff review; none were resent.");

        return self::SUCCESS;
    }
}
