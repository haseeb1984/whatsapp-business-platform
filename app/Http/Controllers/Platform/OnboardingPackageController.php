<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\OnboardingPackage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingPackageController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/OnboardingPackages', [
            'packages' => OnboardingPackage::query()->orderBy('sort_order')->orderBy('name')->get(),
            'featureCatalogue' => config('subscription_features.onboarding_catalogue', []),
            'productFeatureCatalogue' => config('subscription_features.catalogue', []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $setupFeatureKeys = array_keys(config('subscription_features.onboarding_catalogue', []));
        $productFeatureKeys = array_keys(config('subscription_features.catalogue', []));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'features' => ['required', 'array', 'min:1', 'max:20'],
            'features.*' => ['required', 'string', 'max:180'],
            'feature_scope' => ['sometimes', 'array:'.implode(',', $setupFeatureKeys)],
            'feature_scope.*' => ['required', 'boolean'],
            'feature_entitlements' => ['sometimes', 'array:'.implode(',', $productFeatureKeys)],
            'feature_entitlements.*' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);

        $data['currency'] = strtoupper($data['currency']);
        $data['slug'] = Str::slug($data['name']);
        if (OnboardingPackage::query()->where('slug', $data['slug'])->exists()) {
            return back()->withErrors(['name' => 'An onboarding package with this name already exists.']);
        }
        $data['feature_scope'] ??= [];
        $data['feature_entitlements'] ??= array_fill_keys($productFeatureKeys, false);

        $package = DB::transaction(fn (): OnboardingPackage => OnboardingPackage::query()->create($data));
        AuditEvent::query()->create([
            'tenant_id' => null,
            'actor_user_id' => $request->user()?->getAuthIdentifier(),
            'event' => 'platform.onboarding_package.created',
            'subject_type' => 'onboarding_package',
            'subject_id' => (string) $package->getKey(),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'metadata' => [
                'name' => $package->name,
                'slug' => $package->slug,
                'price' => (string) $package->price,
                'currency' => $package->currency,
                'is_active' => (bool) $package->is_active,
                'feature_scope' => $package->feature_scope ?? [],
                'feature_entitlements' => $package->feature_entitlements ?? [],
            ],
            'created_at' => now(),
        ]);

        return back()->with('success', 'Onboarding package created.');
    }

    public function update(Request $request, OnboardingPackage $package): RedirectResponse
    {
        $productFeatureKeys = array_keys(config('subscription_features.catalogue', []));
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'features' => ['required', 'array', 'min:1', 'max:20'],
            'features.*' => ['required', 'string', 'max:180'],
            'feature_scope' => ['sometimes', 'array:business_profile,faq_knowledge,groq_ai_configuration,basic_automation,smtp_setup,google_calendar_setup,whatsapp_connection_setup,catalog_configuration,workflow_configuration,staff_setup,end_to_end_testing'],
            'feature_scope.*' => ['required', 'boolean'],
            'feature_entitlements' => ['sometimes', 'array:'.implode(',', $productFeatureKeys)],
            'feature_entitlements.*' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);

        $validated['currency'] = strtoupper($validated['currency']);

        DB::transaction(function () use ($request, $package, $validated): void {
            $lockedPackage = OnboardingPackage::query()->whereKey($package->getKey())->lockForUpdate()->firstOrFail();
            $before = $lockedPackage->only(['price', 'currency', 'is_active', 'feature_scope', 'feature_entitlements']);
            $validated['feature_scope'] ??= $lockedPackage->feature_scope ?? [];
            $validated['feature_entitlements'] ??= $lockedPackage->feature_entitlements ?? [];
            $lockedPackage->update($validated);

            AuditEvent::query()->create([
                'tenant_id' => null,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'platform.onboarding_package.updated',
                'subject_type' => 'onboarding_package',
                'subject_id' => (string) $lockedPackage->getKey(),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'fields_changed' => array_values(array_keys($lockedPackage->getChanges())),
                    'previous_price' => (string) $before['price'],
                    'new_price' => (string) $lockedPackage->price,
                    'previous_currency' => $before['currency'],
                    'new_currency' => $lockedPackage->currency,
                    'previous_active' => (bool) $before['is_active'],
                    'new_active' => (bool) $lockedPackage->is_active,
                    'previous_feature_scope' => $before['feature_scope'] ?? [],
                    'new_feature_scope' => $lockedPackage->feature_scope ?? [],
                    'previous_feature_entitlements' => $before['feature_entitlements'] ?? [],
                    'new_feature_entitlements' => $lockedPackage->feature_entitlements ?? [],
                ],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Onboarding package updated. Existing customer orders and invoices retain their snapshots.');
    }
}
