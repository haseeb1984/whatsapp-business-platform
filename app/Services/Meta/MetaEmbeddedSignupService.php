<?php

namespace App\\Services\\Meta;

use Illuminate\\Support\\Facades\\Http;
use Illuminate\\Validation\\ValidationException;

class MetaEmbeddedSignupService
{
    public function exchangeCode(string $code): string
    {
        $version = config('services.meta.graph_api_version');
        $appId = config('services.meta.app_id');
        $appSecret = config('services.meta.app_secret');

        if (! is_string($version) || ! preg_match('/^v\\d+\\.\\d+$/', $version)
            || ! is_string($appId) || $appId === ''
            || ! is_string($appSecret) || $appSecret === '') {
            throw ValidationException::withMessages([
                'embedded_signup' => 'Meta Embedded Signup is not configured. Set the Meta App ID, App Secret and Graph API version.',
            ]);
        }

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

        return $token;
    }
}
