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
        $this->assertSame('appointments', $entitlements->featureForRoute('business.appointments.holds.store'));
        $this->assertSame('team_collaboration', $entitlements->featureForRoute('business.invitations.store'));
        $this->assertSame('team_collaboration', $entitlements->featureForRoute('business.members.role'));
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

            $feature = $entitlements->featureForRoute($name);
            $this->assertNotNull($feature, "Tenant route [{$name}] has no subscription feature mapping or explicit exemption.");
            $this->assertArrayHasKey($feature, $catalogue, "Tenant route [{$name}] maps to unknown feature [{$feature}].");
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

        $this->assertSame($snapshot, $subscription->fresh()->plan_snapshot);
        $this->assertSame(['ai_assistant' => false, 'shared_inbox' => true], $plan->fresh()->feature_entitlements);
        $this->assertSame(['whatsapp_connections' => 1], $plan->fresh()->limits);
    }
}
