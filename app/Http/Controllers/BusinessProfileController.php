<?php

namespace App\Http\Controllers;

use App\Models\BusinessProfile;
use App\Support\Tenancy\TenantContext;
use App\Services\Tenancy\TenantSettingsUpdater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BusinessProfileController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('Business/Profile/Edit', [
            'profile' => BusinessProfile::query()->first(),
            'businessType' => app(TenantContext::class)->tenant()->business_type,
            'deliveryZones' => app(TenantContext::class)->tenant()->settings['delivery_zones'] ?? [],
            'retentionPolicy' => array_merge(['messages_days' => 365, 'webhook_payload_days' => 30, 'audit_days' => 2555], app(TenantContext::class)->tenant()->settings['retention_policy'] ?? []),
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        $allowedBusinessTypes = ['retail', 'salon_beauty', 'restaurant', 'professional_services'];
        if ($tenant->business_type === 'clinic') {
            // Existing clinic workspaces may maintain their profile, but new
            // workspaces cannot switch into clinic until the safety review passes.
            $allowedBusinessTypes[] = 'clinic';
        }

        $validated = $request->validate([
            'business_type' => ['required', Rule::in($allowedBusinessTypes)],
            'display_name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:32'],
            'website' => ['nullable', 'url', 'max:2048'],
            'address' => ['nullable', 'string', 'max:2000'],
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'locale' => ['required', 'string', 'max:12', 'regex:/^[a-z]{2}(?:-[A-Z]{2})?$/'],
            'delivery_zones' => ['nullable', 'array', 'max:30'],
            'delivery_zones.*.name' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
            'delivery_zones.*.match_terms' => ['required', 'array', 'min:1', 'max:20'],
            'delivery_zones.*.match_terms.*' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'delivery_zones.*.fee_amount' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'delivery_zones.*.minimum_order_amount' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'delivery_zones.*.active' => ['required', 'boolean'],
            'retention_policy' => ['sometimes', 'array'],
            'retention_policy.messages_days' => ['sometimes', 'required', 'integer', 'min:30', 'max:2555'],
            'retention_policy.webhook_payload_days' => ['sometimes', 'required', 'integer', 'min:7', 'max:90'],
            'retention_policy.audit_days' => ['sometimes', 'required', 'integer', 'min:365', 'max:3650'],
        ]);

        DB::transaction(function () use ($validated): void {
            $profile = BusinessProfile::query()->first();

            if ($profile) {
                $profile->fill(array_diff_key($validated, ['business_type' => true, 'delivery_zones' => true, 'retention_policy' => true]))->save();
            } else {
                BusinessProfile::query()->create(array_diff_key($validated, ['business_type' => true, 'delivery_zones' => true, 'retention_policy' => true]));
            }

            app(TenantSettingsUpdater::class)->update(app(TenantContext::class)->id(), function (array $settings, $tenant) use ($validated): array {
                $settings['retention_policy'] = array_merge(
                    ['messages_days' => 365, 'webhook_payload_days' => 30, 'audit_days' => 2555],
                    is_array($settings['retention_policy'] ?? null) ? $settings['retention_policy'] : [],
                    $validated['retention_policy'] ?? [],
                );
                foreach ($settings['retention_policy'] as $key => $value) {
                    $settings['retention_policy'][$key] = (int) $value;
                }
                if (in_array($validated['business_type'], ['retail', 'restaurant'], true)) {
                    $settings['delivery_zones'] = collect($validated['delivery_zones'] ?? [])
                        ->map(fn (array $zone): array => [
                            'name' => trim($zone['name']),
                            'match_terms' => collect($zone['match_terms'])->map(fn (string $term): string => trim($term))->filter()->values()->all(),
                            'fee_amount' => number_format((float) $zone['fee_amount'], 2, '.', ''),
                            'minimum_order_amount' => number_format((float) $zone['minimum_order_amount'], 2, '.', ''),
                            'active' => (bool) $zone['active'],
                        ])->values()->all();
                }
                $tenant->forceFill(['business_type' => $validated['business_type'], 'timezone' => $validated['timezone'], 'locale' => $validated['locale']]);
                return $settings;
            });
        });

        return back()->with('success', 'Business profile saved.');
    }
}
