<?php

namespace App\Http\Controllers;

use App\Models\RestaurantReservation;
use App\Models\RestaurantReservationNotification;
use App\Jobs\SendRestaurantReservationNotification;
use App\Services\Restaurant\RestaurantReservationService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class RestaurantReservationController extends Controller
{
    public function index(): Response
    {
        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $reservations = RestaurantReservation::query()->with(['customer', 'restaurantTable', 'notifications'])
            ->orderByDesc('starts_at')->limit(200)->get();

        return Inertia::render('Business/RestaurantReservations/Index', [
            'reservations' => $reservations->map(fn (RestaurantReservation $reservation): array => [
                'id' => $reservation->id,
                'customer' => $reservation->customer?->display_name ?: $reservation->customer?->whatsapp_wa_id,
                'table' => $reservation->restaurantTable?->name,
                'party_size' => $reservation->party_size,
                'starts_at' => $reservation->starts_at?->setTimezone($timezone)->format('D, d M Y H:i'),
                'ends_at' => $reservation->ends_at?->setTimezone($timezone)->format('H:i'),
                'status' => $reservation->status === 'pending_confirmation' && $reservation->hold_expires_at?->lessThanOrEqualTo(CarbonImmutable::now($timezone)) ? 'expired' : $reservation->status,
                'hold_expires_at' => $reservation->hold_expires_at?->setTimezone($timezone)->format('H:i'),
                'source' => $reservation->source,
                'note' => $reservation->customer_note,
                'notification_status' => $reservation->notifications->sortByDesc('created_at')->first()?->status,
                'notification_reason' => $reservation->notifications->sortByDesc('created_at')->first()?->failure_reason,
            ])->all(),
            'timezone' => $timezone,
        ]);
    }

    public function confirm(string $reservationId, RestaurantReservationService $reservations): RedirectResponse
    {
        $reservation = $reservations->confirm($reservationId);

        if ($reservation->status === 'expired') {
            return back()->with('error', 'The temporary table hold expired before confirmation. Ask the customer to submit a new request.');
        }

        if ($reservation->status === 'confirmed') {
            $this->queueCustomerNotification($reservation, 'confirmed');
        }

        return back()->with('success', 'Restaurant reservation confirmed. Customer notification has been queued when the WhatsApp service window permits.');
    }

    public function cancel(string $reservationId, RestaurantReservationService $reservations): RedirectResponse
    {
        $reservation = $reservations->cancel($reservationId);
        $this->queueCustomerNotification($reservation, 'cancelled');

        return back()->with('success', 'Restaurant reservation cancelled. Customer notification has been queued when the WhatsApp service window permits.');
    }

    private function queueCustomerNotification(RestaurantReservation $reservation, string $event): void
    {
        $notification = RestaurantReservationNotification::query()->firstOrCreate(
            ['restaurant_reservation_id' => $reservation->id, 'event' => $event],
            ['status' => 'pending'],
        );

        if ($notification->status === 'pending') {
            SendRestaurantReservationNotification::dispatch(
                app(TenantContext::class)->id(),
                $notification->id,
            )->afterCommit();
        }
    }

}
