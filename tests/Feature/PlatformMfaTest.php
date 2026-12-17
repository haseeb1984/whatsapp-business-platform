<?php

namespace Tests\Feature;

use App\Models\PlatformMfaRecoveryCode;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Security\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PlatformMfaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.admin_emails' => ['platform-admin@example.test', 'second-admin@example.test']]);
    }

    public function test_platform_admin_must_enroll_before_accessing_application_routes(): void
    {
        $admin = $this->createAdmin();

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('platform.mfa.setup'));

        $this->get('/workspaces')->assertRedirect(route('platform.mfa.setup'));
        $this->get(route('platform.mfa.setup'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/PlatformMfaSetup')
                ->where('secret', fn (string $secret) => strlen($secret) === 52)
                ->has('provisioningUri'));
    }

    public function test_enrollment_encrypts_secret_and_generates_single_use_recovery_codes(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin);

        $secret = null;
        $this->get(route('platform.mfa.setup'))->assertInertia(function (Assert $page) use (&$secret): void {
            $page->component('Auth/PlatformMfaSetup')
                ->where('secret', function (string $value) use (&$secret): bool {
                    $secret = $value;

                    return strlen($value) === 52;
                });
        });

        $counter = intdiv(now()->timestamp, 30);
        $code = app(Totp::class)->codeAtCounter($secret, $counter);

        $this->post(route('platform.mfa.setup.confirm'), [
            'code' => $code,
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('platform.mfa.recovery'));

        $admin->refresh();
        $this->assertNotNull($admin->platform_mfa_enabled_at);
        $this->assertSame($secret, $admin->platform_mfa_secret);
        $this->assertNotSame($secret, DB::table('users')->where('id', $admin->id)->value('platform_mfa_secret'));
        $this->assertDatabaseCount('platform_mfa_recovery_codes', 10);

        $recoveryCode = null;
        $this->get(route('platform.mfa.recovery'))->assertInertia(function (Assert $page) use (&$recoveryCode): void {
            $page->component('Auth/PlatformMfaRecoveryCodes')
                ->has('codes', 10)
                ->where('codes.0', function (string $value) use (&$recoveryCode): bool {
                    $recoveryCode = $value;

                    return preg_match('/^[A-F0-9]{4}(-[A-F0-9]{4}){3}$/', $value) === 1;
                });
        });

        $this->withSession(['platform_mfa_verified_user_id' => null])
            ->post(route('platform.mfa.challenge.verify'), ['code' => $recoveryCode])
            ->assertRedirect(route('platform.dashboard'));

        $this->withSession(['platform_mfa_verified_user_id' => null])
            ->from(route('platform.mfa.challenge'))
            ->post(route('platform.mfa.challenge.verify'), ['code' => $recoveryCode])
            ->assertSessionHasErrors('code');

        $this->assertSame(1, PlatformMfaRecoveryCode::query()->where('user_id', $admin->id)->whereNotNull('used_at')->count());
    }

    public function test_authenticator_code_cannot_be_replayed(): void
    {
        $totp = app(Totp::class);
        $secret = $totp->generateSecret();
        $admin = $this->createAdmin();
        $admin->forceFill([
            'platform_mfa_secret' => $secret,
            'platform_mfa_enabled_at' => now(),
        ])->save();

        $counter = intdiv(now()->timestamp, 30);
        $code = $totp->codeAtCounter($secret, $counter);

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('platform.mfa.challenge'));

        $this->post(route('platform.mfa.challenge.verify'), ['code' => $code])
            ->assertRedirect(route('platform.dashboard'));

        $this->withSession(['platform_mfa_verified_user_id' => null])
            ->from(route('platform.mfa.challenge'))
            ->post(route('platform.mfa.challenge.verify'), ['code' => $code])
            ->assertSessionHasErrors('code');
    }

    public function test_platform_admin_with_tenant_membership_still_needs_mfa_before_business_routes(): void
    {
        $admin = $this->createAdmin();
        $tenant = Tenant::query()->create(['name' => 'Admin Workspace', 'slug' => 'admin-workspace']);
        $tenant->users()->attach($admin->id, ['role' => 'business_admin', 'status' => 'active']);

        $this->actingAs($admin)
            ->withSession(['current_tenant_id' => (string) $tenant->id])
            ->get('/dashboard')
            ->assertRedirect(route('platform.mfa.setup'));
    }

    public function test_unverified_platform_admin_must_verify_email_before_mfa_enrollment(): void
    {
        $admin = User::query()->create([
            'name' => 'Unverified Admin',
            'email' => 'platform-admin@example.test',
            'password' => 'StrongPassword123',
        ]);

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('verification.notice'));

        $this->get(route('platform.mfa.setup'))->assertRedirect(route('verification.notice'));
    }

    public function test_mfa_session_verification_cannot_be_reused_for_another_platform_admin(): void
    {
        $firstAdmin = $this->createAdmin();
        $secondAdmin = $this->createAdmin('second-admin@example.test');
        $secondAdmin->forceFill([
            'platform_mfa_secret' => app(Totp::class)->generateSecret(),
            'platform_mfa_enabled_at' => now(),
        ])->save();

        $this->actingAs($secondAdmin)
            ->withSession(['platform_mfa_verified_user_id' => (string) $firstAdmin->id])
            ->get('/platform')
            ->assertRedirect(route('platform.mfa.challenge'));
    }

    public function test_non_platform_users_do_not_get_forced_into_platform_mfa(): void
    {
        $user = User::query()->create([
            'name' => 'Workspace Owner',
            'email' => 'workspace-owner@example.test',
            'password' => 'StrongPassword123',
            'email_verified_at' => now(),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'StrongPassword123',
        ])->assertRedirect(route('workspaces.index'));

        $this->assertAuthenticatedAs($user);
    }

    private function createAdmin(string $email = 'platform-admin@example.test', array $attributes = []): User
    {
        $user = User::query()->create(array_merge([
            'name' => 'Platform Admin',
            'email' => $email,
            'password' => 'StrongPassword123',
        ], $attributes));

        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}
