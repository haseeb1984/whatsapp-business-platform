<?php

namespace Tests\Feature;

use App\Models\BusinessHour;
use App\Models\Customer;
use App\Models\GoogleCalendarConnection;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffService;
use App\Models\StaffWorkingHour;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Jobs\SyncAppointmentCalendarEvent;
use Tests\TestCase;

class AppointmentControllerTest extends TestCase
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

    public function test_staff_can_view_availability_and_create_a_temporary_hold(): void
    {
        [$user, $tenant, $service, $staff, $customer] = $this->workspace('appointment-api-staff@example.test', 'staff');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->getJson('/business/appointments/availability?service_id='.$service->id.'&date=2026-11-23')
            ->assertOk()
            ->assertJsonPath('timezone', 'Asia/Karachi')
            ->assertJsonPath('slots.0.local_start', '09:00');

        $this->postJson('/business/appointments/holds', [
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'staff_id' => $staff->id,
            'starts_at' => '2026-11-23T04:00:00+00:00',
            'idempotency_key' => 'appointment-inbound-message-1',
            'source' => 'whatsapp',
        ])->assertStatus(202)->assertJsonPath('appointment.status', 'pending_hold');

        $this->assertDatabaseHas('appointments', [
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'status' => 'pending_hold',
            'calendar_sync_status' => 'pending',
        ]);
    }


    public function test_google_calendar_sync_job_is_dispatched_after_a_hold_commits_when_connected(): void
    {
        [$user, $tenant, $service, $staff, $customer] = $this->workspace('appointment-api-calendar-job@example.test', 'business_admin');
        TenantContext::runForTenant($tenant->id, fn () => GoogleCalendarConnection::query()->create([
            'access_token' => 'calendar-access',
            'refresh_token' => 'calendar-refresh',
            'token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'default_calendar_id' => 'primary',
        ]));
        Http::fake([
            'www.googleapis.com/calendar/v3/freeBusy' => Http::response([
                'calendars' => ['primary' => ['busy' => []]],
            ]),
        ]);
        Queue::fake();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->postJson('/business/appointments/holds', [
                'customer_id' => $customer->id,
                'service_id' => $service->id,
                'staff_id' => $staff->id,
                'starts_at' => '2026-11-23T04:00:00+00:00',
                'idempotency_key' => 'calendar-job-hold-1',
                'source' => 'whatsapp',
            ])->assertStatus(202);

        $appointmentId = TenantContext::runForTenant($tenant->id, fn () => \App\Models\Appointment::query()->value('id'));
        Queue::assertPushed(SyncAppointmentCalendarEvent::class, fn (SyncAppointmentCalendarEvent $job): bool => $job->tenantId === $tenant->id && $job->appointmentId === $appointmentId);
    }

    public function test_cross_tenant_service_id_is_rejected_by_availability_endpoint(): void
    {
        [$user, $tenantA] = $this->workspace('appointment-api-a@example.test', 'staff');
        [, $tenantB, $serviceB] = $this->workspace('appointment-api-b@example.test', 'business_admin');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id])
            ->getJson('/business/appointments/availability?service_id='.$serviceB->id.'&date=2026-11-23')
            ->assertUnprocessable();
    }

    public function test_hold_creation_rejects_foreign_customer_service_and_staff_ids(): void
    {
        [$user, $tenantA, $serviceA, $staffA, $customerA] = $this->workspace('appointment-hold-owner-a@example.test', 'business_admin');
        [, $tenantB, $serviceB, $staffB, $customerB] = $this->workspace('appointment-hold-owner-b@example.test', 'business_admin');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id]);

        $basePayload = [
            'customer_id' => $customerA->id,
            'service_id' => $serviceA->id,
            'staff_id' => $staffA->id,
            'starts_at' => '2026-11-24T04:00:00+00:00',
            'source' => 'dashboard',
        ];

        foreach ([
            ['customer_id' => $customerB->id, 'idempotency_key' => 'foreign-customer-hold'],
            ['service_id' => $serviceB->id, 'idempotency_key' => 'foreign-service-hold'],
            ['staff_id' => $staffB->id, 'idempotency_key' => 'foreign-staff-hold'],
        ] as $foreignField) {
            $this->postJson('/business/appointments/holds', array_merge($basePayload, $foreignField))
                ->assertUnprocessable();
        }

        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_user_cannot_reschedule_or_cancel_another_tenants_appointment(): void
    {
        [$user, $tenantA] = $this->workspace('appointment-cross-tenant-a@example.test', 'business_admin');
        [, $tenantB, $serviceB, $staffB, $customerB] = $this->workspace('appointment-cross-tenant-b@example.test', 'business_admin');

        $foreignAppointment = TenantContext::runForTenant($tenantB->id, fn () => app(\App\Services\Booking\AppointmentBookingService::class)->createHold(
            $customerB->id,
            $serviceB->id,
            $staffB->id,
            CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Karachi'),
            'foreign-appointment-hold',
            'dashboard',
        ));

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenantA->id]);

        $this->post('/business/appointments/'.$foreignAppointment->id.'/cancel-hold')->assertNotFound();
        $this->post('/business/appointments/'.$foreignAppointment->id.'/reschedule', [
            'starts_at' => '2026-11-24T11:00',
            'idempotency_key' => 'cross-tenant-reschedule-attempt',
        ])->assertNotFound();
        $this->post('/business/appointments/'.$foreignAppointment->id.'/confirm-calendar')->assertNotFound();
        $this->post('/business/appointments/'.$foreignAppointment->id.'/cancel')->assertNotFound();

        $this->assertDatabaseHas('appointments', [
            'id' => $foreignAppointment->id,
            'tenant_id' => $tenantB->id,
            'status' => 'pending_hold',
            'starts_at' => $foreignAppointment->starts_at,
        ]);
        $this->assertDatabaseMissing('appointment_events', [
            'appointment_id' => $foreignAppointment->id,
            'event_type' => 'hold_cancelled',
        ]);
    }

    public function test_appointment_index_exposes_only_the_active_tenants_appointments_and_customers(): void
    {
        [$userA, $tenantA, $serviceA, $staffA, $customerA] = $this->workspace('appointment-index-owner-a@example.test', 'business_admin');
        [, $tenantB, $serviceB, $staffB, $customerB] = $this->workspace('appointment-index-owner-b@example.test', 'business_admin');

        $foreignAppointment = TenantContext::runForTenant($tenantB->id, fn () => app(\App\Services\Booking\AppointmentBookingService::class)->createHold(
            $customerB->id,
            $serviceB->id,
            $staffB->id,
            CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Karachi'),
            'foreign-appointment-index-hold',
            'dashboard',
        ));

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id])
            ->get('/business/appointments')
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('Business/Appointments/Index')
                ->has('appointments', 0)
                ->has('customers', 1)
                ->where('customers.0.id', $customerA->id)
                ->has('services', 1)
                ->where('services.0.id', $serviceA->id)
                ->has('staff', 1)
                ->where('staff.0.id', $staffA->id)
            );

        $this->assertDatabaseHas('appointments', [
            'id' => $foreignAppointment->id,
            'tenant_id' => $tenantB->id,
        ]);
    }

    public function test_staff_can_cancel_only_temporary_pending_holds(): void
    {
        [$user, $tenant, $service, $staff, $customer] = $this->workspace('appointment-api-cancel@example.test', 'staff');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $response = $this->postJson('/business/appointments/holds', [
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'staff_id' => $staff->id,
            'starts_at' => '2026-11-23T04:00:00+00:00',
            'idempotency_key' => 'appointment-inbound-message-cancel',
        ])->assertStatus(202);

        $appointmentId = $response->json('appointment.id');
        $this->post('/business/appointments/'.$appointmentId.'/cancel-hold')->assertRedirect();

        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'status' => 'cancelled',
            'calendar_sync_status' => 'not_required',
        ]);
    }

    public function test_monthly_appointment_quota_reserves_capacity_for_active_holds(): void
    {
        [$user, $tenant, $service, $staff, $customer] = $this->workspace('appointment-quota@example.test', 'business_admin');
        TenantSubscription::query()->where('tenant_id', $tenant->id)->latest('created_at')->firstOrFail()
            ->forceFill(['plan_snapshot' => [
                'name' => 'Limited Plan',
                'limits' => ['appointments_per_month' => 1],
            ]])->save();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->postJson('/business/appointments/holds', [
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'staff_id' => $staff->id,
            'starts_at' => '2026-11-23T04:00:00+00:00',
            'idempotency_key' => 'appointment-quota-first',
            'source' => 'dashboard',
        ])->assertStatus(202);

        $this->postJson('/business/appointments/holds', [
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'staff_id' => $staff->id,
            'starts_at' => '2026-11-23T06:00:00+00:00',
            'idempotency_key' => 'appointment-quota-second',
            'source' => 'dashboard',
        ])->assertUnprocessable()->assertJsonValidationErrors('appointment');

        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_internal_junction_workspace_can_create_an_appointment_hold_through_the_ordinary_business_workflow(): void
    {
        [$user, $tenant, $service, $staff, $customer] = $this->workspace('junction-internal-appointment@example.test', 'business_admin');
        $tenant->forceFill([
            'is_internal' => true,
            'internal_key' => 'junction-systems',
            'name' => 'Junction Systems',
        ])->save();

        $response = $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->postJson('/business/appointments/holds', [
                'customer_id' => $customer->id,
                'service_id' => $service->id,
                'staff_id' => $staff->id,
                'starts_at' => '2026-11-23T04:00:00+00:00',
                'idempotency_key' => 'junction-internal-appointment-hold-1',
                'source' => 'dashboard',
            ])->assertStatus(202)
            ->assertJsonPath('appointment.status', 'pending_hold');

        $appointmentId = $response->json('appointment.id');

        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'service_id' => $service->id,
            'staff_id' => $staff->id,
            'status' => 'pending_hold',
        ]);
    }

    private function workspace(string $email, string $role): array
    {
        $user = User::query()->create([
            'name' => 'Appointment User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Appointment Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
            'timezone' => 'Asia/Karachi',
        ]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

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
            $staff = Staff::query()->create(['name' => 'Appointment Staff', 'active' => true]);
            StaffService::query()->create(['staff_id' => $staff->id, 'service_id' => $service->id]);
            BusinessHour::query()->create(['weekday' => 0, 'is_closed' => false, 'opens_at' => '09:00', 'closes_at' => '17:00']);
            StaffWorkingHour::query()->create(['staff_id' => $staff->id, 'weekday' => 0, 'is_closed' => false, 'opens_at' => '09:00', 'closes_at' => '17:00']);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '923001112233']);

            return [$service, $staff, $customer];
        });

        return [$user, $tenant, $service, $staff, $customer];
    }
}
