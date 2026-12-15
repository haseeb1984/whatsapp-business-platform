<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Notifications\Channels\TenantMailChannel;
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
                'host' => 'smtp.tenant.example.test',
                'port' => 465,
                'encryption' => 'ssl',
                'username' => 'tenant-mailbox@example.test',
                'password_encrypted' => Crypt::encryptString('tenant-smtp-password'),
                'from_address' => 'tenant-mailbox@example.test',
                'from_name' => 'Tenant Mail Workspace',
            ],
        ];
        $tenant->save();

        $mailerName = 'tenant-'.$tenant->id;
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('send')->once()->withArgs(function ($view, $data, $callback) use ($tenant, $mailerName): bool {
            $config = config('mail.mailers.'.$mailerName);
            return is_array($config)
                && ($config['host'] ?? null) === 'smtp.tenant.example.test'
                && ($config['scheme'] ?? null) === 'smtps'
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
}
