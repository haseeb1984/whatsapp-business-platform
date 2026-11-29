<?php

namespace App\Http\Controllers;

use App\Models\Order;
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
        return Inertia::render('Business/Orders/Index', [
            'orders' => Order::query()->with('items')->orderByDesc('placed_at')->orderByDesc('created_at')
                ->limit(200)->get()->map(fn (Order $order): array => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => $order->status,
                    'total_amount' => $order->total_amount,
                    'currency' => $order->currency,
                    'customer_name' => $order->customer_name,
                    'customer_phone' => $order->customer_phone,
                    'shipping_address' => $order->shipping_address,
                    'customer_note' => $order->customer_note,
                    'placed_at' => $order->placed_at?->toIso8601String(),
                    'items' => $order->items->map(fn ($item) => [
                        'product_name' => $item->product_name,
                        'sku' => $item->sku,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'line_total' => $item->line_total,
                    ])->all(),
                ])->all(),
        ]);
    }

    public function updateStatus(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending', 'confirmed', 'processing', 'fulfilled', 'cancelled'])],
        ]);

        $transitions = [
            'pending' => ['confirmed', 'cancelled'],
            'confirmed' => ['processing', 'cancelled'],
            'processing' => ['fulfilled', 'cancelled'],
            'fulfilled' => [],
            'cancelled' => [],
        ];
        if ($validated['status'] !== $order->status && ! in_array($validated['status'], $transitions[$order->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => 'This order status transition is not allowed.']);
        }

        $order->forceFill([
            'status' => $validated['status'],
            'fulfilled_at' => $validated['status'] === 'fulfilled' ? ($order->fulfilled_at ?? now()) : null,
        ])->save();

        return back()->with('success', 'Order status updated.');
    }
}
