<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformTenantLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_can_suspend_and_reactivate_a_tenant_with_audited_reasons(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Lifecycle Workspace',
            'slug' => 'lifecycle-workspace',
            'timezone' => 'Asia/Karachi',
            'status' => 'active',
        ]);

        $businessOwner = $this->user('lifecycle-owner@example.test');
        $tenant->users()->attach($businessOwner->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/tenants/'.$tenant->id.'/suspend', ['reason' => 'Terms breach review'])
            ->assertRedirect();

        $this->assertSame('suspended', $tenant->fresh()->status);

        $this->actingAs($businessOwner)
            ->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertForbidden();
        $suspension = AuditEvent::query()
            ->where('event', 'platform.tenant.suspended')
            ->where('subject_id', (string) $tenant->id)
            ->firstOrFail();
        $this->assertSame('Terms breach review', $suspension->metadata['reason']);
        $this->assertSame('active', $suspension->metadata['previous_status']);
        $this->assertSame('suspended', $suspension->metadata['new_status']);
        $this->assertSame($admin->id, $suspension->actor_user_id);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/tenants/'.$tenant->id.'/reactivate', ['reason' => 'Issue resolved'])
            ->assertRedirect();

        $this->assertSame('active', $tenant->fresh()->status);

        $this->actingAs($businessOwner)
            ->withSession(['current_tenant_id' => $tenant->id])
            ->get('/dashboard')
            ->assertOk();
        $reactivation = AuditEvent::query()
            ->where('event', 'platform.tenant.reactivated')
            ->where('subject_id', (string) $tenant->id)
            ->firstOrFail();
        $this->assertSame('Issue resolved', $reactivation->metadata['reason']);
        $this->assertSame('suspended', $reactivation->metadata['previous_status']);
        $this->assertSame('active', $reactivation->metadata['new_status']);
    }

    public function test_tenant_lifecycle_requires_a_reason_and_rejects_invalid_transitions(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $admin = $this->user('platform-admin@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Lifecycle Validation',
            'slug' => 'lifecycle-validation',
            'status' => 'active',
        ]);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/tenants/'.$tenant->id.'/suspend', ['reason' => 'no'])
            ->assertSessionHasErrors('reason');

        $this->assertSame('active', $tenant->fresh()->status);

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/tenants/'.$tenant->id.'/suspend', ['reason' => 'Repeated suspension'])
            ->assertRedirect();

        $this->actingAs($admin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])
            ->post('/platform/tenants/'.$tenant->id.'/suspend', ['reason' => 'Repeated suspension'])
            ->assertStatus(409);

        $this->assertSame('suspended', $tenant->fresh()->status);
        $this->assertSame(1, AuditEvent::query()->where('event', 'platform.tenant.suspended')->where('subject_id', (string) $tenant->id)->count());
    }

    public function test_non_platform_user_cannot_suspend_a_tenant(): void
    {
        config(['platform.admin_emails' => ['platform-admin@example.test']]);
        $user = $this->user('business-owner@example.test');
        $tenant = Tenant::query()->create([
            'name' => 'Protected Workspace',
            'slug' => 'protected-workspace',
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->withSession(['platform_mfa_verified_user_id' => (string) $user->id])
            ->post('/platform/tenants/'.$tenant->id.'/suspend', ['reason' => 'Unauthorized change'])
            ->assertForbidden();

        $this->assertSame('active', $tenant->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->where('event', 'platform.tenant.suspended')->where('subject_id', (string) $tenant->id)->count());
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Platform User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill([
            'email_verified_at' => now(),
            'platform_mfa_secret' => app(\App\Support\Security\Totp::class)->generateSecret(),
            'platform_mfa_enabled_at' => now(),
        ])->save();

        return $user;
    }
}
