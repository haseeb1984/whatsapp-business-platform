<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Models\StaffAvailabilityException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;

class StaffAvailabilityExceptionController extends Controller
{
    public function index(string $staffId): Response
    {
        $staff = Staff::query()->findOrFail($staffId);
        $exceptions = StaffAvailabilityException::query()
            ->where('staff_id', $staff->id)
            ->orderBy('date')
            ->orderBy('interval_index')
            ->get();

        return Inertia::render('Business/Staff/Exceptions', [
            'staff' => ['id' => $staff->id, 'name' => $staff->name],
            'exceptions' => $exceptions->map(fn (StaffAvailabilityException $exception): array => [
                'id' => $exception->id,
                'date' => $exception->date->format('Y-m-d'),
                'interval_index' => $exception->interval_index,
                'is_closed' => $exception->is_closed,
                'opens_at' => $exception->opens_at ? substr((string) $exception->opens_at, 0, 5) : null,
                'closes_at' => $exception->closes_at ? substr((string) $exception->closes_at, 0, 5) : null,
                'reason' => $exception->reason,
            ])->all(),
        ]);
    }

    public function store(Request $request, string $staffId): RedirectResponse
    {
        $staff = Staff::query()->findOrFail($staffId);
        $validated = $this->validated($request, $staff);
        if ($validated['is_closed']) {
            $validated['opens_at'] = null;
            $validated['closes_at'] = null;
        }

        DB::transaction(function () use ($staff, $validated): void {
            $used = StaffAvailabilityException::query()->where('staff_id', $staff->id)
                ->whereDate('date', $validated['date'])->lockForUpdate()->pluck('interval_index')->all();
            $index = collect(range(0, 7))->first(fn (int $candidate): bool => ! in_array($candidate, $used, true));
            if ($index === null) {
                abort(422, 'A maximum of eight availability intervals is allowed per date.');
            }
            StaffAvailabilityException::query()->create([
                'staff_id' => $staff->id,
                'interval_index' => $index,
                ...$validated,
            ]);
        });

        return back()->with('success', 'Staff availability exception saved.');
    }

    public function update(Request $request, string $staffId, string $exceptionId): RedirectResponse
    {
        $staff = Staff::query()->findOrFail($staffId);
        $exception = StaffAvailabilityException::query()
            ->where('staff_id', $staff->id)
            ->findOrFail($exceptionId);
        $validated = $this->validated($request, $staff, $exception);
        if ($validated['is_closed']) {
            $validated['opens_at'] = null;
            $validated['closes_at'] = null;
        }
        $exception->fill($validated)->save();

        return back()->with('success', 'Staff availability exception updated.');
    }

    public function destroy(string $staffId, string $exceptionId): RedirectResponse
    {
        $staff = Staff::query()->findOrFail($staffId);
        StaffAvailabilityException::query()
            ->where('staff_id', $staff->id)
            ->findOrFail($exceptionId)
            ->delete();

        return back()->with('success', 'Staff availability exception removed.');
    }

    private function validated(Request $request, Staff $staff, ?StaffAvailabilityException $exception = null): array
    {
        $validator = validator($request->all(), [
            'date' => ['required', 'date_format:Y-m-d'],
            'is_closed' => ['required', 'boolean'],
            'opens_at' => ['nullable', 'date_format:H:i'],
            'closes_at' => ['nullable', 'date_format:H:i'],
            'reason' => ['nullable', 'string', 'max:160'],
        ]);

        $validator->after(function (Validator $validator) use ($request, $staff, $exception): void {
            $date = $request->input('date');
            if (! is_string($date)) return;

            $existing = StaffAvailabilityException::query()
                ->where('staff_id', $staff->id)
                ->whereDate('date', $date)
                ->when($exception, fn ($query) => $query->whereKeyNot($exception->id))
                ->orderBy('interval_index')->get();

            if ($request->boolean('is_closed')) {
                if ($existing->isNotEmpty()) {
                    $validator->errors()->add('is_closed', 'A closed-day exception must be the only entry for that date.');
                }
                return;
            }

            if ($existing->contains(fn (StaffAvailabilityException $item): bool => $item->is_closed)) {
                $validator->errors()->add('date', 'Remove the closed-day exception before adding working intervals.');
                return;
            }

            $opens = $request->input('opens_at');
            $closes = $request->input('closes_at');
            if (! is_string($opens) || ! is_string($closes) || $opens === $closes) {
                $validator->errors()->add('closes_at', 'Opening and closing times must be different.');
                return;
            }

            $start = $this->minutes($opens);
            $end = $this->minutes($closes);
            if ($end <= $start) $end += 1440;

            foreach ($existing as $item) {
                if (! $item->opens_at || ! $item->closes_at) continue;
                $otherStart = $this->minutes(substr((string) $item->opens_at, 0, 5));
                $otherEnd = $this->minutes(substr((string) $item->closes_at, 0, 5));
                if ($otherEnd <= $otherStart) $otherEnd += 1440;
                if ($start < $otherEnd && $end > $otherStart) {
                    $validator->errors()->add('opens_at', 'This interval overlaps another interval on the same date.');
                    break;
                }
            }

            $previousDate = date('Y-m-d', strtotime($date.' -1 day'));
            $previous = StaffAvailabilityException::query()->where('staff_id', $staff->id)
                ->whereDate('date', $previousDate)->get();
            if ($previous->contains(fn (StaffAvailabilityException $item): bool => $item->is_closed)) return;
            foreach ($previous as $item) {
                if (! $item->opens_at || ! $item->closes_at) continue;
                $previousStart = $this->minutes(substr((string) $item->opens_at, 0, 5));
                $previousEnd = $this->minutes(substr((string) $item->closes_at, 0, 5));
                if ($previousEnd <= $previousStart) $previousEnd += 1440;
                if ($previousEnd > 1440 && $start < ($previousEnd - 1440)) {
                    $validator->errors()->add('opens_at', 'This interval overlaps an overnight exception from the previous date.');
                    break;
                }
            }
        });

        return $validator->validate();
    }

    private function minutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));
        return ($hours * 60) + $minutes;
    }
}
