<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\InventoryMovement;
use App\Models\OrderStatusNotification;
use App\Models\Product;
use App\Support\Tenancy\TenantContext;
use App\Services\Commerce\OrderActivityNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function index(): Response
    {
        return $this->renderOrders(false);
    }

    public function kitchenQueue(): Response
    {
        return $this->renderOrders(true);
    }

    private function renderOrders(bool $kitchenQueue): Response
    {
        $tenant = app(TenantContext::class)->tenant();
        $timezone = $tenant->timezone ?: 'UTC';
        return Inertia::render('Business/Orders/Index', [
            'isKitchenQueue' => $kitchenQueue,
            'isRestaurant' => $tenant->business_type === 'restaurant',
            'orders' => Order::query()->with(['items', 'statusNotifications' => fn ($query) => $query->orderByDesc('created_at')])->when($kitchenQueue, fn ($query) => $query->whereIn('status', ['confirmed', 'processing'])->orderByRaw("CASE WHEN status = 'processing' THEN 0 ELSE 1 END"))->orderByDesc('placed_at')->orderByDesc('created_at')
                ->limit(200)->get()->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => $order->status,
                    'subtotal_amount' => $order->subtotal_amount,
                    'shipping_amount' => $order->shipping_amount,
                    'total_amount' => $order->total_amount,
                    'currency' => $order->currency,
                    'customer_name' => $order->customer_name,
                    'customer_phone' => $order->customer_phone,
                    'shipping_address' => $order->shipping_address,
                    'fulfillment_type' => $order->fulfillment_type,
                    'delivery_zone_name' => $order->delivery_zone_name,
                    'delivery_fee_pending' => $order->delivery_fee_pending,
                    'customer_note' => $order->customer_note,
                    'placed_at' => $order->placed_at?->toIso8601String(),
                    'estimated_ready_at' => $order->estimated_ready_at?->toIso8601String(),
                    'estimated_ready_at_label' => $order->estimated_ready_at?->setTimezone($timezone)->format('D, d M H:i'),
                    'notifications' => $order->statusNotifications->map(fn (OrderStatusNotification $notification): array => [
                        'event' => $notification->event,
                        'status' => $notification->status,
                        'failure_reason' => $notification->failure_reason,
                        'updated_at' => $notification->updated_at?->toIso8601String(),
                    ])->all(),
                    'items' => $order->items->map(fn ($item) => [
                        'id' => $item->id,
                        'product_name' => $item->product_name,
                        'sku' => $item->sku,
                        'quantity' => $item->quantity,
                        'inventory_deducted' => (bool) $item->inventory_deducted,
                        'unit_price' => $item->unit_price,
                        'line_total' => $item->line_total,
                        'base_unit_price' => $item->base_unit_price,
                        'modifiers_snapshot' => $item->modifiers_snapshot ?? [],
                        'variant_snapshot' => $item->variant_snapshot ?? [],
                        'preparation_minutes_snapshot' => $item->preparation_minutes_snapshot,
                        'kitchen_status' => $item->kitchen_status ?? 'queued',
                        'kitchen_started_at' => $item->kitchen_started_at?->toIso8601String(),
                        'kitchen_ready_at' => $item->kitchen_ready_at?->toIso8601String(),
                    ])->all(),
                ])->all(),
        ]);
    }


    public function updateItems(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $updatedOrder = DB::transaction(function () use ($order, $validated, $request): Order {
            $lockedOrder = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);
            if (! in_array($lockedOrder->status, ['pending', 'confirmed'], true)) {
                throw ValidationException::withMessages([
                    'items' => 'Order items can only be changed while the order is pending or confirmed and before preparation starts.',
                ]);
            }

            $requested = collect($validated['items'])->keyBy('id');
            $existingIds = $lockedOrder->items->pluck('id')->sort()->values();
            $requestedIds = $requested->keys()->sort()->values();
            if ($existingIds->all() !== $requestedIds->all()) {
                throw ValidationException::withMessages([
                    'items' => 'Submit the complete current order item list. New products must be added through a new customer order.',
                ]);
            }

            $beforeTotal = (string) $lockedOrder->total_amount;
            $beforeSubtotal = (string) $lockedOrder->subtotal_amount;
            $changes = [];
            foreach ($lockedOrder->items as $item) {
                $oldQuantity = (int) $item->quantity;
                $newQuantity = (int) $requested->get($item->id)['quantity'];
                if ($oldQuantity === $newQuantity) {
                    continue;
                }

                $delta = $newQuantity - $oldQuantity;
                if ($delta !== 0 && $item->inventory_deducted) {
                    $product = Product::query()->lockForUpdate()->find($item->product_id);
                    if (! $product) {
                        throw ValidationException::withMessages([
                            'items' => 'Inventory for '.$item->product_name.' can no longer be adjusted. Review this order manually.',
                        ]);
                    }

                    $variantSnapshot = $item->variant_snapshot ?? [];
                    $variantId = ! empty($variantSnapshot['id']) && (bool) ($variantSnapshot['track_inventory'] ?? false)
                        ? (string) $variantSnapshot['id']
                        : null;

                    if ($variantId !== null) {
                        $variants = collect($product->variants ?? []);
                        $index = $variants->search(fn (array $variant): bool => (string) ($variant['id'] ?? '') === $variantId);
                        if ($index === false) {
                            throw ValidationException::withMessages(['items' => 'The selected stock variant for '.$item->product_name.' no longer exists.']);
                        }
                        $rows = $variants->values()->all();
                        $before = (int) ($rows[$index]['stock_quantity'] ?? 0);
                        $after = $before - $delta;
                        if ($after < 0 || $after > 100000000) {
                            throw ValidationException::withMessages(['items' => 'Insufficient or invalid stock for '.$item->product_name.'.']);
                        }
                        $rows[$index]['stock_quantity'] = $after;
                        $product->forceFill(['variants' => $rows])->save();
                    } else {
                        if (! $product->track_inventory) {
                            throw ValidationException::withMessages(['items' => 'Inventory tracking changed for '.$item->product_name.'. Review this order manually.']);
                        }
                        $before = (int) ($product->stock_quantity ?? 0);
                        $after = $before - $delta;
                        if ($after < 0 || $after > 100000000) {
                            throw ValidationException::withMessages(['items' => 'Insufficient or invalid stock for '.$item->product_name.'.']);
                        }
                        $product->forceFill(['stock_quantity' => $after])->save();
                    }

                    InventoryMovement::query()->create([
                        'product_id' => $product->id,
                        'order_id' => $lockedOrder->id,
                        'order_item_id' => $item->id,
                        'actor_user_id' => $request->user()?->getAuthIdentifier(),
                        'movement_type' => 'order_change_adjustment',
                        'variant_id' => $variantId,
                        'quantity_delta' => -$delta,
                        'stock_before' => $before,
                        'stock_after' => $after,
                        'reason' => substr('Order quantity changed from '.$oldQuantity.' to '.$newQuantity.'. '.trim($validated['reason']), 0, 500),
                    ]);
                }

                $lineTotal = number_format((float) $item->unit_price * $newQuantity, 2, '.', '');
                $item->forceFill(['quantity' => $newQuantity, 'line_total' => $lineTotal])->save();
                $changes[] = [
                    'order_item_id' => $item->id,
                    'product_name' => $item->product_name,
                    'quantity_before' => $oldQuantity,
                    'quantity_after' => $newQuantity,
                    'unit_price' => (string) $item->unit_price,
                    'line_total_after' => $lineTotal,
                ];
            }

            if ($changes === []) {
                throw ValidationException::withMessages(['items' => 'No order item quantities were changed.']);
            }

            $subtotal = number_format((float) $lockedOrder->items()->sum('line_total'), 2, '.', '');
            $total = number_format((float) $subtotal + (float) $lockedOrder->shipping_amount, 2, '.', '');
            $lockedOrder->forceFill(['subtotal_amount' => $subtotal, 'total_amount' => $total])->save();

            AuditEvent::query()->create([
                'tenant_id' => app(TenantContext::class)->id(),
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'order.items_updated',
                'subject_type' => Order::class,
                'subject_id' => $lockedOrder->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'reason' => trim($validated['reason']),
                    'items' => $changes,
                    'subtotal_before' => $beforeSubtotal,
                    'subtotal_after' => $subtotal,
                    'total_before' => $beforeTotal,
                    'total_after' => $total,
                ],
                'created_at' => now(),
            ]);

            return $lockedOrder->fresh(['items']);
        });

        app(OrderActivityNotificationService::class)->notifyBusinessTeam($updatedOrder, 'updated');

        return back()->with('success', 'Order quantities, totals, and inventory have been updated. Contact the customer to confirm the revised order.');
    }

    public function updateDeliveryFee(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'shipping_amount' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
        ]);

        $updatedOrder = DB::transaction(function () use ($order, $validated): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->fulfillment_type !== 'delivery'
                || ! $lockedOrder->delivery_fee_pending
                || ! in_array($lockedOrder->status, ['pending', 'confirmed'], true)) {
                throw ValidationException::withMessages([
                    'shipping_amount' => 'This order is not eligible for manual delivery fee confirmation.',
                ]);
            }

            $shippingAmount = number_format((float) $validated['shipping_amount'], 2, '.', '');
            $totalAmount = number_format((float) $lockedOrder->subtotal_amount + (float) $shippingAmount, 2, '.', '');
            $lockedOrder->forceFill([
                'shipping_amount' => $shippingAmount,
                'total_amount' => $totalAmount,
                'delivery_fee_pending' => false,
            ])->save();

            app(\App\Services\Commerce\OrderStatusNotificationOutbox::class)->record($lockedOrder, 'delivery_fee_confirmed');

            return $lockedOrder->fresh();
        });

        app(OrderActivityNotificationService::class)->notifyBusinessTeam($updatedOrder, 'updated');

        return back()->with('success', 'Delivery fee confirmed and order total updated.');
    }

    public function updateKitchenItemStatus(Request $request, Order $order, OrderItem $item): RedirectResponse
    {
        $validated = $request->validate([
            'kitchen_status' => ['required', Rule::in(['queued', 'preparing', 'ready'])],
        ]);

        abort_unless($order->items()->whereKey($item->id)->exists(), 404);

        $statusChanged = false;
        $orderStatusChanged = false;
        DB::transaction(function () use ($order, $item, $validated, &$statusChanged, &$orderStatusChanged): void {
            $lockedOrder = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);
            $lockedItem = $lockedOrder->items()->lockForUpdate()->findOrFail($item->id);
            if (! in_array($lockedOrder->status, ['confirmed', 'processing'], true)) {
                throw ValidationException::withMessages(['kitchen_status' => 'Kitchen work can start only after the order is confirmed.']);
            }

            $transitions = ['queued' => ['preparing'], 'preparing' => ['ready'], 'ready' => []];
            $next = $validated['kitchen_status'];
            if ($next !== $lockedItem->kitchen_status
                && ! in_array($next, $transitions[$lockedItem->kitchen_status] ?? [], true)) {
                throw ValidationException::withMessages(['kitchen_status' => 'This kitchen item transition is not allowed.']);
            }

            if ($next !== $lockedItem->kitchen_status) {
                $lockedItem->forceFill([
                    'kitchen_status' => $next,
                    'kitchen_started_at' => $next === 'preparing' ? ($lockedItem->kitchen_started_at ?? now()) : $lockedItem->kitchen_started_at,
                    'kitchen_ready_at' => $next === 'ready' ? ($lockedItem->kitchen_ready_at ?? now()) : null,
                ])->save();
                $statusChanged = true;
            }

            if ($lockedOrder->status === 'confirmed' && $next === 'preparing') {
                $lockedOrder->forceFill(['status' => 'processing'])->save();
                $orderStatusChanged = true;
            }

            if ($lockedOrder->status === 'processing'
                && $lockedOrder->items->isNotEmpty()
                && $lockedOrder->items->every(fn (OrderItem $row): bool => $row->id === $lockedItem->id
                    ? $next === 'ready'
                    : $row->kitchen_status === 'ready')) {
                $lockedOrder->forceFill(['status' => 'ready'])->save();
                $orderStatusChanged = true;
            }

            if ($orderStatusChanged) {
                app(\App\Services\Commerce\OrderStatusNotificationOutbox::class)->record($lockedOrder, $lockedOrder->status);
            }
        });

        if ($orderStatusChanged) {
            $updatedOrder = Order::query()->findOrFail($order->id);
            app(OrderActivityNotificationService::class)->notifyBusinessTeam($updatedOrder, 'updated');
        }

        return back()->with('success', $statusChanged ? 'Kitchen item status updated.' : 'Kitchen item status is unchanged.');
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending', 'confirmed', 'processing', 'ready', 'shipped', 'fulfilled', 'cancelled'])],
        ]);
        $statusChanged = false;

        DB::transaction(function () use ($order, $validated, &$statusChanged): void {
            $lockedOrder = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);
            if ($validated['status'] === 'ready'
                && app(TenantContext::class)->tenant()->business_type === 'restaurant'
                && $lockedOrder->items->isNotEmpty()
                && $lockedOrder->items->contains(fn (OrderItem $item): bool => ($item->kitchen_status ?? 'queued') !== 'ready')) {
                throw ValidationException::withMessages([
                    'status' => 'Mark every kitchen item as ready before completing the restaurant kitchen stage.',
                ]);
            }

            if ($validated['status'] === 'confirmed' && $lockedOrder->delivery_fee_pending) {
                throw ValidationException::withMessages([
                    'status' => 'Confirm the delivery fee before confirming this delivery order.',
                ]);
            }

            $transitions = [
                'pending' => ['confirmed', 'cancelled'],
                'confirmed' => ['processing', 'cancelled'],
                'processing' => ['ready', 'shipped', 'fulfilled', 'cancelled'],
                'ready' => ['fulfilled', 'cancelled'],
                'shipped' => ['fulfilled', 'cancelled'],
                'fulfilled' => [],
                'cancelled' => [],
            ];

            if ($validated['status'] !== $lockedOrder->status
                && ! in_array($validated['status'], $transitions[$lockedOrder->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'This order status transition is not allowed.']);
            }

            if ($validated['status'] === 'cancelled' && $lockedOrder->stock_released_at === null) {
                foreach ($lockedOrder->items as $item) {
                    if (! $item->product_id || ! $item->inventory_deducted) {
                        continue;
                    }

                    $product = Product::query()->lockForUpdate()->find($item->product_id);
                    if (! $product) {
                        throw ValidationException::withMessages([
                            'status' => 'Inventory for '.$item->product_name.' is missing. The order cannot be cancelled automatically; review stock manually.',
                        ]);
                    }

                    $variantSnapshot = $item->variant_snapshot ?? [];
                    $variantId = ! empty($variantSnapshot['id']) && (bool) ($variantSnapshot['track_inventory'] ?? false) ? (string) $variantSnapshot['id'] : null;
                    if ($variantId !== null) {
                        $variants = collect($product->variants ?? []);
                        $index = $variants->search(fn (array $variant): bool => (string) ($variant['id'] ?? '') === $variantId);
                        if ($index === false) {
                            throw ValidationException::withMessages([
                                'status' => 'The original stock variant for '.$item->product_name.' no longer exists. The order cannot be cancelled automatically; review stock manually.',
                            ]);
                        }

                        $variantRows = $variants->values()->all();
                        $before = (int) ($variantRows[$index]['stock_quantity'] ?? 0);
                        $after = $before + (int) $item->quantity;
                        if ($after > 100000000) {
                            throw ValidationException::withMessages([
                                'status' => 'Restoring '.$item->product_name.' would exceed the maximum supported stock. Review inventory manually.',
                            ]);
                        }
                        $variantRows[$index]['stock_quantity'] = $after;
                        $product->forceFill(['variants' => $variantRows])->save();
                        InventoryMovement::query()->create(['product_id' => $product->id, 'order_id' => $lockedOrder->id, 'order_item_id' => $item->id, 'movement_type' => 'order_cancellation_release', 'variant_id' => $variantId, 'quantity_delta' => (int) $item->quantity, 'stock_before' => $before, 'stock_after' => $after, 'reason' => 'Stock released after business order cancellation.']);
                    } else {
                        $before = (int) ($product->stock_quantity ?? 0);
                        $after = $before + (int) $item->quantity;
                        if ($after > 100000000) {
                            throw ValidationException::withMessages([
                                'status' => 'Restoring '.$item->product_name.' would exceed the maximum supported stock. Review inventory manually.',
                            ]);
                        }
                        $product->forceFill(['stock_quantity' => $after])->save();
                        InventoryMovement::query()->create(['product_id' => $product->id, 'order_id' => $lockedOrder->id, 'order_item_id' => $item->id, 'movement_type' => 'order_cancellation_release', 'quantity_delta' => (int) $item->quantity, 'stock_before' => $before, 'stock_after' => $after, 'reason' => 'Stock released after business order cancellation.']);
                    }
                }
                $lockedOrder->stock_released_at = now();
            }

            if ($validated['status'] === 'cancelled'
                && app(TenantContext::class)->tenant()->business_type === 'restaurant') {
                $lockedOrder->items()->whereIn('kitchen_status', ['queued', 'preparing', 'ready'])
                    ->update(['kitchen_status' => 'cancelled', 'updated_at' => now()]);
            }

            $statusChanged = $validated['status'] !== $lockedOrder->status;
            $lockedOrder->forceFill([
                'status' => $validated['status'],
                'fulfilled_at' => $validated['status'] === 'fulfilled' ? ($lockedOrder->fulfilled_at ?? now()) : null,
                'delivery_fee_pending' => $validated['status'] === 'cancelled' ? false : $lockedOrder->delivery_fee_pending,
            ])->save();

            if ($statusChanged) {
                app(\App\Services\Commerce\OrderStatusNotificationOutbox::class)->record($lockedOrder, $validated['status']);
            }
        });

        if ($statusChanged) {
            $updatedOrder = Order::query()->findOrFail($order->id);
            app(OrderActivityNotificationService::class)->notifyBusinessTeam($updatedOrder, 'updated');
        }

        return back()->with('success', 'Order status updated.');
    }
}
