<?php

namespace App\Services\Booking;

use App\Models\Appointment;
use App\Models\AppointmentReschedule;
use App\Models\BookingPolicy;
use App\Models\BusinessHoliday;
use App\Models\GoogleCalendarConnection;
use App\Models\BusinessHour;
use App\Services\BusinessHours\BusinessHoursCalendar;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffAvailabilityException;
use App\Models\StaffService;
use App\Models\StaffWorkingHour;
use App\Services\Google\GoogleCalendarService;
use App\Support\Tenancy\TenantContext;
use Throwable;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class AppointmentAvailabilityService
{
    /**
     * Return available local start times for an active service and eligible staff.
     *
     * @return array<int, array{staff_id: string, staff_name: string, starts_at: string, ends_at: string, local_start: string, local_end: string, utc_offset: string, timezone: string, calendar_checked: bool}>
     */
    public function availableSlots(string $serviceId, string $localDate, ?string $staffId = null, ?int $intervalMinutes = null, bool $checkExternalCalendar = true): array
    {
        $policy = BookingPolicy::query()->first();
        $intervalMinutes ??= $policy?->slot_interval_minutes ?? 15;
        if ($intervalMinutes < 5 || $intervalMinutes > 60 || $intervalMinutes % 5 !== 0) {
            throw ValidationException::withMessages(['interval' => 'Slot interval must be between 5 and 60 minutes in 5-minute increments.']);
        }

        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $date = $this->parseLocalDate($localDate, $timezone);
        $today = CarbonImmutable::now($timezone)->startOfDay();
        if ($date->lt($today) || $date->gt($today->addDays($policy?->booking_horizon_days ?? 60))) return [];
        $earliestStart = CarbonImmutable::now($timezone)->addMinutes($policy?->minimum_notice_minutes ?? 60);

        $service = Service::query()->where('active', true)->find($serviceId);
        if (! $service) throw ValidationException::withMessages(['service_id' => 'The selected service is unavailable.']);

        $holidays = BusinessHoliday::query()->where(function ($query) use ($date): void {
            $query->whereDate('date', $date->toDateString())
                ->orWhere(fn ($recurring) => $recurring->where('recurs_annually', true)->whereMonth('date', $date->month)->whereDay('date', $date->day));
        })->orderBy('created_at')->orderBy('id')->get();
        if ($holidays->isNotEmpty()) {
            $businessWindows = $holidays->contains(fn (BusinessHoliday $entry): bool => $entry->is_closed)
                ? []
                : $holidays->filter(fn (BusinessHoliday $entry): bool => $entry->opens_at && $entry->closes_at)
                    ->map(fn (BusinessHoliday $entry): array => app(BusinessHoursCalendar::class)->window($date, (string) $entry->opens_at, (string) $entry->closes_at))
                    ->values()->all();
        } else {
            $businessWindows = app(BusinessHoursCalendar::class)->windowsForDate($date);
        }
        if ($businessWindows === []) return [];

        $staffQuery = Staff::query()->where('active', true)->whereHas('serviceAssignments', fn ($query) => $query->where('service_id', $service->id));
        if ($staffId !== null) $staffQuery->whereKey($staffId);
        $staffMembers = $staffQuery->orderBy('name')->get();
        $calendarConnection = $checkExternalCalendar ? GoogleCalendarConnection::query()->where('status', 'connected')->first() : null;
        $calendarService = app(GoogleCalendarService::class);
        $externalBusyByRange = [];
        $slotsByStart = [];
        $dateFloor = $date->startOfDay();

        foreach ($staffMembers as $staff) {
            $staffWindows = $this->staffWindows($staff, $date);
            foreach ($businessWindows as $businessWindow) {
                foreach ($staffWindows as $staffWindow) {
                    $opensAt = $businessWindow['opens_at']->greaterThan($staffWindow['opens_at']) ? $businessWindow['opens_at'] : $staffWindow['opens_at'];
                    $closesAt = $businessWindow['closes_at']->lessThan($staffWindow['closes_at']) ? $businessWindow['closes_at'] : $staffWindow['closes_at'];
                    if ($opensAt->greaterThanOrEqualTo($closesAt)) continue;

                    $externalBusy = [];
                    if ($calendarConnection) {
                        $calendarId = $staff->google_calendar_id ?: $calendarConnection->default_calendar_id;
                        $rangeKey = $calendarId.'|'.$opensAt->getTimestamp().'|'.$closesAt->getTimestamp();
                        if (! array_key_exists($rangeKey, $externalBusyByRange)) {
                            try {
                                $calendarData = $calendarService->freeBusy([$calendarId], $opensAt->utc()->toIso8601String(), $closesAt->utc()->toIso8601String());
                            } catch (Throwable $exception) {
                                throw ValidationException::withMessages(['calendar' => 'Google Calendar availability could not be verified. Please retry or reconnect the calendar.']);
                            }
                            if (! is_array($calendarData[$calendarId] ?? null) || isset($calendarData[$calendarId]['errors'])) {
                                throw ValidationException::withMessages(['calendar' => 'The assigned Google Calendar is not accessible. Check the staff calendar mapping.']);
                            }
                            $externalBusyByRange[$rangeKey] = $calendarData[$calendarId]['busy'] ?? [];
                        }
                        $externalBusy = $externalBusyByRange[$rangeKey];
                    }

                    $firstStart = $opensAt->greaterThan($dateFloor) ? $opensAt : $dateFloor;
                    $firstStart = $firstStart->addMinutes((int) $service->buffer_before_minutes);
                    if ($earliestStart->greaterThan($firstStart)) {
                        $steps = (int) ceil(($earliestStart->getTimestamp() - $firstStart->getTimestamp()) / ($intervalMinutes * 60));
                        $firstStart = $firstStart->addMinutes($steps * $intervalMinutes);
                    }
                    $lastStart = $closesAt->subMinutes((int) $service->duration_minutes + (int) $service->buffer_after_minutes);
                    if ($firstStart->greaterThan($lastStart)) continue;

                    for ($start = $firstStart; $start->lessThanOrEqualTo($lastStart); $start = $start->addMinutes($intervalMinutes)) {
                        if ($start->lessThanOrEqualTo(CarbonImmutable::now($timezone))) continue;
                        $end = $start->addMinutes((int) $service->duration_minutes);
                        $reservedStart = $start->subMinutes((int) $service->buffer_before_minutes);
                        $reservedEnd = $end->addMinutes((int) $service->buffer_after_minutes);
                        if ($this->isBusy($staff->id, $reservedStart, $reservedEnd) || $this->isExternallyBusy($externalBusy, $reservedStart, $reservedEnd)) continue;

                        $slotsByStart[$start->getTimestamp().'|'.$staff->id] = [
                            'staff_id' => $staff->id, 'staff_name' => $staff->name,
                            'starts_at' => $start->utc()->toIso8601String(), 'ends_at' => $end->utc()->toIso8601String(),
                            'local_start' => $start->format('H:i'), 'local_end' => $end->format('H:i'),
                            'utc_offset' => $start->format('P'), 'timezone' => $timezone,
                            'calendar_checked' => $calendarConnection !== null,
                        ];
                    }
                }
            }
        }

        $slots = array_values($slotsByStart);
        usort($slots, static fn (array $left, array $right): int => [$left['starts_at'], $left['staff_name']] <=> [$right['starts_at'], $right['staff_name']]);
        return $slots;
    }

    public function assertSlotAvailable(string $serviceId, string $staffId, CarbonImmutable $localStart, bool $checkExternalCalendar = true): void
    {
        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $localStart = $localStart->setTimezone($timezone);
        $slots = $this->availableSlots($serviceId, $localStart->format('Y-m-d'), $staffId, null, $checkExternalCalendar);
        $requestedUtc = $localStart->utc()->getTimestamp();

        foreach ($slots as $slot) {
            if (CarbonImmutable::parse($slot['starts_at'])->getTimestamp() === $requestedUtc) {
                return;
            }
        }

        throw ValidationException::withMessages(['starts_at' => 'That appointment time is no longer available.']);
    }


    private function isExternallyBusy(array $busyPeriods, CarbonImmutable $reservedStart, CarbonImmutable $reservedEnd): bool
    {
        foreach ($busyPeriods as $period) {
            if (! is_array($period) || ! is_string($period['start'] ?? null) || ! is_string($period['end'] ?? null)) {
                continue;
            }

            $busyStart = CarbonImmutable::parse($period['start'])->utc();
            $busyEnd = CarbonImmutable::parse($period['end'])->utc();
            if ($busyStart->lessThan($reservedEnd->utc()) && $busyEnd->greaterThan($reservedStart->utc())) {
                return true;
            }
        }

        return false;
    }

    private function staffWindows(Staff $staff, CarbonImmutable $date): array
    {
        $windows = [];
        $currentExceptions = StaffAvailabilityException::query()
            ->where('staff_id', $staff->id)->whereDate('date', $date->toDateString())
            ->orderBy('interval_index')->get();

        if ($currentExceptions->isNotEmpty()) {
            if ($currentExceptions->contains(fn (StaffAvailabilityException $item): bool => $item->is_closed)) return [];
            foreach ($currentExceptions as $exception) {
                if (! $exception->opens_at || ! $exception->closes_at) continue;
                $window = $this->window($date, (string) $exception->opens_at, (string) $exception->closes_at);
                if ($window) $windows[] = $window;
            }
        } else {
            $weekday = $date->dayOfWeekIso - 1;
            $hours = StaffWorkingHour::query()->where('staff_id', $staff->id)->where('weekday', $weekday)
                ->where('is_closed', false)->orderBy('interval_index')->get();
            foreach ($hours as $hour) {
                if (! $hour->opens_at || ! $hour->closes_at) continue;
                $window = $this->window($date, (string) $hour->opens_at, (string) $hour->closes_at);
                if ($window) $windows[] = $window;
            }
        }

        $previousDate = $date->subDay();
        $previousExceptions = StaffAvailabilityException::query()
            ->where('staff_id', $staff->id)->whereDate('date', $previousDate->toDateString())
            ->orderBy('interval_index')->get();

        if ($previousExceptions->isNotEmpty()) {
            $previousHours = $previousExceptions->contains(fn (StaffAvailabilityException $item): bool => $item->is_closed)
                ? collect()
                : $previousExceptions->filter(fn (StaffAvailabilityException $item): bool => ! $item->is_closed);
            foreach ($previousHours as $hour) {
                if (! $hour->opens_at || ! $hour->closes_at
                    || substr((string) $hour->closes_at, 0, 5) > substr((string) $hour->opens_at, 0, 5)) continue;
                $window = $this->window($previousDate, (string) $hour->opens_at, (string) $hour->closes_at);
                if ($window) $windows[] = $window;
            }
        } else {
            $previousHours = StaffWorkingHour::query()->where('staff_id', $staff->id)->where('weekday', $previousDate->dayOfWeekIso - 1)
                ->where('is_closed', false)->orderBy('interval_index')->get();
            foreach ($previousHours as $hour) {
                if (! $hour->opens_at || ! $hour->closes_at
                    || substr((string) $hour->closes_at, 0, 5) > substr((string) $hour->opens_at, 0, 5)) continue;
                $window = $this->window($previousDate, (string) $hour->opens_at, (string) $hour->closes_at);
                if ($window) $windows[] = $window;
            }
        }

        usort($windows, static fn (array $a, array $b): int => $a['opens_at']->getTimestamp() <=> $b['opens_at']->getTimestamp());
        return $windows;
    }

    private function window(CarbonImmutable $date, string $opensAt, string $closesAt): ?array
    {
        $timezone = $date->getTimezone();
        $openTime = substr($opensAt, 0, 5);
        $closeTime = substr($closesAt, 0, 5);
        $open = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date->toDateString().' '.$openTime, $timezone);
        $close = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date->toDateString().' '.$closeTime, $timezone);
        if (! $open || ! $close
            || $open->format('Y-m-d H:i') !== $date->toDateString().' '.$openTime
            || $close->format('Y-m-d H:i') !== $date->toDateString().' '.$closeTime
            || $openTime === $closeTime) return null;
        if ($closeTime <= $openTime) $close = $close->addDay();
        return ['opens_at' => $open, 'closes_at' => $close];
    }

    private function isBusy(string $staffId, CarbonImmutable $reservedStart, CarbonImmutable $reservedEnd): bool
    {
        $appointmentBusy = Appointment::query()
            ->where('staff_id', $staffId)
            ->where(function ($query): void {
                $query->whereIn('status', ['calendar_pending', 'confirmed'])
                    ->orWhere(function ($pending): void {
                        $pending->where('status', 'pending_hold')
                            ->where(function ($expiry): void {
                                // A malformed legacy hold without an expiry is not safe to release;
                                // keep it blocking until the lifecycle reconciler expires it.
                                $expiry->whereNull('hold_expires_at')->orWhere('hold_expires_at', '>', now());
                            });
                    });
            })
            ->where('reserved_starts_at', '<', $reservedEnd->utc())
            ->where('reserved_ends_at', '>', $reservedStart->utc())
            ->exists();

        $pendingRescheduleBusy = AppointmentReschedule::query()
            ->whereIn('status', ['pending', 'unknown'])
            ->whereHas('appointment', fn ($query) => $query->where('staff_id', $staffId))
            ->where('new_reserved_starts_at', '<', $reservedEnd->utc())
            ->where('new_reserved_ends_at', '>', $reservedStart->utc())
            ->exists();

        return $appointmentBusy || $pendingRescheduleBusy;
    }

    private function parseLocalDate(string $localDate, string $timezone): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $localDate, $timezone);
        if (! $date || $date->format('Y-m-d') !== $localDate) {
            throw ValidationException::withMessages(['date' => 'Provide a valid local date in YYYY-MM-DD format.']);
        }

        return $date;
    }
}
