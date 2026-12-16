<?php

namespace Tests\Feature;

use App\Models\BusinessHour;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessHoursTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_admin_can_save_all_seven_days_and_closed_days(): void
    {
        [$user, $tenant] = $this->workspace('hours-admin@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $days = $this->weeklyPayload();
        $days[6] = ['weekday' => 6, 'is_closed' => true, 'intervals' => []];

        $this->put('/business/hours', ['days' => $days])->assertRedirect();
        $this->assertDatabaseCount('business_hours', 7);
        $this->assertDatabaseHas('business_hours', ['tenant_id' => $tenant->id, 'weekday' => 6, 'is_closed' => 1, 'opens_at' => null, 'closes_at' => null]);
        $this->assertDatabaseHas('business_hours', ['tenant_id' => $tenant->id, 'weekday' => 0, 'interval_index' => 0, 'is_closed' => 0, 'opens_at' => '09:00', 'closes_at' => '17:00']);
    }

    public function test_business_admin_can_save_multiple_daily_intervals_and_overnight_hours(): void
    {
        [$user, $tenant] = $this->workspace('hours-split@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $days = $this->weeklyPayload();
        $days[0]['intervals'] = [
            ['opens_at' => '09:00', 'closes_at' => '12:00'],
            ['opens_at' => '13:00', 'closes_at' => '17:00'],
        ];
        $days[1]['intervals'] = [['opens_at' => '22:00', 'closes_at' => '02:00']];

        $this->put('/business/hours', ['days' => $days])->assertRedirect();
        $this->assertDatabaseHas('business_hours', ['tenant_id' => $tenant->id, 'weekday' => 0, 'interval_index' => 1, 'opens_at' => '13:00', 'closes_at' => '17:00']);
        $this->assertDatabaseHas('business_hours', ['tenant_id' => $tenant->id, 'weekday' => 1, 'interval_index' => 0, 'opens_at' => '22:00', 'closes_at' => '02:00']);
        $this->assertSame(8, TenantContext::runForTenant($tenant->id, fn (): int => BusinessHour::query()->count()));
    }

    public function test_business_hours_reject_duplicate_days_overlaps_and_equal_times(): void
    {
        [$user, $tenant] = $this->workspace('hours-invalid@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $days = $this->weeklyPayload();
        $days[6]['weekday'] = 5;
        $days[0]['intervals'] = [
            ['opens_at' => '22:00', 'closes_at' => '02:00'],
            ['opens_at' => '01:00', 'closes_at' => '03:00'],
        ];
        $days[1]['intervals'] = [['opens_at' => '09:00', 'closes_at' => '09:00']];

        $this->put('/business/hours', ['days' => $days])->assertSessionHasErrors([
            'days', 'days.0.intervals.1.opens_at', 'days.1.intervals.0.closes_at',
        ]);
        $this->assertDatabaseCount('business_hours', 0);
    }


    public function test_business_hours_reject_overlap_between_previous_overnight_shift_and_next_day_interval(): void
    {
        [$user, $tenant] = $this->workspace('hours-cross-day-overlap@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $days = $this->weeklyPayload();
        $days[0]['intervals'] = [['opens_at' => '22:00', 'closes_at' => '02:00']];
        $days[1]['intervals'] = [['opens_at' => '01:00', 'closes_at' => '03:00']];

        $this->put('/business/hours', ['days' => $days])->assertSessionHasErrors('days.1.intervals.0.opens_at');
        $this->assertDatabaseCount('business_hours', 0);
    }

    public function test_business_hours_are_isolated_between_tenants(): void
    {
        [, $tenantA] = $this->workspace('hours-a@example.test');
        [, $tenantB] = $this->workspace('hours-b@example.test');
        TenantContext::runForTenant($tenantA->id, fn () => BusinessHour::query()->create([
            'weekday' => 0, 'interval_index' => 0, 'is_closed' => false, 'opens_at' => '08:00', 'closes_at' => '16:00',
        ]));
        TenantContext::runForTenant($tenantB->id, function (): void {
            $this->assertSame(0, BusinessHour::query()->count());
            BusinessHour::query()->create(['weekday' => 0, 'interval_index' => 0, 'is_closed' => false, 'opens_at' => '10:00', 'closes_at' => '18:00']);
            $this->assertSame('10:00', substr((string) BusinessHour::query()->firstOrFail()->opens_at, 0, 5));
        });
    }

    public function test_staff_cannot_read_or_update_business_hours(): void
    {
        [$user, $tenant] = $this->workspace('hours-staff@example.test', 'staff');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/hours')->assertForbidden();
        $this->put('/business/hours', ['days' => []])->assertForbidden();
    }

    public function test_hours_update_does_not_overwrite_another_tenants_weekly_hours(): void
    {
        [$userA, $tenantA] = $this->workspace('hours-isolation-a@example.test');
        [, $tenantB] = $this->workspace('hours-isolation-b@example.test');
        TenantContext::runForTenant($tenantB->id, fn () => BusinessHour::query()->create([
            'weekday' => 0, 'interval_index' => 0, 'is_closed' => false, 'opens_at' => '10:00', 'closes_at' => '18:00',
        ]));

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->put('/business/hours', ['days' => $this->weeklyPayload('08:00', '16:00')])->assertRedirect();
        $this->assertDatabaseHas('business_hours', ['tenant_id' => $tenantB->id, 'weekday' => 0, 'opens_at' => '10:00', 'closes_at' => '18:00']);
        $this->assertDatabaseHas('business_hours', ['tenant_id' => $tenantA->id, 'weekday' => 0, 'opens_at' => '08:00', 'closes_at' => '16:00']);
    }

    private function weeklyPayload(string $opens = '09:00', string $closes = '17:00'): array
    {
        $days = [];
        for ($weekday = 0; $weekday < 7; $weekday++) {
            $days[] = [
                'weekday' => $weekday,
                'is_closed' => false,
                'intervals' => [['opens_at' => $opens, 'closes_at' => $closes]],
            ];
        }
        return $days;
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create(['name' => 'Hours User', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create(['name' => 'Hours Workspace', 'slug' => str_replace(['@', '.'], '-', $email)]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        return [$user, $tenant];
    }
}
