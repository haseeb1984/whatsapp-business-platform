<?php

namespace Tests\Feature;

use App\Models\BookingPolicy;
use App\Models\Staff;
use App\Models\StaffAvailabilityException;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingPolicyAndStaffExceptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_admin_can_configure_booking_policy_and_staff_date_exceptions(): void
    {
        [$admin, $tenant, $staff] = $this->workspace('policy-admin@example.test', 'business_admin');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/appointments/policy')->assertOk();
        $tenant->forceFill(['business_type' => 'salon_beauty'])->save();

        $this->put('/business/appointments/policy', [
            'minimum_notice_minutes' => 90,
            'booking_horizon_days' => 45,
            'slot_interval_minutes' => 30,
            'hold_minutes' => 12,
            'restaurant_reservation_duration_minutes' => 120,
        ])->assertRedirect();

        $policy = TenantContext::runForTenant($tenant->id, fn () => BookingPolicy::query()->firstOrFail());
        $this->assertSame(90, $policy->minimum_notice_minutes);
        $this->assertSame(45, $policy->booking_horizon_days);
        $this->assertSame(30, $policy->slot_interval_minutes);
        $this->assertSame(12, $policy->hold_minutes);
        $this->assertSame(120, $policy->restaurant_reservation_duration_minutes);

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-01',
            'is_closed' => true,
            'opens_at' => '09:00',
            'closes_at' => '17:00',
            'reason' => 'Annual leave',
        ])->assertRedirect();

        $exception = TenantContext::runForTenant($tenant->id, fn () => StaffAvailabilityException::query()->firstOrFail());
        $this->assertTrue($exception->is_closed);
        $this->assertNull($exception->opens_at);
        $this->assertNull($exception->closes_at);

        $this->put('/business/staff/'.$staff->id.'/exceptions/'.$exception->id, [
            'date' => '2026-12-01',
            'is_closed' => false,
            'opens_at' => '12:00',
            'closes_at' => '16:00',
            'reason' => 'Afternoon only',
        ])->assertRedirect();

        $this->assertDatabaseHas('staff_availability_exceptions', [
            'id' => $exception->id,
            'is_closed' => false,
            'opens_at' => '12:00',
            'closes_at' => '16:00',
        ]);
    }

    public function test_user_cannot_read_or_mutate_another_tenants_staff_exceptions(): void
    {
        [$userA, $tenantA] = $this->workspace('policy-foreign-a@example.test', 'business_admin');
        [, $tenantB, $staffB] = $this->workspace('policy-foreign-b@example.test', 'business_admin');

        $foreignException = TenantContext::runForTenant($tenantB->id, fn () => StaffAvailabilityException::query()->create([
            'staff_id' => $staffB->id,
            'date' => '2026-12-02',
            'is_closed' => true,
            'opens_at' => null,
            'closes_at' => null,
            'reason' => 'Tenant B private leave',
        ]));

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);

        $this->get('/business/staff/'.$staffB->id.'/exceptions')->assertNotFound();
        $this->post('/business/staff/'.$staffB->id.'/exceptions', [
            'date' => '2026-12-03',
            'is_closed' => true,
            'reason' => 'Unauthorized exception',
        ])->assertNotFound();
        $this->put('/business/staff/'.$staffB->id.'/exceptions/'.$foreignException->id, [
            'date' => '2026-12-02',
            'is_closed' => false,
            'opens_at' => '12:00',
            'closes_at' => '16:00',
            'reason' => 'Tampered exception',
        ])->assertNotFound();
        $this->delete('/business/staff/'.$staffB->id.'/exceptions/'.$foreignException->id)->assertNotFound();

        $this->assertDatabaseHas('staff_availability_exceptions', [
            'id' => $foreignException->id,
            'tenant_id' => $tenantB->id,
            'staff_id' => $staffB->id,
            'is_closed' => true,
            'reason' => 'Tenant B private leave',
        ]);
        $this->assertDatabaseCount('staff_availability_exceptions', 1);
    }


    public function test_retail_tenant_cannot_access_appointment_booking_policy(): void
    {
        [$admin, $tenant] = $this->workspace('policy-retail-denied@example.test', 'business_admin');
        $tenant->forceFill(['business_type' => 'retail'])->save();

        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/appointments/policy')
            ->assertNotFound();

        $this->put('/business/appointments/policy', [
            'minimum_notice_minutes' => 0,
            'booking_horizon_days' => 30,
            'slot_interval_minutes' => 15,
            'hold_minutes' => 10,
        ])->assertNotFound();

        $this->assertDatabaseMissing('booking_policies', ['tenant_id' => $tenant->id]);
    }

    public function test_staff_cannot_change_booking_policy_or_staff_exceptions(): void
    {
        [$staffUser, $tenant, $staff] = $this->workspace('policy-staff@example.test', 'staff');
        $this->actingAs($staffUser)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/appointments/policy', [
            'minimum_notice_minutes' => 0,
            'booking_horizon_days' => 30,
            'slot_interval_minutes' => 15,
            'hold_minutes' => 10,
        ])->assertForbidden();

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-01',
            'is_closed' => true,
            'reason' => 'Leave',
        ])->assertForbidden();
    }

    public function test_invalid_booking_policy_interval_and_duplicate_staff_exception_are_rejected(): void
    {
        [$admin, $tenant, $staff] = $this->workspace('policy-validation@example.test', 'business_admin');
        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/appointments/policy', [
            'minimum_notice_minutes' => 0,
            'booking_horizon_days' => 30,
            'slot_interval_minutes' => 17,
            'hold_minutes' => 10,
        ])->assertSessionHasErrors('slot_interval_minutes');

        $this->put('/business/appointments/policy', [
            'minimum_notice_minutes' => 0,
            'booking_horizon_days' => 30,
            'slot_interval_minutes' => 15,
            'hold_minutes' => 10,
            'restaurant_reservation_duration_minutes' => 361,
        ])->assertSessionHasErrors('restaurant_reservation_duration_minutes');

        $payload = ['date' => '2026-12-01', 'is_closed' => true, 'reason' => 'Leave'];
        $this->post('/business/staff/'.$staff->id.'/exceptions', $payload)->assertRedirect();
        $this->post('/business/staff/'.$staff->id.'/exceptions', $payload)->assertSessionHasErrors('is_closed');
    }

    public function test_booking_policy_update_is_scoped_to_the_current_tenant(): void
    {
        [$userA, $tenantA] = $this->workspace('policy-isolation-a@example.test', 'business_admin');
        [, $tenantB] = $this->workspace('policy-isolation-b@example.test', 'business_admin');

        TenantContext::runForTenant($tenantB->id, function (): void {
            BookingPolicy::query()->create([
                'minimum_notice_minutes' => 240,
                'booking_horizon_days' => 90,
                'slot_interval_minutes' => 15,
                'hold_minutes' => 8,
                'restaurant_reservation_duration_minutes' => 180,
            ]);
        });

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->put('/business/appointments/policy', [
            'minimum_notice_minutes' => 30,
            'booking_horizon_days' => 30,
            'slot_interval_minutes' => 30,
            'hold_minutes' => 10,
            'restaurant_reservation_duration_minutes' => 120,
        ])->assertRedirect();

        $policyB = TenantContext::runForTenant($tenantB->id, fn () => BookingPolicy::query()->firstOrFail());
        $this->assertSame(240, $policyB->minimum_notice_minutes);
        $this->assertSame(90, $policyB->booking_horizon_days);
        $this->assertSame(180, $policyB->restaurant_reservation_duration_minutes);
        $policyA = TenantContext::runForTenant($tenantA->id, fn () => BookingPolicy::query()->firstOrFail());
        $this->assertSame(30, $policyA->minimum_notice_minutes);
        $this->assertSame(30, $policyA->booking_horizon_days);
        $this->assertSame(120, $policyA->restaurant_reservation_duration_minutes);
    }

    public function test_staff_date_exceptions_allow_split_and_overnight_intervals_but_reject_overlaps(): void
    {
        [$admin, $tenant, $staff] = $this->workspace('policy-split-exceptions@example.test', 'business_admin');
        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-08', 'is_closed' => false,
            'opens_at' => '09:00', 'closes_at' => '12:00', 'reason' => 'Morning',
        ])->assertRedirect();

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-08', 'is_closed' => false,
            'opens_at' => '13:00', 'closes_at' => '17:00', 'reason' => 'Afternoon',
        ])->assertRedirect();

        $this->assertSame(2, TenantContext::runForTenant($tenant->id, fn () => StaffAvailabilityException::query()->whereDate('date', '2026-12-08')->count()));

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-08', 'is_closed' => false,
            'opens_at' => '11:00', 'closes_at' => '14:00',
        ])->assertSessionHasErrors('opens_at');

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-08', 'is_closed' => true,
        ])->assertSessionHasErrors('is_closed');

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-09', 'is_closed' => false,
            'opens_at' => '22:00', 'closes_at' => '02:00', 'reason' => 'Overnight',
        ])->assertRedirect();

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-10', 'is_closed' => false,
            'opens_at' => '01:00', 'closes_at' => '04:00',
        ])->assertSessionHasErrors('opens_at');
    }

    public function test_staff_closed_date_exception_must_be_exclusive(): void
    {
        [$admin, $tenant, $staff] = $this->workspace('policy-closed-exception@example.test', 'business_admin');
        $this->actingAs($admin)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-11', 'is_closed' => true, 'reason' => 'Leave',
        ])->assertRedirect();

        $this->post('/business/staff/'.$staff->id.'/exceptions', [
            'date' => '2026-12-11', 'is_closed' => false,
            'opens_at' => '10:00', 'closes_at' => '16:00',
        ])->assertSessionHasErrors('date');
    }

    private function workspace(string $email, string $role): array
    {
        $user = User::query()->create([
            'name' => 'Booking Administrator',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Booking Policy Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
        ]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        $staff = TenantContext::runForTenant($tenant->id, fn () => Staff::query()->create([
            'name' => 'Staff Member',
            'active' => true,
        ]));

        return [$user, $tenant, $staff];
    }
}
