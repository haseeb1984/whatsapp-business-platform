<?php

namespace App\\Jobs;

use App\\Models\\Appointment;
use App\\Services\\Booking\\AppointmentCalendarOrchestrator;
use App\\Support\\Tenancy\\TenantContext;
use Illuminate\\Bus\\Queueable;
use Illuminate\\Contracts\\Queue\\ShouldBeUnique;
use Illuminate\\Contracts\\Queue\\ShouldQueue;
use Illuminate\\Foundation\\Bus\\Dispatchable;
use Illuminate\\Queue\\InteractsWithQueue;
use Illuminate\\Queue\\SerializesModels;
use Illuminate\\Support\\Facades\\Log;
use Throwable;

class ReconcileAppointmentCalendarDeletion implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120, 300];

    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $appointmentId,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->appointmentId.':calendar-deletion';
    }

    public function handle(AppointmentCalendarOrchestrator $calendar): void
    {
        TenantContext::runForTenant($this->tenantId, function () use ($calendar): void {
            $appointment = Appointment::query()->find($this->appointmentId);
            if (! $appointment || $appointment->status === 'cancelled') {
                return;
            }

            if ($appointment->status !== 'confirmed'
                || ! in_array($appointment->calendar_sync_status, ['pending', 'unknown'], true)) {
                return;
            }

            $calendar->cancel($this->appointmentId);
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Appointment Calendar deletion reconciliation exhausted retries.', [
            'tenant_id' => $this->tenantId,
            'appointment_id' => $this->appointmentId,
            'exception' => $exception::class,
        ]);
    }
}
