<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Security\Totp;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Services\Billing\FeatureEntitlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionFeatureEntitlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_explicitly_disabled_features_are_denied_and_enabled_features_are_allowed(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Feature Gate Workspace',
            'slug' => 'feature-gate-workspace',
            'business_type' => 'salon_beauty',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Feature Gate Plan',
            'slug' => 'feature-gate-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'feature_entitlements' => ['ai_assistant' => false, 'shared_inbox' => true],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'plan_snapshot' => [
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'feature_entitlements_enforced' => true,
                'feature_entitlements' => ['ai_assistant' => false, 'shared_inbox' => true],
                'limits' => [],
            ],
        ]);

        $entitlements = app(FeatureEntitlement::class);

        $this->assertFalse($entitlements->allows($tenant, 'ai_assistant'));
        $this->assertTrue($entitlements->allows($tenant, 'shared_inbox'));
        $this->assertFalse($entitlements->allows($tenant, 'commerce'));
        $this->assertTrue($entitlements->snapshotForPlan($plan)['feature_entitlements_enforced']);
    }

    public function test_explicit_feature_toggle_is_enforced_at_the_http_route_boundary(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Route Entitlement Workspace',
            'slug' => 'route-entitlement-workspace',
            'business_type' => 'salon_beauty',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $user = $this->verifiedTenantUser('route-entitlement@example.test');
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Route Entitlement Plan',
            'slug' => 'route-entitlement-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'feature_entitlements' => [
                'workspace_configuration' => true,
                'faq_management' => false,
            ],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'plan_snapshot' => [
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'feature_entitlements_enforced' => true,
                'feature_entitlements' => [
                    'workspace_configuration' => true,
                    'faq_management' => false,
                ],
                'limits' => [],
            ],
        ]);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/business/profile')
            ->assertOk();

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/business/faqs')
            ->assertForbidden();
    }

    public function test_legacy_subscription_without_feature_map_remains_grandfathered(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Legacy Feature Workspace',
            'slug' => 'legacy-feature-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Legacy Plan',
            'slug' => 'legacy-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'plan_snapshot' => ['name' => $plan->name, 'features' => [], 'limits' => []],
        ]);

        $this->assertTrue(app(FeatureEntitlement::class)->allows($tenant, 'ai_assistant'));
    }

    public function test_route_catalogue_maps_real_professional_service_and_booking_routes(): void
    {
        $entitlements = app(FeatureEntitlement::class);

        $this->assertSame('professional_leads', $entitlements->featureForRoute('business.leads.assign'));
        $this->assertSame('professional_leads', $entitlements->featureForRoute('business.proposals.send'));
        $this->assertSame(
            ['commerce', 'restaurant_operations'],
            $entitlements->featuresForRoute('business.orders.items.kitchen-status'),
        );
        $this->assertSame('appointments', $entitlements->featureForRoute('business.appointments.holds.store'));
        $this->assertSame(
            ['appointments', 'google_calendar'],
            $entitlements->featuresForRoute('business.appointments.holds.store'),
        );
        $this->assertSame(
            ['appointments', 'google_calendar'],
            $entitlements->featuresForRoute('business.appointments.reschedule'),
        );
        $this->assertSame(
            ['appointments'],
            $entitlements->featuresForRoute('business.appointments.holds.cancel'),
        );
        $this->assertSame([], $entitlements->featuresForRoute('business.calendar.disconnect'));
        $this->assertSame([], $entitlements->featuresForRoute('business.whatsapp.destroy'));
        $this->assertSame([], $entitlements->featuresForRoute('business.integrations.ai.groq.destroy'));
        $this->assertSame([], $entitlements->featuresForRoute('business.integrations.email.smtp.destroy'));
        $this->assertSame('ai_assistant', $entitlements->featureForRoute('business.integrations.ai.groq.update'));
        $this->assertSame('email_notifications', $entitlements->featureForRoute('business.integrations.email.smtp.update'));
        $this->assertSame('whatsapp', $entitlements->featureForRoute('business.whatsapp.store'));
        $this->assertSame('google_calendar', $entitlements->featureForRoute('business.calendar.connect'));
        $this->assertSame('team_collaboration', $entitlements->featureForRoute('business.invitations.store'));
        $this->assertSame('team_collaboration', $entitlements->featureForRoute('business.members.role'));
    }

    public function test_appointment_booking_is_blocked_when_google_calendar_entitlement_is_disabled(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Calendar Toggle Workspace',
            'slug' => 'calendar-toggle-workspace',
            'business_type' => 'salon_beauty',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $user = $this->verifiedTenantUser('calendar-toggle@example.test');
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Appointments Without Calendar Plan',
            'slug' => 'appointments-without-calendar-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => [],
            'feature_entitlements' => ['appointments' => true, 'google_calendar' => false],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'plan_snapshot' => [
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'feature_entitlements_enforced' => true,
                'feature_entitlements' => ['appointments' => true, 'google_calendar' => false],
                'limits' => [],
            ],
        ]);

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => (string) $tenant->id])
            ->post('/business/appointments/holds')
            ->assertForbidden();
    }

    public function test_every_tenant_business_and_conversation_route_is_mapped_or_explicitly_exempt(): void
    {
        $entitlements = app(FeatureEntitlement::class);
        $catalogue = $entitlements->catalogue();

        foreach (app('router')->getRoutes() as $route) {
            $name = $route->getName();
            if (! is_string($name)) {
                continue;
            }

            $isBusinessRoute = str_starts_with($name, 'business.');
            $isConversationRoute = str_starts_with($name, 'conversations.');
            if (! $isBusinessRoute && ! $isConversationRoute) {
                continue;
            }

            // Billing must remain reachable when a subscription is inactive;
            // support access is an operational channel, not a paid product feature.
            if (str_starts_with($name, 'business.billing.') || str_starts_with($name, 'business.support-access.')) {
                continue;
            }

            if (in_array($name, config('subscription_features.route_feature_exemptions', []), true)) {
                continue;
            }

            $features = $entitlements->featuresForRoute($name);
            $this->assertNotEmpty($features, "Tenant route [{$name}] has no subscription feature mapping or explicit exemption.");

            foreach ($features as $feature) {
                $this->assertArrayHasKey($feature, $catalogue, "Tenant route [{$name}] maps to unknown feature [{$feature}].");
            }
        }
    }

    public function test_platform_plan_feature_toggles_persist_and_existing_subscription_snapshot_is_immutable(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);

        $admin = User::query()->create([
            'name' => 'Platform Admin',
            'email' => 'platform-admin@example.test',
            'password' => 'StrongPassword123',
        ]);
        $admin->forceFill([
            'email_verified_at' => now(),
            'platform_mfa_secret' => app(Totp::class)->generateSecret(),
            'platform_mfa_enabled_at' => now(),
        ])->save();

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Entitlement Editor Plan',
            'slug' => 'entitlement-editor-plan',
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'features' => ['Shared inbox'],
            'feature_entitlements' => ['ai_assistant' => false, 'shared_inbox' => true],
            'limits' => ['whatsapp_connections' => 2],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $payload = [
            'name' => $plan->name,
            'description' => null,
            'currency' => 'PKR',
            'monthly_price' => 1000,
            'yearly_price' => null,
            'features' => ['Shared inbox'],
            'feature_entitlements' => ['ai_assistant' => true, 'shared_inbox' => false],
            'limits' => ['whatsapp_connections' => 3],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ];

        $this->actingAs($admin)->withSession([
            'platform_mfa_verified_user_id' => (string) $admin->id,
        ])->put('/platform/subscription-plans/'.$plan->id, $payload)->assertRedirect();

        $plan->refresh();
        $this->assertSame(['ai_assistant' => true, 'shared_inbox' => false], $plan->feature_entitlements);
        $this->assertSame(['whatsapp_connections' => 3], $plan->limits);

        $tenant = Tenant::query()->create([
            'name' => 'Snapshot Stability Workspace',
            'slug' => 'snapshot-stability-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $snapshot = app(FeatureEntitlement::class)->snapshotForPlan($plan);
        $subscription = TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'currency' => 'PKR',
            'unit_price' => 1000,
            'plan_snapshot' => $snapshot,
        ]);

        $payload['feature_entitlements'] = ['ai_assistant' => false, 'shared_inbox' => true];
        $payload['limits'] = ['whatsapp_connections' => 1];
        $this->actingAs($admin)->withSession([
            'platform_mfa_verified_user_id' => (string) $admin->id,
        ])->put('/platform/subscription-plans/'.$plan->id, $payload)->assertRedirect();

        $this->assertEquals($snapshot, $subscription->fresh()->plan_snapshot);
        $this->assertSame(['ai_assistant' => false, 'shared_inbox' => true], $plan->fresh()->feature_entitlements);
        $this->assertSame(['whatsapp_connections' => 1], $plan->fresh()->limits);
    }

    public function test_inactive_subscription_keeps_billing_available_and_redirects_product_access(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Inactive Subscription Workspace',
            'slug' => 'inactive-subscription-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $user = $this->verifiedTenantUser('inactive-subscription@example.test');
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/business/profile')
            ->assertRedirect(route('business.billing.index'));

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/business/billing')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Billing/Index'));
    }

    public function test_first_party_internal_workspace_bypasses_subscription_billing_gate(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Junction Systems Internal Workspace',
            'slug' => 'junction-systems-internal-workspace',
            'business_type' => 'professional_services',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);
        $tenant->forceFill(['is_internal' => true, 'internal_key' => 'junction-systems'])->save();
        $user = $this->verifiedTenantUser('internal-workspace-owner@example.test');
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($user)->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/business/profile')
            ->assertOk();
    }

    private function verifiedTenantUser(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Tenant Owner',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}
