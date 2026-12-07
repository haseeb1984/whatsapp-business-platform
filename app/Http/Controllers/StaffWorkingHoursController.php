<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Models\StaffWorkingHour;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class StaffWorkingHoursController extends Controller
{
    private const DAYS = [0 => 'Monday', 1 => 'Tuesday', 2 => 'Wednesday', 3 => 'Thursday', 4 => 'Friday', 5 => 'Saturday', 6 => 'Sunday'];

    public function edit(Staff $staff): Response
    {
        $stored = StaffWorkingHour::query()->where('staff_id', $staff->id)
            ->orderBy('weekday')->orderBy('interval_index')->get()->groupBy('weekday');

        return Inertia::render('Business/Staff/Hours', [
            'staff' => ['id' => $staff->id, 'name' => $staff->name],
            'days' => collect(self::DAYS)->map(function (string $label, int $weekday) use ($stored): array {
                $rows = $stored->get($weekday, collect());
                $closed = $rows->isNotEmpty() ? (bool) $rows->first()->is_closed : $weekday === 6;

                return [
                    'weekday' => $weekday,
                    'label' => $label,
                    'is_closed' => $closed,
                    'intervals' => $closed ? [] : ($rows->isEmpty()
                        ? [['opens_at' => '09:00', 'closes_at' => '17:00']]
                        : $rows->map(fn (StaffWorkingHour $hour): array => [
                            'opens_at' => substr((string) $hour->opens_at, 0, 5),
                            'closes_at' => substr((string) $hour->closes_at, 0, 5),
                        ])->values()->all()),
                ];
            })->values()->all(),
        ]);
    }

    public function update(Request $request, Staff $staff): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'days' => ['required', 'array', 'size:7'],
            'days.*.weekday' => ['required', 'integer', 'between:0,6'],
            'days.*.is_closed' => ['required', 'boolean'],
            'days.*.intervals' => ['present', 'array', 'max:8'],
            'days.*.intervals.*.opens_at' => ['required', 'date_format:H:i'],
            'days.*.intervals.*.closes_at' => ['required', 'date_format:H:i'],
        ]);

        $validator->after(function ($validator) use ($request): void {
            $days = $request->input('days', []);
            if (! is_array($days)) return;

            $weekdays = array_map(static fn ($day) => is_array($day) ? ($day['weekday'] ?? null) : null, $days);
            if (count(array_unique($weekdays, SORT_REGULAR)) !== 7 || array_diff(range(0, 6), $weekdays) !== []) {
                $validator->errors()->add('days', 'Provide each weekday exactly once.');
            }

            foreach ($days as $dayIndex => $day) {
                if (! is_array($day)) continue;
                $intervals = $day['intervals'] ?? [];
                if (($day['is_closed'] ?? false) && $intervals !== []) {
                    $validator->errors()->add("days.{$dayIndex}.intervals", 'Closed days cannot contain working intervals.');
                    continue;
                }
                if (! ($day['is_closed'] ?? false) && $intervals === []) {
                    $validator->errors()->add("days.{$dayIndex}.intervals", 'Add at least one working interval or mark the day closed.');
                    continue;
                }

                $ranges = [];
                foreach ($intervals as $intervalIndex => $interval) {
                    if (! is_array($interval) || ! is_string($interval['opens_at'] ?? null) || ! is_string($interval['closes_at'] ?? null)) continue;
                    $open = $this->minutes($interval['opens_at']);
                    $close = $this->minutes($interval['closes_at']);
                    if ($open === null || $close === null || $open === $close) {
                        $validator->errors()->add("days.{$dayIndex}.intervals.{$intervalIndex}.closes_at", 'Opening and closing times must be different.');
                        continue;
                    }
                    $ranges[] = ['start' => $open, 'end' => $close <= $open ? $close + 1440 : $close, 'index' => $intervalIndex];
                }

                for ($i = 0; $i < count($ranges); $i++) {
                    for ($j = $i + 1; $j < count($ranges); $j++) {
                        $a = $ranges[$i]; $b = $ranges[$j];
                        $overlap = $a['start'] < $b['end'] && $a['end'] > $b['start'];
                        $overlap = $overlap || ($a['start'] < $b['start'] + 1440 && $a['end'] > $b['start'] + 1440)
                            || ($b['start'] < $a['start'] + 1440 && $b['end'] > $a['start'] + 1440);
                        if ($overlap) $validator->errors()->add("days.{$dayIndex}.intervals.{$b['index']}.opens_at", 'Working intervals on the same day cannot overlap.');
                    }
                }
            }

            $byWeekday = [];
            foreach ($days as $dayIndex => $day) {
                if (is_array($day) && isset($day['weekday'])) $byWeekday[(int) $day['weekday']] = ['day' => $day, 'index' => $dayIndex];
            }
            foreach (range(0, 6) as $weekday) {
                $current = $byWeekday[$weekday] ?? null;
                $previous = $byWeekday[($weekday + 6) % 7] ?? null;
                if (! $current || ! $previous || ($current['day']['is_closed'] ?? true) || ($previous['day']['is_closed'] ?? true)) continue;
                foreach (($previous['day']['intervals'] ?? []) as $previousInterval) {
                    if (! is_array($previousInterval) || ! is_string($previousInterval['opens_at'] ?? null) || ! is_string($previousInterval['closes_at'] ?? null)) continue;
                    $previousOpen = $this->minutes($previousInterval['opens_at']);
                    $previousClose = $this->minutes($previousInterval['closes_at']);
                    if ($previousOpen === null || $previousClose === null || $previousClose > $previousOpen) continue;
                    foreach (($current['day']['intervals'] ?? []) as $intervalIndex => $interval) {
                        if (! is_array($interval) || ! is_string($interval['opens_at'] ?? null)) continue;
                        $currentOpen = $this->minutes($interval['opens_at']);
                        if ($currentOpen !== null && $currentOpen < $previousClose) {
                            $validator->errors()->add("days.{$current['index']}.intervals.{$intervalIndex}.opens_at", 'This interval overlaps the previous weekday overnight working period.');
                        }
                    }
                }
            }
        });

        $validated = $validator->validate();
        DB::transaction(function () use ($validated, $staff): void {
            foreach ($validated['days'] as $day) {
                StaffWorkingHour::query()->where('staff_id', $staff->id)->where('weekday', $day['weekday'])->delete();
                if ($day['is_closed']) {
                    StaffWorkingHour::query()->create([
                        'staff_id' => $staff->id, 'weekday' => $day['weekday'], 'interval_index' => 0,
                        'is_closed' => true, 'opens_at' => null, 'closes_at' => null,
                    ]);
                    continue;
                }
                foreach ($day['intervals'] as $index => $interval) {
                    StaffWorkingHour::query()->create([
                        'staff_id' => $staff->id, 'weekday' => $day['weekday'], 'interval_index' => $index,
                        'is_closed' => false, 'opens_at' => $interval['opens_at'], 'closes_at' => $interval['closes_at'],
                    ]);
                }
            }
        });

        return back()->with('success', 'Staff working hours saved.');
    }

    private function minutes(string $time): ?int
    {
        if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) return null;
        [$hours, $minutes] = array_map('intval', explode(':', $time));
        return ($hours * 60) + $minutes;
    }
}
