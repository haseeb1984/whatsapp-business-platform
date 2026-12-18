<?php

namespace App\Http\Controllers;

use App\Exceptions\AiProviderException;
use App\Services\AI\GroqModelResolver;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AiProviderSettingsController extends Controller
{
    public function index(): Response
    {
        $settings = app(TenantContext::class)->tenant()->settings ?? [];
        $encrypted = is_array($settings) ? ($settings['groq_api_key_encrypted'] ?? null) : null;

        return Inertia::render('Business/Integrations/AiProvider', [
            'groq' => [
                'configured' => is_string($encrypted) && $encrypted !== '',
                'model' => config('services.groq.model') ?: 'Automatically selected from compatible models available to this Groq key',
                'base_url' => config('services.groq.base_url'),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'api_key' => ['required', 'string', 'min:20', 'max:512'],
        ]);
        $tenant = app(TenantContext::class)->tenant();
        $settings = $tenant->settings ?? [];
        $settings = is_array($settings) ? $settings : [];
        $settings['groq_api_key_encrypted'] = Crypt::encryptString(trim($validated['api_key']));
        $tenant->forceFill(['settings' => $settings])->save();

        return back()->with('success', 'Groq API key saved securely. Test the connection before using AI automation.');
    }

    public function test(): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $settings = $tenant->settings ?? [];
        $encrypted = is_array($settings) ? ($settings['groq_api_key_encrypted'] ?? null) : null;

        if (! is_string($encrypted) || $encrypted === '') {
            throw ValidationException::withMessages(['groq' => 'Add your Groq API key before testing the connection.']);
        }

        try {
            $key = Crypt::decryptString($encrypted);
            $response = Http::withToken($key)->acceptJson()->timeout(10)
                ->get(rtrim((string) config('services.groq.base_url'), '/').'/models');

            if (! $response->successful()) {
                throw new AiProviderException('Groq rejected this API key. Check that the key is active in your own Groq account.', $response->status() === 429 || $response->status() >= 500);
            }

            if (trim((string) config('services.groq.model')) === '') {
                $models = $response->json('data');
                if (! is_array($models)) {
                    throw new AiProviderException('Groq returned an invalid model list.', false);
                }
                app(GroqModelResolver::class)->resolve($key, $models);
            }
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['groq' => 'Groq could not be reached. Check your network and try again.']);
        } catch (AiProviderException $exception) {
            throw ValidationException::withMessages(['groq' => $exception->getMessage()]);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['groq' => 'The saved Groq credential could not be validated. Replace the key and try again.']);
        }

        return back()->with('success', 'Groq connection verified. A compatible chat model is ready for this workspace.');
    }

    public function destroy(): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $settings = $tenant->settings ?? [];
        $settings = is_array($settings) ? $settings : [];
        unset($settings['groq_api_key_encrypted']);
        $tenant->forceFill(['settings' => $settings])->save();

        return back()->with('success', 'Groq API key removed from this workspace.');
    }
}
