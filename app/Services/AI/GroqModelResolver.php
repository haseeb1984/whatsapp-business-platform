<?php

namespace App\Services\AI;

use App\Exceptions\AiProviderException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GroqModelResolver
{
    /**
     * Keep the automatic selection limited to active production chat models
     * that support the structured tool-selection workload used by Junction WA.
     */
    private const PREFERRED_MODELS = [
        'qwen/qwen3.8-27b',
        'minimaxai/minimax-m2.7',
        'meta-models/muse-spark-open',
    ];

    public function resolve(string $apiKey, ?array $availableModels = null): string
    {
        $configured = trim((string) config('services.groq.model'));
        if ($configured !== '') {
            return $configured;
        }

        $baseUrl = rtrim((string) config('services.groq.base_url'), '/');
        if ($baseUrl === '') {
            throw new AiProviderException('Groq is not configured.', false);
        }

        $tenantId = app(TenantContext::class)->id();
        $cacheKey = 'groq:auto_model:'.$tenantId.':'.hash('sha256', $apiKey);

        if ($availableModels !== null) {
            Cache::forget($cacheKey);
            $selected = $this->selectFromAvailableModels($availableModels);
            Cache::put($cacheKey, $selected, now()->addMinutes(30));

            return $selected;
        }

        return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($apiKey, $baseUrl): string {
            try {
                $response = Http::withToken($apiKey)
                    ->acceptJson()
                    ->timeout(8)
                    ->get($baseUrl.'/models');
            } catch (ConnectionException) {
                Log::warning('Groq model discovery failed.', [
                    'provider' => 'groq',
                    'failure' => 'connection',
                ]);

                throw new AiProviderException('Groq model discovery is temporarily unavailable.', true);
            }

            if (! $response->successful()) {
                $status = $response->status();
                $retryable = $status === 429 || $status >= 500;
                Log::warning('Groq model discovery failed.', [
                    'provider' => 'groq',
                    'status' => $status,
                    'retryable' => $retryable,
                ]);

                throw new AiProviderException('Groq model discovery could not be completed.', $retryable);
            }

            $models = $response->json('data');
            if (! is_array($models)) {
                throw new AiProviderException('Groq returned an invalid model list.', false);
            }

            return $this->selectFromAvailableModels($models);
        });
    }

    private function selectFromAvailableModels(array $models): string
    {
        $available = [];
        foreach ($models as $model) {
            if (! is_array($model)
                || ! is_string($model['id'] ?? null)
                || ($model['active'] ?? true) !== true) {
                continue;
            }

            $available[$model['id']] = true;
        }

        foreach (self::PREFERRED_MODELS as $preferred) {
            if (isset($available[$preferred])) {
                return $preferred;
            }
        }

        Log::warning('Groq account has no supported automatic chat model.', [
            'provider' => 'groq',
            'available_model_count' => count($available),
        ]);

        throw new AiProviderException('No supported chat model is available for this Groq account.', false);
    }
}
