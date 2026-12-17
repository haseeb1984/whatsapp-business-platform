<?php
namespace App\Services\Commerce;

use App\Models\BusinessHoliday;
use App\Models\BusinessHour;
use App\Services\BusinessHours\BusinessHoursCalendar;
use App\Models\ConversationNote;
use App\Models\CommerceOrderSession;
use App\Models\CommerceOrderSessionItem;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\Messaging\ConversationNotificationService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommerceConversationHandler
{
    public function handle(Conversation $conversation, string $message, string $inboundMessageId): ?string
    {
        $businessType = app(TenantContext::class)->tenant()->business_type;
        if (! in_array($businessType, ['retail', 'restaurant'], true)) return null;
        $message = trim($message);
        if ($message === '') return null;

        if ($businessType === 'restaurant' && $this->isOrderIntent($message)) {
            $existingSession = CommerceOrderSession::query()->where('conversation_id', $conversation->id)->first();
            if (! $existingSession || in_array($existingSession->state, ['completed', 'cancelled', 'expired'], true)) {
                $availabilityMessage = $this->restaurantOrderingAvailabilityMessage();
                if ($availabilityMessage !== null) {
                    return $availabilityMessage;
                }
            }
        }

        return DB::transaction(function () use ($conversation, $message, $inboundMessageId): ?string {
            $conversation->refresh();
            $session = CommerceOrderSession::query()->where('conversation_id', $conversation->id)->lockForUpdate()->first();
            if ($session && $session->last_inbound_message_id === $inboundMessageId) return $session->last_reply;

            if (app(TenantContext::class)->tenant()->business_type === 'restaurant' && $this->requiresAllergenReview($message)) {
                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer asked an allergen or food-sensitivity question. Staff must verify current ingredients, preparation and cross-contact directly. Do not guarantee allergen safety from menu notes alone.',
                ]);
                $conversation->forceFill([
                    'automation_state' => 'WAITING_FOR_STAFF',
                    'handover_requested_at' => now(),
                    'handover_reason' => 'Restaurant allergen or food-sensitivity question — staff verification required',
                ])->save();
                app(ConversationNotificationService::class)->handover($conversation->id);

                $reply = 'I have asked the restaurant team to verify the ingredients and possible cross-contact with you. Please wait for their confirmation; our automated menu information cannot guarantee that a dish is allergen-safe.';

                return $session
                    ? $this->remember($session, $inboundMessageId, $reply, 'handover')
                    : $reply;
            }

            if (app(TenantContext::class)->tenant()->business_type === 'restaurant' && $this->isTableReservationIntent($message)) {
                $reason = 'Restaurant table reservation request — staff confirmation required';
                if ($conversation->automation_state !== 'WAITING_FOR_STAFF' || $conversation->handover_reason !== $reason) {
                    ConversationNote::query()->create([
                        'conversation_id' => $conversation->id,
                        'created_by_user_id' => null,
                        'body' => 'Customer requested a dine-in table reservation. Staff must verify party size, requested date/time and actual table capacity before confirming. No table has been reserved automatically. Customer request: '.$message,
                    ]);
                    $conversation->forceFill([
                        'automation_state' => 'WAITING_FOR_STAFF',
                        'handover_requested_at' => now(),
                        'handover_reason' => $reason,
                    ])->save();
                    app(ConversationNotificationService::class)->handover($conversation->id);
                }

                return 'I have forwarded your table reservation request to the restaurant team. Your table is not reserved yet; the team must confirm the date, time and seating availability with you.';
            }

            if ($this->isOrderChangeIntent($message)) {
                $latestOrder = Order::query()
                    ->where('customer_id', $conversation->customer_id)
                    ->orderByRaw('COALESCE(placed_at, created_at) DESC')
                    ->first();

                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer requested a change to an existing order. Order reference: '.($latestOrder?->order_number ?? 'not identified').'. Staff must verify the order status, requested change and any price or inventory impact before updating it. No order, stock or payment changes were made automatically. Customer request: '.$message,
                ]);
                $conversation->forceFill([
                    'automation_state' => 'WAITING_FOR_STAFF',
                    'handover_requested_at' => now(),
                    'handover_reason' => 'Customer order change request — staff review required',
                ])->save();
                app(ConversationNotificationService::class)->handover($conversation->id);

                $reply = 'I have forwarded your order change request to the business team. The team will check whether the order can still be changed and confirm any price or availability difference. No changes have been made yet.';

                return $session
                    ? $this->remember($session, $inboundMessageId, $reply, 'handover')
                    : $reply;
            }

            if ($this->isReturnOrRefundIntent($message)) {
                $latestOrder = Order::query()
                    ->where('customer_id', $conversation->customer_id)
                    ->orderByRaw('COALESCE(placed_at, created_at) DESC')
                    ->first();
                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer requested a return, exchange, or refund. Order reference: '.($latestOrder?->order_number ?? 'not identified').'. Manual staff review required. No refund or payment action was performed automatically.',
                ]);
                $conversation->forceFill([
                    'automation_state' => 'WAITING_FOR_STAFF',
                    'handover_requested_at' => now(),
                    'handover_reason' => 'Customer return or refund request — staff review required',
                ])->save();
                app(ConversationNotificationService::class)->handover($conversation->id);

                $reply = 'I have sent your return or refund request to the business team for review. No refund has been processed automatically. Please do not send card details, passwords, or payment credentials in this chat.';

                return $session
                    ? $this->remember($session, $inboundMessageId, $reply, 'handover')
                    : $reply;
            }

            if (preg_match('/^\\s*(cancel\\s+(my\\s+)?order|order\\s+cancel|mera\\s+order\\s+cancel(\\s+kar(\\s+do|na))?)\\s*$/iu', $message) === 1) {
                $reply = $this->cancelLatestCustomerOrder($conversation);

                return $session
                    ? $this->remember($session, $inboundMessageId, $reply)
                    : $reply;
            }

            if (preg_match('/^\\s*(order\\s+status|track\\s+(my\\s+)?order|where\\s+is\\s+(my\\s+)?order|mera\\s+order\\s+(kahan|kidhar)\\s+(hai|he)|order\\s+ka\\s+status)\\s*[?!.]*\\s*$/iu', $message) === 1) {
                return $this->latestCustomerOrderStatus($conversation);
            }

            if (! $session || in_array($session->state, ['completed', 'cancelled', 'expired'], true)) {
                if (! $this->isOrderIntent($message)) return null;
                $session = CommerceOrderSession::query()->updateOrCreate(
                    ['conversation_id' => $conversation->id],
                    ['state'=>'awaiting_product','product_id'=>null,'quantity'=>null,'shipping_address'=>null,'fulfillment_type'=>null,'order_id'=>null,
                     'last_inbound_message_id'=>null,'last_reply'=>null,'expires_at'=>now()->addMinutes(30)]
                );
                $session = CommerceOrderSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                CommerceOrderSessionItem::query()->where('session_id', $session->id)->delete();
            }

            if ($session->expires_at->isPast() && ! in_array($session->state, ['completed','cancelled'], true)) {
                return $this->remember($session,$inboundMessageId,'Your previous order session expired. Send “order” to start again.','expired');
            }
            if (preg_match('/^\s*(cancel|stop|nevermind|never mind)\s*$/i',$message) === 1) {
                return $this->remember($session,$inboundMessageId,'Your order request has been cancelled. Send “order” whenever you are ready.','cancelled');
            }

            $reply = match ($session->state) {
                'awaiting_product' => $this->chooseProduct($session,$message),
                'awaiting_variant' => $this->chooseVariant($session, $message),
                'awaiting_quantity' => $this->chooseQuantity($session,$message),
                'awaiting_modifiers' => $this->chooseModifiers($session,$message),
                'awaiting_address' => $this->saveAddress($session,$message),
                'awaiting_fulfillment' => $this->chooseFulfillment($session,$message),
                'awaiting_confirmation' => $this->confirmOrder($conversation,$session,$message),
                'completed' => 'Your order is already recorded. Order number: '.(Order::query()->find($session->order_id)?->order_number ?? 'confirmed').'.',
                default => 'Send “order” to start a new order, or “cancel” to stop.',
            };
            return $this->remember($session,$inboundMessageId,$reply);
        },3);
    }

    private function requiresAllergenReview(string $message): bool
    {
        return preg_match('/\\b(allerg(?:y|ies|ic)|food sensitivity|peanuts?|tree nuts?|nuts?|gluten|dairy|milk|eggs?|shellfish|sesame|soy|soya|celiac|coeliac|cross[- ]?contamination|nut[- ]free|gluten[- ]free|dairy[- ]free)\\b/iu', $message) === 1
            || preg_match('/(الرجی|الرجی ہے|مونگ پھلی|دودھ سے الرجی|گلوٹن|نٹس سے الرجی)/u', $message) === 1;
    }

    private function isTableReservationIntent(string $message): bool
    {
        return preg_match('/\\b(reserve|reservation|book|booking)\\b.{0,40}\\b(table|dine[- ]?in|seat|seating)\\b/iu', $message) === 1
            || preg_match('/\\b(table|dine[- ]?in|seating)\\b.{0,40}\\b(reserve|reservation|book|booking|for)\\b/iu', $message) === 1
            || preg_match('/\\b(table|dine[- ]?in)\\s+for\\s+[1-9][0-9]?\\b/iu', $message) === 1
            || preg_match('/\\b(table|mez|meez)\\b.{0,40}\\b(book|reserve|chahiye|karna|karwa)\\b/iu', $message) === 1
            || preg_match('/\\b(mujhe|humain|humein)\\b.{0,30}\\b(table|mez|meez)\\b/iu', $message) === 1
            || preg_match('/(ٹیبل|میز).*(بک|ریزرو|چاہیے|درکار)/u', $message) === 1;
    }

    private function isOrderChangeIntent(string $message): bool
    {
        return preg_match('/\\b(change|modify|update|edit)\\b.{0,35}\\b(my|the)?\\s*order\\b/iu', $message) === 1
            || preg_match('/\\b(add|remove)\\b.{0,35}\\b(to|from)\\b.{0,15}\\b(my|the)?\\s*order\\b/iu', $message) === 1
            || preg_match('/\\b(order)\\b.{0,35}\\b(change|modify|update|edit)\\b/iu', $message) === 1
            || preg_match('/\\b(order mein tabdeeli|mera order badal|order change karna|order mein item add|order se item remove)\\b/iu', $message) === 1
            || preg_match('/(آرڈر میں تبدیلی|میرا آرڈر تبدیل|آرڈر میں شامل کریں|آرڈر سے نکالیں)/u', $message) === 1;
    }

    private function isReturnOrRefundIntent(string $message): bool
    {
        return preg_match('/\\b(refund|exchange|replace|replacement|damaged|broken|wrong item|missing item|not delivered|item not received)\\b/iu', $message) === 1
            || preg_match('/\\b(return (this|the|my|an?)? ?(item|product|order)|i want to return|request a return|return request)\\b/iu', $message) === 1
            || preg_match('/\\b(wapas karna|refund chahiye|paisa wapas|tabdeel karna|galat item|toota hua)\\b/iu', $message) === 1
            || preg_match('/(واپس کرنا|رقم واپس|ریفنڈ|غلط چیز|خراب چیز)/u', $message) === 1;
    }

    private function isOrderIntent(string $m): bool
    {
        return preg_match('/^\s*(order|buy|purchase|shop)\s*$/i',$m)===1
            || preg_match('/\b(place|make|start)\s+(an?\s+)?order\b/i',$m)===1
            || preg_match('/\b(order\s+(food|meal|menu)|food\s+order|can\s+i\s+order|could\s+i\s+order|i\s+would\s+like\s+to\s+order|i\'d\s+like\s+to\s+order)\b/i',$m)===1
            || preg_match('/\b(i want to buy|i would like to buy|i\'d like to buy|i want to order)\b/i',$m)===1
            || preg_match('/\b(order karna|order dena|mujhe order|kharidna|khareedna|kharidna hai|khareedna hai|khana mangwana|khana order|food order|pizza mangwana|mujhe khana chahiye)\b/iu',$m)===1
            || preg_match('/(آرڈر کرنا|آرڈر دینا|خریدنا ہے|خریدنا چاہتا|خریدنا چاہتی)/u',$m)===1;
    }

    private function chooseProduct(CommerceOrderSession $s, string $m): string
    {
        if (in_array(mb_strtoupper(trim($m)), ['CLEAR', 'CLEAR CART', 'EMPTY CART'], true)) {
            CommerceOrderSessionItem::query()->where('session_id', $s->id)->delete();

            return 'Your cart is now empty. Choose another item or send DONE to stop.';
        }

        if (preg_match('/^(?:remove|delete)\\s+(?:item\\s+)?([1-9][0-9]*)$/iu', trim($m), $matches) === 1) {
            $items = CommerceOrderSessionItem::query()
                ->with('product')
                ->where('session_id', $s->id)
                ->get()
                ->sortBy(fn (CommerceOrderSessionItem $cartItem) => $cartItem->product?->name ?? '')
                ->values();
            $index = (int) $matches[1] - 1;
            $item = $items->values()->get($index);
            if (! $item) {
                return 'That cart item number was not found. Please check your cart and try again.';
            }

            $removedName = $item->product?->name ?? 'item';
            $item->delete();

            return 'Removed '.$removedName.'. Cart: '.($this->cartSummary($s) ?: 'empty')."\\nReply with another item number, REMOVE 1, CLEAR CART, or DONE.";
        }

        if (strtoupper($m) === 'DONE') {
            if (! CommerceOrderSessionItem::query()->where('session_id', $s->id)->exists()) {
                return 'Please select at least one item before continuing.';
            }

            $s->forceFill(['product_id' => null, 'variant_id' => null, 'quantity' => null])->save();
            if (app(TenantContext::class)->tenant()->business_type === 'restaurant') {
                $s->forceFill(['state' => 'awaiting_fulfillment'])->save();
                return 'Would you like pickup or delivery? Reply PICKUP or DELIVERY.';
            }

            $s->forceFill(['state' => 'awaiting_address', 'fulfillment_type' => 'delivery'])->save();
            return 'Please send your complete delivery address. No payment will be collected in this chat.';
        }

        $products = Product::query()
            ->where('active', true)
            ->orderBy('name')
            ->limit(30)
            ->get()
            ->filter(fn (Product $product): bool => $this->productHasAvailableStock($product))
            ->take(10)
            ->values();

        if ($products->isEmpty()) {
            return app(TenantContext::class)->tenant()->business_type === 'restaurant'
                ? 'There are currently no menu items available to order. Please contact the restaurant team.'
                : 'There are currently no products available to order. Please contact the business team.';
        }

        $n = $this->choiceIndex($m, $products->count());
        if ($n === null) {
            $isRestaurant = app(TenantContext::class)->tenant()->business_type === 'restaurant';
            $lines = [$isRestaurant ? 'Available menu items:' : 'Available products:'];
            foreach ($products as $i => $product) {
                $lines[] = ($i + 1).'. '.$product->name.' — '.$product->price_amount.' '.$product->currency.(! empty($product->modifiers) ? ' (custom add-ons available)' : '').(! empty($product->variants) ? ' (variants available)' : '').(! empty($product->allergen_notes) ? ' | Allergen info: '.$product->allergen_notes : '');
            }
            $cart = $this->cartSummary($s);
            if ($cart !== '') {
                $lines[] = 'Your cart: '.$cart;
            }
            $lines[] = 'Reply with an item number to add it, or DONE to continue. Send “cancel” to stop.';

            return implode("\n", $lines);
        }

        $product = $products->values()->get($n);
        $currency = CommerceOrderSessionItem::query()->where('session_id', $s->id)->with('product')->first()?->product?->currency;
        if ($currency && $currency !== $product->currency) {
            return 'Items with different currencies cannot be combined. Please choose a '.$currency.' item.';
        }

        $allVariants = collect($product->variants ?? []);
        $variants = $allVariants->filter(fn (array $variant): bool => (bool) ($variant['active'] ?? false) && $this->variantHasAvailableStock($variant, $product))->values();
        if ($allVariants->isNotEmpty()) {
            if ($variants->isEmpty()) {
                return 'No options are currently available for that product. Please contact the business team.';
            }
            $s->forceFill(['state' => 'awaiting_variant', 'product_id' => $product->id, 'variant_id' => null])->save();

            return $this->variantPrompt($product, $variants);
        }

        $s->forceFill(['state' => 'awaiting_quantity', 'product_id' => $product->id, 'variant_id' => null])->save();

        return 'You selected '.$product->name.' ('.$product->price_amount.' '.$product->currency.').'.(! empty($product->allergen_notes) ? ' Menu allergen information: '.$product->allergen_notes.'.' : '').' How many would you like?';
    }

    private function variantPrompt(Product $product, $variants): string
    {
        $lines = ['Choose an option for '.$product->name.':'];
        foreach ($variants as $index => $variant) {
            $lines[] = ($index + 1).'. '.$variant['name'].' — '.$variant['price_amount'].' '.$product->currency;
        }
        $lines[] = 'Reply with the option number.';

        return implode("\n", $lines);
    }

    private function chooseVariant(CommerceOrderSession $session, string $message): string
    {
        $product = Product::query()->where('active', true)->find($session->product_id);
        if (! $product) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null])->save();

            return 'That product is no longer available. Please choose another product.';
        }

        $variants = collect($product->variants ?? [])->filter(fn (array $variant): bool => (bool) ($variant['active'] ?? false) && $this->variantHasAvailableStock($variant, $product))->values();
        if ($variants->isEmpty()) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null, 'quantity' => null])->save();

            return 'No options are currently available for that product. Please choose another product.';
        }
        $index = $this->choiceIndex($message, $variants->count());
        if ($index === null) {
            return $this->variantPrompt($product, $variants);
        }

        $variant = $variants->get($index);
        $session->forceFill([
            'state' => 'awaiting_quantity',
            'variant_id' => $variant['id'],
        ])->save();

        return 'You selected '.$product->name.' — '.$variant['name'].' ('.$variant['price_amount'].' '.$product->currency.'). How many would you like?';
    }

    private function chooseQuantity(CommerceOrderSession $session, string $message): string
    {
        if (! ctype_digit($message) || (int) $message < 1 || (int) $message > 20) {
            return 'Please enter a quantity from 1 to 20.';
        }

        $product = Product::query()->where('active', true)->find($session->product_id);
        if (! $product) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null, 'quantity' => null])->save();

            return 'That product is no longer available. Please choose another product.';
        }

        $selectedVariant = [];
        $unitPrice = $product->price_amount;
        if ($session->variant_id) {
            $variant = collect($product->variants ?? [])->first(fn (array $item): bool =>
                ($item['id'] ?? null) === $session->variant_id && (bool) ($item['active'] ?? false)
            );
            if (! $variant) {
                $variants = collect($product->variants ?? [])->filter(fn (array $item): bool => (bool) ($item['active'] ?? false) && $this->variantHasAvailableStock($item, $product))->values();
                if ($variants->isEmpty()) {
                    $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null, 'quantity' => null])->save();

                    return 'The available options for this product have changed. Please choose another product.';
                }
                $session->forceFill(['state' => 'awaiting_variant', 'variant_id' => null])->save();

                return $this->variantPrompt($product, $variants);
            }

            $unitPrice = number_format((float) $variant['price_amount'], 2, '.', '');
            $selectedVariant = [
                'id' => $variant['id'],
                'name' => $variant['name'],
                'price_amount' => $unitPrice,
                'track_inventory' => $this->variantTracksInventory($variant, $product),
            ];
        }

        $existing = CommerceOrderSessionItem::query()->where('session_id', $session->id)->where('product_id', $product->id)->first();
        $totalQuantity = (int) $message + (int) ($existing?->quantity ?? 0);
        $tracksVariantInventory = ! empty($selectedVariant) && (bool) ($selectedVariant['track_inventory'] ?? false);
        $availableStock = $tracksVariantInventory
            ? (int) (collect($product->variants ?? [])->firstWhere('id', $selectedVariant['id'])['stock_quantity'] ?? 0)
            : (int) ($product->stock_quantity ?? 0);
        if (($tracksVariantInventory || $product->track_inventory) && $availableStock < $totalQuantity) {
            return 'Only '.$availableStock.' unit(s) are available for this selection; your cart already has '.(int) ($existing?->quantity ?? 0).'. Enter a smaller quantity.';
        }

        if (! empty($product->modifiers)) {
            $session->forceFill(['state' => 'awaiting_modifiers', 'quantity' => (int) $message])->save();

            return $this->modifierPrompt($product);
        }

        return $this->addProductToCart($session, $product, (int) $message, [], $selectedVariant);
    }

    private function chooseModifiers(CommerceOrderSession $session, string $message): string
    {
        $product = Product::query()->where('active', true)->find($session->product_id);
        if (! $product) {
            $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null, 'quantity' => null])->save();

            return 'That menu item is no longer available. Please choose another item.';
        }

        $selected = [];
        $choice = mb_strtoupper(trim($message));
        $hasGroups = collect($product->modifiers ?? [])->contains(fn (array $modifier): bool => isset($modifier['options']));
        if ($hasGroups) {
            $tokens = in_array($choice, ['NONE', 'NO', '0'], true) ? [] : (preg_split('/\\s*,\\s*/', $choice) ?: []);
            $chosenByGroup = [];
            foreach ($tokens as $token) {
                if (preg_match('/^([1-9][0-9]*)\\.([1-9][0-9]*)$/', $token, $matches) !== 1) {
                    return 'Please use group.option numbers, for example 1.2,2.1, or reply NONE.';
                }
                $groupIndex = (int) $matches[1] - 1;
                $optionIndex = (int) $matches[2] - 1;
                $group = $product->modifiers[$groupIndex] ?? null;
                $options = isset($group['options']) ? $group['options'] : [['name' => $group['name'] ?? '', 'price_delta' => $group['price_delta'] ?? '0.00']];
                if (! $group || ! isset($options[$optionIndex])) {
                    return 'One of those modifier choices is not available. Please review the list and try again.';
                }
                $key = (string) $groupIndex;
                $chosenByGroup[$key] ??= [];
                if (in_array($optionIndex, $chosenByGroup[$key], true)) {
                    return 'Please do not repeat a modifier choice.';
                }
                $chosenByGroup[$key][] = $optionIndex;
            }

            foreach ($product->modifiers as $groupIndex => $group) {
                $options = isset($group['options']) ? $group['options'] : [['name' => $group['name'], 'price_delta' => $group['price_delta'] ?? '0.00']];
                $minimum = isset($group['options']) ? (int) ($group['min_select'] ?? ((bool) ($group['required'] ?? false) ? 1 : 0)) : 0;
                $maximum = isset($group['options']) ? (int) ($group['max_select'] ?? 1) : 1;
                $selectedIndexes = $chosenByGroup[(string) $groupIndex] ?? [];
                if (count($selectedIndexes) < $minimum || count($selectedIndexes) > $maximum) {
                    return 'Please choose between '.$minimum.' and '.$maximum.' option(s) for '.$group['name'].'.';
                }
                foreach ($selectedIndexes as $optionIndex) {
                    $option = $options[$optionIndex];
                    $selected[] = [
                        'name' => (string) $option['name'],
                        'group_name' => (string) $group['name'],
                        'price_delta' => number_format((float) ($option['price_delta'] ?? 0), 2, '.', ''),
                    ];
                }
            }
        } elseif (! in_array($choice, ['NONE', 'NO', '0'], true)) {
            $numbers = preg_split('/\\s*,\\s*/', $choice) ?: [];
            if (count($numbers) > count($product->modifiers) || count(array_unique($numbers)) !== count($numbers)) {
                return 'Please choose valid, non-repeated option numbers, or reply NONE.';
            }
            foreach ($numbers as $number) {
                if (! ctype_digit($number) || (int) $number < 1 || (int) $number > count($product->modifiers)) {
                    return 'Please choose valid option numbers from the list, or reply NONE.';
                }
                $modifier = $product->modifiers[(int) $number - 1];
                $selected[] = [
                    'name' => (string) $modifier['name'],
                    'price_delta' => number_format((float) $modifier['price_delta'], 2, '.', ''),
                ];
            }
        }

        $selectedVariant = [];
        if ($session->variant_id) {
            $variant = collect($product->variants ?? [])->first(fn (array $item): bool =>
                ($item['id'] ?? null) === $session->variant_id && (bool) ($item['active'] ?? false)
            );
            if (! $variant) {
                $variants = collect($product->variants ?? [])->filter(fn (array $item): bool => (bool) ($item['active'] ?? false) && $this->variantHasAvailableStock($item, $product))->values();
                if ($variants->isEmpty()) {
                    $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null, 'quantity' => null])->save();

                    return 'The available options for this product have changed. Please choose another product.';
                }
                $session->forceFill(['state' => 'awaiting_variant', 'variant_id' => null])->save();

                return $this->variantPrompt($product, $variants);
            }
            $selectedVariant = [
                'id' => $variant['id'],
                'name' => $variant['name'],
                'price_amount' => number_format((float) $variant['price_amount'], 2, '.', ''),
                'track_inventory' => $this->variantTracksInventory($variant, $product),
            ];
        }

        return $this->addProductToCart($session, $product, (int) $session->quantity, $selected, $selectedVariant);
    }

    private function addProductToCart(CommerceOrderSession $session, Product $product, int $quantity, array $selectedModifiers, array $selectedVariant = []): string
    {
        $existing = CommerceOrderSessionItem::query()
            ->where('session_id', $session->id)
            ->where('product_id', $product->id)
            ->first();
        $existingModifiers = $existing?->selected_modifiers ?? [];
        $existingVariant = $existing?->selected_variant ?? [];
        if ($existing && ($existingModifiers !== $selectedModifiers || $existingVariant !== $selectedVariant)) {
            return 'This item is already in your cart with a different variant or add-on selection. To avoid changing your existing selection, finish or cancel this order before adding it again.';
        }

        $unitPrice = $selectedVariant['price_amount'] ?? $product->price_amount;
        $totalQuantity = $quantity + (int) ($existing?->quantity ?? 0);
        $tracksVariantInventory = ! empty($selectedVariant) && (bool) ($selectedVariant['track_inventory'] ?? false);
        $availableStock = $tracksVariantInventory
            ? (int) (collect($product->variants ?? [])->firstWhere('id', $selectedVariant['id'])['stock_quantity'] ?? 0)
            : (int) ($product->stock_quantity ?? 0);
        if (($tracksVariantInventory || (empty($selectedVariant) && $product->track_inventory) || (! empty($selectedVariant) && ! $tracksVariantInventory && $product->track_inventory)) && $availableStock < $totalQuantity) {
            return 'Only '.$availableStock.' unit(s) are available for this selection; your cart already has '.(int) ($existing?->quantity ?? 0).'. Enter a smaller quantity.';
        }

        if ($existing && $existing->unit_price_snapshot !== null && (float) $existing->unit_price_snapshot !== (float) $unitPrice) {
            return 'The price of '.$product->name.' changed while it was in your cart. Please restart the order to review the current price.';
        }

        CommerceOrderSessionItem::query()->updateOrCreate(
            ['session_id' => $session->id, 'product_id' => $product->id],
            [
                'quantity' => $totalQuantity,
                'selected_modifiers' => $selectedModifiers,
                'selected_variant' => $selectedVariant,
                'unit_price_snapshot' => $existing?->unit_price_snapshot ?? $unitPrice,
            ],
        );
        $session->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'variant_id' => null, 'quantity' => null])->save();

        return 'Added '.$product->name.' x '.$quantity.'. Cart: '.$this->cartSummary($session)."\nReply with another item number, or DONE to continue.";
    }

    private function chooseFulfillment(CommerceOrderSession $s, string $message): string
    {
        $choice = mb_strtolower(trim($message));
        if (in_array($choice, ['pickup', 'pick up', 'collect', 'collection'], true)) {
            $s->forceFill([
                'fulfillment_type' => 'pickup',
                'shipping_address' => null,
                'shipping_fee_snapshot' => '0.00',
                'delivery_zone_name' => null,
                'delivery_fee_pending' => false,
                'state' => 'awaiting_confirmation',
            ])->save();
            return $this->confirmationSummary($s, null);
        }
        if (in_array($choice, ['delivery', 'deliver'], true)) {
            $s->forceFill(['fulfillment_type' => 'delivery', 'state' => 'awaiting_address'])->save();
            return 'Please send your complete delivery address. No payment will be collected in this chat.';
        }

        return 'Please choose one option: PICKUP or DELIVERY.';
    }

    private function saveAddress(CommerceOrderSession $s, string $message): string
    {
        $choice = mb_strtoupper(trim($message));
        if (app(TenantContext::class)->tenant()->business_type === 'restaurant'
            && in_array($choice, ['PICKUP', 'PICK UP', 'COLLECT', 'COLLECTION'], true)) {
            $s->forceFill([
                'state' => 'awaiting_confirmation',
                'fulfillment_type' => 'pickup',
                'shipping_address' => null,
                'shipping_fee_snapshot' => '0.00',
                'delivery_zone_name' => null,
                'delivery_fee_pending' => false,
            ])->save();

            return $this->confirmationSummary($s, null);
        }

        if (in_array($choice, ['BACK', 'ADD ITEMS', 'ADD MORE'], true)) {
            $s->forceFill(['state' => 'awaiting_product', 'product_id' => null, 'quantity' => null])->save();

            return $this->chooseProduct($s, '');
        }

        if (mb_strlen($message) < 8 || mb_strlen($message) > 1000) {
            return 'Please send a complete delivery address between 8 and 1000 characters, or reply BACK to add items.';
        }

        $items = CommerceOrderSessionItem::query()->with('product')->where('session_id', $s->id)->get();
        if ($items->isEmpty() || $items->contains(fn ($item) => ! $item->product || ! $item->product->active)) {
            $s->forceFill(['state' => 'awaiting_product'])->save();

            return 'A product in your cart is no longer available. Please review your cart.';
        }

        $zoneResult = $this->resolveDeliveryZone($message);
        if (isset($zoneResult['error'])) {
            return $zoneResult['error'];
        }

        $subtotal = $items->sum(fn ($item) => $this->modifierUnitPrice($item->product, $item->selected_modifiers ?? [], $item->unit_price_snapshot) * (int) $item->quantity);
        if (isset($zoneResult['minimum_order_amount']) && $subtotal < (float) $zoneResult['minimum_order_amount']) {
            return 'Delivery in '.$zoneResult['name'].' requires a minimum order of '.number_format((float) $zoneResult['minimum_order_amount'], 2, '.', '').' '.$items->first()->product->currency.'. Your current subtotal is '.number_format($subtotal, 2, '.', '').'. Reply BACK to add more items.';
        }

        $s->forceFill([
            'state' => 'awaiting_confirmation',
            'shipping_address' => $message,
            'fulfillment_type' => 'delivery',
            'shipping_fee_snapshot' => $zoneResult['fee_amount'] ?? '0.00',
            'delivery_zone_name' => $zoneResult['name'] ?? null,
            'delivery_fee_pending' => empty($zoneResult['name']),
        ])->save();

        return $this->confirmationSummary($s, $message);
    }

    private function resolveDeliveryZone(string $address): array
    {
        $settings = app(TenantContext::class)->tenant()->settings ?? [];
        $allZones = collect($settings['delivery_zones'] ?? []);
        if ($allZones->isEmpty()) {
            return ['fee_amount' => '0.00', 'name' => null];
        }

        $activeZones = $allZones->filter(fn (array $zone): bool => (bool) ($zone['active'] ?? false));
        if ($activeZones->isEmpty()) {
            return ['error' => 'Delivery is currently unavailable because no delivery areas are active. Please contact the business team.'];
        }

        $matches = [];
        foreach ($activeZones as $zone) {
            foreach ($zone['match_terms'] ?? [] as $term) {
                $term = trim((string) $term);
                if ($term !== '' && mb_stripos($address, $term) !== false) {
                    $matches[] = ['zone' => $zone, 'term_length' => mb_strlen($term)];
                }
            }
        }

        if ($matches === []) {
            return ['error' => 'This address does not match our configured delivery areas. Please check the area name or contact the business team.'];
        }

        $longest = max(array_column($matches, 'term_length'));
        $bestMatches = collect($matches)->where('term_length', $longest)->pluck('zone')->unique('name')->values();
        if ($bestMatches->count() !== 1) {
            return ['error' => 'Your address matches more than one delivery area. Please include a more specific neighborhood or landmark so the team can verify the correct fee.'];
        }

        $zone = $bestMatches->first();

        return [
            'name' => $zone['name'],
            'fee_amount' => number_format((float) $zone['fee_amount'], 2, '.', ''),
            'minimum_order_amount' => number_format((float) ($zone['minimum_order_amount'] ?? 0), 2, '.', ''),
        ];
    }

    private function confirmationSummary(CommerceOrderSession $s, ?string $address): string
    {
        $items = CommerceOrderSessionItem::query()->with('product')->where('session_id', $s->id)->get();
        $currency = $items->first()?->product?->currency ?? 'PKR';
        $subtotal = $items->sum(fn ($item) => $this->modifierUnitPrice($item->product, $item->selected_modifiers ?? [], $item->unit_price_snapshot) * (int) $item->quantity);
        $shippingFee = (float) ($s->shipping_fee_snapshot ?? 0);
        $total = $subtotal + $shippingFee;
        $lines = $items->map(function ($item) use ($currency): string {
            $modifierNames = collect($item->selected_modifiers ?? [])->map(fn (array $modifier): string =>
                (! empty($modifier['group_name']) ? $modifier['group_name'].': ' : '').($modifier['name'] ?? '')
            )->filter()->implode(', ');
            $variantName = $item->selected_variant['name'] ?? null;
            $label = $item->product->name.($variantName ? ' — '.$variantName : '').' x '.$item->quantity.($modifierNames !== '' ? ' ('.$modifierNames.')' : '');
            $lineTotal = $this->modifierUnitPrice($item->product, $item->selected_modifiers ?? [], $item->unit_price_snapshot) * (int) $item->quantity;

            return $label.' — '.number_format($lineTotal, 2, '.', '').' '.$currency;
        })->all();
        $mode = $s->fulfillment_type === 'pickup' ? 'Pickup' : 'Delivery';
        $addressLine = $address ? "\nDelivery address: {$address}" : '';

        $deliveryLine = $mode === 'Pickup'
            ? "Delivery fee: 0.00 {$currency}"
            : ($s->delivery_zone_name
                ? 'Delivery area: '.$s->delivery_zone_name."\nDelivery fee: ".number_format($shippingFee, 2, '.', '')." {$currency}"
                : "Delivery fee: to be confirmed by the business");
        $totalLine = $mode === 'Pickup' || $s->delivery_zone_name
            ? "\nTotal: ".number_format($total, 2, '.', '')." {$currency}"
            : "\nTotal before delivery fee: ".number_format($subtotal, 2, '.', '')." {$currency}";

        return "Please confirm your order:\n".implode("\n", $lines)."\nSubtotal: ".number_format($subtotal, 2, '.', '')." {$currency}\n{$deliveryLine}{$totalLine}\nFulfilment: {$mode}{$addressLine}\nReply YES to place this order or NO to cancel.";
    }

    private function confirmOrder(Conversation $c,CommerceOrderSession $s,string $m): string
    {
        $a=strtoupper(trim($m));
        if(in_array($a,['NO','N','CANCEL','NAHI','NAHIN','NAHI CHAHIYE','نہیں'],true)) { $s->forceFill(['state'=>'cancelled'])->save(); return 'Your order was not placed. Send “order” whenever you are ready.'; }
        if(!in_array($a,['YES','Y','CONFIRM','HAAN','HAN','JI','JEE','ہاں','جی'],true)) return 'Please reply YES to place the order or NO to cancel.';
        if (app(TenantContext::class)->tenant()->business_type === 'restaurant') {
            $availabilityMessage = $this->restaurantOrderingAvailabilityMessage();
            if ($availabilityMessage !== null) {
                return $availabilityMessage;
            }
        }
        if($s->order_id && ($existing=Order::query()->find($s->order_id))) { $s->forceFill(['state'=>'completed'])->save(); return 'Your order is already recorded. Order number: '.$existing->order_number.'.'; }
        $items=CommerceOrderSessionItem::query()->where('session_id',$s->id)->get();
        if($items->isEmpty()) { $s->forceFill(['state'=>'awaiting_product'])->save(); return 'Your cart is empty. Please add a product before confirming.'; }
        $locked=[];
        foreach($items as $item) {
            $p=Product::query()->where('active',true)->lockForUpdate()->find($item->product_id);
            if (! $p) {
                return 'Sorry, a product in your cart is no longer available. Please cancel or restart your order.';
            }
            $expectedBasePrice = $p->price_amount;
            $activeVariants = collect($p->variants ?? [])->filter(fn (array $variant): bool => (bool) ($variant['active'] ?? false));
            if (empty($item->selected_variant) && $activeVariants->isNotEmpty()) {
                return 'Product options changed after the item was added. Your order was not placed; please restart and choose an available option.';
            }
            if (! empty($item->selected_variant)) {
                $selectedVariant = $item->selected_variant;
                $currentVariant = collect($p->variants ?? [])->first(fn (array $variant): bool =>
                    ($variant['id'] ?? null) === ($selectedVariant['id'] ?? null) && (bool) ($variant['active'] ?? false)
                );
                if (! $currentVariant
                    || ($currentVariant['name'] ?? null) !== ($selectedVariant['name'] ?? null)
                    || number_format((float) ($currentVariant['price_amount'] ?? 0), 2, '.', '') !== number_format((float) ($selectedVariant['price_amount'] ?? 0), 2, '.', '')) {
                    return 'A selected product option is no longer available or its price changed. Your order was not placed; please restart and review the current options.';
                }
                $expectedBasePrice = $currentVariant['price_amount'];
                $variantTracksInventory = $this->variantTracksInventory($currentVariant, $p);
                $availableStock = $variantTracksInventory
                    ? (int) ($currentVariant['stock_quantity'] ?? 0)
                    : (int) ($p->stock_quantity ?? 0);
                if (($variantTracksInventory || $p->track_inventory) && $availableStock < (int) $item->quantity) {
                    return 'Sorry, the selected product option is no longer in stock in the requested quantity. Please review your cart.';
                }
            } elseif ($p->track_inventory && (int) $p->stock_quantity < (int) $item->quantity) {
                return 'Sorry, a product in your cart is no longer in stock in the requested quantity. Please cancel or restart your order.';
            }
            if ($item->unit_price_snapshot !== null && (float) $item->unit_price_snapshot !== (float) $expectedBasePrice) {
                return 'The price of '.$p->name.' changed after it was added. Your order was not placed; please restart and review the current price.';
            }
            foreach ($item->selected_modifiers ?? [] as $selectedModifier) {
                $stillAvailable = $this->modifierOptionIsCurrent($p, $selectedModifier);
                if (! $stillAvailable) {
                    return 'A menu add-on or its price changed after it was selected. Your order was not placed; please restart and review the current menu.';
                }
            }
            $locked[] = [$item, $p];
        }
        $currency = $locked[0][1]->currency;
        $subtotal = 0.0;
        foreach ($locked as [$item, $product]) {
            if ($product->currency !== $currency) {
                return 'Your cart contains different currencies. Please restart your order.';
            }
            $subtotal += $this->modifierUnitPrice($product, $item->selected_modifiers ?? [], $item->unit_price_snapshot) * (int) $item->quantity;
        }

        $shippingFee = (float) ($s->shipping_fee_snapshot ?? 0);
        if (($s->fulfillment_type ?? 'delivery') === 'delivery' && $s->delivery_zone_name) {
            $zones = collect((app(TenantContext::class)->tenant()->settings ?? [])['delivery_zones'] ?? []);
            $currentZone = $zones->first(fn (array $zone): bool => ($zone['name'] ?? null) === $s->delivery_zone_name && (bool) ($zone['active'] ?? false));
            $addressStillMatches = $currentZone && collect($currentZone['match_terms'] ?? [])->contains(
                fn (string $term): bool => trim($term) !== '' && mb_stripos((string) $s->shipping_address, $term) !== false,
            );
            if (! $currentZone || ! $addressStillMatches || (float) ($currentZone['fee_amount'] ?? 0) !== $shippingFee) {
                return 'The delivery area or fee changed after you reviewed it. Please send your delivery address again for an updated quote.';
            }
            if ($subtotal < (float) ($currentZone['minimum_order_amount'] ?? 0)) {
                return 'The minimum order for '.$s->delivery_zone_name.' has changed. Please add items and review the order again.';
            }
        }

        $total = $subtotal + $shippingFee;
        $customer = $c->customer()->firstOrFail();
        $subtotalAmount = number_format($subtotal, 2, '.', '');
        $shippingAmount = number_format($shippingFee, 2, '.', '');
        $amount = number_format($total, 2, '.', '');
        $placedAt = now();
        $preparationMinutes = app(TenantContext::class)->tenant()->business_type === 'restaurant'
            ? collect($locked)->map(fn (array $entry): ?int => $entry[1]->preparation_minutes)->filter()->max()
            : null;
        $estimatedReadyAt = $preparationMinutes ? $placedAt->copy()->addMinutes((int) $preparationMinutes) : null;
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'order_number' => 'JWA-'.now()->format('ymd').'-'.strtoupper(Str::random(6)),
            'status' => 'pending',
            'subtotal_amount' => $subtotalAmount,
            'shipping_amount' => $shippingAmount,
            'total_amount' => $amount,
            'currency' => $currency,
            'customer_name' => $customer->display_name,
            'customer_phone' => $customer->whatsapp_wa_id,
            'shipping_address' => $s->shipping_address,
            'fulfillment_type' => $s->fulfillment_type ?? 'delivery',
            'delivery_zone_name' => $s->delivery_zone_name,
            'delivery_fee_pending' => (bool) $s->delivery_fee_pending,
            'placed_at' => $placedAt,
            'estimated_ready_at' => $estimatedReadyAt,
        ]);
        foreach($locked as [$item,$p]) {
            $selectedModifiers = $item->selected_modifiers ?? [];
            $unitPrice = $this->modifierUnitPrice($p, $selectedModifiers, $item->unit_price_snapshot);
            $line = number_format($unitPrice * (int) $item->quantity, 2, '.', '');
            $orderItem = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $p->id,
                'product_name' => $p->name,
                'sku' => $p->sku,
                'variant_snapshot' => $item->selected_variant ?? [],
                'quantity' => (int) $item->quantity,
                'unit_price' => number_format($unitPrice, 2, '.', ''),
                'base_unit_price' => $item->unit_price_snapshot ?? $p->price_amount,
                'line_total' => $line,
                'inventory_deducted' => $p->track_inventory || (! empty($item->selected_variant) && (bool) ($item->selected_variant['track_inventory'] ?? false)),
                'modifiers_snapshot' => $selectedModifiers,
                'preparation_minutes_snapshot' => $p->preparation_minutes,
            ]);
            if (! empty($item->selected_variant)) {
                $variantSnapshot = $item->selected_variant;
                $variantTracksInventory = (bool) ($variantSnapshot['track_inventory'] ?? false);
                if ($variantTracksInventory) {
                    $variants = collect($p->variants ?? [])->map(function (array $variant) use ($variantSnapshot, $item): array {
                        if (($variant['id'] ?? null) === ($variantSnapshot['id'] ?? null)) {
                            $variant['stock_quantity'] = max(0, (int) ($variant['stock_quantity'] ?? 0) - (int) $item->quantity);
                        }
                        return $variant;
                    })->values()->all();
                    $p->forceFill(['variants' => $variants])->save();
                } elseif ($p->track_inventory) {
                    $p->decrement('stock_quantity', (int) $item->quantity);
                }
            } elseif ($p->track_inventory) {
                $p->decrement('stock_quantity', (int) $item->quantity);
            }

            $tracksVariant = ! empty($item->selected_variant['id']) && (bool) ($item->selected_variant['track_inventory'] ?? false);
            $tracksParent = $p->track_inventory && ! $tracksVariant;
            if ($tracksVariant || $tracksParent) {
                $quantity = (int) $item->quantity;
                $after = $tracksVariant
                    ? (int) collect($p->fresh()->variants ?? [])->firstWhere('id', $item->selected_variant['id'])['stock_quantity']
                    : (int) $p->fresh()->stock_quantity;
                InventoryMovement::query()->create([
                    'product_id' => $p->id,
                    'order_id' => $order->id,
                    'order_item_id' => $orderItem->id,
                    'movement_type' => 'order_deduction',
                    'variant_id' => $tracksVariant ? (string) $item->selected_variant['id'] : null,
                    'quantity_delta' => -$quantity,
                    'stock_before' => $after + $quantity,
                    'stock_after' => $after,
                    'reason' => 'Stock reserved when order was placed.',
                ]);
            }
        }
        $s->forceFill(['state'=>'completed','order_id'=>$order->id])->save();

        DB::afterCommit(function () use ($order): void {
            app(OrderActivityNotificationService::class)->notifyBusinessTeam(
                Order::query()->findOrFail($order->id),
                'placed',
            );
        });

        return 'Thank you! Your order has been placed. Order number: '.$order->order_number.'.'.($preparationMinutes ? ' Estimated kitchen preparation time is about '.(int) $preparationMinutes.' minutes based on the longest menu-item estimate; this is an estimate, not a guarantee.' : '').' The business will contact you to confirm delivery and payment. No payment has been collected.';
    }

    private function restaurantOrderingAvailabilityMessage(): ?string
    {
        $tenant = app(TenantContext::class)->tenant();
        $now = CarbonImmutable::now($tenant->timezone ?: 'UTC');
        $date = $now->startOfDay();
        $holidays = BusinessHoliday::query()
            ->where(function ($query) use ($now): void {
                $query->whereDate('date', $now->toDateString())
                    ->orWhere(fn ($recurring) => $recurring->where('recurs_annually', true)->whereMonth('date', $now->month)->whereDay('date', $now->day));
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($holidays->contains(fn (BusinessHoliday $holiday): bool => $holiday->is_closed)) {
            $names = $holidays->where('is_closed', true)->pluck('name')->filter()->unique()->implode(', ');
            return 'Sorry, the restaurant is closed today'.($names !== '' ? ' for '.$names : '').'. Please order during our published opening hours.';
        }

        $specialHours = $holidays->filter(fn (BusinessHoliday $holiday): bool => ! $holiday->is_closed && $holiday->opens_at && $holiday->closes_at);
        if ($specialHours->isNotEmpty()) {
            $calendar = app(BusinessHoursCalendar::class);
            $windows = $specialHours->map(fn (BusinessHoliday $holiday): array => $calendar->window($date, (string) $holiday->opens_at, (string) $holiday->closes_at))->all();
        } else {
            $windows = app(BusinessHoursCalendar::class)->windowsForDate($date);
        }

        if ($windows === []) {
            if (! BusinessHour::query()->exists()) {
                return 'Restaurant ordering hours have not been configured for today yet. Please contact the restaurant team.';
            }
            return 'Sorry, the restaurant is closed today. Please order during our published opening hours.';
        }

        $currentlyOpen = collect($windows)->contains(fn (array $window): bool => $now->greaterThanOrEqualTo($window['opens_at']) && $now->lessThan($window['closes_at']));
        if (! $currentlyOpen) {
            $hoursText = collect($windows)->map(function (array $window): string {
                $nextDay = $window['opens_at']->toDateString() !== $window['closes_at']->toDateString();
                return $window['opens_at']->format('H:i').'–'.$window['closes_at']->format('H:i').($nextDay ? ' (+1 day)' : '');
            })->implode(', ');

            return 'The restaurant is currently closed for orders. Today’s ordering hours are '.$hoursText.' ('.$now->timezoneName.').';
        }

        return null;
    }

    private function latestCustomerOrderStatus(Conversation $conversation): string
    {
        $order = Order::query()
            ->where('customer_id', $conversation->customer_id)
            ->orderByDesc('placed_at')
            ->orderByDesc('created_at')
            ->first();

        if (! $order) {
            return 'I could not find an order for this WhatsApp number yet. Send “order” to place one, or contact the business team for help.';
        }

        $status = match ($order->status) {
            'pending' => 'received and awaiting business confirmation',
            'confirmed' => 'confirmed by the business',
            'processing' => 'being prepared',
            'ready' => 'ready for pickup or dispatch',
            'shipped' => 'out for delivery',
            'fulfilled', 'completed' => 'completed',
            'cancelled' => 'cancelled',
            default => 'currently marked as '.$order->status,
        };

        return 'Your latest order '.$order->order_number.' is '.$status.'. If you need more details, reply to this message and the business team can assist.';
    }

    private function cancelLatestCustomerOrder(Conversation $conversation): string
    {
        $order = Order::query()
            ->where('customer_id', $conversation->customer_id)
            ->whereIn('status', ['pending', 'confirmed', 'processing'])
            ->orderByDesc('placed_at')
            ->orderByDesc('created_at')
            ->lockForUpdate()
            ->first();

        if (! $order) {
            return 'There is no recent order eligible for cancellation. Please contact the business team if you need help.';
        }

        if ($order->stock_released_at === null) {
            $items = $order->items()->orderBy('id')->lockForUpdate()->get();
            $productIds = $items
                ->filter(fn (OrderItem $item): bool => $item->inventory_deducted)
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
            $inventoryProblem = null;

            foreach ($items as $item) {
                if (! $item->inventory_deducted) {
                    continue;
                }

                $product = $item->product_id ? $products->get($item->product_id) : null;
                if (! $product) {
                    $inventoryProblem = 'The original product stock record for '.$item->product_name.' is missing.';
                    break;
                }

                $variantSnapshot = $item->variant_snapshot ?? [];
                $variantId = ! empty($variantSnapshot['id']) && (bool) ($variantSnapshot['track_inventory'] ?? false)
                    ? (string) $variantSnapshot['id']
                    : null;

                if ($variantId !== null) {
                    $variantRows = collect($product->variants ?? [])->values()->all();
                    $index = collect($variantRows)->search(fn (array $variant): bool => (string) ($variant['id'] ?? '') === $variantId);
                    if ($index === false) {
                        $inventoryProblem = 'The original stock option for '.$item->product_name.' is missing.';
                        break;
                    }

                    $before = (int) ($variantRows[$index]['stock_quantity'] ?? 0);
                    $after = $before + (int) $item->quantity;
                    if ($after > 100000000) {
                        $inventoryProblem = 'Restoring '.$item->product_name.' would exceed the supported stock limit.';
                        break;
                    }

                    $variantRows[$index]['stock_quantity'] = $after;
                    // Carry planned changes forward when multiple order lines reference the same product.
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
                        $inventoryProblem = 'Restoring '.$item->product_name.' would exceed the supported stock limit.';
                        break;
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

            if ($inventoryProblem !== null) {
                ConversationNote::query()->create([
                    'conversation_id' => $conversation->id,
                    'created_by_user_id' => null,
                    'body' => 'Customer requested order cancellation for '.$order->order_number.'. Automatic cancellation was blocked because inventory could not be restored safely: '.$inventoryProblem.' Staff must review the order and stock ledger. No cancellation or stock changes were made.',
                ]);
                $conversation->forceFill([
                    'automation_state' => 'WAITING_FOR_STAFF',
                    'handover_requested_at' => now(),
                    'handover_reason' => 'Order cancellation requires inventory reconciliation',
                ])->save();
                app(ConversationNotificationService::class)->handover($conversation->id);

                return 'I have sent your cancellation request to the business team for review because the original inventory record needs checking. Your order has not been cancelled and no stock changes were made yet.';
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
                    'reason' => 'Stock released after customer order cancellation.',
                ]);
            }
        }

        $order->forceFill(['status' => 'cancelled', 'stock_released_at' => $order->stock_released_at ?? now()])->save();

        DB::afterCommit(function () use ($order): void {
            app(OrderActivityNotificationService::class)->notifyBusinessTeam(
                Order::query()->findOrFail($order->id),
                'cancelled',
            );
        });

        return 'Your order '.$order->order_number.' has been cancelled. Any reserved inventory has been released. Please contact the business team if you need further assistance.';
    }

    private function variantTracksInventory(array $variant, Product $product): bool
    {
        // Only an explicit variant-level setting owns separate stock. Legacy variants inherit parent stock.
        return array_key_exists('track_inventory', $variant) && (bool) $variant['track_inventory'];
    }

    private function variantHasAvailableStock(array $variant, Product $product): bool
    {
        if (! $this->variantTracksInventory($variant, $product)) {
            return ! $product->track_inventory || (int) $product->stock_quantity > 0;
        }

        return (int) ($variant['stock_quantity'] ?? 0) > 0;
    }

    private function productHasAvailableStock(Product $product): bool
    {
        $variants = collect($product->variants ?? [])->filter(fn (array $variant): bool =>
            (bool) ($variant['active'] ?? false) && $this->variantHasAvailableStock($variant, $product)
        );

        if ($variants->isNotEmpty()) {
            return true;
        }

        if (! empty($product->variants)) {
            return false;
        }

        return ! $product->track_inventory || (int) $product->stock_quantity > 0;
    }

    private function modifierPrompt(Product $product): string
    {
        $hasGroups = collect($product->modifiers ?? [])->contains(fn (array $modifier): bool => isset($modifier['options']));
        if (! $hasGroups) {
            $lines = ['Choose optional add-ons for '.$product->name.':'];
            foreach ($product->modifiers ?? [] as $index => $modifier) {
                $extra = number_format((float) ($modifier['price_delta'] ?? 0), 2, '.', '');
                $lines[] = ($index + 1).'. '.$modifier['name'].' (+'.$extra.' '.$product->currency.')';
            }
            $lines[] = 'Reply with option numbers separated by commas (for example 1,2), or NONE for no add-ons.';

            return implode("\n", $lines);
        }

        $lines = ['Choose options for '.$product->name.':'];
        foreach ($product->modifiers ?? [] as $groupIndex => $group) {
            $options = isset($group['options']) ? $group['options'] : [['name' => $group['name'], 'price_delta' => $group['price_delta'] ?? '0.00']];
            $minimum = isset($group['options']) ? (int) ($group['min_select'] ?? ((bool) ($group['required'] ?? false) ? 1 : 0)) : 0;
            $maximum = isset($group['options']) ? (int) ($group['max_select'] ?? 1) : 1;
            $lines[] = ($groupIndex + 1).'. '.$group['name'].' (choose '.$minimum.'-'.$maximum.')';
            foreach ($options as $optionIndex => $option) {
                $extra = number_format((float) ($option['price_delta'] ?? 0), 2, '.', '');
                $lines[] = '   '.($groupIndex + 1).'.'.($optionIndex + 1).' '.$option['name'].' (+'.$extra.' '.$product->currency.')';
            }
        }
        $lines[] = 'Reply with group.option choices separated by commas (example 1.2,2.1), or NONE if all groups are optional.';

        return implode("\n", $lines);
    }

    private function modifierOptionIsCurrent(Product $product, array $selectedModifier): bool
    {
        foreach ($product->modifiers ?? [] as $modifier) {
            if (isset($modifier['options'])) {
                if (($modifier['name'] ?? null) !== ($selectedModifier['group_name'] ?? null)) {
                    continue;
                }
                foreach ($modifier['options'] as $option) {
                    if (($option['name'] ?? null) === ($selectedModifier['name'] ?? null)
                        && number_format((float) ($option['price_delta'] ?? 0), 2, '.', '') === number_format((float) ($selectedModifier['price_delta'] ?? 0), 2, '.', '')) {
                        return true;
                    }
                }
            } elseif (($modifier['name'] ?? null) === ($selectedModifier['name'] ?? null)
                && number_format((float) ($modifier['price_delta'] ?? 0), 2, '.', '') === number_format((float) ($selectedModifier['price_delta'] ?? 0), 2, '.', '')) {
                return true;
            }
        }

        return false;
    }

    private function modifierUnitPrice(Product $product, array $selectedModifiers, ?string $basePrice = null): float
    {
        $base = (float) ($basePrice ?? $product->price_amount);
        $extras = collect($selectedModifiers)->sum(fn (array $modifier): float => (float) ($modifier['price_delta'] ?? 0));

        return round($base + $extras, 2);
    }

    private function cartSummary(CommerceOrderSession $s): string
    {
        return CommerceOrderSessionItem::query()->with('product')->where('session_id', $s->id)->get()
            ->sortBy(fn (CommerceOrderSessionItem $item) => $item->product?->name ?? '')
            ->values()
            ->map(function ($item, int $index): string {
                $modifierNames = collect($item->selected_modifiers ?? [])->map(fn (array $modifier): string =>
                    (! empty($modifier['group_name']) ? $modifier['group_name'].': ' : '').($modifier['name'] ?? '')
                )->filter()->implode(', ');
                $variantName = $item->selected_variant['name'] ?? null;
                $label = ($item->product?->name ?? 'Unavailable product').($variantName ? ' — '.$variantName : '').' x '.$item->quantity.($modifierNames !== '' ? ' ('.$modifierNames.')' : '');

                return ($index + 1).'. '.$label;
            })->implode('; ');
    }
    private function choiceIndex(string $m,int $count): ?int { if(!ctype_digit(trim($m))) return null; $n=(int)trim($m); return $n>=1&&$n<=$count?$n-1:null; }
    private function remember(CommerceOrderSession $s,string $id,string $reply,?string $state=null): string
    {
        $v=['last_inbound_message_id'=>$id,'last_reply'=>$reply]; if($state!==null)$v['state']=$state;
        $s->forceFill($v)->save(); return $reply;
    }
}
