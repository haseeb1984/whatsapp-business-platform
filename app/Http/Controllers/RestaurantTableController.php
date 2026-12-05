<?php

namespace App\Http\Controllers;

use App\Models\RestaurantTable;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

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
        $restaurantTable->fill($this->validated($request, $restaurantTable))->save();

        return back()->with('success', 'Restaurant table updated.');
    }

    public function destroy(RestaurantTable $restaurantTable): RedirectResponse
    {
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
