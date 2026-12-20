<?php

namespace App\\Http\\Middleware;

use Closure;
use Illuminate\\Http\\Request;
use Symfony\\Component\\HttpFoundation\\Response;

class EnforceSessionVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            $sessionVersion = $request->session()->get('auth_session_version');
            if ($sessionVersion === null) {
                $request->session()->put('auth_session_version', (int) $user->auth_session_version);
            } elseif (! is_numeric($sessionVersion) || (int) $sessionVersion !== (int) $user->auth_session_version) {
                auth()->guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors([
                    'email' => 'Your session has expired. Please sign in again.',
                ]);
            }
        }

        return $next($request);
    }
}
