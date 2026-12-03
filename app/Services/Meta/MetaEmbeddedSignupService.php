<?php

namespace App\Services\Meta;

use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MetaEmbeddedSignupService
{
    /**
     * @return array{access_token: string, expires_at: \Illuminate\Support\Carbon}
     */
    public function exchangeCode(string $code): array
    {
        [$version, $appId, $appSecret] = $this->credentials();

        $response = Http::acceptJson()
            ->timeout(10)
            ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'code' => $code,
            ]);

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta could not exchange the signup code. It may have expired; start Embedded Signup again.',
            ]);
        }

        return [
            'access_token' => $token,
            'expires_at' => $this->expiryFromResponse($response->json('expires_in')),
        ];
    }

    /**
     * Refresh a 60-day business integration system-user token before it expires.
     *
     * @return array{access_token: string, expires_at: \Illuminate\Support\Carbon}
     */
    public function refreshSystemUserToken(WhatsAppConnection $connection): array
    {
        [$version, $appId, $appSecret] = $this->credentials();

        $response = Http::acceptJson()
            ->timeout(15)
            ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'set_token_expires_in_60_days' => 'true',
                'fb_exchange_token' => $connection->access_token,
            ]);

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Meta rejected the WhatsApp business token refresh.');
        }

        return [
            'access_token' => $token,
            'expires_at' => $this->expiryFromResponse($response->json('expires_in')),
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function credentials(): array
    {
        $version = config('services.meta.graph_api_version');
        $appId = config('services.meta.app_id');
        $appSecret = config('services.meta.app_secret');

        if (! is_string($version) || ! preg_match('/^v\d+\.\d+$/', $version)
            || ! is_string($appId) || $appId === ''
            || ! is_string($appSecret) || $appSecret === '') {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta Embedded Signup is not configured. Set the Meta App ID, App Secret and Graph API version.',
            ]);
        }

        return [$version, $appId, $appSecret];
    }

    private function expiryFromResponse(mixed $expiresIn): \Illuminate\Support\Carbon
    {
        if (is_numeric($expiresIn) && (int) $expiresIn > 0) {
            return now()->addSeconds((int) $expiresIn);
        }

        // Meta's documented Embedded Signup exchange example does not always
        // include expires_in. The configured Facebook Login for Business
        // template is explicitly the 60-day expiring-token template.
        $lifetimeDays = (int) config('services.meta.embedded_signup_token_lifetime_days', 0);
        if ($lifetimeDays < 1 || $lifetimeDays > 60) {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta did not return a token expiry and the configured Embedded Signup token lifetime is invalid. Set META_EMBEDDED_SIGNUP_TOKEN_LIFETIME_DAYS to the lifetime of the selected Meta configuration.',
            ]);
        }

        return now()->addDays($lifetimeDays);
    }
namespace App\Services\Meta;

use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MetaEmbeddedSignupService
{
    /**
     * @return array{access_token: string, expires_at: \Illuminate\Support\Carbon}
     */
    public function exchangeCode(string $code): array
    {
        [$version, $appId, $appSecret] = $this->credentials();

        $response = Http::acceptJson()
            ->timeout(10)
            ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'code' => $code,
            ]);

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta could not exchange the signup code. It may have expired; start Embedded Signup again.',
            ]);
        }

        return [
            'access_token' => $token,
            'expires_at' => $this->expiryFromResponse($response->json('expires_in')),
        ];
    }

    /**
     * Refresh a 60-day business integration system-user token before it expires.
     *
     * @return array{access_token: string, expires_at: \Illuminate\Support\Carbon}
     */
    public function refreshSystemUserToken(WhatsAppConnection $connection): array
    {
        [$version, $appId, $appSecret] = $this->credentials();

        $response = Http::acceptJson()
            ->timeout(15)
            ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'set_token_expires_in_60_days' => 'true',
                'fb_exchange_token' => $connection->access_token,
            ]);

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Meta rejected the WhatsApp business token refresh.');
        }

        return [
            'access_token' => $token,
            'expires_at' => $this->expiryFromResponse($response->json('expires_in')),
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function credentials(): array
    {
        $version = config('services.meta.graph_api_version');
        $appId = config('services.meta.app_id');
        $appSecret = config('services.meta.app_secret');

        if (! is_string($version) || ! preg_match('/^v\d+\.\d+$/', $version)
            || ! is_string($appId) || $appId === ''
            || ! is_string($appSecret) || $appSecret === '') {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta Embedded Signup is not configured. Set the Meta App ID, App Secret and Graph API version.',
            ]);
        }

        return [$version, $appId, $appSecret];
    }

    private function expiryFromResponse(mixed $expiresIn): \Illuminate\Support\Carbon
    {
        if (! is_numeric($expiresIn) || (int) $expiresIn < 1) {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta did not return a valid token expiry. The connection was not saved; retry signup or review the Meta app configuration.',
            ]);
        }

        return now()->addSeconds((int) $expiresIn);
    }}
