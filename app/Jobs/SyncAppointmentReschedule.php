<?php

namespace App\Jobs;

use App\Models\AppointmentReschedule;
use App\Services\Billing\FeatureEntitlement;
use App\Services\Billing\SubscriptionEntitlement;
use App\Services\Booking\AppointmentRescheduleService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class SyncAppointmentReschedule implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 300];

    public int $uniqueFor = 900;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $rescheduleId,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->rescheduleId;
    }

    public function handle(AppointmentRescheduleService $reschedules): void
    {
        TenantContext::runForTenant($this->tenantId, function () use ($reschedules): void {
            $tenant = app(TenantContext::class)->tenant();
            if (! app(SubscriptionEntitlement::class)->hasPaidAccess($tenant)
                || ! app(FeatureEntitlement::class)->allows($tenant, 'google_calendar')
                || ! app(FeatureEntitlement::class)->allows($tenant, 'appointments')) {
                return;
            }

            $request = AppointmentReschedule::query()->find($this->rescheduleId);
            if (! $request || ! in_array($request->status, ['pending', 'unknown'], true)) {
                return;
            }

            try {
                $reschedules->reschedule(
                    $request->appointment_id,
                    CarbonImmutable::instance($request->new_starts_at),
                    $request->idempotency_key,
                );
            } catch (ValidationException $exception) {
                $request->refresh();
                if ($request->status === 'cancelled' && $request->last_error === 'customer_deleted') {
                    return;
                }

                throw $exception;
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        TenantContext::runForTenant($this->tenantId, function () use ($exception): void {
            Log::error('Appointment reschedule reconciliation exhausted retries.', [
                'tenant_id' => $this->tenantId,
                'reschedule_id' => $this->rescheduleId,
                'exception' => $exception::class,
            ]);
        });
    }
}
