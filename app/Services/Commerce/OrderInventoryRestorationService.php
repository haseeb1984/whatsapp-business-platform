<?php

namespace App\\Services\\Commerce;

use App\\Models\\InventoryMovement;
use App\\Models\\Order;
use App\\Models\\OrderItem;
use App\\Models\\Product;

class OrderInventoryRestorationService
{
    /**
     * Restore every inventory deduction for a locked order atomically.
     *
     * Returns a staff-review reason without mutating stock when any historical
     * product/variant is missing or the restoration would exceed the stock cap.
     */
    public function restoreForCancellation(Order $order, string $reason): ?string
    {
        if ($order->stock_released_at !== null) {
            return null;
        }

        $items = $order->items()->orderBy('id')->lockForUpdate()->get();
        $productIds = $items
            ->filter(fn (OrderItem $item): bool => (bool) $item->inventory_deducted)
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $products = collect();
        foreach ($productIds as $productId) {
            $product = Product::query()->lockForUpdate()->find($productId);
            if ($product) {
                $products->put($productId, $product);
            }
        }

        $restorePlan = [];
        foreach ($items as $item) {
            if (! $item->inventory_deducted) {
                continue;
            }

            $product = $item->product_id ? $products->get($item->product_id) : null;
            if (! $product) {
                return 'The original product stock record for '.$item->product_name.' is missing.';
            }

            $variantSnapshot = $item->variant_snapshot ?? [];
            $variantId = ! empty($variantSnapshot['id']) && (bool) ($variantSnapshot['track_inventory'] ?? false)
                ? (string) $variantSnapshot['id']
                : null;

            if ($variantId !== null) {
                $variantRows = collect($product->variants ?? [])->values()->all();
                $index = collect($variantRows)->search(fn (array $variant): bool => (string) ($variant['id'] ?? '') === $variantId);
                if ($index === false) {
                    return 'The original stock option for '.$item->product_name.' is missing.';
                }

                $before = (int) ($variantRows[$index]['stock_quantity'] ?? 0);
                $after = $before + (int) $item->quantity;
                if ($after > 100000000) {
                    return 'Restoring '.$item->product_name.' would exceed the supported stock limit.';
                }

                $variantRows[$index]['stock_quantity'] = $after;
                // Carry planned changes forward when several order lines share a product.
                $product->setAttribute('variants', $variantRows);
                $restorePlan[] = [
                    'item' => $item,
                    'product' => $product,
                    'variant_id' => $variantId,
                    'variant_rows' => $variantRows,
                    'before' => $before,
                    'after' => $after,
                ];
            } else {
                $before = (int) ($product->stock_quantity ?? 0);
                $after = $before + (int) $item->quantity;
                if ($after > 100000000) {
                    return 'Restoring '.$item->product_name.' would exceed the supported stock limit.';
                }

                $product->setAttribute('stock_quantity', $after);
                $restorePlan[] = [
                    'item' => $item,
                    'product' => $product,
                    'variant_id' => null,
                    'variant_rows' => null,
                    'before' => $before,
                    'after' => $after,
                ];
            }
        }

        foreach ($restorePlan as $entry) {
            /** @var OrderItem $item */
            $item = $entry['item'];
            /** @var Product $product */
            $product = $entry['product'];

            if ($entry['variant_id'] !== null) {
                $product->forceFill(['variants' => $entry['variant_rows']])->save();
            } else {
                $product->forceFill(['stock_quantity' => $entry['after']])->save();
            }

            InventoryMovement::query()->create([
                'product_id' => $product->id,
                'order_id' => $order->id,
                'order_item_id' => $item->id,
                'movement_type' => 'order_cancellation_release',
                'variant_id' => $entry['variant_id'],
                'quantity_delta' => (int) $item->quantity,
                'stock_before' => $entry['before'],
                'stock_after' => $entry['after'],
                'reason' => $reason,
            ]);
        }

        $order->setAttribute('stock_released_at', now());

        return null;
    }
}
