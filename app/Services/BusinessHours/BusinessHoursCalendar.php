<?php

namespace App\Services\BusinessHours;

use App\Models\BusinessHour;
use Carbon\CarbonImmutable;

class BusinessHoursCalendar
{
    /**
     * @return array<int, array{opens_at: CarbonImmutable, closes_at: CarbonImmutable}>
     */
    public function windowsForDate(CarbonImmutable $date): array
    {
        $weekday = $date->dayOfWeekIso - 1;
        $previousDate = $date->subDay();
        $previousWeekday = $previousDate->dayOfWeekIso - 1;
        $windows = [];

        $today = BusinessHour::query()->where('weekday', $weekday)->where('is_closed', false)->orderBy('interval_index')->get();
        foreach ($today as $hour) {
            if ($hour->opens_at && $hour->closes_at) {
                $windows[] = $this->window($date, (string) $hour->opens_at, (string) $hour->closes_at);
            }
        }

        $previousOvernight = BusinessHour::query()->where('weekday', $previousWeekday)->where('is_closed', false)->get()
            ->filter(fn (BusinessHour $hour): bool => $hour->opens_at && $hour->closes_at && substr((string) $hour->closes_at, 0, 5) <= substr((string) $hour->opens_at, 0, 5));
        foreach ($previousOvernight as $hour) {
            $windows[] = $this->window($previousDate, (string) $hour->opens_at, (string) $hour->closes_at);
        }

        usort($windows, static fn (array $a, array $b): int => $a['opens_at']->getTimestamp() <=> $b['opens_at']->getTimestamp());

        return $windows;
    }

    public function window(CarbonImmutable $date, string $opensAt, string $closesAt): array
    {
        $timezone = $date->getTimezone();
        $openTime = substr($opensAt, 0, 5);
        $closeTime = substr($closesAt, 0, 5);
        $open = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date->toDateString().' '.$openTime, $timezone);
        $close = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date->toDateString().' '.$closeTime, $timezone);
        if ($close && $closeTime <= $openTime) {
            $close = $close->addDay();
        }

        return ['opens_at' => $open, 'closes_at' => $close];
    }
}
