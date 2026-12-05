<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\OrderItem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Business/Products/Index', [
            'products' => Product::query()->orderBy('name')->get()->map(fn (Product $product): array => [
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
            ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Product::query()->create($this->validated($request));
        return back()->with('success', 'Product created.');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $product->fill($this->validated($request, $product))->save();
        return back()->with('success', 'Product updated.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        if (OrderItem::query()->where('product_id', $product->id)->exists()) {
            $product->forceFill(['active' => false])->save();
            return back()->with('success', 'Product archived because it is referenced by order history.');
        }

        $product->delete();
        return back()->with('success', 'Product removed.');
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
            'modifiers.*.price_delta' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
        ]);

        if (! $validated['track_inventory']) {
            $validated['stock_quantity'] = null;
            $validated['low_stock_threshold'] = 0;
        }
        $validated['sku'] = $validated['sku'] ?: null;
        $validated['modifiers'] = array_values($validated['modifiers'] ?? []);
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
