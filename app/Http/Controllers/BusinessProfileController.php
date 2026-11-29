<?php

namespace App\Http\Controllers;

use App\Models\BusinessProfile;
use App\Support\Tenancy\TenantContext;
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
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'business_type' => ['required', Rule::in(['retail', 'salon_beauty', 'restaurant', 'professional_services', 'clinic'])],
            'display_name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:32'],
            'website' => ['nullable', 'url', 'max:2048'],
            'address' => ['nullable', 'string', 'max:2000'],
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'locale' => ['required', 'string', 'max:12', 'regex:/^[a-z]{2}(?:-[A-Z]{2})?$/'],
        ]);

        DB::transaction(function () use ($validated): void {
            $profile = BusinessProfile::query()->first();

            if ($profile) {
                $profile->fill(array_diff_key($validated, ['business_type' => true]))->save();
            } else {
                BusinessProfile::query()->create(array_diff_key($validated, ['business_type' => true]));
            }

            $tenant = app(TenantContext::class)->tenant();
            $tenant->forceFill([
                'business_type' => $validated['business_type'],
                'timezone' => $validated['timezone'],
                'locale' => $validated['locale'],
            ])->save();
        });

        return back()->with('success', 'Business profile saved.');
    }
}
