<?php

namespace App\Jobs;

use App\Models\Appointment;
use App\Services\Billing\FeatureEntitlement;
use App\Services\Billing\SubscriptionEntitlement;
use Illuminate\Support\Facades\DB;
use App\Services\Booking\AppointmentCalendarOrchestrator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SyncAppointmentCalendarEvent implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 300];

    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->appointmentId;
    }

    public function __construct(
        public readonly string $tenantId,
        public readonly string $appointmentId,
    ) {
    }

    public function handle(AppointmentCalendarOrchestrator $calendar): void
    {
        TenantContext::runForTenant($this->tenantId, function () use ($calendar): void {
            $tenant = app(TenantContext::class)->tenant();
            if (! app(SubscriptionEntitlement::class)->hasPaidAccess($tenant)
                || ! app(FeatureEntitlement::class)->allows($tenant, 'google_calendar')
                || ! app(FeatureEntitlement::class)->allows($tenant, 'appointments')) {
                // Preserve the pending appointment and its reserved slot, but renew
                // the reconciliation lease so the scheduler does not enqueue this
                // same blocked job on every tick. It becomes eligible again later.
                DB::transaction(function (): void {
                    $appointment = Appointment::query()->lockForUpdate()->find($this->appointmentId);
                    if ($appointment
                        && $appointment->status === 'calendar_pending'
                        && in_array($appointment->calendar_sync_status, ['pending', 'unknown'], true)) {
                        $appointment->touch();
                    }
                });

                return;
            }

            try {
                $calendar->confirm($this->appointmentId);
            } catch (ValidationException $exception) {
                Log::warning('Appointment Calendar synchronization was rejected.', [
                    'tenant_id' => $this->tenantId,
                    'appointment_id' => $this->appointmentId,
                    'error_keys' => array_keys($exception->errors()),
                ]);
            } catch (RuntimeException $exception) {
                if (Appointment::query()->find($this->appointmentId)?->status === 'failed') {
                    return;
                }

                // Ambiguous provider failures are retried with the same deterministic Google event ID.
                throw $exception;
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Appointment Calendar synchronization exhausted retries.', [
            'tenant_id' => $this->tenantId,
            'appointment_id' => $this->appointmentId,
            'exception' => $exception::class,
        ]);
    }
}
