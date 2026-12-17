<?php

namespace App\Notifications\Channels;

use App\Models\Tenant;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

class TenantMailChannel extends MailChannel
{
    public function send($notifiable, Notification $notification)
    {
        if (! $notifiable->routeNotificationFor('mail', $notification)) {
            return null;
        }

        $tenantId = $notification->tenantId ?? null;
        if (! is_string($tenantId) || $tenantId === '') {
            throw new RuntimeException('Tenant mail notification is missing its tenant context.');
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $smtp = is_array($settings['smtp'] ?? null) ? $settings['smtp'] : [];

        foreach (['host', 'username', 'from_address', 'from_name', 'password_encrypted'] as $field) {
            if (! is_string($smtp[$field] ?? null) || trim($smtp[$field]) === '') {
                throw new RuntimeException('This workspace must configure its own SMTP account before tenant email notifications can be delivered.');
            }
        }

        try {
            $password = Crypt::decryptString($smtp['password_encrypted']);
        } catch (\Throwable) {
            throw new RuntimeException('The workspace SMTP credential could not be decrypted. Save the SMTP settings again.');
        }

        $message = $notification->toMail($notifiable);
        if (! $message instanceof MailMessage) {
            throw new RuntimeException('Tenant mail channel only supports Laravel MailMessage notifications.');
        }

        $mailerName = 'tenant-'.$tenant->getKey();
        $encryption = $smtp['encryption'] ?? 'tls';

        config([
            'mail.mailers.'.$mailerName => [
                'transport' => 'smtp',
                'host' => $smtp['host'],
                'port' => (int) ($smtp['port'] ?? 587),
                'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
                'auto_tls' => $encryption !== 'none',
                'username' => $smtp['username'],
                'password' => $password,
                'timeout' => 10,
            ],
        ]);

        $message->mailer = $mailerName;
        $message->from($smtp['from_address'], $smtp['from_name']);

        $manager = app('mail.manager');
        $manager->purge($mailerName);

        try {
            return $this->mailer->mailer($mailerName)->send(
                $this->buildView($message),
                array_merge($message->data(), $this->additionalMessageData($notification)),
                $this->messageBuilder($notifiable, $notification, $message)
            );
        } finally {
            $manager->purge($mailerName);
            $mailers = config('mail.mailers', []);
            unset($mailers[$mailerName]);
            config(['mail.mailers' => $mailers]);
        }
    }
}
