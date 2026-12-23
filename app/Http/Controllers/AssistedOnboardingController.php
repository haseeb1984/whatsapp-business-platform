<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AssistedOnboardingRequest;
use App\Models\AuditEvent;
use App\Models\OnboardingPackage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AssistedOnboardingController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Public/AssistedOnboarding', [
            'packages' => OnboardingPackage::query()->where('is_active', true)->orderBy('sort_order')
                ->get(['id', 'name', 'price', 'currency', 'description', 'features', 'feature_scope', 'feature_entitlements']),
            'featureCatalogue' => config('subscription_features.onboarding_catalogue', []),
            'productFeatureCatalogue' => config('subscription_features.catalogue', []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $key = 'assisted-onboarding:'.sha1((string) $request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Too many requests. Please try again later.');
        }

        $validated = $request->validate([
            'package_id' => ['required', 'uuid', Rule::exists('onboarding_packages', 'id')->where('is_active', true)],
            'contact_name' => ['required', 'string', 'max:120'],
            'business_name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'business_type' => ['required', Rule::in(['retail', 'salon_beauty', 'restaurant', 'professional_services', 'other'])],
            'requirements' => ['nullable', 'string', 'max:3000'],
            'consent_to_contact' => ['accepted'],
        ]);

        DB::transaction(function () use ($request, $validated): void {
            $package = OnboardingPackage::query()
                ->whereKey($validated['package_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $onboardingRequest = AssistedOnboardingRequest::query()->create([
                'onboarding_package_id' => $package->id,
                'package_name_snapshot' => $package->name,
                'setup_fee_snapshot' => $package->price,
                'currency_snapshot' => $package->currency,
                'feature_scope_snapshot' => $package->feature_scope ?? [],
                'feature_entitlements_snapshot' => $package->feature_entitlements ?? [],
                'contact_name' => $validated['contact_name'],
                'business_name' => $validated['business_name'],
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'],
                'business_type' => $validated['business_type'],
                'requirements' => $validated['requirements'] ?? null,
                'consent_to_contact' => true,
                'status' => 'requested',
                'payment_status' => 'pending',
            ]);

            AuditEvent::query()->create([
                'tenant_id' => null,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'public.assisted_onboarding.requested',
                'subject_type' => 'assisted_onboarding_request',
                'subject_id' => $onboardingRequest->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'package_id' => $package->id,
                    'business_type' => $validated['business_type'],
                    'status' => 'requested',
                    'payment_status' => 'pending',
                ],
                'created_at' => now(),
            ]);
        });
        RateLimiter::hit($key, 3600);

        return back()->with('success', 'Your assisted onboarding request has been received. No payment has been collected. Junction Systems will contact you to confirm scope and next steps.');
    }
}
