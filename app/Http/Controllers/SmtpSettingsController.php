<?php

namespace App\Http\Controllers;

use App\Services\Mail\SmtpEndpointResolver;
use App\Support\Tenancy\TenantContext;
use App\Services\Tenancy\TenantSettingsUpdater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Inertia\Inertia;
use Inertia\Response;

class SmtpSettingsController extends Controller
{
    public function index(): Response
    {
        $settings = app(TenantContext::class)->tenant()->settings ?? [];
        $smtp = is_array($settings) ? ($settings['smtp'] ?? []) : [];
        $encrypted = is_array($smtp) ? ($smtp['password_encrypted'] ?? null) : null;

        return Inertia::render('Business/Integrations/Smtp', [
            'smtp' => [
                'configured' => is_array($smtp) && ! empty($smtp['host']) && is_string($encrypted) && $encrypted !== '',
                'host' => is_array($smtp) ? ($smtp['host'] ?? '') : '',
                'port' => is_array($smtp) ? ($smtp['port'] ?? 587) : 587,
                'encryption' => is_array($smtp) ? ($smtp['encryption'] ?? 'tls') : 'tls',
                'username' => is_array($smtp) ? ($smtp['username'] ?? '') : '',
                'from_address' => is_array($smtp) ? ($smtp['from_address'] ?? '') : '',
                'from_name' => is_array($smtp) ? ($smtp['from_name'] ?? '') : '',
                'password_configured' => is_string($encrypted) && $encrypted !== '',
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', 'in:tls,ssl,none'],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1024'],
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['required', 'string', 'max:255'],
        ]);

        try {
            app(SmtpEndpointResolver::class)->resolve($validated['host']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['host' => $exception->getMessage()]);
        }

        app(TenantSettingsUpdater::class)->update(app(TenantContext::class)->id(), function (array $settings) use ($validated): array {
            $previous = is_array($settings['smtp'] ?? null) ? $settings['smtp'] : [];
            $password = filled($validated['password'] ?? null)
                ? Crypt::encryptString($validated['password'])
                : ($previous['password_encrypted'] ?? null);
            if (! is_string($password) || $password === '') {
                throw ValidationException::withMessages(['password' => 'SMTP password is required for the first configuration.']);
            }
            $settings['smtp'] = [
                'host' => trim($validated['host']),
                'port' => (int) $validated['port'],
                'encryption' => $validated['encryption'],
                'username' => trim($validated['username']),
                'password_encrypted' => $password,
                'from_address' => strtolower(trim($validated['from_address'])),
                'from_name' => trim($validated['from_name']),
            ];
            return $settings;
        });

        return back()->with('success', 'SMTP settings saved encrypted. Send a test email to verify your own mail account.');
    }

    public function test(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $settings = $tenant->settings ?? [];
        $smtp = is_array($settings) && is_array($settings['smtp'] ?? null) ? $settings['smtp'] : [];

        try {
            $password = Crypt::decryptString((string) ($smtp['password_encrypted'] ?? ''));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['smtp' => 'SMTP password is missing or cannot be decrypted. Save the settings again.']);
        }

        foreach (['host', 'username', 'from_address', 'from_name'] as $field) {
            if (! is_string($smtp[$field] ?? null) || trim($smtp[$field]) === '') {
                throw ValidationException::withMessages(['smtp' => 'Complete and save SMTP settings before testing.']);
            }
        }

        try {
            $endpoint = app(SmtpEndpointResolver::class)->resolve($smtp['host']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['host' => $exception->getMessage()]);
        }

        $mailer = Mail::build([
            'transport' => 'smtp',
            'host' => $endpoint['connect_host'],
            'port' => (int) ($smtp['port'] ?? 587),
            'scheme' => ($smtp['encryption'] ?? 'tls') === 'ssl' ? 'smtps' : 'smtp',
            'auto_tls' => ($smtp['encryption'] ?? 'tls') !== 'none',
            'username' => $smtp['username'],
            'password' => $password,
            'timeout' => 10,
            'stream' => ['ssl' => [
                'peer_name' => $endpoint['peer_name'],
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
            ]],
        ]);

        $recipient = $request->user()->email;
        $mailer->raw('This is a connection test from Junction WA for workspace '.$tenant->name.'.', function ($message) use ($recipient, $smtp): void {
            $message->to($recipient)
                ->from($smtp['from_address'], $smtp['from_name'])
                ->subject('Junction WA SMTP connection test');
        });

        return back()->with('success', 'Test email sent to your verified account email address: '.$recipient);
    }

    public function destroy(): RedirectResponse
    {
        app(TenantSettingsUpdater::class)->update(app(TenantContext::class)->id(), function (array $settings): array {
            unset($settings['smtp']);
            return $settings;
        });

        return back()->with('success', 'SMTP credentials removed from this workspace.');
    }
}
