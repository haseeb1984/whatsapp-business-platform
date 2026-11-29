<?php

namespace App\\Http\\Controllers\\Platform;

use App\\Http\\Controllers\\Controller;
use App\\Models\\AssistedOnboardingRequest;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Validation\\Rule;
use Inertia\\Inertia;
use Inertia\\Response;

class AssistedOnboardingAdminController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/AssistedOnboardingRequests', [
            'requests' => AssistedOnboardingRequest::query()->latest()->paginate(25)->withQueryString(),
        ]);
    }

    public function update(Request $request, AssistedOnboardingRequest $onboardingRequest): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['requested', 'reviewing', 'scheduled', 'in_progress', 'completed', 'cancelled'])],
            'payment_status' => ['required', Rule::in(['pending', 'paid', 'waived'])],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $validated['completed_at'] = $validated['status'] === 'completed'
            ? ($onboardingRequest->completed_at ?? now())
            : null;
        $onboardingRequest->update($validated);

        return back()->with('success', 'Assisted onboarding request updated. Payment status is an administrative record only; no payment was processed.');
    }
}
