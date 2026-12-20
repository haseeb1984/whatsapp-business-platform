<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\Mail\SmtpEndpointResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantProviderSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_groq_credential_is_encrypted_and_not_exposed_to_browser(): void
    {
        [$user, $tenant] = $this->workspace('groq-settings@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $credential = 'test-groq-credential-value';

        $this->put('/business/integrations/ai/groq', ['api_key' => $credential])->assertRedirect();
        $settings = $this->settings($tenant);
        $encrypted = $settings['groq_api_key_encrypted'] ?? null;
        $this->assertIsString($encrypted);
        $this->assertNotSame($credential, $encrypted);
        $this->assertSame($credential, Crypt::decryptString($encrypted));

        $this->get('/business/integrations/ai')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Business/Integrations/AiProvider')
            ->where('groq.configured', true)
            ->missing('groq.api_key')
            ->missing('groq_api_key_encrypted'));

        $this->delete('/business/integrations/ai/groq')->assertRedirect();
        $this->assertArrayNotHasKey('groq_api_key_encrypted', $this->settings($tenant));
    }

    public function test_smtp_settings_reject_private_network_hosts(): void
    {
        [$user, $tenant] = $this->workspace('smtp-private-host@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/integrations/email/smtp', [
            'host' => '169.254.169.254',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailbox@example.com',
            'password' => 'secret',
            'from_address' => 'mailbox@example.com',
            'from_name' => 'Private Host Workspace',
        ])->assertSessionHasErrors('host');

        $this->assertArrayNotHasKey('smtp', $this->settings($tenant));
    }

    public function test_smtp_credential_is_encrypted_and_not_exposed_to_browser(): void
    {
        [$user, $tenant] = $this->workspace('smtp-settings@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $credential = 'test-smtp-credential-value';
        $this->app->instance(SmtpEndpointResolver::class, new SmtpEndpointResolver(
            static fn (string $host): array => [['ip' => '93.184.216.34', 'type' => 'A']],
        ));

        $this->put('/business/integrations/email/smtp', [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailbox@example.test',
            'password' => $credential,
            'from_address' => 'mailbox@example.test',
            'from_name' => 'Example Workspace',
        ])->assertRedirect();

        $smtp = $this->settings($tenant)['smtp'];
        $encrypted = $smtp['password_encrypted'] ?? null;
        $this->assertIsString($encrypted);
        $this->assertNotSame($credential, $encrypted);
        $this->assertSame($credential, Crypt::decryptString($encrypted));

        $this->get('/business/integrations/email')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Business/Integrations/Smtp')
            ->where('smtp.configured', true)
            ->where('smtp.password_configured', true)
            ->missing('smtp.password')
            ->missing('smtp.password_encrypted'));

        $this->delete('/business/integrations/email/smtp')->assertRedirect();
        $this->assertArrayNotHasKey('smtp', $this->settings($tenant));
    }

    public function test_groq_and_smtp_updates_preserve_other_tenant_settings(): void
    {
        [$user, $tenant] = $this->workspace('settings-merge@example.test');
        $tenant->forceFill(['settings' => ['custom_flag' => 'preserve-me']])->save();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->put('/business/integrations/ai/groq', ['api_key' => 'test-groq-credential-value'])->assertRedirect();
        $this->app->instance(SmtpEndpointResolver::class, new SmtpEndpointResolver(
            static fn (string $host): array => [['ip' => '93.184.216.34', 'type' => 'A']],
        ));
        $this->put('/business/integrations/email/smtp', [
            'host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls',
            'username' => 'mailbox@example.test', 'password' => 'test-smtp-credential-value',
            'from_address' => 'mailbox@example.test', 'from_name' => 'Settings Merge Workspace',
        ])->assertRedirect();
        $settings = $this->settings($tenant->fresh());
        $this->assertSame('preserve-me', $settings['custom_flag']);
        $this->assertArrayHasKey('groq_api_key_encrypted', $settings);
        $this->assertArrayHasKey('smtp', $settings);
    }

    private function settings(Tenant $tenant): array
    {
        $raw = DB::table('tenants')->where('id', $tenant->id)->value('settings');
        $settings = is_string($raw) ? json_decode($raw, true) : $raw;
        return is_array($settings) ? $settings : [];
    }

    private function workspace(string $email): array
    {
        $user = User::query()->create([
            'name' => 'Provider Settings User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Provider Settings Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        return [$user, $tenant];
    }
}
