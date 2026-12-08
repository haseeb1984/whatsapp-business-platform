<?php

namespace App\\Http\\Controllers\\Auth;

use App\\Http\\Controllers\\Controller;
use App\\Models\\PlatformMfaRecoveryCode;
use App\\Models\\User;
use App\\Support\\Security\\Totp;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Hash;
use Illuminate\\Validation\\ValidationException;
use Inertia\\Inertia;
use Inertia\\Response;

class PlatformMfaController extends Controller
{
    public function setup(Request $request, Totp $totp): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->isPlatformAdmin($user), 403);

        if ($user->platform_mfa_enabled_at) {
            return redirect()->route('platform.mfa.challenge');
        }

        $secret = $request->session()->get('platform_mfa_setup_secret');
        if (! is_string($secret)) {
            $secret = $totp->generateSecret();
            $request->session()->put('platform_mfa_setup_secret', $secret);
        }

        return Inertia::render('Auth/PlatformMfaSetup', [
            'secret' => $secret,
            'provisioningUri' => $totp->provisioningUri($secret, $user->email),
        ]);
    }

    public function confirmSetup(Request $request, Totp $totp): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'regex:/^\\d{6}$/'],
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();
        abort_unless($this->isPlatformAdmin($user), 403);

        if (! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'The password is incorrect.']);
        }

        $secret = $request->session()->get('platform_mfa_setup_secret');
        if (! is_string($secret) || ! $totp->verify($secret, $validated['code'])) {
            throw ValidationException::withMessages(['code' => 'The authenticator code is invalid or expired.']);
        }

        $codes = [];
        DB::transaction(function () use ($request, $user, $secret, &$codes): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            if ($lockedUser->platform_mfa_enabled_at) {
                return;
            }

            $lockedUser->forceFill([
                'platform_mfa_secret' => $secret,
                'platform_mfa_enabled_at' => now(),
            ])->save();

            $now = now();
            for ($i = 0; $i < 10; $i++) {
                $raw = strtoupper(bin2hex(random_bytes(8)));
                $codes[] = implode('-', str_split($raw, 4));
                PlatformMfaRecoveryCode::query()->create([
                    'user_id' => $lockedUser->getKey(),
                    'code_hash' => $this->recoveryCodeHash($raw),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        $request->session()->forget('platform_mfa_setup_secret');
        $request->session()->put('platform_mfa_verified_user_id', (string) $user->getKey());

        return redirect()->route('platform.mfa.recovery')->with('recoveryCodes', $codes);
    }

    public function challenge(Request $request): Response
    {
        abort_unless($this->isPlatformAdmin($request->user()), 403);

        return Inertia::render('Auth/PlatformMfaChallenge');
    }

    public function verifyChallenge(Request $request, Totp $totp): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:6', 'max:32'],
        ]);

        $user = $request->user();
        abort_unless($this->isPlatformAdmin($user) && $user->platform_mfa_enabled_at && $user->platform_mfa_secret, 403);

        $code = strtoupper(str_replace(['-', ' '], '', $validated['code']));
        $valid = $totp->verify($user->platform_mfa_secret, $code);

        if (! $valid) {
            $hash = $this->recoveryCodeHash($code);
            $valid = DB::transaction(function () use ($user, $hash): bool {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $recoveryCode = $lockedUser->platformMfaRecoveryCodes()
                    ->where('code_hash', $hash)
                    ->whereNull('used_at')
                    ->lockForUpdate()
                    ->first();

                if (! $recoveryCode) {
                    return false;
                }

                $recoveryCode->forceFill(['used_at' => now()])->save();

                return true;
            });
        }

        if (! $valid) {
            throw ValidationException::withMessages(['code' => 'The authenticator or recovery code is invalid.']);
        }

        $request->session()->put('platform_mfa_verified_user_id', (string) $user->getKey());

        return redirect()->intended(route('platform.dashboard'));
    }

    public function recovery(Request $request): Response
    {
        abort_unless($this->isPlatformAdmin($request->user()), 403);

        return Inertia::render('Auth/PlatformMfaRecoveryCodes', [
            'codes' => $request->session()->get('recoveryCodes', []),
        ]);
    }

    private function isPlatformAdmin(?User $user): bool
    {
        $email = mb_strtolower((string) $user?->email);

        return $email !== '' && in_array($email, config('platform.admin_emails', []), true);
    }

    private function recoveryCodeHash(string $code): string
    {
        return hash_hmac('sha256', strtoupper(str_replace('-', '', $code)), (string) config('app.key'));
    }
}
