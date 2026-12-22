<?php

namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_admin_can_create_and_update_their_business_profile(): void
    {
        [$user, $tenant] = $this->workspace('profile-admin@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = [
            'business_type' => 'salon_beauty',
            'display_name' => 'Northside Studio',
            'description' => 'Hair and beauty services.',
            'email' => 'hello@example.test',
            'phone' => '+923001234567',
            'website' => 'https://example.test',
            'address' => 'Karachi',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
        ];

        $this->put('/business/profile', $payload)->assertRedirect();
        $this->assertDatabaseHas('business_profiles', [
            'tenant_id' => $tenant->id,
            'display_name' => 'Northside Studio',
        ]);
        $defaults = $tenant->fresh()->settings['retention_policy'];
        $this->assertSame(365, $defaults['messages_days']);
        $this->assertSame(30, $defaults['webhook_payload_days']);
        $this->assertSame(2555, $defaults['audit_days']);
        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'business_type' => 'salon_beauty',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
        ]);

        $this->put('/business/profile', [...$payload, 'display_name' => 'Northside Studio Updated'])->assertRedirect();
        $this->assertDatabaseHas('business_profiles', [
            'tenant_id' => $tenant->id,
            'display_name' => 'Northside Studio Updated',
        ]);
    }

    public function test_retail_and_restaurant_profile_can_configure_delivery_zones_and_fees(): void
    {
        [$user, $tenant] = $this->workspace('profile-delivery-zones@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/profile', [
            'business_type' => 'restaurant',
            'display_name' => 'Karachi Kitchen',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
            'delivery_zones' => [
                [
                    'name' => 'North Nazimabad',
                    'match_terms' => ['North Nazimabad', 'Buffer Zone'],
                    'fee_amount' => '180.00',
                    'minimum_order_amount' => '1200.00',
                    'active' => true,
                ],
                [
                    'name' => 'Saddar',
                    'match_terms' => ['Saddar', 'Regal Chowk'],
                    'fee_amount' => '120.00',
                    'minimum_order_amount' => '800.00',
                    'active' => true,
                ],
            ],
        ])->assertRedirect();

        $zones = $tenant->fresh()->settings['delivery_zones'];
        $this->assertCount(2, $zones);
        $this->assertSame('180.00', $zones[0]['fee_amount']);
        $this->assertSame(['North Nazimabad', 'Buffer Zone'], $zones[0]['match_terms']);
        $this->assertTrue($zones[0]['active']);

        $this->get('/business/profile')->assertOk()->assertInertia(fn ($page) => $page
            ->where('deliveryZones.0.name', 'North Nazimabad')
            ->where('deliveryZones.1.fee_amount', '120.00'));
    }

    public function test_delivery_zone_names_and_address_terms_must_be_unique(): void
    {
        [$user, $tenant] = $this->workspace('profile-delivery-zones-duplicate@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/profile', [
            'business_type' => 'retail',
            'display_name' => 'Duplicate Zones Shop',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
            'delivery_zones' => [
                ['name' => 'Central', 'match_terms' => ['Saddar'], 'fee_amount' => '100.00', 'minimum_order_amount' => '0.00', 'active' => true],
                ['name' => 'central', 'match_terms' => ['Garden'], 'fee_amount' => '150.00', 'minimum_order_amount' => '0.00', 'active' => true],
            ],
        ])->assertSessionHasErrors('delivery_zones.1.name');
    }

    public function test_business_admin_can_configure_workspace_retention_periods(): void
    {
        [$user, $tenant] = $this->workspace('profile-retention@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = [
            'business_type' => 'professional_services',
            'display_name' => 'Retention Services',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
            'retention_policy' => [
                'messages_days' => 180,
                'webhook_payload_days' => 14,
                'audit_days' => 1095,
            ],
        ];

        $this->put('/business/profile', $payload)->assertRedirect();
        $retentionPolicy = $tenant->fresh()->settings['retention_policy'];
        $this->assertSame(180, $retentionPolicy['messages_days']);
        $this->assertSame(14, $retentionPolicy['webhook_payload_days']);
        $this->assertSame(1095, $retentionPolicy['audit_days']);

        $this->get('/business/profile')->assertOk()->assertInertia(fn ($page) => $page
            ->where('retentionPolicy.messages_days', 180)
            ->where('retentionPolicy.webhook_payload_days', 14)
            ->where('retentionPolicy.audit_days', 1095));
    }

    public function test_retention_periods_outside_platform_safeguards_are_rejected(): void
    {
        [$user, $tenant] = $this->workspace('profile-retention-invalid@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/profile', [
            'business_type' => 'professional_services',
            'display_name' => 'Retention Services',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
            'retention_policy' => [
                'messages_days' => 1,
                'webhook_payload_days' => 14,
                'audit_days' => 1095,
            ],
        ])->assertSessionHasErrors('retention_policy.messages_days');
    }

    public function test_profile_records_are_isolated_between_tenants(): void
    {
        [, $tenantA] = $this->workspace('profile-a@example.test');
        [, $tenantB] = $this->workspace('profile-b@example.test');

        \App\Support\Tenancy\TenantContext::runForTenant($tenantA->id, function (): void {
            BusinessProfile::query()->create(['display_name' => 'Tenant A']);
        });
        \App\Support\Tenancy\TenantContext::runForTenant($tenantB->id, function (): void {
            BusinessProfile::query()->create(['display_name' => 'Tenant B']);
        });
        \App\Support\Tenancy\TenantContext::runForTenant($tenantA->id, function (): void {
            $this->assertSame('Tenant A', BusinessProfile::query()->firstOrFail()->display_name);
            $this->assertSame(1, BusinessProfile::query()->count());
        });
    }

    public function test_staff_cannot_manage_business_profile(): void
    {
        [$user, $tenant] = $this->workspace('profile-staff@example.test', 'staff');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->get('/business/profile')->assertForbidden();
        $this->put('/business/profile', ['display_name' => 'Not allowed'])->assertForbidden();
    }

    public function test_profile_update_cannot_read_or_overwrite_another_tenants_profile(): void
    {
        [$userA, $tenantA] = $this->workspace('profile-isolation-a@example.test');
        [, $tenantB] = $this->workspace('profile-isolation-b@example.test');

        \App\Support\Tenancy\TenantContext::runForTenant($tenantB->id, function (): void {
            BusinessProfile::query()->create(['display_name' => 'Tenant B private profile']);
        });

        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->put('/business/profile', [
            'business_type' => 'retail',
            'display_name' => 'Tenant A profile',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
        ])->assertRedirect();

        $this->assertDatabaseHas('business_profiles', [
            'tenant_id' => $tenantB->id,
            'display_name' => 'Tenant B private profile',
        ]);
        $this->assertDatabaseHas('business_profiles', [
            'tenant_id' => $tenantA->id,
            'display_name' => 'Tenant A profile',
        ]);
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create([
            'name' => 'Profile User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Profile Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
        ]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        return [$user, $tenant];
    }

    public function test_existing_non_clinic_workspace_cannot_switch_into_clinic(): void
    {
        [$user, $tenant] = $this->workspace('profile-clinic-block@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/profile', [
            'business_type' => 'clinic',
            'display_name' => 'Restricted Clinic',
            'timezone' => 'Asia/Karachi',
            'locale' => 'en',
        ])->assertSessionHasErrors('business_type');

        $this->assertNotSame('clinic', $tenant->fresh()->business_type);
    }

}
