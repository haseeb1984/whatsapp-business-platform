<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\BusinessHoliday;
use App\Models\BookingPolicy;
use App\Models\BusinessHour;
use App\Models\Customer;
use App\Models\GoogleCalendarConnection;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffAvailabilityException;
use App\Models\StaffService;
use App\Models\StaffWorkingHour;
use App\Models\Tenant;
use App\Services\Booking\AppointmentAvailabilityService;
use App\Services\Booking\AppointmentBookingService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AppointmentAvailabilityTest extends TestCase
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

    public function test_slots_intersect_business_and_staff_hours_and_include_service_buffers(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-basic');

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots(
            $service->id,
            '2026-11-23',
            $staff->id,
        ));

        $this->assertNotEmpty($slots);
        $this->assertSame('10:15', $slots[0]['local_start']);
        $this->assertSame('11:15', $slots[0]['local_end']);
        $this->assertSame('Asia/Karachi', $slots[0]['timezone']);
        $this->assertSame('2026-11-23T05:15:00+00:00', $slots[0]['starts_at']);
    }

    public function test_business_holiday_closure_removes_slots_and_special_hours_override_weekly_hours(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-holiday');

        TenantContext::runForTenant($tenant->id, function (): void {
            BusinessHoliday::query()->create([
                'date' => '2026-11-23',
                'name' => 'Closed for holiday',
                'is_closed' => true,
            ]);
        });

        $closed = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertSame([], $closed);

        TenantContext::runForTenant($tenant->id, function (): void {
            BusinessHoliday::query()->firstOrFail()->update([
                'name' => 'Holiday special hours',
                'is_closed' => false,
                'opens_at' => '12:00',
                'closes_at' => '14:00',
            ]);
        });

        $special = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertNotEmpty($special);
        $this->assertSame('12:15', $special[0]['local_start']);
    }


    public function test_closed_holiday_entry_overrides_other_same_day_special_hours(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-multiple-holidays');
        TenantContext::runForTenant($tenant->id, function (): void {
            BusinessHoliday::query()->create(['date' => '2026-11-23', 'name' => 'Special opening', 'is_closed' => false, 'opens_at' => '12:00', 'closes_at' => '16:00']);
            BusinessHoliday::query()->create(['date' => '2026-11-23', 'name' => 'Public closure', 'is_closed' => true]);
        });

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertSame([], $slots);
    }

    public function test_active_holds_block_overlapping_slots_but_expired_holds_do_not(): void
    {
        [$tenant, $service, $staff, $customer] = $this->schedule('availability-holds');

        $appointment = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentBookingService::class)->createHold(
            $customer->id,
            $service->id,
            $staff->id,
            CarbonImmutable::parse('2026-11-23 10:15:00', 'Asia/Karachi'),
            'inbound-booking-message-1',
        ));

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertNotContains('10:30', array_column($slots, 'local_start'));
        $this->assertNotContains('11:15', array_column($slots, 'local_start'));
        $this->assertContains('11:45', array_column($slots, 'local_start'));

        TenantContext::runForTenant($tenant->id, function () use ($appointment): void {
            $appointment->forceFill(['hold_expires_at' => now()->subMinute()])->save();
        });

        $afterExpiry = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertContains('10:15', array_column($afterExpiry, 'local_start'));

        // A legacy/malformed hold with no expiry is not safe to treat as free.
        TenantContext::runForTenant($tenant->id, fn () => $appointment->forceFill(['hold_expires_at' => null])->save());
        $withoutExpiry = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertNotContains('10:15', array_column($withoutExpiry, 'local_start'));

        TenantContext::runForTenant($tenant->id, fn () => app(\\App\\Services\\Booking\\AppointmentLifecycleService::class)->expireHoldsForTenant($tenant->id));
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'expired']);
        $afterReconciliation = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertContains('10:15', array_column($afterReconciliation, 'local_start'));
    }

    public function test_booking_hold_is_idempotent_and_never_marked_confirmed_without_calendar_sync(): void
    {
        [$tenant, $service, $staff, $customer] = $this->schedule('availability-idempotent');
        $booking = app(AppointmentBookingService::class);

        $first = TenantContext::runForTenant($tenant->id, fn () => $booking->createHold(
            $customer->id,
            $service->id,
            $staff->id,
            CarbonImmutable::parse('2026-11-23 10:15:00', 'Asia/Karachi'),
            'same-inbound-message',
        ));
        $again = TenantContext::runForTenant($tenant->id, fn () => $booking->createHold(
            $customer->id,
            $service->id,
            $staff->id,
            CarbonImmutable::parse('2026-11-23 10:15:00', 'Asia/Karachi'),
            'same-inbound-message',
        ));

        $this->assertSame($first->id, $again->id);
        $this->assertSame('pending_hold', $first->status);
        $this->assertSame('pending', $first->calendar_sync_status);
        $this->assertDatabaseCount('appointments', 1);
        $this->assertDatabaseHas('appointment_events', ['appointment_id' => $first->id, 'event_type' => 'hold_created']);

        try {
            TenantContext::runForTenant($tenant->id, fn () => $booking->createHold(
                $customer->id,
                $service->id,
                $staff->id,
                CarbonImmutable::parse('2026-11-23 11:45:00', 'Asia/Karachi'),
                'same-inbound-message',
            ));
            $this->fail('An idempotency key cannot be reused for a different slot.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }
    }


    public function test_staff_date_exception_can_close_or_override_weekly_hours(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-staff-exception');

        TenantContext::runForTenant($tenant->id, fn () => StaffAvailabilityException::query()->create([
            'staff_id' => $staff->id,
            'date' => '2026-11-23',
            'is_closed' => true,
            'reason' => 'Annual leave',
        ]));

        $closed = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertSame([], $closed);

        TenantContext::runForTenant($tenant->id, function () use ($staff): void {
            StaffAvailabilityException::query()->firstOrFail()->update([
                'is_closed' => false,
                'opens_at' => '12:00',
                'closes_at' => '14:00',
                'reason' => 'Special afternoon hours',
            ]);
        });

        $special = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertNotEmpty($special);
        $this->assertSame('12:15', $special[0]['local_start']);
    }

    public function test_minimum_notice_and_booking_horizon_are_applied_from_tenant_policy(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-booking-policy');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 04:00:00 UTC'));

        TenantContext::runForTenant($tenant->id, fn () => BookingPolicy::query()->create([
            'minimum_notice_minutes' => 120,
            'booking_horizon_days' => 1,
            'slot_interval_minutes' => 15,
            'hold_minutes' => 20,
        ]));

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertNotEmpty($slots);
        $this->assertSame('11:00', $slots[0]['local_start']);

        $outsideHorizon = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-25', $staff->id));
        $this->assertSame([], $outsideHorizon);
    }


    public function test_connected_google_calendar_busy_periods_are_removed_from_local_slots(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-google-busy');
        TenantContext::runForTenant($tenant->id, fn () => GoogleCalendarConnection::query()->create([
            'access_token' => 'calendar-access',
            'refresh_token' => 'calendar-refresh',
            'token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'default_calendar_id' => 'primary',
        ]));

        Http::fake([
            'www.googleapis.com/calendar/v3/freeBusy' => Http::response([
                'calendars' => ['primary' => ['busy' => [[
                    'start' => '2026-11-23T05:00:00Z',
                    'end' => '2026-11-23T05:30:00Z',
                ]]]],
            ]),
        ]);

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $this->assertTrue($slots[0]['calendar_checked']);
        $this->assertSame('10:45', $slots[0]['local_start']);
    }

    public function test_calendar_freebusy_failure_fails_closed_instead_of_returning_unverified_slots(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-google-error');
        TenantContext::runForTenant($tenant->id, fn () => GoogleCalendarConnection::query()->create([
            'access_token' => 'calendar-access',
            'refresh_token' => 'calendar-refresh',
            'token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'default_calendar_id' => 'primary',
        ]));

        Http::fake([
            'www.googleapis.com/calendar/v3/freeBusy' => Http::response(['error' => 'unavailable'], 503),
        ]);

        $this->expectException(ValidationException::class);
        TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
    }

    public function test_a_service_from_another_tenant_cannot_be_used_for_availability(): void
    {
        [$tenantA] = $this->schedule('availability-tenant-a');
        [$tenantB, $serviceB] = $this->schedule('availability-tenant-b');

        $this->expectException(ValidationException::class);
        TenantContext::runForTenant($tenantA->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($serviceB->id, '2026-11-23'));
    }


    public function test_split_business_hours_keep_lunch_closure_out_of_available_slots(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-split-hours');
        TenantContext::runForTenant($tenant->id, function (): void {
            BusinessHour::query()->where('weekday', 0)->firstOrFail()->update(['opens_at' => '09:00', 'closes_at' => '12:00']);
            BusinessHour::query()->create(['weekday' => 0, 'interval_index' => 1, 'is_closed' => false, 'opens_at' => '13:00', 'closes_at' => '17:00']);
        });

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $times = array_column($slots, 'local_start');
        $this->assertContains('10:15', $times);
        $this->assertNotContains('12:15', $times);
        $this->assertContains('13:15', $times);
    }


    public function test_split_staff_working_hours_exclude_breaks_from_available_appointment_slots(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-staff-split-hours');
        TenantContext::runForTenant($tenant->id, function () use ($staff): void {
            StaffWorkingHour::query()->where('staff_id', $staff->id)->where('weekday', 0)->firstOrFail()
                ->update(['opens_at' => '10:00', 'closes_at' => '12:00']);
            StaffWorkingHour::query()->create([
                'staff_id' => $staff->id, 'weekday' => 0, 'interval_index' => 1,
                'is_closed' => false, 'opens_at' => '13:00', 'closes_at' => '16:00',
            ]);
        });

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $times = array_column($slots, 'local_start');
        $this->assertContains('10:15', $times);
        $this->assertNotContains('12:15', $times);
        $this->assertContains('13:15', $times);
    }

    public function test_overnight_business_and_staff_hours_offer_after_midnight_slots_on_following_date(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-overnight-hours');
        TenantContext::runForTenant($tenant->id, function () use ($staff): void {
            BusinessHour::query()->where('weekday', 0)->firstOrFail()->update(['opens_at' => '22:00', 'closes_at' => '02:00']);
            StaffWorkingHour::query()->where('staff_id', $staff->id)->where('weekday', 0)->firstOrFail()->update(['opens_at' => '22:00', 'closes_at' => '02:00']);
        });

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-24', $staff->id));
        $this->assertNotEmpty($slots);
        $this->assertSame('00:15', $slots[0]['local_start']);
        $this->assertSame('01:15', $slots[0]['local_end']);
    }

    public function test_multiple_staff_date_exception_intervals_are_intersected_with_business_hours(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-date-split-exceptions');
        TenantContext::runForTenant($tenant->id, function () use ($staff): void {
            StaffAvailabilityException::query()->create([
                'staff_id' => $staff->id, 'date' => '2026-11-23', 'interval_index' => 0,
                'is_closed' => false, 'opens_at' => '10:00', 'closes_at' => '12:00',
            ]);
            StaffAvailabilityException::query()->create([
                'staff_id' => $staff->id, 'date' => '2026-11-23', 'interval_index' => 1,
                'is_closed' => false, 'opens_at' => '13:00', 'closes_at' => '16:00',
            ]);
        });

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-23', $staff->id));
        $times = array_column($slots, 'local_start');
        $this->assertContains('10:15', $times);
        $this->assertNotContains('12:15', $times);
        $this->assertContains('13:15', $times);
    }

    public function test_overnight_staff_date_exception_carries_into_following_date(): void
    {
        [$tenant, $service, $staff] = $this->schedule('availability-date-overnight-exception');
        TenantContext::runForTenant($tenant->id, function () use ($staff): void {
            BusinessHour::query()->where('weekday', 0)->firstOrFail()->update(['opens_at' => '22:00', 'closes_at' => '02:00']);
            StaffAvailabilityException::query()->create([
                'staff_id' => $staff->id, 'date' => '2026-11-23', 'interval_index' => 0,
                'is_closed' => false, 'opens_at' => '22:00', 'closes_at' => '02:00',
            ]);
        });

        $slots = TenantContext::runForTenant($tenant->id, fn () => app(AppointmentAvailabilityService::class)->availableSlots($service->id, '2026-11-24', $staff->id));
        $this->assertNotEmpty($slots);
        $this->assertSame('00:15', $slots[0]['local_start']);
    }

    private function schedule(string $slug): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Booking Workspace',
            'slug' => $slug,
            'timezone' => 'Asia/Karachi',
        ]);

        return TenantContext::runForTenant($tenant->id, function () use ($tenant): array {
            $service = Service::query()->create([
                'name' => 'Hair styling',
                'price_amount' => '75.00',
                'currency' => 'PKR',
                'duration_minutes' => 60,
                'buffer_before_minutes' => 15,
                'buffer_after_minutes' => 15,
                'active' => true,
            ]);
            $staff = Staff::query()->create(['name' => 'Ayesha', 'active' => true]);
            StaffService::query()->create(['staff_id' => $staff->id, 'service_id' => $service->id]);
            BusinessHour::query()->create([
                'weekday' => 0,
                'is_closed' => false,
                'opens_at' => '09:00',
                'closes_at' => '17:00',
            ]);
            StaffWorkingHour::query()->create([
                'staff_id' => $staff->id,
                'weekday' => 0,
                'is_closed' => false,
                'opens_at' => '10:00',
                'closes_at' => '16:00',
            ]);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);

            return [$tenant, $service, $staff, $customer];
        });
    }
}
