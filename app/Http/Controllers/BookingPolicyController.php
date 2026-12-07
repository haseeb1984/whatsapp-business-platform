<?php

namespace App\Http\Controllers;

use App\Models\BookingPolicy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BookingPolicyController extends Controller
{
    public function edit(): Response
    {
        $policy = BookingPolicy::query()->first();

        return Inertia::render('Business/BookingPolicy/Edit', [
            'policy' => [
                'minimum_notice_minutes' => $policy?->minimum_notice_minutes ?? 60,
                'booking_horizon_days' => $policy?->booking_horizon_days ?? 60,
                'slot_interval_minutes' => $policy?->slot_interval_minutes ?? 15,
                'hold_minutes' => $policy?->hold_minutes ?? 10,
                'restaurant_reservation_duration_minutes' => $policy?->restaurant_reservation_duration_minutes ?? 90,
            ],
            'isRestaurant' => app(TenantContext::class)->tenant()->business_type === 'restaurant',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'minimum_notice_minutes' => ['required', 'integer', 'between:0,10080'],
            'booking_horizon_days' => ['required', 'integer', 'between:1,365'],
            'slot_interval_minutes' => ['required', 'integer', 'between:5,60'],
            'hold_minutes' => ['required', 'integer', 'between:1,60'],
            'restaurant_reservation_duration_minutes' => ['sometimes', 'required', 'integer', 'between:30,360'],
        ]);

        if ($validated['slot_interval_minutes'] % 5 !== 0) {
            throw ValidationException::withMessages(['slot_interval_minutes' => 'Slot interval must be a multiple of five minutes.']);
        }

        DB::transaction(function () use ($validated): void {
            $policy = BookingPolicy::query()->first();
            if ($policy) {
                $policy->fill($validated)->save();
            } else {
                BookingPolicy::query()->create($validated);
            }
        });

        return back()->with('success', 'Booking policy saved.');
    }
}
