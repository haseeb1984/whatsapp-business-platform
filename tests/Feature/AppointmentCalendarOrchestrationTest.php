<?php

namespace Tests\Feature;

use App\Exceptions\GoogleCalendarBusyException;
use App\Jobs\SyncAppointmentCalendarEvent;
use App\Models\Appointment;
use App\Models\BusinessHour;
use App\Models\Customer;
use App\Models\GoogleCalendarConnection;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffService;
use App\Models\StaffWorkingHour;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\AppointmentBookingService;
use App\Services\Billing\FeatureEntitlement;
use App\Services\Billing\SubscriptionEntitlement;
use App\Services\Booking\AppointmentCalendarOrchestrator;
use App\Services\Google\GoogleCalendarService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class FakeAppointmentGoogleCalendarService extends GoogleCalendarService
{
    public ?string $existingEventId = null;
    public string $createdEventId = 'google-event-created';
    public ?Throwable $availabilityFailure = null;
    public ?Throwable $createFailure = null;
    public ?Throwable $deleteFailure = null;
    public ?\Closure $deleteCallback = null;

    public function findAppointmentEvent(Appointment $appointment): ?string
    {
        return $this->existingEventId;
    }

    public function assertAppointmentCalendarAvailable(Appointment $appointment): void
    {
        if ($this->availabilityFailure) {
            throw $this->availabilityFailure;
        }
    }

    public function createAppointmentEvent(Appointment $appointment): string
    {
        if ($this->createFailure) {
            throw $this->createFailure;
        }

        return $this->createdEventId;
    }

    public function deleteAppointmentEvent(Appointment $appointment): void
    {
        if ($this->deleteCallback) {
            ($this->deleteCallback)($appointment);
        }

        if ($this->deleteFailure) {
            throw $this->deleteFailure;
        }
    }
}

class AppointmentCalendarOrchestrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 06:00:00 UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_appointment_is_confirmed_only_after_freebusy_and_event_creation_succeed(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-confirm');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->createdEventId = 'google-event-confirmed';
        $this->app->instance(GoogleCalendarService::class, $calendar);

        $confirmed = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));
        $this->assertSame('confirmed', $confirmed->status);
        $this->assertSame('synced', $confirmed->calendar_sync_status);
        $this->assertSame('google-event-confirmed', $confirmed->external_event_id);

        $cancelled = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->cancel($appointment->id));
        $this->assertSame('cancelled', $cancelled->status);
    }

    public function test_appointment_reschedule_and_cancellation_keep_using_the_original_calendar_after_mapping_changes(): void
    {
        config(['services.google.api_base_url' => 'https://www.googleapis.com/calendar/v3']);
        [$tenant, $appointment] = $this->booking('calendar-mapping-stability');

        TenantContext::runForTenant($tenant->id, function () use ($appointment): void {
            GoogleCalendarConnection::query()->create([
                'access_token' => 'calendar-access-token',
                'refresh_token' => 'calendar-refresh-token',
                'token_expires_at' => now()->addHour(),
                'status' => 'connected',
                'default_calendar_id' => 'default-original',
            ]);
            $staff = Staff::query()->findOrFail($appointment->staff_id);
            $staff->forceFill(['google_calendar_id' => 'staff-original'])->save();
        });

        $eventId = substr(hash('sha256', 'appointment:'.$appointment->id), 0, 32);
        Http::fake(function ($request) use ($eventId, $appointment) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/calendars/staff-original/events')) {
                return Http::response(['id' => $eventId], 200);
            }
            if ($request->method() === 'GET' && str_contains($request->url(), '/calendars/staff-original/events/')) {
                return Http::response([
                    'id' => $eventId,
                    'extendedProperties' => ['private' => [
                        'platformAppointmentId' => $appointment->id,
                        'platformTenantId' => $appointment->tenant_id,
                    ]],
                ], 200);
            }
            if ($request->method() === 'PATCH' && str_contains($request->url(), '/calendars/staff-original/events/')) {
                return Http::response(['id' => $eventId], 200);
            }
            if ($request->method() === 'DELETE' && str_contains($request->url(), '/calendars/staff-original/events/')) {
                return Http::response([], 204);
            }

            return Http::response(['error' => ['message' => 'Unexpected calendar target']], 404);
        });

        $calendar = app(GoogleCalendarService::class);
        $createdEventId = TenantContext::runForTenant($tenant->id, fn () => $calendar->createAppointmentEvent($appointment));
        $this->assertSame($eventId, $createdEventId);
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'external_calendar_id' => 'staff-original',
        ]);

        TenantContext::runForTenant($tenant->id, function () use ($appointment): void {
            $staff = Staff::query()->findOrFail($appointment->staff_id);
            $staff->forceFill(['google_calendar_id' => 'staff-new'])->save();
            $fresh = Appointment::query()->findOrFail($appointment->id);
            $fresh->forceFill([
                'status' => 'confirmed',
                'calendar_sync_status' => 'synced',
                'external_event_id' => substr(hash('sha256', 'appointment:'.$appointment->id), 0, 32),
            ])->save();
        });

        $startsAt = CarbonImmutable::parse('2026-11-25 11:00:00', 'Asia/Karachi');
        $endsAt = $startsAt->addMinutes(30);
        TenantContext::runForTenant($tenant->id, function () use ($calendar, $appointment, $startsAt, $endsAt): void {
            $fresh = Appointment::query()->findOrFail($appointment->id);
            $calendar->updateAppointmentEvent($fresh, $startsAt, $endsAt);
            $calendar->deleteAppointmentEvent($fresh);
        });

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/calendars/staff-original/events'));
        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && str_contains($request->url(), '/calendars/staff-original/events/'));
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/calendars/staff-original/events/'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/calendars/staff-new/'));
    }

    public function test_calendar_deletion_reserves_appointment_before_external_request(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-delete-reserved');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->createdEventId = 'google-event-delete-reserved';
        $this->app->instance(GoogleCalendarService::class, $calendar);

        TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));

        $calendar->deleteCallback = function (Appointment $deleting) use ($tenant): void {
            $fresh = TenantContext::runForTenant($tenant->id, fn () => Appointment::query()->findOrFail($deleting->id));
            $this->assertSame('confirmed', $fresh->status);
            $this->assertSame('pending', $fresh->calendar_sync_status);
        };

        $cancelled = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->cancel($appointment->id));

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('synced', $cancelled->calendar_sync_status);
        $this->assertDatabaseHas('appointment_events', [
            'appointment_id' => $appointment->id,
            'event_type' => 'calendar_deletion_started',
        ]);
    }

    public function test_calendar_busy_response_releases_the_temporary_hold_without_creating_an_event(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-busy');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->availabilityFailure = new GoogleCalendarBusyException('Calendar is busy.');
        $this->app->instance(GoogleCalendarService::class, $calendar);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));
            $this->fail('Calendar conflict should prevent confirmation.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('appointment', $exception->errors());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'failed',
            'calendar_sync_status' => 'failed',
        ]);
    }

    public function test_malformed_google_freebusy_intervals_fail_closed_before_booking_confirmation(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-malformed-freebusy');
        TenantContext::runForTenant($tenant->id, fn () => GoogleCalendarConnection::query()->create([
            'access_token' => 'calendar-access',
            'refresh_token' => 'calendar-refresh',
            'token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'default_calendar_id' => 'primary',
        ]));

        Http::fake([
            'www.googleapis.com/calendar/v3/freeBusy' => Http::response([
                'calendars' => [
                    'primary' => [
                        'busy' => [
                            ['start' => 'not-a-valid-date', 'end' => '2026-11-23T10:30:00Z'],
                        ],
                    ],
                ],
            ]),
        ]);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(GoogleCalendarService::class)->assertAppointmentCalendarAvailable($appointment));
            $this->fail('Malformed FreeBusy intervals must never be treated as available time.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid busy interval', $exception->getMessage());
        }

        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/events'));
    }

    public function test_ambiguous_calendar_create_keeps_the_appointment_reserved_for_reconciliation(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-unknown');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->createFailure = new RuntimeException('Google Calendar API request failed with HTTP 500.');
        $this->app->instance(GoogleCalendarService::class, $calendar);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));
            $this->fail('Ambiguous provider response must not confirm.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 500', $exception->getMessage());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'calendar_pending',
            'calendar_sync_status' => 'unknown',
        ]);
    }

    public function test_google_rate_limit_keeps_calendar_pending_for_retry_instead_of_releasing_slot(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-rate-limit');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->availabilityFailure = new RuntimeException('Google Calendar API request failed with HTTP 429.');
        $this->app->instance(GoogleCalendarService::class, $calendar);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));
            $this->fail('A rate-limited calendar request must remain pending.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 429', $exception->getMessage());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'calendar_pending',
            'calendar_sync_status' => 'unknown',
        ]);
    }

    public function test_definite_calendar_deletion_rejection_is_recorded_as_failed(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-delete-rejected');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->createdEventId = 'google-event-delete-rejected';
        $calendar->deleteFailure = new RuntimeException('Google Calendar API request failed with HTTP 403.');
        $this->app->instance(GoogleCalendarService::class, $calendar);

        TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->cancel($appointment->id));
            $this->fail('A definite provider rejection must not be treated as an ambiguous outcome.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 403', $exception->getMessage());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'confirmed',
            'calendar_sync_status' => 'failed',
        ]);
        $this->assertDatabaseHas('appointment_events', [
            'appointment_id' => $appointment->id,
            'event_type' => 'calendar_deletion_failed',
        ]);
    }

    public function test_ambiguous_calendar_deletion_keeps_appointment_confirmed_and_reserved(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-delete-unknown');
        $calendar = new FakeAppointmentGoogleCalendarService();
        $calendar->createdEventId = 'google-event-delete-unknown';
        $calendar->deleteFailure = new RuntimeException('Google Calendar API request failed with HTTP 500.');
        $this->app->instance(GoogleCalendarService::class, $calendar);

        TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->confirm($appointment->id));

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->cancel($appointment->id));
            $this->fail('An ambiguous calendar deletion must not mark the appointment cancelled.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 500', $exception->getMessage());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'confirmed',
            'calendar_sync_status' => 'unknown',
        ]);
        $this->assertDatabaseHas('appointment_events', [
            'appointment_id' => $appointment->id,
            'event_type' => 'calendar_deletion_unknown',
        ]);

        // A retry is safe because Google Calendar treats an already deleted event
        // as success (HTTP 404 is normalized to success by the adapter).
        $calendar->deleteFailure = null;
        $cancelled = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentCalendarOrchestrator::class)->cancel($appointment->id));
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('synced', $cancelled->calendar_sync_status);
    }

    public function test_calendar_reconciliation_renews_lease_while_paid_access_is_inactive(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-paid-access-paused');
        $previousUpdatedAt = TenantContext::runForTenant($tenant->id, function () use ($appointment) {
            $appointment->forceFill([
                'status' => 'calendar_pending',
                'calendar_sync_status' => 'unknown',
                'updated_at' => now()->subMinutes(20),
            ])->saveQuietly();

            return $appointment->fresh()->updated_at;
        });

        $entitlement = \Mockery::mock(SubscriptionEntitlement::class);
        $entitlement->shouldReceive('hasPaidAccess')->once()->with(\Mockery::type(Tenant::class))->andReturn(false);
        $this->app->instance(SubscriptionEntitlement::class, $entitlement);

        $calendar = new FakeAppointmentGoogleCalendarService();
        $this->app->instance(GoogleCalendarService::class, $calendar);

        (new SyncAppointmentCalendarEvent($tenant->id, $appointment->id))->handle(app(AppointmentCalendarOrchestrator::class));

        $deferred = $appointment->fresh();
        $this->assertSame('calendar_pending', $deferred->status);
        $this->assertSame('unknown', $deferred->calendar_sync_status);
        $this->assertTrue($deferred->updated_at->greaterThan($previousUpdatedAt));
        $this->assertNull($deferred->external_event_id);
    }

    public function test_calendar_reconciliation_renews_lease_when_appointments_feature_is_disabled(): void
    {
        [$tenant, $appointment] = $this->booking('calendar-appointments-feature-disabled');
        $previousUpdatedAt = TenantContext::runForTenant($tenant->id, function () use ($appointment) {
            $appointment->forceFill([
                'status' => 'calendar_pending',
                'calendar_sync_status' => 'unknown',
                'updated_at' => now()->subMinutes(20),
            ])->saveQuietly();

            return $appointment->fresh()->updated_at;
        });

        $subscription = \\Mockery::mock(SubscriptionEntitlement::class);
        $subscription->shouldReceive('hasPaidAccess')->once()->with(\\Mockery::type(Tenant::class))->andReturn(true);
        $this->app->instance(SubscriptionEntitlement::class, $subscription);

        $features = \\Mockery::mock(FeatureEntitlement::class);
        $features->shouldReceive('allows')->once()->with(\\Mockery::type(Tenant::class), 'google_calendar')->andReturn(true);
        $features->shouldReceive('allows')->once()->with(\\Mockery::type(Tenant::class), 'appointments')->andReturn(false);
        $this->app->instance(FeatureEntitlement::class, $features);

        $calendar = new FakeAppointmentGoogleCalendarService();
        $this->app->instance(GoogleCalendarService::class, $calendar);

        (new SyncAppointmentCalendarEvent($tenant->id, $appointment->id))->handle(app(AppointmentCalendarOrchestrator::class));

        $deferred = $appointment->fresh();
        $this->assertSame('calendar_pending', $deferred->status);
        $this->assertSame('unknown', $deferred->calendar_sync_status);
        $this->assertTrue($deferred->updated_at->greaterThan($previousUpdatedAt));
        $this->assertNull($deferred->external_event_id);
    }

    private function booking(string $slug): array
    {
        $user = User::query()->create([
            'name' => 'Calendar Admin',
            'email' => $slug.'@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Calendar Workspace',
            'slug' => $slug,
            'timezone' => 'Asia/Karachi',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        [$service, $staff, $customer] = TenantContext::runForTenant($tenant->id, function (): array {
            $service = Service::query()->create([
                'name' => 'Consultation',
                'price_amount' => '100.00',
                'currency' => 'PKR',
                'duration_minutes' => 30,
                'buffer_before_minutes' => 0,
                'buffer_after_minutes' => 0,
                'active' => true,
            ]);
            $staff = Staff::query()->create(['name' => 'Calendar Staff', 'active' => true]);
            StaffService::query()->create(['staff_id' => $staff->id, 'service_id' => $service->id]);
            BusinessHour::query()->create(['weekday' => 0, 'is_closed' => false, 'opens_at' => '09:00', 'closes_at' => '17:00']);
            StaffWorkingHour::query()->create(['staff_id' => $staff->id, 'weekday' => 0, 'is_closed' => false, 'opens_at' => '09:00', 'closes_at' => '17:00']);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);

            return [$service, $staff, $customer];
        });

        $appointment = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentBookingService::class)->createHold(
            $customer->id,
            $service->id,
            $staff->id,
            CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Karachi'),
            'calendar-booking-'.$slug,
        ));

        return [$tenant, $appointment];
    }
}
