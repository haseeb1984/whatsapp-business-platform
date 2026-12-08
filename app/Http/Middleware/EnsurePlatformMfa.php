<?php

namespace App\\Http\\Middleware;

use App\\Models\\User;
use Closure;
use Illuminate\\Http\\Request;
use Symfony\\Component\\HttpFoundation\\Response;

class EnsurePlatformMfa
{
    private const ALLOWED_ROUTES = [
        'platform.mfa.setup',
        'platform.mfa.setup.confirm',
        'platform.mfa.challenge',
        'platform.mfa.challenge.verify',
        'platform.mfa.recovery',
        'logout',
        'verification.notice',
        'verification.verify',
        'verification.send',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $email = mb_strtolower((string) $user?->email);

        if (! $user || $email === '' || ! in_array($email, config('platform.admin_emails', []), true)) {
            return $next($request);
        }

        $routeName = (string) $request->route()?->getName();
        if (in_array($routeName, self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        if (! $user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        if (! $user->platform_mfa_enabled_at || ! $user->platform_mfa_secret) {
            return redirect()->route('platform.mfa.setup');
        }

        if ((string) $request->session()->get('platform_mfa_verified_user_id') !== (string) $user->getKey()) {
            return redirect()->route('platform.mfa.challenge');
        }

        return $next($request);
    }
}
