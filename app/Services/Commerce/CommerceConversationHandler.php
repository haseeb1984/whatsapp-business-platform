<?php

namespace App\Services\Commerce;

use App\Models\CommerceOrderSession;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommerceConversationHandler
{
    public function handle(Conversation $conversation, string $message, string $inboundMessageId): ?string
    {
        $tenant = app(TenantContext::class)->tenant();
        if ($tenant->business_type !== 'retail') {
            return null;
        }

        $message = trim($message);
        if ($message === '') {
            return null;
        }

        return DB::transaction(function () use ($conversation, $message, $inboundMessageId): ?string {
            $session = CommerceOrderSession::query()
                ->where('conversation_id', $conversation->id)
                ->lockForUpdate()
                ->first();

            if ($session && $session->last_inbound_message_id === $inboundMessageId) {
                return $session->last_reply;
            }

            if (! $session || in_array($session->state, ['completed', 'cancelled', 'expired'], true)) {
                if (! $this->isOrderIntent($message)) {
                    return null;
                }

                $session = CommerceOrderSession::query()->updateOrCreate(
                    ['conversation_id' => $conversation->id],
                    [
                        'state' => 'awaiting_product',
                        'product_id' => null,
                        'quantity' => null,
                        'shipping_address' => null,
                        'order_id' => null,
                        'last_inbound_message_id' => null,
                        'last_reply' => null,
                        'expires_at' => now()->addMinutes(30),
                    ],
                );
                $session = CommerceOrderSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            }

            if ($session->expires_at->isPast() && ! in_array($session->state, ['completed', 'cancelled'], true)) {
                $reply = 'Your previous order session expired. Send “order” to start again.';
                return $this->remember($session, $inboundMessageId, $reply, 'expired');
            }

            if (preg_match('/^\s*(cancel|stop|nevermind|never mind)\s*$/i', $message) === 1) {
                $reply = 'Your order request has been cancelled. Send “order” whenever you are ready.';
                return $this->remember($session, $inboundMessageId, $reply, 'cancelled');
            }

            $reply = match ($session->state) {
                'awaiting_product' => $this->chooseProduct($session, $message),
                'awaiting_quantity' => $this->chooseQuantity($session, $message),
                'awaiting_address' => $this->saveAddress($session, $message),
                'awaiting_confirmation' => $this->confirmOrder($conversation, $session, $message),
                'completed' => $session->order_id
                    ? 'Your order is already recorded. Order number: '.(Order::query()->find($session->order_id)?->order_number ?? 'confirmed').'.'
                    : 'Your order request is complete. Send “order” to place another order.',
                default => 'Send “order” to start a new order, or “cancel” to stop.',
            };

            return $this->remember($session, $inboundMessageId, $reply);
        }, 3);
    }

    private function isOrderIntent(string $message): bool
    {
        return preg_match('/^\s*(order|buy|purchase|shop)\s*$/i', $message) === 1
            || preg_match('/\b(place|make|start)\s+(an?\s+)?order\b/i', $message) === 1
            || preg_match('/\b(i want to buy|i would like to buy|i\'d like to buy|i want to order)\b/i', $message) === 1
            || preg_match('/\b(order karna|order dena|mujhe order|kharidna|khareedna|kharidna hai|khareedna hai)\b/iu', $message) === 1
            || preg_match('/(آرڈر کرنا|آرڈر دینا|خریدنا ہے|خریدنا چاہتا|خریدنا چاہتی)/u', $message) === 1;
    }

    private function chooseProduct(CommerceOrderSession $session, string $message): string
    {
        $products = Product::query()->where('active', true)
            ->where(function ($query): void {
                $query->where('track_inventory', false)->orWhere('stock_quantity', '>', 0);
            })->orderBy('name')->limit(10)->get();

        if ($products->isEmpty()) {
            return 'There are currently no products available to order. Please contact the business team.';
        }

        $index = $this->choiceIndex($message, $products->count());
        if ($index === null) {
            $lines = ['Available products:'];
            foreach ($products as $i => $product) {
                $lines[] = ($i + 1).'. '.$product->name.' — '.$product->price_amount.' '.$product->currency;
            }
            $lines[] = 'Reply with a product number. Send “cancel” to stop.';
            return implode("\n", $lines);
        }

        $product = $products->values()->get($index);
        $session->forceFill(['state' => 'awaiting_quantity', 'product_id' => $product->id])->save();
        return 'You selected '.$product->name.' ('.$product->price_amount.' '.$product->currency.'). How many would you like?';
    }

    private function chooseQuantity(CommerceOrderSession $session, string $message): string
    {
        if (! ctype_digit($message) || (int) $message < 1 || (int) $message > 20) {
            return 'Please enter a quantity from 1 to 20.';
        }

        $product = Product::query()->where('active', true)->find($session->product_id);
        if (! $product) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null])->save();
            return 'That product is no longer available. Please choose another product number.';
        }

        $quantity = (int) $message;
        if ($product->track_inventory && $product->stock_quantity < $quantity) {
            return 'Only '.$product->stock_quantity.' unit(s) are currently available. Please enter a smaller quantity.';
        }

        $session->forceFill(['state' => 'awaiting_address', 'quantity' => $quantity])->save();
        return 'Please send your complete delivery address. No payment will be collected in this chat.';
    }

    private function saveAddress(CommerceOrderSession $session, string $message): string
    {
        if (mb_strlen($message) < 8 || mb_strlen($message) > 1000) {
            return 'Please send a complete delivery address between 8 and 1000 characters.';
        }

        $product = Product::query()->where('active', true)->find($session->product_id);
        if (! $product) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'quantity' => null])->save();
            return 'That product is no longer available. Send “order” to choose another product.';
        }

        $total = number_format(((float) $product->price_amount) * (int) $session->quantity, 2, '.', '');
        $session->forceFill(['state' => 'awaiting_confirmation', 'shipping_address' => $message])->save();

        return "Please confirm your order:\n{$product->name} x {$session->quantity}\nTotal: {$total} {$product->currency} (delivery fee, if any, will be confirmed by the business)\nDelivery address: {$message}\nReply YES to place this order or NO to cancel.";
    }

    private function confirmOrder(Conversation $conversation, CommerceOrderSession $session, string $message): string
    {
        $answer = strtoupper(trim($message));
        if (in_array($answer, ['NO', 'N', 'CANCEL', 'NAHI', 'NAHIN', 'NAHI CHAHIYE', 'نہیں'], true)) {
            $session->forceFill(['state' => 'cancelled'])->save();
            return 'Your order was not placed. Send “order” whenever you are ready.';
        }
        if (! in_array($answer, ['YES', 'Y', 'CONFIRM', 'HAAN', 'HAN', 'JI', 'JEE', 'ہاں', 'جی'], true)) {
            return 'Please reply YES to place the order or NO to cancel.';
        }

        if ($session->order_id) {
            $existing = Order::query()->find($session->order_id);
            if ($existing) {
                $session->forceFill(['state' => 'completed'])->save();
                return 'Your order is already recorded. Order number: '.$existing->order_number.'.';
            }
        }

        $product = Product::query()->where('active', true)->lockForUpdate()->find($session->product_id);
        if (! $product) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'quantity' => null])->save();
            return 'Sorry, that product is no longer available. Please choose another product.';
        }

        $quantity = (int) $session->quantity;
        if ($quantity < 1 || ($product->track_inventory && (int) $product->stock_quantity < $quantity)) {
            return 'Sorry, the requested quantity is no longer in stock. Please choose a smaller quantity or another product.';
        }

        $customer = $conversation->customer()->firstOrFail();
        $unitPrice = number_format((float) $product->price_amount, 2, '.', '');
        $subtotal = number_format(((float) $unitPrice) * $quantity, 2, '.', '');
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'order_number' => 'JWA-'.now()->format('ymd').'-'.strtoupper(Str::random(6)),
            'status' => 'pending',
            'subtotal_amount' => $subtotal,
            'shipping_amount' => '0.00',
            'total_amount' => $subtotal,
            'currency' => $product->currency,
            'customer_name' => $customer->display_name,
            'customer_phone' => $customer->whatsapp_wa_id,
            'shipping_address' => $session->shipping_address,
            'placed_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => $subtotal,
            'inventory_deducted' => $product->track_inventory,
        ]);

        if ($product->track_inventory) {
            $product->decrement('stock_quantity', $quantity);
        }

        $session->forceFill(['state' => 'completed', 'order_id' => $order->id])->save();
        return 'Thank you! Your order has been placed. Order number: '.$order->order_number.'. The business will contact you to confirm delivery and payment. No payment has been collected.';
    }

    private function choiceIndex(string $message, int $count): ?int
    {
        if (! ctype_digit(trim($message))) {
            return null;
        }
        $number = (int) trim($message);
        return $number >= 1 && $number <= $count ? $number - 1 : null;
    }

    private function remember(CommerceOrderSession $session, string $messageId, string $reply, ?string $state = null): string
    {
        $values = ['last_inbound_message_id' => $messageId, 'last_reply' => $reply];
        if ($state !== null) {
            $values['state'] = $state;
        }
        $session->forceFill($values)->save();
        return $reply;
    }
}
