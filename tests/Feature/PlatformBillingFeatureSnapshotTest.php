<?php

namespace Tests\\Feature;

use App\\Models\\BillingInvoice;
use App\\Models\\SubscriptionPlan;
use App\\Models\\Tenant;
use App\\Models\\TenantSubscription;
use App\\Models\\User;
use App\\Support\\Security\\Totp;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class PlatformBillingFeatureSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_issued_subscription_invoice_captures_enforced_feature_entitlements(): void
    {
        config(['platform.admin_emails' => ['billing-admin@example.test']]);

        $admin = User::query()->create([
            'name' => 'Platform Billing Admin',
            'email' => 'billing-admin@example.test',
            'password' => 'StrongPassword123',
        ]);
        $admin->forceFill([
            'email_verified_at' => now(),
            'platform_mfa_secret' => app(Totp::class)->generateSecret(),
            'platform_mfa_enabled_at' => now(),
        ])->save();

        $tenant = Tenant::query()->create([
            'name' => 'Manually Billed Workspace',
            'slug' => 'manually-billed-workspace',
            'business_type' => 'retail',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Manual Billing Plan',
            'slug' => 'manual-billing-plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'features' => ['Shared inbox'],
            'feature_entitlements' => [
                'shared_inbox' => true,
                'ai_assistant' => false,
                'commerce' => true,
            ],
            'limits' => ['whatsapp_connections' => 2],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post(route('platform.billing.invoices.store'), [
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'billing_cycle' => 'monthly',
                'currency' => 'PKR',
            ])
            ->assertRedirect();

        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();
        $invoice = BillingInvoice::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertSame('pending', $subscription->status);
        $this->assertSame($subscription->id, $invoice->tenant_subscription_id);
        $this->assertTrue($subscription->plan_snapshot['feature_entitlements_enforced']);
        $this->assertSame([
            'shared_inbox' => true,
            'ai_assistant' => false,
            'commerce' => true,
        ], $subscription->plan_snapshot['feature_entitlements']);
        $this->assertSame(['whatsapp_connections' => 2], $subscription->plan_snapshot['limits']);
        $this->assertSame(['Shared inbox'], $subscription->plan_snapshot['features']);
    }
}
