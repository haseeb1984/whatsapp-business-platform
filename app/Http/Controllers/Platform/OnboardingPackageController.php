<?php

namespace App\\Http\\Controllers\\Platform;

use App\\Http\\Controllers\\Controller;
use App\\Models\\OnboardingPackage;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Http\\Request;
use Inertia\\Inertia;
use Inertia\\Response;

class OnboardingPackageController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/OnboardingPackages', [
            'packages' => OnboardingPackage::query()->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, OnboardingPackage $package): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'features' => ['required', 'array', 'min:1', 'max:20'],
            'features.*' => ['required', 'string', 'max:180'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);

        $validated['currency'] = strtoupper($validated['currency']);
        $package->update($validated);

        return back()->with('success', 'Onboarding package updated. Existing customers are not automatically repriced.');
    }
}
