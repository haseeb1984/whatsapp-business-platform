<?php

namespace App\Services\Restaurant;

use App\Models\BookingPolicy;
use App\Models\BusinessHoliday;
use App\Models\BusinessHour;
use App\Services\BusinessHours\BusinessHoursCalendar;
use App\Models\Customer;
use App\Models\RestaurantReservation;
use App\Models\RestaurantTable;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RestaurantReservationService
{
    public function availableTables(string $localDateTime, int $partySize, ?int $durationMinutes = null): array
    {
        [$start, $end] = $this->validatedWindow($localDateTime, $partySize, $durationMinutes);
        $tables = RestaurantTable::query()->where('active', true)->where('capacity', '>=', $partySize)
            ->orderBy('capacity')->orderBy('name')->get();
        $available = [];

        foreach ($tables as $table) {
            $busy = RestaurantReservation::query()
                ->where('restaurant_table_id', $table->id)
                ->where(function ($statusQuery): void {
                    $statusQuery->where('status', 'confirmed')
                        ->orWhere(fn ($pending) => $pending->where('status', 'pending_confirmation')->where('hold_expires_at', '>', CarbonImmutable::now()));
                })
                ->where('starts_at', '<', $end->utc())
                ->where('ends_at', '>', $start->utc())
                ->exists();
            if (! $busy) {
                $available[] = ['id' => $table->id, 'name' => $table->name, 'capacity' => $table->capacity];
            }
        }

        return $available;
    }

    /**
     * Suggest bookable local times for a date without creating table holds.
     *
     * @return array<int, array{starts_at: string, available_tables: int}>
     */
    public function suggestSlots(string $localDate, int $partySize, ?int $durationMinutes = null, int $limit = 5): array
    {
        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $localDate, $timezone);
        if (! $date || $date->format('Y-m-d') !== $localDate) {
            throw ValidationException::withMessages(['date' => 'Provide a valid local date in YYYY-MM-DD format.']);
        }
        $policy = BookingPolicy::query()->first();
        $durationMinutes ??= $policy?->restaurant_reservation_duration_minutes ?? 90;
        if ($partySize < 1 || $partySize > 50) {
            throw ValidationException::withMessages(['party_size' => 'Party size must be between 1 and 50.']);
        }
        if ($durationMinutes < 30 || $durationMinutes > 360) {
            throw ValidationException::withMessages(['duration' => 'Reservation duration must be between 30 and 360 minutes.']);
        }
        if ($limit < 1 || $limit > 20) {
            throw ValidationException::withMessages(['limit' => 'Slot suggestion limit must be between 1 and 20.']);
        }

        $interval = $policy?->slot_interval_minutes ?? 30;
        if ($interval < 5 || $interval > 240) {
            $interval = 30;
        }

        $suggestions = [];
        $cursor = $date->startOfDay();
        $dayEnd = $date->endOfDay();

        while ($cursor->lessThanOrEqualTo($dayEnd) && count($suggestions) < $limit) {
            $localDateTime = $cursor->format('Y-m-d H:i');

            try {
                $tables = $this->availableTables($localDateTime, $partySize, $durationMinutes);
                if ($tables !== []) {
                    $suggestions[] = [
                        'starts_at' => $localDateTime,
                        'available_tables' => count($tables),
                    ];
                }
            } catch (ValidationException) {
                // Closed hours, holidays, notice periods and invalid candidate windows
                // are expected while scanning a date for valid suggestions.
            }

            $cursor = $cursor->addMinutes($interval);
        }

        return $suggestions;
    }

    public function requestReservation(
        string $customerId,
        string $localDateTime,
        int $partySize,
        string $idempotencyKey,
        string $source = 'whatsapp',
        ?string $customerNote = null,
        ?int $durationMinutes = null,
    ): RestaurantReservation {
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
            throw ValidationException::withMessages(['idempotency_key' => 'A valid request identifier is required.']);
        }
        if (! in_array($source, ['whatsapp', 'dashboard', 'api'], true)) {
            throw ValidationException::withMessages(['source' => 'The reservation source is invalid.']);
        }

        [$start, $end] = $this->validatedWindow($localDateTime, $partySize, $durationMinutes);
        $tenantId = app(TenantContext::class)->id();

        return DB::transaction(function () use ($tenantId, $customerId, $start, $end, $partySize, $idempotencyKey, $source, $customerNote): RestaurantReservation {
            Tenant::query()->lockForUpdate()->findOrFail($tenantId);

            $existing = RestaurantReservation::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                if ($existing->customer_id !== $customerId
                    || $existing->party_size !== $partySize
                    || ! $existing->starts_at?->equalTo($start->utc())
                    || ! $existing->ends_at?->equalTo($end->utc())) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This request identifier was already used for a different reservation.']);
                }

                return $existing;
            }

            Customer::query()->findOrFail($customerId);
            $tables = RestaurantTable::query()->where('active', true)->where('capacity', '>=', $partySize)
                ->orderBy('capacity')->orderBy('name')->lockForUpdate()->get();
            $table = $tables->first(function (RestaurantTable $candidate) use ($start, $end): bool {
                return ! RestaurantReservation::query()
                    ->where('restaurant_table_id', $candidate->id)
                    ->where(function ($statusQuery): void {
                        $statusQuery->where('status', 'confirmed')
                            ->orWhere(fn ($pending) => $pending->where('status', 'pending_confirmation')->where('hold_expires_at', '>', CarbonImmutable::now()));
                    })
                    ->where('starts_at', '<', $end->utc())
                    ->where('ends_at', '>', $start->utc())
                    ->exists();
            });

            if (! $table) {
                throw ValidationException::withMessages(['starts_at' => 'No table with sufficient capacity is available for that time.']);
            }

            return RestaurantReservation::query()->create([
                'customer_id' => $customerId,
                'restaurant_table_id' => $table->id,
                'party_size' => $partySize,
                'starts_at' => $start->utc(),
                'ends_at' => $end->utc(),
                'hold_expires_at' => CarbonImmutable::now()->addMinutes(BookingPolicy::query()->first()?->hold_minutes ?? 10),
                'status' => 'pending_confirmation',
                'source' => $source,
                'idempotency_key' => $idempotencyKey,
                'customer_note' => $customerNote,
            ]);
        }, 3);
    }

    public function confirm(string $reservationId): RestaurantReservation
    {
        return DB::transaction(function () use ($reservationId): RestaurantReservation {
            $reservation = RestaurantReservation::query()->lockForUpdate()->findOrFail($reservationId);
            if ($reservation->status === 'confirmed') {
                return $reservation;
            }
            if ($reservation->status !== 'pending_confirmation') {
                throw ValidationException::withMessages(['reservation' => 'Only pending reservations can be confirmed.']);
            }
            if ($reservation->hold_expires_at && $reservation->hold_expires_at->lessThanOrEqualTo(CarbonImmutable::now())) {
                $reservation->forceFill(['status' => 'expired'])->save();

                return $reservation->refresh();
            }

            $table = RestaurantTable::query()->whereKey($reservation->restaurant_table_id)->lockForUpdate()->firstOrFail();
            if (! $table->active || $table->capacity < $reservation->party_size) {
                throw ValidationException::withMessages(['reservation' => 'The assigned table is no longer suitable.']);
            }

            $conflict = RestaurantReservation::query()->where('id', '!=', $reservation->id)
                ->where('restaurant_table_id', $table->id)
                ->where(function ($statusQuery): void {
                    $statusQuery->where('status', 'confirmed')
                        ->orWhere(fn ($pending) => $pending->where('status', 'pending_confirmation')->where('hold_expires_at', '>', CarbonImmutable::now()));
                })
                ->where('starts_at', '<', $reservation->ends_at)
                ->where('ends_at', '>', $reservation->starts_at)
                ->exists();
            if ($conflict) {
                throw ValidationException::withMessages(['reservation' => 'This table now has an overlapping reservation.']);
            }

            $reservation->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();

            return $reservation->refresh();
        }, 3);
    }

    public function cancel(string $reservationId): RestaurantReservation
    {
        return DB::transaction(function () use ($reservationId): RestaurantReservation {
            $reservation = RestaurantReservation::query()->lockForUpdate()->findOrFail($reservationId);
            if ($reservation->status === 'cancelled') {
                return $reservation;
            }
            $reservation->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();

            return $reservation->refresh();
        }, 3);
    }

    private function validatedWindow(string $localDateTime, int $partySize, ?int $durationMinutes): array
    {
        $policy = BookingPolicy::query()->first();
        $durationMinutes ??= $policy?->restaurant_reservation_duration_minutes ?? 90;
        if ($partySize < 1 || $partySize > 50) {
            throw ValidationException::withMessages(['party_size' => 'Party size must be between 1 and 50.']);
        }
        if ($durationMinutes < 30 || $durationMinutes > 360) {
            throw ValidationException::withMessages(['duration' => 'Reservation duration must be between 30 and 360 minutes.']);
        }

        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i', $localDateTime, $timezone);
        if (! $start || $start->format('Y-m-d H:i') !== $localDateTime) {
            throw ValidationException::withMessages(['starts_at' => 'Provide a valid local date and time.']);
        }

        $policy = BookingPolicy::query()->first();
        $now = CarbonImmutable::now($timezone);
        if ($start->lessThan($now->addMinutes($policy?->minimum_notice_minutes ?? 60))) {
            throw ValidationException::withMessages(['starts_at' => 'Choose a time that meets the restaurant booking notice period.']);
        }
        if ($start->greaterThan($now->addDays($policy?->booking_horizon_days ?? 60)->endOfDay())) {
            throw ValidationException::withMessages(['starts_at' => 'That date is outside the restaurant booking window.']);
        }

        $end = $start->addMinutes($durationMinutes);
        $holidays = BusinessHoliday::query()->get()->filter(function (BusinessHoliday $candidate) use ($start): bool {
            $holidayDate = $candidate->date;
            return $holidayDate && ($candidate->recurs_annually
                ? $holidayDate->format('m-d') === $start->format('m-d')
                : $holidayDate->format('Y-m-d') === $start->format('Y-m-d'));
        });

        if ($holidays->contains(fn (BusinessHoliday $candidate): bool => $candidate->is_closed)) {
            throw ValidationException::withMessages(['starts_at' => 'The restaurant is closed on the selected holiday.']);
        }

        if ($holidays->isNotEmpty()) {
            $windows = $holidays->filter(fn (BusinessHoliday $candidate): bool => ! $candidate->is_closed && $candidate->opens_at && $candidate->closes_at)
                ->map(fn (BusinessHoliday $candidate): array => app(BusinessHoursCalendar::class)->window($start->startOfDay(), (string) $candidate->opens_at, (string) $candidate->closes_at))
                ->all();
            $previousDate = $start->startOfDay()->subDay();
            $previousHolidays = BusinessHoliday::query()->get()->filter(function (BusinessHoliday $candidate) use ($previousDate): bool {
                $holidayDate = $candidate->date;
                return $holidayDate && ($candidate->recurs_annually
                    ? $holidayDate->format('m-d') === $previousDate->format('m-d')
                    : $holidayDate->format('Y-m-d') === $previousDate->format('Y-m-d'));
            });
            if ($previousHolidays->contains(fn (BusinessHoliday $candidate): bool => $candidate->is_closed)) {
                // A closure on the previous holiday does not cancel today's opening schedule.
            } else {
                foreach ($previousHolidays as $candidate) {
                    if ($candidate->opens_at && $candidate->closes_at
                        && substr((string) $candidate->closes_at, 0, 5) <= substr((string) $candidate->opens_at, 0, 5)) {
                        $windows[] = app(BusinessHoursCalendar::class)->window($previousDate, (string) $candidate->opens_at, (string) $candidate->closes_at);
                    }
                }
            }
        } else {
            $windows = app(BusinessHoursCalendar::class)->windowsForDate($start->startOfDay());
        }

        $fitsOpeningWindow = false;
        foreach ($windows as $window) {
            if ($start->greaterThanOrEqualTo($window['opens_at']) && $end->lessThanOrEqualTo($window['closes_at'])) {
                $fitsOpeningWindow = true;
                break;
            }
        }
        if (! $fitsOpeningWindow) {
            throw ValidationException::withMessages(['starts_at' => 'The requested reservation must fit entirely within restaurant opening hours.']);
        }

        return [$start, $end];
    }
}
