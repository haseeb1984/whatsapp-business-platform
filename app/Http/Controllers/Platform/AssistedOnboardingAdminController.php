<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AssistedOnboardingRequest;
use App\Models\AuditEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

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

        DB::transaction(function () use ($request, $onboardingRequest, $validated): void {
            $lockedRequest = AssistedOnboardingRequest::query()
                ->whereKey($onboardingRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $previousStatus = $lockedRequest->status;
            $previousPaymentStatus = $lockedRequest->payment_status;
            $previousScheduledAt = $lockedRequest->scheduled_at?->toISOString();

            $changes = $validated;
            $changes['completed_at'] = $validated['status'] === 'completed'
                ? ($lockedRequest->completed_at ?? now())
                : null;
            $lockedRequest->update($changes);

            AuditEvent::query()->create([
                'tenant_id' => null,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'platform.assisted_onboarding.updated',
                'subject_type' => 'assisted_onboarding_request',
                'subject_id' => (string) $lockedRequest->getKey(),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'previous_status' => $previousStatus,
                    'new_status' => $lockedRequest->status,
                    'previous_payment_status' => $previousPaymentStatus,
                    'new_payment_status' => $lockedRequest->payment_status,
                    'scheduled_at_changed' => $previousScheduledAt !== $lockedRequest->scheduled_at?->toISOString(),
                    'internal_notes_changed' => array_key_exists('internal_notes', $lockedRequest->getChanges()),
                ],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Assisted onboarding request updated. Payment status is an administrative record only; no payment was processed.');
    }
}
