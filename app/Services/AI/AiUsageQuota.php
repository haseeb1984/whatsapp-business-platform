<?php

namespace App\Services\AI;

use App\Models\TenantSubscription;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AiUsageQuota
{
    /** Atomically reserve a provider request and its estimated token ceiling. */
    public function reserveRequest(int $estimatedTokens = 0, ?string $usageDate = null): bool
    {
        if (! app()->bound(TenantContext::class)) {
            return true;
        }

        $tenantId = app(TenantContext::class)->id();
        $planLimits = $this->activePlanLimits($tenantId);
        $requestLimit = $this->effectiveLimit(
            (int) config('services.groq.daily_request_limit', 0),
            $planLimits['ai_requests_per_day'] ?? 0,
        );
        $tokenLimit = $this->effectiveLimit(
            (int) config('services.groq.daily_token_limit', 0),
            $planLimits['ai_tokens_per_day'] ?? 0,
        );
        $estimatedTokens = max(0, $estimatedTokens);
        $date = $this->usageDate($usageDate);

        return DB::transaction(function () use ($tenantId, $requestLimit, $tokenLimit, $estimatedTokens, $date): bool {
            DB::table('ai_usage_daily')->insertOrIgnore([
                'tenant_id' => $tenantId, 'usage_date' => $date, 'requests' => 0,
                'tokens' => 0, 'reserved_tokens' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $usage = DB::table('ai_usage_daily')->where('tenant_id', $tenantId)
                ->where('usage_date', $date)->lockForUpdate()->first();

            if (! $usage) {
                throw new RuntimeException('Daily AI usage counter could not be reserved.');
            }
            if ($requestLimit > 0 && (int) $usage->requests >= $requestLimit) {
                return false;
            }

            $reserved = (int) ($usage->reserved_tokens ?? 0);
            if ($tokenLimit > 0 && ((int) $usage->tokens + $reserved + $estimatedTokens) > $tokenLimit) {
                return false;
            }

            DB::table('ai_usage_daily')->where('id', $usage->id)->update([
                'requests' => (int) $usage->requests + 1,
                'reserved_tokens' => $reserved + $estimatedTokens,
                'updated_at' => now(),
            ]);

            return true;
        }, 3);
    }


    /** Resolve an omitted usage date in the active tenant's business timezone. */
    private function usageDate(?string $usageDate): string
    {
        if ($usageDate !== null) {
            return $usageDate;
        }

        $tenant = app(TenantContext::class)->tenant();
        $timezone = is_string($tenant->timezone) && $tenant->timezone !== ''
            ? $tenant->timezone
            : (string) config('app.timezone', 'UTC');

        return CarbonImmutable::now($timezone)->toDateString();
    }

    /**
     * Resolve immutable limits from the paid subscription snapshot. Missing or
     * zero plan limits remain unlimited for backward compatibility.
     */
    private function activePlanLimits(string $tenantId): array
    {
        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenantId)
            ->withPaidAccess()
            ->latest('created_at')
            ->first(['id', 'plan_snapshot']);

        $limits = $subscription?->plan_snapshot['limits'] ?? [];

        return is_array($limits) ? $limits : [];
    }

    /** Zero means unlimited; otherwise apply the stricter positive ceiling. */
    private function effectiveLimit(int $platformLimit, mixed $planLimit): int
    {
        $platformLimit = max(0, $platformLimit);
        $planLimit = is_numeric($planLimit) ? max(0, (int) $planLimit) : 0;

        if ($platformLimit === 0) {
            return $planLimit;
        }
        if ($planLimit === 0) {
            return $platformLimit;
        }

        return min($platformLimit, $planLimit);
    }

    /**
     * Release the estimate. When usage metadata is absent after a successful
     * completion, charge the estimate conservatively instead of failing open.
     */
    public function finalizeTokenReservation(int $reservedTokens, ?int $actualTokens = 0, ?string $usageDate = null): void
    {
        if (! app()->bound(TenantContext::class) || $reservedTokens <= 0) {
            return;
        }

        $tenantId = app(TenantContext::class)->id();
        $date = $usageDate ?? now()->toDateString();

        DB::transaction(function () use ($tenantId, $date, $reservedTokens, $actualTokens): void {
            $usage = DB::table('ai_usage_daily')->where('tenant_id', $tenantId)
                ->where('usage_date', $date)->lockForUpdate()->first();
            if (! $usage) {
                return;
            }

            DB::table('ai_usage_daily')->where('id', $usage->id)->update([
                'reserved_tokens' => max(0, (int) ($usage->reserved_tokens ?? 0) - $reservedTokens),
                'tokens' => (int) $usage->tokens + ($actualTokens === null ? $reservedTokens : max(0, $actualTokens)),
                'updated_at' => now(),
            ]);
        }, 3);
    }
}
