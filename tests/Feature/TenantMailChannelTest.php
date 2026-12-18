<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Notifications\Channels\TenantMailChannel;
use App\Services\Mail\SmtpEndpointResolver;
use App\Notifications\TenantStaffInvitation;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Crypt;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class TenantMailChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_notification_uses_its_own_smtp_transport_and_sender(): void
    {
        $tenant = new Tenant(['name' => 'Tenant Mail Workspace', 'slug' => 'tenant-mail-workspace']);
        $tenant->settings = [
            'smtp' => [
                'host' => 'smtp.tenant.example.com',
                'port' => 465,
                'encryption' => 'ssl',
                'username' => 'tenant-mailbox@example.test',
                'password_encrypted' => Crypt::encryptString('tenant-smtp-password'),
                'from_address' => 'tenant-mailbox@example.test',
                'from_name' => 'Tenant Mail Workspace',
            ],
        ];
        $tenant->save();

        $this->app->instance(SmtpEndpointResolver::class, new SmtpEndpointResolver(
            static fn (string $host): array => [['ip' => '93.184.216.34', 'type' => 'A']],
        ));
        $mailerName = 'tenant-'.$tenant->id;
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('send')->once()->withArgs(function ($view, $data, $callback) use ($tenant, $mailerName): bool {
            $config = config('mail.mailers.'.$mailerName);
            return is_array($config)
                && ($config['host'] ?? null) === '93.184.216.34'
                && ($config['scheme'] ?? null) === 'smtps'
                && ($config['stream']['ssl']['peer_name'] ?? null) === 'smtp.tenant.example.com'
                && ($config['username'] ?? null) === 'tenant-mailbox@example.test'
                && ($config['password'] ?? null) === 'tenant-smtp-password'
                && ($data['__laravel_notification'] ?? null) === TenantStaffInvitation::class;
        });

        $factory = Mockery::mock(MailFactory::class);
        $factory->shouldReceive('mailer')->once()->with($mailerName)->andReturn($mailer);

        $notification = new TenantStaffInvitation(
            $tenant->id,
            $tenant->name,
            'Workspace Owner',
            'manager',
            'https://wa.example.test/invitations/token',
            now()->addDays(7)->toDayDateTimeString(),
        );
        $notifiable = (new AnonymousNotifiable)->route('mail', 'recipient@example.test');

        $channel = new TenantMailChannel($factory, app(Markdown::class));
        $channel->send($notifiable, $notification);

        $this->assertArrayNotHasKey($mailerName, config('mail.mailers', []));
    }

    public function test_tenant_notification_rejects_private_smtp_host_from_stored_settings(): void
    {
        $tenant = new Tenant(['name' => 'Private SMTP Workspace', 'slug' => 'private-smtp-workspace']);
        $tenant->settings = [
            'smtp' => [
                'host' => '169.254.169.254',
                'port' => 587,
                'encryption' => 'tls',
                'username' => 'tenant-mailbox@example.test',
                'password_encrypted' => Crypt::encryptString('tenant-smtp-password'),
                'from_address' => 'tenant-mailbox@example.test',
                'from_name' => 'Private SMTP Workspace',
            ],
        ];
        $tenant->save();

        $notification = new TenantStaffInvitation(
            $tenant->id,
            $tenant->name,
            'Workspace Owner',
            'manager',
            'https://wa.example.test/invitations/token',
            now()->addDays(7)->toDayDateTimeString(),
        );
        $notifiable = (new AnonymousNotifiable)->route('mail', 'recipient@example.test');
        $channel = new TenantMailChannel(app(MailFactory::class), app(Markdown::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SMTP host is not publicly routable');
        $channel->send($notifiable, $notification);
    }

    public function test_tenant_notification_fails_closed_when_own_smtp_is_not_configured(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'No SMTP Workspace',
            'slug' => 'no-smtp-workspace',
        ]);
        $notification = new TenantStaffInvitation(
            $tenant->id,
            $tenant->name,
            'Workspace Owner',
            'manager',
            'https://wa.example.test/invitations/token',
            now()->addDays(7)->toDayDateTimeString(),
        );
        $notifiable = (new AnonymousNotifiable)->route('mail', 'recipient@example.test');

        $channel = new TenantMailChannel(app(MailFactory::class), app(Markdown::class));

        $this->expectException(RuntimeException::class);
        $channel->send($notifiable, $notification);
    }

    public function test_sequential_notifications_keep_each_tenants_smtp_transport_isolated(): void
    {
        $tenants = collect([
            ['name' => 'First Mail Workspace', 'slug' => 'first-mail-workspace', 'host' => 'smtp.first.example.com'],
            ['name' => 'Second Mail Workspace', 'slug' => 'second-mail-workspace', 'host' => 'smtp.second.example.com'],
        ])->map(function (array $data): Tenant {
            $tenant = new Tenant(['name' => $data['name'], 'slug' => $data['slug']]);
            $tenant->settings = [
                'smtp' => [
                    'host' => $data['host'],
                    'port' => 587,
                    'encryption' => 'tls',
                    'username' => 'mailer@'.$data['slug'].'.example.test',
                    'password_encrypted' => Crypt::encryptString('password-'.$data['slug']),
                    'from_address' => 'mailer@'.$data['slug'].'.example.test',
                    'from_name' => $data['name'],
                ],
            ];
            $tenant->save();

            return $tenant;
        });

        $this->app->instance(SmtpEndpointResolver::class, new SmtpEndpointResolver(
            static fn (string $host): array => [[
                'ip' => str_contains($host, 'first') ? '93.184.216.34' : '1.1.1.1',
                'type' => 'A',
            ]],
        ));
        $firstMailerName = 'tenant-'.$tenants[0]->id;
        $secondMailerName = 'tenant-'.$tenants[1]->id;
        $firstMailer = Mockery::mock(Mailer::class);
        $firstMailer->shouldReceive('send')->once()->withArgs(function ($view, $data, $callback) use ($firstMailerName): bool {
            return config('mail.mailers.'.$firstMailerName.'.host') === '93.184.216.34'
                && ($data['__laravel_notification'] ?? null) === TenantStaffInvitation::class;
        });
        $secondMailer = Mockery::mock(Mailer::class);
        $secondMailer->shouldReceive('send')->once()->withArgs(function ($view, $data, $callback) use ($secondMailerName, $firstMailerName): bool {
            return config('mail.mailers.'.$secondMailerName.'.host') === '1.1.1.1'
                && ! array_key_exists($firstMailerName, config('mail.mailers', []))
                && ($data['__laravel_notification'] ?? null) === TenantStaffInvitation::class;
        });

        $factory = Mockery::mock(MailFactory::class);
        $factory->shouldReceive('mailer')->once()->with($firstMailerName)->andReturn($firstMailer);
        $factory->shouldReceive('mailer')->once()->with($secondMailerName)->andReturn($secondMailer);
        $channel = new TenantMailChannel($factory, app(Markdown::class));

        foreach ($tenants as $tenant) {
            $notification = new TenantStaffInvitation(
                $tenant->id,
                $tenant->name,
                'Workspace Owner',
                'manager',
                'https://wa.example.test/invitations/token',
                now()->addDays(7)->toDayDateTimeString(),
            );
            $channel->send(
                (new AnonymousNotifiable)->route('mail', 'recipient@example.test'),
                $notification,
            );
        }

        $this->assertArrayNotHasKey($firstMailerName, config('mail.mailers', []));
        $this->assertArrayNotHasKey($secondMailerName, config('mail.mailers', []));
    }

}
