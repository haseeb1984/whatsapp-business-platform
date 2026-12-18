<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\OnboardingPackage;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InternalWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_workspace_is_not_billable_and_is_protected_from_ordinary_lifecycle_changes(): void
    {
        $internal = $this->internalWorkspace();
        $customer = Tenant::query()->create(['name' => 'Customer', 'slug' => 'customer']);

        $this->assertFalse($internal->isBillableCustomer());
        $this->assertTrue($customer->isBillableCustomer());

        try {
            $internal->status = 'suspended';
            $internal->save();
            $this->fail('Internal workspace suspension should be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $internal->refresh();
        try {
            $internal->is_internal = false;
            $internal->save();
            $this->fail('Internal marker removal should be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $internal->refresh();
        try {
            $internal->internal_key = null;
            $internal->save();
            $this->fail('Internal workspace key changes should be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $internal->refresh();
        try {
            $internal->delete();
            $this->fail('Internal workspace deletion should be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('tenants', ['id' => $internal->id, 'is_internal' => true, 'status' => 'active']);
    }

    public function test_internal_workspace_appears_only_for_its_active_member_in_workspace_selector(): void
    {
        $user = $this->user('internal-admin@example.test');
        $internal = $this->internalWorkspace();
        $other = Tenant::query()->create(['name' => 'Customer Workspace', 'slug' => 'customer-workspace']);
        $internal->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $other->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'suspended']);

        $this->actingAs($user)->get('/workspaces')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Workspaces/Index')
                ->has('workspaces', 1)
                ->where('workspaces.0.id', $internal->id)
                ->where('workspaces.0.is_internal', true));
    }

    public function test_platform_dashboard_counts_internal_workspace_separately_and_hides_it_from_customer_list(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        Tenant::query()->create(['name' => 'Customer Workspace', 'slug' => 'customer-workspace']);
        $this->internalWorkspace();

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/platform')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('metrics.tenants_total', 1)
                ->where('metrics.tenants_active', 1)
                ->where('metrics.internal_workspaces', 1)
                ->has('tenants.data', 1)
                ->where('tenants.data.0.name', 'Customer Workspace')
                ->where('tenants.data.0.is_internal', false));

        $export = $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/platform/tenants/export');
        $export->assertOk();
        $this->assertStringNotContainsString('Junction Systems', $export->streamedContent());
    }

    public function test_internal_workspace_form_prefills_the_signed_in_platform_owner_as_the_default_business_admin(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/platform/internal-workspace')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Platform/InternalWorkspace')
                ->where('defaultOwnerEmail', 'platform-admin@example.test')
                ->where('workspace', null));
    }

    public function test_only_platform_owner_can_provision_internal_workspace_for_an_existing_user(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $owner = $this->user('junction-owner@example.test');

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->post('/platform/internal-workspace', [
            'business_name' => 'Junction Systems',
            'owner_email' => $owner->email,
            'timezone' => 'Asia/Karachi',
        ])->assertRedirect(route('platform.internal-workspace.index'));

        $workspace = Tenant::query()->where('internal_key', 'junction-systems')->firstOrFail();
        $provisioningEvent = DB::table('audit_events')
            ->where('event', 'platform.internal_workspace.provisioned')
            ->where('subject_id', $workspace->id)
            ->first();
        $this->assertNotNull($provisioningEvent);
        $this->assertSame((string) $admin->id, (string) $provisioningEvent->actor_user_id);
        $this->assertSame(\\App\\Models\\Tenant::class, $provisioningEvent->subject_type);
        $provisioningMetadata = json_decode($provisioningEvent->metadata, true);
        $this->assertSame('professional_services', $provisioningMetadata['business_type']);
        $this->assertSame('Asia/Karachi', $provisioningMetadata['timezone']);
        $this->assertSame((string) $owner->id, (string) $provisioningMetadata['owner_user_id']);
        $this->assertArrayNotHasKey('owner_email', $provisioningMetadata);
        $this->assertTrue($workspace->is_internal);
        $this->assertSame('professional_services', $workspace->business_type);
        $this->assertDatabaseMissing('tenant_user', [
            'tenant_id' => $workspace->id,
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('tenant_user', [
            'tenant_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => 'business_admin',
            'status' => 'active',
        ]);

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->post('/platform/internal-workspace', [
            'business_name' => 'Junction Systems',
            'owner_email' => $owner->email,
            'timezone' => 'Asia/Karachi',
        ])->assertStatus(409);

        $nonOwner = $this->user('ordinary-user@example.test');
        $this->actingAs($nonOwner)->get('/platform/internal-workspace')->assertForbidden();
    }

    public function test_database_blocks_bulk_suspension_marker_removal_and_deletion_of_internal_workspace(): void
    {
        $internal = $this->internalWorkspace();

        foreach ([
            fn () => DB::table('tenants')->where('id', $internal->id)->update(['status' => 'suspended']),
            fn () => DB::table('tenants')->where('id', $internal->id)->update(['is_internal' => false]),
            fn () => DB::table('tenants')->where('id', $internal->id)->update(['internal_key' => null]),
            fn () => DB::table('tenants')->where('id', $internal->id)->delete(),
        ] as $operation) {
            try {
                DB::transaction($operation);
                $this->fail('The database should reject destructive bulk operations on the internal workspace.');
            } catch (QueryException) {
                // Each operation runs in its own transaction so PostgreSQL can recover after a trigger error.
            }
        }

        $this->assertDatabaseHas('tenants', [
            'id' => $internal->id,
            'status' => 'active',
            'is_internal' => true,
            'internal_key' => 'junction-systems',
        ]);
    }

    public function test_database_rejects_a_second_internal_workspace_even_if_model_events_are_bypassed(): void
    {
        $this->internalWorkspace();

        try {
            DB::transaction(function (): void {
                DB::table('tenants')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => 'Duplicate Internal Workspace',
                    'slug' => 'duplicate-internal-workspace',
                    'is_internal' => true,
                    'status' => 'active',
                    'timezone' => 'UTC',
                    'locale' => 'en',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
            $this->fail('The database should enforce a single internal workspace.');
        } catch (QueryException) {
            // The nested transaction rolls back to a savepoint on PostgreSQL.
        }

        $this->assertSame(1, Tenant::query()->where('is_internal', true)->count());
    }

    public function test_platform_owner_cannot_access_internal_business_data_without_explicit_workspace_membership(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $this->internalWorkspace();

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/dashboard')->assertForbidden();
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/workspaces')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Workspaces/Index')->has('workspaces', 0));
    }

    public function test_explicit_internal_workspace_member_can_use_the_ordinary_business_dashboard(): void
    {
        $owner = $this->user('junction-owner@example.test');
        $workspace = $this->internalWorkspace();
        $workspace->users()->attach($owner->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($owner)->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard'));
    }

    public function test_internal_workspace_is_exempt_from_customer_checkout_and_cannot_create_billing_invoices(): void
    {
        $owner = $this->user('junction-billing-owner@example.test');
        $workspace = $this->internalWorkspace();
        $workspace->users()->attach($owner->id, ['role' => 'business_admin', 'status' => 'active']);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Customer Plan',
            'slug' => 'internal-checkout-customer-plan',
            'currency' => 'PKR',
            'monthly_price' => 2500,
            'yearly_price' => 25000,
            'features' => ['Inbox'],
            'limits' => [],
            'is_active' => true,
            'is_public' => true,
            'is_contact_sales' => false,
            'sort_order' => 1,
        ]);
        $package = OnboardingPackage::query()->create([
            'name' => 'Standard Setup',
            'slug' => 'internal-checkout-standard',
            'description' => 'Customer onboarding',
            'price' => 3500,
            'currency' => 'PKR',
            'features' => ['Setup'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($owner)->withSession(['current_tenant_id' => $workspace->id])
            ->get('/business/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                ->where('isBillableCustomer', false)
                ->has('subscriptionPlans', 0)
                ->has('onboardingPackages', 0)
                ->where('currentSubscription', null));

        $this->actingAs($owner)->withSession(['current_tenant_id' => $workspace->id])
            ->post('/business/billing/subscriptions', [
                'plan_id' => $plan->id,
                'billing_cycle' => 'monthly',
            ])->assertForbidden();

        $this->actingAs($owner)->withSession(['current_tenant_id' => $workspace->id])
            ->post('/business/billing/assisted-onboarding', [
                'package_id' => $package->id,
                'phone' => '+923001234567',
                'consent_to_contact' => true,
            ])->assertForbidden();

        $this->assertDatabaseCount('tenant_subscriptions', 0);
        $this->assertDatabaseCount('billing_invoices', 0);
        $this->assertDatabaseCount('assisted_onboarding_requests', 0);
    }

    public function test_internal_workspace_business_admin_can_use_the_same_tenant_scoped_product_workflow(): void
    {
        $owner = $this->user('junction-owner@example.test');
        $workspace = $this->internalWorkspace();
        $workspace->forceFill(['business_type' => 'retail'])->save();
        $workspace->users()->attach($owner->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($owner)->withSession(['current_tenant_id' => $workspace->id])
            ->post('/business/products', [
                'sku' => 'JUNC-WA-001',
                'name' => 'Junction WA Subscription',
                'category' => 'Software',
                'description' => 'Platform subscription product',
                'price_amount' => '5000.00',
                'currency' => 'PKR',
                'track_inventory' => false,
                'stock_quantity' => null,
                'low_stock_threshold' => 0,
                'active' => true,
            ])->assertRedirect();

        $product = TenantContext::runForTenant($workspace->id, fn () => Product::query()->firstOrFail());

        $this->assertSame($workspace->id, $product->tenant_id);
        $this->assertSame('Junction WA Subscription', $product->name);
        $this->assertFalse($product->track_inventory);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $workspace->id,
            'sku' => 'JUNC-WA-001',
        ]);
    }

    private function internalWorkspace(): Tenant
    {
        $tenant = new Tenant([
            'name' => 'Junction Systems',
            'slug' => 'junction-systems',
        ]);
        $tenant->is_internal = true;
        $tenant->internal_key = 'junction-systems';
        $tenant->save();

        return $tenant;
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Workspace Test User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        if (in_array(mb_strtolower($email), config('platform.admin_emails', []), true)) {
            $user->forceFill([
                'platform_mfa_secret' => app(\App\Support\Security\Totp::class)->generateSecret(),
                'platform_mfa_enabled_at' => now(),
            ])->save();
        }

        return $user;
    }
}
