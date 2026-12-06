<?php

namespace App\\Http\\Controllers;

use App\\Models\\RestaurantReservation;
use App\\Models\\RestaurantTable;
use App\\Support\\Tenancy\\TenantContext;
use Carbon\\CarbonImmutable;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Validation\\Rule;
use Illuminate\\Validation\\ValidationException;
use Inertia\\Inertia;
use Inertia\\Response;

class RestaurantTableController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Business/RestaurantTables/Index', [
            'tables' => RestaurantTable::query()->orderBy('name')->get()
                ->map(fn (RestaurantTable $table): array => [
                    'id' => $table->id,
                    'name' => $table->name,
                    'capacity' => $table->capacity,
                    'active' => $table->active,
                ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        RestaurantTable::query()->create($this->validated($request));

        return back()->with('success', 'Restaurant table created.');
    }

    public function update(Request $request, RestaurantTable $restaurantTable): RedirectResponse
    {
        $validated = $this->validated($request, $restaurantTable);
        $activeReservations = RestaurantReservation::query()
            ->where('restaurant_table_id', $restaurantTable->id)
            ->where(function ($statusQuery): void {
                $statusQuery->where('status', 'confirmed')
                    ->orWhere(fn ($pending) => $pending->where('status', 'pending_confirmation')->where('hold_expires_at', '>', CarbonImmutable::now()));
            });

        if (! $validated['active'] && $activeReservations->exists()) {
            throw ValidationException::withMessages(['active' => 'This table has pending or confirmed reservations. Cancel or reassign them before deactivating it.']);
        }

        $largestParty = (clone $activeReservations)->max('party_size');
        if ($largestParty !== null && $validated['capacity'] < (int) $largestParty) {
            throw ValidationException::withMessages(['capacity' => 'Capacity cannot be reduced below the size of an existing pending or confirmed reservation.']);
        }

        $restaurantTable->fill($validated)->save();

        return back()->with('success', 'Restaurant table updated.');
    }

    public function destroy(RestaurantTable $restaurantTable): RedirectResponse
    {
        if (RestaurantReservation::query()->where('restaurant_table_id', $restaurantTable->id)->exists()) {
            throw ValidationException::withMessages(['table' => 'This table has reservation history. Deactivate it instead of deleting it.']);
        }

        $restaurantTable->delete();

        return back()->with('success', 'Restaurant table removed.');
    }

    private function validated(Request $request, ?RestaurantTable $table = null): array
    {
        $uniqueName = Rule::unique('restaurant_tables', 'name')
            ->where(fn ($query) => $query->where('tenant_id', app(TenantContext::class)->id()));
        if ($table !== null) {
            $uniqueName->ignore($table->id);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:80', $uniqueName],
            'capacity' => ['required', 'integer', 'between:1,50'],
            'active' => ['required', 'boolean'],
        ]);
    }
}
