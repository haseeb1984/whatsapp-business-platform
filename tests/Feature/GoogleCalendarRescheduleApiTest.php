<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use App\Models\GoogleCalendarConnection;
use App\Models\Staff;
use App\Models\Tenant;
use App\Services\Google\GoogleCalendarService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleCalendarRescheduleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_google_calendar_event_is_patched_to_the_new_appointment_time(): void
    {
        [$tenant, $appointment] = $this->calendarAppointment();
        Http::fake(function ($request) use ($appointment) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'id' => 'google-event-reschedule',
                    'extendedProperties' => ['private' => [
                        'platformAppointmentId' => $appointment->id,
                        'platformTenantId' => $appointment->tenant_id,
                    ]],
                ], 200);
            }

            return Http::response(['id' => 'google-event-reschedule'], 200);
        });

        $newStart = CarbonImmutable::parse('2026-11-25 06:00:00 UTC');
        $newEnd = $newStart->addMinutes(30);
        $eventId = TenantContext::runForTenant($tenant->id, fn () => app(GoogleCalendarService::class)
            ->updateAppointmentEvent($appointment, $newStart, $newEnd));

        $this->assertSame('google-event-reschedule', $eventId);
        Http::assertSent(fn ($request) => $request->method() === 'PATCH'
            && $request->url() === 'https://www.googleapis.com/calendar/v3/calendars/primary/events/google-event-reschedule'
            && $request['start']['dateTime'] === $newStart->toIso8601String()
            && $request['end']['dateTime'] === $newEnd->toIso8601String()
            && $request['extendedProperties']['private']['platformAppointmentId'] === $appointment->id);
    }

    public function test_ambiguous_google_patch_is_resolved_by_reading_the_existing_event(): void
    {
        [$tenant, $appointment] = $this->calendarAppointment();
        $newStart = CarbonImmutable::parse('2026-11-25 06:00:00 UTC');
        $newEnd = $newStart->addMinutes(30);
        $methods = [];
        Http::fake(function ($request) use (&$methods, $appointment, $newStart, $newEnd) {
            $method = strtoupper($request->method());
            $methods[] = $method;
            if ($method === 'PATCH') {
                return Http::response(['error' => ['message' => 'temporary upstream failure']], 500);
            }

            return Http::response([
                'id' => 'google-event-reschedule',
                'start' => ['dateTime' => $newStart->toIso8601String()],
                'end' => ['dateTime' => $newEnd->toIso8601String()],
                'extendedProperties' => ['private' => [
                    'platformAppointmentId' => $appointment->id,
                    'platformTenantId' => $appointment->tenant_id,
                ]],
            ], 200);
        });

        try {
            $eventId = TenantContext::runForTenant($tenant->id, fn () => app(GoogleCalendarService::class)
                ->updateAppointmentEvent($appointment, $newStart, $newEnd));
        } catch (\RuntimeException $exception) {
            $this->assertSame(['PATCH', 'GET'], $methods, 'The ambiguous update should perform one PATCH and one read-back GET.');
            throw $exception;
        }

        $this->assertSame('google-event-reschedule', $eventId);
        Http::assertSent(fn ($request) => $request->method() === 'PATCH');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_ends_with($request->url(), '/events/google-event-reschedule'));
    }

    public function test_reschedule_refuses_to_modify_a_calendar_event_owned_by_another_appointment(): void
    {
        [$tenant, $appointment] = $this->calendarAppointment();
        Http::fake(function ($request) use ($appointment) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'id' => 'google-event-reschedule',
                    'extendedProperties' => ['private' => [
                        'platformAppointmentId' => 'different-appointment',
                        'platformTenantId' => $appointment->tenant_id,
                    ]],
                ], 200);
            }

            return Http::response(['id' => 'google-event-reschedule'], 200);
        });

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(GoogleCalendarService::class)
                ->updateAppointmentEvent($appointment, CarbonImmutable::now()->addDays(2), CarbonImmutable::now()->addDays(2)->addMinutes(30)));
            $this->fail('An event not owned by this appointment must never be modified.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('ownership could not be verified', $exception->getMessage());
        }

        Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
    }

    public function test_calendar_deletion_refuses_an_event_owned_by_another_appointment(): void
    {
        [$tenant, $appointment] = $this->calendarAppointment();
        Http::fake(function ($request) use ($appointment) {
            if ($request->method() === 'GET') {
                return Http::response([
                    'id' => 'google-event-reschedule',
                    'extendedProperties' => ['private' => [
                        'platformAppointmentId' => 'different-appointment',
                        'platformTenantId' => $appointment->tenant_id,
                    ]],
                ], 200);
            }

            return Http::response([], 204);
        });

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(GoogleCalendarService::class)
                ->deleteAppointmentEvent($appointment));
            $this->fail('An event not owned by this appointment must never be deleted.');
        } catch (\\RuntimeException $exception) {
            $this->assertStringContainsString('ownership could not be verified', $exception->getMessage());
        }

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    private function calendarAppointment(): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Google Reschedule Workspace',
            'slug' => 'google-reschedule-'.uniqid(),
            'timezone' => 'Asia/Karachi',
        ]);

        [$staff, $appointment] = TenantContext::runForTenant($tenant->id, function () use ($tenant): array {
            $staff = Staff::query()->create(['name' => 'Calendar Staff', 'active' => true]);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);
            $service = Service::query()->create([
                'name' => 'Consultation',
                'price_amount' => '100.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'buffer_before_minutes' => 0,
                'buffer_after_minutes' => 0,
                'active' => true,
            ]);
            GoogleCalendarConnection::query()->create([
                'access_token' => 'google-access-token',
                'refresh_token' => 'google-refresh-token',
                'token_expires_at' => now()->addHour(),
                'status' => 'connected',
                'default_calendar_id' => 'primary',
            ]);

            $startsAt = now()->addDay();
            $endsAt = $startsAt->copy()->addMinutes(30);
            $appointment = Appointment::query()->create([
                'id' => 'appointment-reschedule-api-test',
                'customer_id' => $customer->id,
                'service_id' => $service->id,
                'staff_id' => $staff->id,
                'service_name' => 'Consultation',
                'price_amount' => '100.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'reserved_starts_at' => $startsAt,
                'reserved_ends_at' => $endsAt,
                'status' => 'confirmed',
                'source' => 'whatsapp',
                'idempotency_key' => 'reschedule-api-test',
                'calendar_sync_status' => 'synced',
                'external_event_id' => 'google-event-reschedule',
            ]);

            return [$staff, $appointment];
        });

        return [$tenant, $appointment];
    }
}
