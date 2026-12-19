<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\OrderItem;
use App\Models\InventoryMovement;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Business/Products/Index', [
            'products' => Product::query()->with('inventoryMovements.actor')->orderBy('name')->get()->map(fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'category' => $product->category,
                'description' => $product->description,
                'price_amount' => $product->price_amount,
                'currency' => $product->currency,
                'track_inventory' => $product->track_inventory,
                'stock_quantity' => $product->stock_quantity,
                'low_stock_threshold' => $product->low_stock_threshold,
                'active' => $product->active,
                'modifiers' => $product->modifiers ?? [],
                'variants' => $product->variants ?? [],
                'allergen_notes' => $product->allergen_notes,
                'preparation_minutes' => $product->preparation_minutes,
                'movements' => $product->inventoryMovements->take(10)->map(fn (InventoryMovement $movement): array => [
                    'id' => $movement->id,
                    'type' => $movement->movement_type,
                    'variant_id' => $movement->variant_id,
                    'delta' => $movement->quantity_delta,
                    'before' => $movement->stock_before,
                    'after' => $movement->stock_after,
                    'reason' => $movement->reason,
                    'actor' => $movement->actor?->name ?? 'System',
                    'created_at' => $movement->created_at?->toIso8601String(),
                ])->all(),
            ])->all(),
            'isRestaurant' => app(TenantContext::class)->tenant()->business_type === 'restaurant',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $product = Product::query()->create($this->validated($request));
            if ($product->track_inventory && (int) $product->stock_quantity > 0) {
                InventoryMovement::query()->create([
                    'product_id' => $product->id, 'movement_type' => 'opening_balance',
                    'quantity_delta' => (int) $product->stock_quantity, 'stock_before' => 0,
                    'stock_after' => (int) $product->stock_quantity, 'reason' => 'Opening stock entered when product was created.',
                    'actor_user_id' => $request->user()?->getAuthIdentifier(),
                ]);
            }
            foreach ($product->variants ?? [] as $variant) {
                if ((bool) ($variant['track_inventory'] ?? false) && (int) ($variant['stock_quantity'] ?? 0) > 0) {
                    InventoryMovement::query()->create([
                        'product_id' => $product->id, 'movement_type' => 'opening_balance',
                        'variant_id' => (string) $variant['id'], 'quantity_delta' => (int) $variant['stock_quantity'],
                        'stock_before' => 0, 'stock_after' => (int) $variant['stock_quantity'],
                        'reason' => 'Opening variant stock entered when product was created.',
                        'actor_user_id' => $request->user()?->getAuthIdentifier(),
                    ]);
                }
            }
        });
        return back()->with('success', 'Product created.');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        DB::transaction(function () use ($request, $product): void {
            // Checkout and inventory adjustments lock this same product row.
            // Re-read and validate only after acquiring the lock so a stale form
            // cannot overwrite stock deducted by a concurrent order.
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $validated = $this->validated($request, $lockedProduct);

            if ($lockedProduct->track_inventory
                && (int) ($validated['stock_quantity'] ?? 0) !== (int) ($lockedProduct->stock_quantity ?? 0)) {
                throw ValidationException::withMessages(['stock_quantity' => 'Use the stock adjustment control so every inventory change is recorded.']);
            }

            $existingVariants = collect($lockedProduct->variants ?? [])->keyBy('id');
            $submittedVariantIds = collect($validated['variants'] ?? [])->pluck('id')->filter()->all();
            $historicalVariantIds = OrderItem::query()
                ->where('product_id', $lockedProduct->id)
                ->where('inventory_deducted', true)
                ->get()
                ->map(fn (OrderItem $item): ?string => $item->variant_snapshot['id'] ?? null)
                ->filter()
                ->unique();

            foreach ($historicalVariantIds as $historicalVariantId) {
                if (! in_array($historicalVariantId, $submittedVariantIds, true)) {
                    throw ValidationException::withMessages(['variants' => 'A variant referenced by tracked order history cannot be removed; archive the product instead.']);
                }
            }

            foreach ($validated['variants'] ?? [] as $index => $variant) {
                $existing = $existingVariants->get($variant['id'] ?? '');
                if ($existing && (bool) ($existing['track_inventory'] ?? false)
                    && (int) ($variant['stock_quantity'] ?? 0) !== (int) ($existing['stock_quantity'] ?? 0)) {
                    throw ValidationException::withMessages(["variants.{$index}.stock_quantity" => 'Use the stock adjustment control so every inventory change is recorded.']);
                }
            }

            $wasTrackingProduct = (bool) $lockedProduct->track_inventory;
            $previousVariants = collect($lockedProduct->variants ?? []);
            $lockedProduct->fill($validated)->save();

            if (! $wasTrackingProduct && $lockedProduct->track_inventory && (int) $lockedProduct->stock_quantity > 0) {
                InventoryMovement::query()->create([
                    'product_id' => $lockedProduct->id, 'movement_type' => 'opening_balance',
                    'quantity_delta' => (int) $lockedProduct->stock_quantity, 'stock_before' => 0,
                    'stock_after' => (int) $lockedProduct->stock_quantity, 'reason' => 'Opening stock recorded when inventory tracking was enabled.',
                    'actor_user_id' => $request->user()?->getAuthIdentifier(),
                ]);
            }

            foreach ($lockedProduct->variants ?? [] as $variant) {
                $previous = $previousVariants->firstWhere('id', $variant['id'] ?? null);
                if ((bool) ($variant['track_inventory'] ?? false)
                    && ! (bool) ($previous['track_inventory'] ?? false)
                    && (int) ($variant['stock_quantity'] ?? 0) > 0) {
                    InventoryMovement::query()->create([
                        'product_id' => $lockedProduct->id, 'movement_type' => 'opening_balance',
                        'variant_id' => (string) $variant['id'],
                        'quantity_delta' => (int) $variant['stock_quantity'],
                        'stock_before' => 0, 'stock_after' => (int) $variant['stock_quantity'],
                        'reason' => 'Opening variant stock recorded when inventory tracking was enabled.',
                        'actor_user_id' => $request->user()?->getAuthIdentifier(),
                    ]);
                }
            }
        });

        return back()->with('success', 'Product updated.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $archived = DB::transaction(function () use ($product): bool {
            // Serialize deletion with checkout and stock movements on the product row.
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $hasHistory = OrderItem::query()->where('product_id', $lockedProduct->id)->exists()
                || InventoryMovement::query()->where('product_id', $lockedProduct->id)->exists();

            if ($hasHistory) {
                $lockedProduct->forceFill(['active' => false])->save();

                return true;
            }

            $lockedProduct->delete();

            return false;
        });

        return back()->with(
            'success',
            $archived
                ? 'Product archived because it is referenced by order history.'
                : 'Product removed.',
        );
    }

    private function validated(Request $request, ?Product $product = null): array
    {
        $tenantId = app(TenantContext::class)->id();
        $skuRule = Rule::unique('products', 'sku')->where(fn ($query) => $query->where('tenant_id', $tenantId));
        if ($product) $skuRule->ignore($product->id);

        $validated = $request->validate([
            'sku' => ['nullable', 'string', 'max:80', $skuRule],
            'name' => ['required', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price_amount' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'track_inventory' => ['required', 'boolean'],
            'stock_quantity' => ['nullable', 'required_if:track_inventory,true', 'integer', 'min:0', 'max:100000000'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'active' => ['required', 'boolean'],
            'allergen_notes' => ['nullable', 'string', 'max:500'],
            'preparation_minutes' => ['nullable', 'integer', 'between:1,1440'],
            'variants' => ['sometimes', 'nullable', 'array', 'max:30'],
            'variants.*.id' => ['nullable', 'uuid'],
            'variants.*.name' => ['required', 'string', 'max:80'],
            'variants.*.price_amount' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'variants.*.active' => ['required', 'boolean'],
            'variants.*.track_inventory' => ['sometimes', 'boolean'],
            'variants.*.stock_quantity' => ['nullable', 'required_if:variants.*.track_inventory,true', 'integer', 'min:0', 'max:100000000'],
            'variants.*.low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'modifiers' => ['nullable', 'array', 'max:12'],
            'modifiers.*.name' => ['required', 'string', 'max:80'],
            'modifiers.*.price_delta' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'modifiers.*.required' => ['sometimes', 'boolean'],
            'modifiers.*.min_select' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'modifiers.*.max_select' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'modifiers.*.options' => ['sometimes', 'array', 'min:1', 'max:20'],
            'modifiers.*.options.*.name' => ['required_with:modifiers.*.options', 'string', 'max:80'],
            'modifiers.*.options.*.price_delta' => ['required_with:modifiers.*.options', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
        ]);

        if (! $validated['track_inventory']) {
            $validated['stock_quantity'] = null;
            $validated['low_stock_threshold'] = 0;
        }
        $validated['sku'] = $validated['sku'] ?: null;
        if (app(TenantContext::class)->tenant()->business_type !== 'restaurant') {
            $validated['preparation_minutes'] = null;
        }
        $modifiers = array_values($validated['modifiers'] ?? []);
        $modifierGroupNames = [];
        foreach ($modifiers as $index => &$modifier) {
            $modifier['name'] = trim($modifier['name']);
            $groupName = mb_strtolower($modifier['name']);
            if (in_array($groupName, $modifierGroupNames, true)) {
                throw ValidationException::withMessages([
                    "modifiers.{$index}.name" => 'Modifier group or option names must be unique at the same level.',
                ]);
            }
            $modifierGroupNames[] = $groupName;

            if (isset($modifier['options'])) {
                $options = array_values($modifier['options']);
                $optionNames = [];
                foreach ($options as $optionIndex => &$option) {
                    $option['name'] = trim($option['name']);
                    $optionName = mb_strtolower($option['name']);
                    if (in_array($optionName, $optionNames, true)) {
                        throw ValidationException::withMessages([
                            "modifiers.{$index}.options.{$optionIndex}.name" => 'Option names must be unique within a modifier group.',
                        ]);
                    }
                    $optionNames[] = $optionName;
                    $option['price_delta'] = number_format((float) $option['price_delta'], 2, '.', '');
                }
                unset($option);

                $required = (bool) ($modifier['required'] ?? false);
                $minimum = (int) ($modifier['min_select'] ?? ($required ? 1 : 0));
                $maximum = (int) ($modifier['max_select'] ?? 1);
                if (($required && $minimum < 1) || $minimum > $maximum || $maximum > count($options)) {
                    throw ValidationException::withMessages([
                        "modifiers.{$index}.max_select" => 'Required groups must have a minimum of one selection; the maximum must be at least the minimum and cannot exceed available options.',
                    ]);
                }
                $modifier = [
                    'name' => $modifier['name'],
                    'required' => $required,
                    'min_select' => $minimum,
                    'max_select' => $maximum,
                    'options' => $options,
                ];
            } else {
                if (! array_key_exists('price_delta', $modifier) || $modifier['price_delta'] === null) {
                    throw ValidationException::withMessages([
                        "modifiers.{$index}.price_delta" => 'An extra price is required for a flat modifier option.',
                    ]);
                }
                $modifier['price_delta'] = number_format((float) $modifier['price_delta'], 2, '.', '');
            }
        }
        unset($modifier);
        $validated['modifiers'] = $modifiers;
        if (array_key_exists('variants', $validated)) {
            $variants = array_values($validated['variants'] ?? []);
            $existingIds = collect($product?->variants ?? [])->pluck('id')->filter()->all();
            $names = [];
            $submittedIds = [];
            foreach ($variants as $index => &$variant) {
                $name = mb_strtolower(trim($variant['name']));
                if (in_array($name, $names, true)) {
                    throw ValidationException::withMessages([
                        "variants.{$index}.name" => 'Variant names must be unique within a product.',
                    ]);
                }
                $names[] = $name;

                if (! empty($variant['id']) && in_array($variant['id'], $submittedIds, true)) {
                    throw ValidationException::withMessages([
                        "variants.{$index}.id" => 'A variant can only appear once in the product options.',
                    ]);
                }

                if (! empty($variant['id']) && ! in_array($variant['id'], $existingIds, true)) {
                    throw ValidationException::withMessages([
                        "variants.{$index}.id" => 'This variant does not belong to the selected product.',
                    ]);
                }

                $variant['id'] = ($variant['id'] ?? null) ?: (string) Str::uuid();
                $submittedIds[] = $variant['id'];
                $variant['name'] = trim($variant['name']);
                $variant['price_amount'] = number_format((float) $variant['price_amount'], 2, '.', '');
                $variant['active'] = (bool) $variant['active'];
                $variant['track_inventory'] = (bool) ($variant['track_inventory'] ?? false);
                if (! $variant['track_inventory']) {
                    $variant['stock_quantity'] = null;
                    $variant['low_stock_threshold'] = 0;
                } else {
                    $variant['stock_quantity'] = (int) ($variant['stock_quantity'] ?? 0);
                    $variant['low_stock_threshold'] = (int) ($variant['low_stock_threshold'] ?? 0);
                }
            }
            unset($variant);
            $validated['variants'] = $variants;
        }
        return $validated;
    }
}
