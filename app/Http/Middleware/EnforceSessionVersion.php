<?php

namespace App\\Http\\Middleware;

use Closure;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Symfony\\Component\\HttpFoundation\\Response;

class EnforceSessionVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user) {
            // Read the authoritative version from the database. The authenticated
            // model can be an in-memory instance created before the column default
            // was hydrated (notably in tests), and may also be stale after revocation.
            $currentVersion = DB::table('users')
                ->where('id', $user->getAuthIdentifier())
                ->value('auth_session_version');
            $sessionVersion = $request->session()->get('auth_session_version');

            if (! is_numeric($currentVersion)
                || ! is_numeric($sessionVersion)
                || (int) $sessionVersion !== (int) $currentVersion) {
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
