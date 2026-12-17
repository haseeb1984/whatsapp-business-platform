<?php

namespace App\Http\Controllers;

use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function adjust(Request $request, Product $product): RedirectResponse
    {
        $data = $request->validate([
            'variant_id' => ['nullable', 'string', 'max:64'],
            'quantity_delta' => ['required', 'integer', 'between:-100000000,100000000', 'not_in:0'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        DB::transaction(function () use ($product, $data, $request): void {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
            [$before, $after, $variantId] = $this->changeStock($locked, $data['variant_id'] ?? null, (int) $data['quantity_delta']);
            InventoryMovement::query()->create([
                'product_id' => $locked->id,
                'movement_type' => 'adjustment',
                'variant_id' => $variantId,
                'quantity_delta' => (int) $data['quantity_delta'],
                'stock_before' => $before,
                'stock_after' => $after,
                'reason' => trim($data['reason']),
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
            ]);
        });

        return back()->with('success', 'Stock adjusted and movement recorded.');
    }

    public function returnItem(Request $request, Order $order, OrderItem $item): RedirectResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        abort_unless($order->items()->whereKey($item->id)->exists(), 404);

        DB::transaction(function () use ($order, $item, $data, $request): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($lockedOrder->status, ['fulfilled', 'shipped', 'ready'], true)) {
                throw ValidationException::withMessages(['quantity' => 'Only fulfilled, shipped, or ready orders can be returned. Cancel pending orders instead.']);
            }

            $lockedItem = $lockedOrder->items()->lockForUpdate()->findOrFail($item->id);
            if (! $lockedItem->product_id || ! $lockedItem->inventory_deducted) {
                throw ValidationException::withMessages(['quantity' => 'This order item has no tracked inventory to return.']);
            }

            $alreadyReturned = InventoryMovement::query()
                ->where('order_item_id', $lockedItem->id)
                ->where('movement_type', 'customer_return')
                ->sum('quantity_delta');
            $remaining = (int) $lockedItem->quantity - (int) $alreadyReturned;
            $quantity = (int) $data['quantity'];
            if ($quantity > $remaining) {
                throw ValidationException::withMessages(['quantity' => 'Return quantity exceeds the remaining unreturned quantity ('.$remaining.').']);
            }

            $product = Product::query()->lockForUpdate()->findOrFail($lockedItem->product_id);
            $variant = $lockedItem->variant_snapshot ?? [];
            $variantId = ! empty($variant['id']) && (bool) ($variant['track_inventory'] ?? false) ? (string) $variant['id'] : null;
            [$before, $after, $variantId] = $this->changeStock($product, $variantId, $quantity, true);

            InventoryMovement::query()->create([
                'product_id' => $product->id,
                'order_id' => $lockedOrder->id,
                'order_item_id' => $lockedItem->id,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'movement_type' => 'customer_return',
                'variant_id' => $variantId,
                'quantity_delta' => $quantity,
                'stock_before' => $before,
                'stock_after' => $after,
                'reason' => trim($data['reason']),
            ]);
        });

        return back()->with('success', 'Returned quantity added back to stock and recorded.');
    }

    private function changeStock(Product $product, ?string $variantId, int $delta, bool $restoreHistoricalTracking = false): array
    {
        if ($variantId !== null) {
            $variants = collect($product->variants ?? []);
            $index = $variants->search(fn (array $variant): bool => (string) ($variant['id'] ?? '') === $variantId);
            if ($index === false || (! $restoreHistoricalTracking && ! (bool) ($variants[$index]['track_inventory'] ?? false))) {
                throw ValidationException::withMessages(['variant_id' => 'The selected inventory-tracked variant was not found.']);
            }
            $variantRows = $variants->values()->all();
                            $before = (int) ($variantRows[$index]['stock_quantity'] ?? 0);
            $after = $before + $delta;
            if ($after < 0 || $after > 100000000) {
                throw ValidationException::withMessages(['quantity_delta' => 'Stock must remain between zero and 100,000,000 units.']);
            }
            $variantRows[$index]['track_inventory'] = true;
            $variantRows[$index]['stock_quantity'] = $after;
            $product->forceFill(['variants' => $variantRows])->save();

            return [$before, $after, $variantId];
        }

        if (! $product->track_inventory && ! $restoreHistoricalTracking) {
            throw ValidationException::withMessages(['quantity_delta' => 'Inventory tracking is not enabled for this product.']);
        }
        $before = (int) ($product->stock_quantity ?? 0);
        $after = $before + $delta;
        if ($after < 0 || $after > 100000000) {
            throw ValidationException::withMessages(['quantity_delta' => 'Stock must remain between zero and 100,000,000 units.']);
        }
        $product->forceFill(['track_inventory' => true, 'stock_quantity' => $after])->save();

        return [$before, $after, null];
    }
}
