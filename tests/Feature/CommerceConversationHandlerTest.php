<?php

namespace Tests\Feature;

use App\Models\BusinessHour;
use App\Models\BusinessHoliday;
use App\Models\CommerceOrderSession;
use App\Models\ConversationNote;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use App\Models\User;
use App\Notifications\OrderActivityNotification;
use App\Services\Commerce\OrderActivityNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use App\Services\Messaging\ConversationNotificationService;
use App\Services\Commerce\CommerceConversationHandler;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class CommerceConversationHandlerTest extends TestCase
{
    use RefreshDatabase;

    public function test_retail_customer_can_place_a_stock_tracked_order_and_duplicate_delivery_is_idempotent(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-order-flow');

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);
            return [
                $handler->handle($conversation, 'order', 'wamid-order-start'),
                $handler->handle($conversation, '1', 'wamid-order-product'),
                $handler->handle($conversation, '2', 'wamid-order-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-order-done'),
                $handler->handle($conversation, 'House 12, Street 4, Karachi', 'wamid-order-address'),
                $handler->handle($conversation, 'YES', 'wamid-order-confirm'),
                $handler->handle($conversation, 'YES', 'wamid-order-confirm'),
            ];
        });

        $this->assertStringContainsString('Available products:', $replies[0]);
        $this->assertStringContainsString('How many', $replies[1]);
        $this->assertStringContainsString('DONE', $replies[2]);
        $this->assertStringContainsString('delivery address', $replies[3]);
        $this->assertStringContainsString('Reply YES', $replies[4]);
        $this->assertStringContainsString('order has been placed', $replies[5]);
        $this->assertSame($replies[5], $replies[6]);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('orders', [
            'tenant_id' => $tenant->id,
            'status' => 'pending',
            'total_amount' => '2000.00',
        ]);
        $storedOrder = TenantContext::runForTenant($tenant->id, fn () => Order::query()->firstOrFail());
        $this->assertSame('House 12, Street 4, Karachi', $storedOrder->shipping_address);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id, 'stock_quantity' => 8]);
        $this->assertDatabaseHas('order_items', [
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'inventory_deducted' => true,
        ]);
        $session = TenantContext::runForTenant($tenant->id, fn () => CommerceOrderSession::query()->firstOrFail());
        $this->assertSame('completed', $session->state);
        $this->assertNotNull($session->order_id);
    }

    public function test_internal_junction_workspace_can_process_a_retail_whatsapp_order(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('junction-internal-commerce');
        $tenant->forceFill([
            'is_internal' => true,
            'internal_key' => 'junction-systems',
            'name' => 'Junction Systems',
        ])->save();

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-junction-order-start'),
                $handler->handle($conversation, '1', 'wamid-junction-order-product'),
                $handler->handle($conversation, '2', 'wamid-junction-order-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-junction-order-done'),
                $handler->handle($conversation, 'House 12, Karachi', 'wamid-junction-order-address'),
                $handler->handle($conversation, 'YES', 'wamid-junction-order-confirm'),
            ];
        });

        $this->assertStringContainsString('order has been placed', strtolower($replies[5]));
        $this->assertDatabaseHas('orders', [
            'tenant_id' => $tenant->id,
            'customer_id' => $conversation->customer_id,
            'status' => 'pending',
            'total_amount' => '2000.00',
        ]);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => 8,
        ]);
    }

    public function test_customer_order_change_request_is_handed_to_staff_without_mutating_order_or_stock(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-order-change-handover');
        $order = TenantContext::runForTenant($tenant->id, function () use ($conversation): Order {
            return Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-CHANGE-001',
                'status' => 'confirmed',
                'subtotal_amount' => '2000.00',
                'total_amount' => '2000.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
        });

        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'Please change my order and add one more item', 'wamid-order-change-request'));

        $this->assertStringContainsString('forwarded your order change request', strtolower($reply));
        $this->assertStringContainsString('no changes have been made', strtolower($reply));
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'handover_reason' => 'Customer order change request — staff review required',
        ]);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->where('conversation_id', $conversation->id)->firstOrFail());
        $this->assertStringContainsString('JWA-CHANGE-001', $note->body);
        $this->assertStringContainsString('No order, stock or payment changes were made automatically', $note->body);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'tenant_id' => $tenant->id,
            'status' => 'confirmed',
            'total_amount' => '2000.00',
        ]);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => 10,
        ]);
    }

    public function test_customer_can_add_multiple_products_to_one_cart_and_stock_is_deducted(): void
    {
        [$tenant,$conversation,$first]=$this->retailConversation('commerce-multi-cart');
        $second=TenantContext::runForTenant($tenant->id,fn()=>Product::query()->create([
            'sku'=>'SKU-SECOND','name'=>'Zulu Second Product','price_amount'=>'500.00','currency'=>'PKR',
            'track_inventory'=>true,'stock_quantity'=>5,'active'=>true,
        ]));
        $replies=TenantContext::runForTenant($tenant->id,function() use($conversation): array {
            $h=app(CommerceConversationHandler::class);
            return [
                $h->handle($conversation,'order','wamid-multi-start'),
                $h->handle($conversation,'1','wamid-multi-p1'),
                $h->handle($conversation,'2','wamid-multi-q1'),
                $h->handle($conversation,'2','wamid-multi-p2'),
                $h->handle($conversation,'3','wamid-multi-q2'),
                $h->handle($conversation,'DONE','wamid-multi-done'),
                $h->handle($conversation,'House 20, Karachi','wamid-multi-address'),
                $h->handle($conversation,'YES','wamid-multi-confirm'),
            ];
        });
        $this->assertStringContainsString('Added Test Product x 2',$replies[2]);
        $this->assertStringContainsString('Added Zulu Second Product x 3',$replies[4]);
        $this->assertStringContainsString('Subtotal: 3500.00 PKR',$replies[6]);
        $this->assertStringContainsString('order has been placed',$replies[7]);
        $this->assertDatabaseCount('orders',1);
        $this->assertDatabaseCount('order_items',2);
        $this->assertDatabaseHas('products',['id'=>$first->id,'stock_quantity'=>8]);
        $this->assertDatabaseHas('products',['id'=>$second->id,'stock_quantity'=>2]);
        $this->assertDatabaseHas('orders',['tenant_id'=>$tenant->id,'subtotal_amount'=>'3500.00']);
    }

    public function test_customer_can_remove_a_cart_line_before_confirming_the_order(): void
    {
        [$tenant, $conversation, $first] = $this->retailConversation('commerce-remove-cart-line');
        $second = TenantContext::runForTenant($tenant->id, fn () => Product::query()->create([
            'sku' => 'SKU-REMOVE-SECOND',
            'name' => 'Zulu Second Product',
            'price_amount' => '500.00',
            'currency' => 'PKR',
            'track_inventory' => true,
            'stock_quantity' => 5,
            'active' => true,
        ]));

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-remove-cart-start'),
                $handler->handle($conversation, '1', 'wamid-remove-cart-first'),
                $handler->handle($conversation, '2', 'wamid-remove-cart-first-qty'),
                $handler->handle($conversation, '2', 'wamid-remove-cart-second'),
                $handler->handle($conversation, '1', 'wamid-remove-cart-second-qty'),
                $handler->handle($conversation, 'REMOVE 1', 'wamid-remove-cart-remove'),
                $handler->handle($conversation, 'DONE', 'wamid-remove-cart-done'),
                $handler->handle($conversation, 'House 30, Karachi', 'wamid-remove-cart-address'),
                $handler->handle($conversation, 'YES', 'wamid-remove-cart-confirm'),
            ];
        });

        $this->assertStringContainsString('Removed Test Product', $replies[5]);
        $this->assertStringContainsString('1. Zulu Second Product x 1', $replies[5]);
        $this->assertStringContainsString('Subtotal: 500.00 PKR', $replies[7]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[8]));
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseHas('order_items', ['tenant_id' => $tenant->id, 'product_id' => $second->id, 'quantity' => 1]);
        $this->assertDatabaseHas('products', ['id' => $first->id, 'stock_quantity' => 10]);
        $this->assertDatabaseHas('products', ['id' => $second->id, 'stock_quantity' => 4]);
    }

    public function test_customer_can_update_a_cart_line_quantity_before_confirmation(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-update-cart-quantity');

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-update-cart-start'),
                $handler->handle($conversation, '1', 'wamid-update-cart-product'),
                $handler->handle($conversation, '2', 'wamid-update-cart-quantity'),
                $handler->handle($conversation, 'UPDATE 1 4', 'wamid-update-cart-edit'),
                $handler->handle($conversation, 'DONE', 'wamid-update-cart-done'),
                $handler->handle($conversation, 'House 44, Karachi', 'wamid-update-cart-address'),
                $handler->handle($conversation, 'YES', 'wamid-update-cart-confirm'),
            ];
        });

        $this->assertStringContainsString('Updated Test Product quantity to 4', $replies[3]);
        $this->assertStringContainsString('Test Product x 4', $replies[3]);
        $this->assertStringContainsString('Subtotal: 4000.00 PKR', $replies[5]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[6]));
        $this->assertDatabaseHas('order_items', [
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'quantity' => 4,
        ]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 6]);
    }

    public function test_cart_quantity_update_rejects_stock_overflow_without_changing_existing_quantity(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-update-cart-stock-guard');

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-update-stock-start'),
                $handler->handle($conversation, '1', 'wamid-update-stock-product'),
                $handler->handle($conversation, '2', 'wamid-update-stock-quantity'),
                $handler->handle($conversation, 'UPDATE 1 11', 'wamid-update-stock-overflow'),
            ];
        });

        $this->assertStringContainsString('Only 10 unit(s) are currently available', $replies[3]);
        $this->assertStringContainsString('quantity remains 2', $replies[3]);
        $this->assertDatabaseHas('commerce_order_session_items', [
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
    }

    public function test_customer_can_add_the_same_product_with_different_modifier_configurations(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('restaurant-same-product-multiple-configs', 'restaurant');
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'name' => 'Chicken Burger',
            'modifiers' => [
                ['name' => 'Extra cheese', 'price_delta' => '150.00'],
                ['name' => 'Extra sauce', 'price_delta' => '50.00'],
            ],
        ])->save());

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-multi-config-start'),
                $handler->handle($conversation, '1', 'wamid-multi-config-product-one'),
                $handler->handle($conversation, '1', 'wamid-multi-config-qty-one'),
                $handler->handle($conversation, '1', 'wamid-multi-config-modifier-one'),
                $handler->handle($conversation, '1', 'wamid-multi-config-product-two'),
                $handler->handle($conversation, '1', 'wamid-multi-config-qty-two'),
                $handler->handle($conversation, '2', 'wamid-multi-config-modifier-two'),
                $handler->handle($conversation, 'DONE', 'wamid-multi-config-done'),
                $handler->handle($conversation, 'PICKUP', 'wamid-multi-config-pickup'),
                $handler->handle($conversation, 'YES', 'wamid-multi-config-confirm'),
            ];
        });

        $this->assertStringContainsString('Extra cheese', $replies[3]);
        $this->assertStringContainsString('Extra sauce', $replies[6]);
        $this->assertStringContainsString('Chicken Burger x 1 (Extra cheese)', $replies[6]);
        $this->assertStringContainsString('Chicken Burger x 1 (Extra sauce)', $replies[6]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[9]));

        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->with('items')->firstOrFail());
        $this->assertCount(2, $order->items);
        $this->assertSame('2200.00', $order->subtotal_amount);
        $this->assertSame(
            [['name' => 'Extra cheese', 'price_delta' => '150.00']],
            $order->items->firstWhere('modifiers_snapshot.0.name', 'Extra cheese')?->modifiers_snapshot,
        );
        $this->assertSame(
            [['name' => 'Extra sauce', 'price_delta' => '50.00']],
            $order->items->firstWhere('modifiers_snapshot.0.name', 'Extra sauce')?->modifiers_snapshot,
        );
    }

    public function test_delivery_zone_fee_and_minimum_are_included_in_customer_quote_and_order_snapshot(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-delivery-zone-quote');
        $tenant->forceFill(['settings' => ['delivery_zones' => [[
            'name' => 'North Nazimabad',
            'match_terms' => ['North Nazimabad'],
            'fee_amount' => '180.00',
            'minimum_order_amount' => '1200.00',
            'active' => true,
        ]]]])->save();

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-zone-order-start'),
                $handler->handle($conversation, '1', 'wamid-zone-order-product'),
                $handler->handle($conversation, '2', 'wamid-zone-order-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-zone-order-done'),
                $handler->handle($conversation, 'House 22, North Nazimabad, Karachi', 'wamid-zone-order-address'),
                $handler->handle($conversation, 'YES', 'wamid-zone-order-confirm'),
            ];
        });

        $this->assertStringContainsString('Delivery area: North Nazimabad', $replies[4]);
        $this->assertStringContainsString('Delivery fee: 180.00 PKR', $replies[4]);
        $this->assertStringContainsString('Total: 2180.00 PKR', $replies[4]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[5]));
        $this->assertDatabaseHas('orders', [
            'tenant_id' => $tenant->id,
            'subtotal_amount' => '2000.00',
            'shipping_amount' => '180.00',
            'total_amount' => '2180.00',
            'delivery_zone_name' => 'North Nazimabad',
            'delivery_fee_pending' => false,
        ]);
    }

    public function test_restaurant_customer_can_switch_to_pickup_when_delivery_area_does_not_cover_address(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-zone-pickup-fallback', 'restaurant');
        $tenant->forceFill(['settings' => ['delivery_zones' => [[
            'name' => 'North Nazimabad',
            'match_terms' => ['North Nazimabad'],
            'fee_amount' => '180.00',
            'minimum_order_amount' => '0.00',
            'active' => true,
        ]]]])->save();

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-zone-pickup-start'),
                $handler->handle($conversation, '1', 'wamid-zone-pickup-product'),
                $handler->handle($conversation, '1', 'wamid-zone-pickup-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-zone-pickup-done'),
                $handler->handle($conversation, 'DELIVERY', 'wamid-zone-pickup-delivery'),
                $handler->handle($conversation, 'House 9, Clifton, Karachi', 'wamid-zone-pickup-outside'),
                $handler->handle($conversation, 'PICKUP', 'wamid-zone-pickup-switch'),
                $handler->handle($conversation, 'YES', 'wamid-zone-pickup-confirm'),
            ];
        });

        $this->assertStringContainsString('does not match our configured delivery areas', strtolower($replies[5]));
        $this->assertStringContainsString('Fulfilment: Pickup', $replies[6]);
        $this->assertStringContainsString('Delivery fee: 0.00 PKR', $replies[6]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[7]));
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->firstOrFail());
        $this->assertSame('pickup', $order->fulfillment_type);
        $this->assertFalse($order->delivery_fee_pending);
        $this->assertSame('0.00', $order->shipping_amount);
    }

    public function test_delivery_quote_is_rejected_if_area_or_fee_changes_before_customer_confirms(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-delivery-zone-stale-quote');
        $zone = [
            'name' => 'North Nazimabad',
            'match_terms' => ['North Nazimabad'],
            'fee_amount' => '180.00',
            'minimum_order_amount' => '0.00',
            'active' => true,
        ];
        $tenant->forceFill(['settings' => ['delivery_zones' => [$zone]]])->save();

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $handler = app(CommerceConversationHandler::class);
            $handler->handle($conversation, 'order', 'wamid-stale-zone-start');
            $handler->handle($conversation, '1', 'wamid-stale-zone-product');
            $handler->handle($conversation, '1', 'wamid-stale-zone-quantity');
            $handler->handle($conversation, 'DONE', 'wamid-stale-zone-done');
            $handler->handle($conversation, 'House 4, North Nazimabad, Karachi', 'wamid-stale-zone-address');
        });

        $tenant->forceFill(['settings' => ['delivery_zones' => [[...$zone, 'fee_amount' => '250.00']]]])->save();

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'YES', 'wamid-stale-zone-confirm'));

        $this->assertStringContainsString('delivery area or fee changed', strtolower($reply));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['tenant_id' => $tenant->id, 'stock_quantity' => 10]);
    }

    public function test_delivery_zone_rejects_out_of_area_address_and_enforces_minimum_order(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-delivery-zone-guard');
        $tenant->forceFill(['settings' => ['delivery_zones' => [[
            'name' => 'North Nazimabad',
            'match_terms' => ['North Nazimabad'],
            'fee_amount' => '180.00',
            'minimum_order_amount' => '1200.00',
            'active' => true,
        ]]]])->save();

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-zone-guard-start'),
                $handler->handle($conversation, '1', 'wamid-zone-guard-product'),
                $handler->handle($conversation, '1', 'wamid-zone-guard-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-zone-guard-done'),
                $handler->handle($conversation, 'House 10, Clifton, Karachi', 'wamid-zone-guard-outside'),
                $handler->handle($conversation, 'House 10, North Nazimabad, Karachi', 'wamid-zone-guard-minimum'),
                $handler->handle($conversation, 'BACK', 'wamid-zone-guard-back'),
            ];
        });

        $this->assertStringContainsString('does not match our configured delivery areas', strtolower($replies[4]));
        $this->assertStringContainsString('minimum order of 1200.00', strtolower($replies[5]));
        $this->assertStringContainsString('Available products:', $replies[6]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('commerce_order_sessions', [
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'state' => 'awaiting_product',
        ]);
    }

    public function test_stock_is_checked_again_at_confirmation_to_prevent_overselling(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-stock-race');

        TenantContext::runForTenant($tenant->id, function () use ($conversation, $product): void {
            $handler = app(CommerceConversationHandler::class);
            $handler->handle($conversation, 'order', 'wamid-race-start');
            $handler->handle($conversation, '1', 'wamid-race-product');
            $handler->handle($conversation, '2', 'wamid-race-quantity');
            $handler->handle($conversation, 'DONE', 'wamid-race-done');
            $handler->handle($conversation, 'House 12, Street 4, Karachi', 'wamid-race-address');

            $product->refresh()->forceFill(['stock_quantity' => 1])->save();
            $reply = $handler->handle($conversation, 'YES', 'wamid-race-confirm');

            $this->assertStringContainsString('no longer in stock', strtolower($reply));
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(1, $product->fresh()->stock_quantity);
        });
    }

    public function test_roman_urdu_order_intent_and_confirmation_are_supported(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-roman-urdu');

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);
            return [
                $handler->handle($conversation, 'Mujhe order dena hai', 'wamid-roman-start'),
                $handler->handle($conversation, '1', 'wamid-roman-product'),
                $handler->handle($conversation, '1', 'wamid-roman-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-roman-done'),
                $handler->handle($conversation, 'House 9, Karachi', 'wamid-roman-address'),
                $handler->handle($conversation, 'Haan', 'wamid-roman-confirm'),
            ];
        });

        $this->assertStringContainsString('Available products:', $replies[0]);
        $this->assertStringContainsString('order has been placed', $replies[5]);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_retail_customer_can_cancel_latest_pending_order_and_inventory_is_released_once(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-customer-cancel');

        $order = TenantContext::runForTenant($tenant->id, function () use ($conversation, $product): Order {
            $order = Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-CANCEL-001',
                'status' => 'pending',
                'subtotal_amount' => '2000.00',
                'total_amount' => '2000.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 2,
                'unit_price' => '1000.00',
                'line_total' => '2000.00',
                'inventory_deducted' => true,
            ]);
            $product->decrement('stock_quantity', 2);

            return $order;
        });

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'cancel order', 'wamid-customer-cancel-1'),
                $handler->handle($conversation, 'cancel order', 'wamid-customer-cancel-2'),
            ];
        });

        $this->assertStringContainsString('JWA-CANCEL-001 has been cancelled', $replies[0]);
        $this->assertStringContainsString('no recent order eligible', strtolower($replies[1]));
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'tenant_id' => $tenant->id,
            'status' => 'cancelled',
        ]);
        $this->assertSame(10, TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->stock_quantity));
        $this->assertNotNull(TenantContext::runForTenant($tenant->id, fn () => $order->fresh()->stock_released_at));
    }

    public function test_order_activity_notifications_only_reach_active_business_admins_and_managers(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Notification Shop',
            'slug' => 'commerce-order-notification',
            'business_type' => 'retail',
        ]);

        [$admin, $manager, $staff, $order] = TenantContext::runForTenant($tenant->id, function () use ($tenant): array {
            $admin = User::query()->create(['name' => 'Admin', 'email' => 'order-admin@example.test', 'password' => 'StrongPassword123']);
            $manager = User::query()->create(['name' => 'Manager', 'email' => 'order-manager@example.test', 'password' => 'StrongPassword123']);
            $staff = User::query()->create(['name' => 'Staff', 'email' => 'order-staff@example.test', 'password' => 'StrongPassword123']);
            $tenant->users()->attach($admin->id, ['role' => 'business_admin', 'status' => 'active']);
            $tenant->users()->attach($manager->id, ['role' => 'manager', 'status' => 'active']);
            $tenant->users()->attach($staff->id, ['role' => 'staff', 'status' => 'active']);
            $order = Order::query()->create([
                'order_number' => 'JWA-NOTIFY-001',
                'status' => 'pending',
                'total_amount' => '1000.00',
                'currency' => 'PKR',
            ]);

            return [$admin, $manager, $staff, $order];
        });

        Notification::fake();
        TenantContext::runForTenant($tenant->id, fn () => app(OrderActivityNotificationService::class)
            ->notifyBusinessTeam($order, 'placed'));

        Notification::assertSentTo($admin, OrderActivityNotification::class);
        Notification::assertSentTo($manager, OrderActivityNotification::class);
        Notification::assertNotSentTo($staff, OrderActivityNotification::class);
    }

    public function test_retail_customer_can_check_their_latest_order_status_over_whatsapp(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-order-status');

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-STATUS-001',
                'status' => 'processing',
                'subtotal_amount' => '1500.00',
                'total_amount' => '1500.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'track my order', 'wamid-order-status'));

        $this->assertStringContainsString('JWA-STATUS-001', $reply);
        $this->assertStringContainsString('being prepared', $reply);
    }

    public function test_order_status_request_without_an_order_returns_a_helpful_reply(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-no-order-status');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'mera order kahan hai', 'wamid-no-order-status'));

        $this->assertStringContainsString('could not find an order', strtolower($reply));
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_flow_is_not_started_for_appointment_led_businesses(): void
    {
        foreach (['salon_beauty', 'professional_services', 'clinic'] as $businessType) {
            $tenant = Tenant::query()->create([
                'name' => 'Appointment Business',
                'slug' => 'commerce-not-applicable-'.$businessType,
                'business_type' => $businessType,
            ]);
            $conversation = TenantContext::runForTenant($tenant->id, function (): Conversation {
                $customer = Customer::query()->create(['whatsapp_wa_id' => '923001234567']);

                return Conversation::query()->create([
                    'customer_id' => $customer->id,
                    'status' => 'open',
                    'automation_state' => 'AUTO_ACTIVE',
                ]);
            });

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'order', 'wamid-not-applicable-'.$businessType));

            $this->assertNull($reply);
            TenantContext::runForTenant($tenant->id, fn () => $this->assertDatabaseCount('commerce_order_sessions', 0));
        }
    }

    public function test_customer_return_or_refund_request_is_recorded_for_staff_without_processing_payment(): void
    {
        [$tenant, $conversation] = $this->retailConversation('retail-refund-request');
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'customer_id' => $conversation->customer_id,
            'order_number' => 'RET-REFUND-001',
            'status' => 'fulfilled',
            'subtotal_amount' => '2000.00',
            'total_amount' => '2000.00',
            'currency' => 'PKR',
            'placed_at' => now(),
        ]));

        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)->handle(
            $conversation,
            'I want a refund',
            'wamid-retail-refund-request',
        ));

        $this->assertStringContainsString('sent your return or refund request', strtolower($reply));
        $this->assertStringContainsString('No refund has been processed automatically', $reply);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertStringContainsString('RET-REFUND-001', $note->body);
        $this->assertStringContainsString('Manual staff review required', $note->body);
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'tenant_id' => $tenant->id,
            'status' => 'fulfilled',
        ]);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_retail_customer_can_select_a_product_variant_and_order_uses_variant_price_snapshot(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-product-variant-order');
        $smallId = (string) \Illuminate\Support\Str::uuid();
        $largeId = (string) \Illuminate\Support\Str::uuid();
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'variants' => [
                ['id' => $smallId, 'name' => 'Small', 'price_amount' => '900.00', 'active' => true],
                ['id' => $largeId, 'name' => 'Large', 'price_amount' => '1200.00', 'active' => true],
            ],
        ])->save());

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-variant-start'),
                $handler->handle($conversation, '1', 'wamid-variant-product'),
                $handler->handle($conversation, '2', 'wamid-variant-choice'),
                $handler->handle($conversation, '2', 'wamid-variant-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-variant-done'),
                $handler->handle($conversation, 'House 12, Karachi', 'wamid-variant-address'),
                $handler->handle($conversation, 'YES', 'wamid-variant-confirm'),
            ];
        });

        $this->assertStringContainsString('1. Small — 900.00 PKR', $replies[1]);
        $this->assertStringContainsString('Large (1200.00 PKR)', $replies[2]);
        $this->assertStringContainsString('Test Product — Large x 2', $replies[5]);
        $this->assertStringContainsString('Subtotal: 2400.00 PKR', $replies[5]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[6]));

        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->with('items')->firstOrFail());
        $this->assertSame('2400.00', $order->total_amount);
        $this->assertSame('1200.00', $order->items->first()->base_unit_price);
        $this->assertSame($largeId, $order->items->first()->variant_snapshot['id']);
        $this->assertSame('Large', $order->items->first()->variant_snapshot['name']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id, 'stock_quantity' => 8]);
    }

    public function test_retail_variant_price_change_after_selection_prevents_order_confirmation(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-product-variant-stale-price');
        $variantId = (string) \Illuminate\Support\Str::uuid();
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'variants' => [['id' => $variantId, 'name' => 'Medium', 'price_amount' => '1100.00', 'active' => true]],
        ])->save());

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $handler = app(CommerceConversationHandler::class);
            $handler->handle($conversation, 'order', 'wamid-stale-variant-start');
            $handler->handle($conversation, '1', 'wamid-stale-variant-product');
            $handler->handle($conversation, '1', 'wamid-stale-variant-choice');
            $handler->handle($conversation, '1', 'wamid-stale-variant-quantity');
            $handler->handle($conversation, 'DONE', 'wamid-stale-variant-done');
            $handler->handle($conversation, 'House 12, Karachi', 'wamid-stale-variant-address');
        });

        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'variants' => [['id' => $variantId, 'name' => 'Medium', 'price_amount' => '1300.00', 'active' => true]],
        ])->save());

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'YES', 'wamid-stale-variant-confirm'));

        $this->assertStringContainsString('selected product option', strtolower($reply));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id, 'stock_quantity' => 10]);
    }

    public function test_variant_inventory_tracking_change_after_cart_selection_prevents_order_confirmation(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-product-variant-stale-inventory-mode');
        $variantId = (string) \Illuminate\Support\Str::uuid();
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'variants' => [[
                'id' => $variantId,
                'name' => 'Medium',
                'price_amount' => '1100.00',
                'active' => true,
                'track_inventory' => true,
                'stock_quantity' => 5,
            ]],
        ])->save());

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $handler = app(CommerceConversationHandler::class);
            $handler->handle($conversation, 'order', 'wamid-stale-variant-stock-mode-start');
            $handler->handle($conversation, '1', 'wamid-stale-variant-stock-mode-product');
            $handler->handle($conversation, '1', 'wamid-stale-variant-stock-mode-choice');
            $handler->handle($conversation, '2', 'wamid-stale-variant-stock-mode-quantity');
            $handler->handle($conversation, 'DONE', 'wamid-stale-variant-stock-mode-done');
            $handler->handle($conversation, 'House 12, Karachi', 'wamid-stale-variant-stock-mode-address');
        });

        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'variants' => [[
                'id' => $variantId,
                'name' => 'Medium',
                'price_amount' => '1100.00',
                'active' => true,
                'track_inventory' => false,
                'stock_quantity' => 5,
            ]],
        ])->save());

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'YES', 'wamid-stale-variant-stock-mode-confirm'));

        $this->assertStringContainsString('selected product option', strtolower($reply));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => 10,
        ]);
    }

    public function test_restaurant_table_reservation_request_is_handed_to_staff_without_false_confirmation(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-table-request', 'restaurant');
        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'I would like to reserve a table for 4 tonight', 'wamid-table-request'));

        $this->assertStringContainsString('not reserved yet', strtolower($reply));
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
            'handover_reason' => 'Restaurant table reservation request — staff confirmation required',
        ]);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertStringContainsString('actual table capacity', $note->body);
        $this->assertStringContainsString('I would like to reserve a table for 4 tonight', $note->body);
        $this->assertDatabaseCount('orders', 0);

        $duplicateReply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'I would like to reserve a table for 4 tonight', 'wamid-table-request'));
        $this->assertSame($reply, $duplicateReply);
        $this->assertSame(1, TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->count()));
    }

    public function test_restaurant_allergen_question_is_handed_to_staff_without_claiming_food_is_safe(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('restaurant-allergen-handover', 'restaurant');
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'allergen_notes' => 'Kitchen handles dairy, wheat and nuts.',
        ])->save());

        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'I have a peanut allergy. Is this dish safe?', 'wamid-restaurant-allergy-question'));

        $this->assertStringContainsString('cannot guarantee', strtolower($reply));
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'tenant_id' => $tenant->id,
            'automation_state' => 'WAITING_FOR_STAFF',
        ]);
        $note = TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->firstOrFail());
        $this->assertStringContainsString('verify current ingredients', $note->body);
        $this->assertStringNotContainsString('peanut allergy', strtolower($note->body));
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_restaurant_customer_can_select_paid_menu_addons_and_order_snapshot_preserves_the_price(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('restaurant-menu-addons', 'restaurant');
        TenantContext::runForTenant($tenant->id, function () use ($product): void {
            $product->forceFill([
                'name' => 'Chicken Burger',
                'modifiers' => [
                    ['name' => 'Extra cheese', 'price_delta' => '150.00'],
                    ['name' => 'Extra sauce', 'price_delta' => '50.00'],
                ],
            ])->save();
        });

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'I want to order', 'wamid-menu-addon-start'),
                $handler->handle($conversation, '1', 'wamid-menu-addon-product'),
                $handler->handle($conversation, '2', 'wamid-menu-addon-quantity'),
                $handler->handle($conversation, '1,2', 'wamid-menu-addon-selection'),
                $handler->handle($conversation, 'DONE', 'wamid-menu-addon-done'),
                $handler->handle($conversation, 'PICKUP', 'wamid-menu-addon-pickup'),
                $handler->handle($conversation, 'YES', 'wamid-menu-addon-confirm'),
            ];
        });

        $this->assertStringContainsString('Extra cheese (+150.00 PKR)', $replies[2]);
        $this->assertStringContainsString('Extra sauce (+50.00 PKR)', $replies[2]);
        $this->assertStringContainsString('Extra cheese, Extra sauce', $replies[5]);
        $this->assertStringContainsString('2400.00 PKR', $replies[5]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[6]));

        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->with('items')->firstOrFail());
        $this->assertSame('2400.00', $order->total_amount);
        $this->assertSame('1200.00', $order->items->first()->unit_price);
        $this->assertSame('2400.00', $order->items->first()->line_total);
        $this->assertSame([
            ['name' => 'Extra cheese', 'price_delta' => '150.00'],
            ['name' => 'Extra sauce', 'price_delta' => '50.00'],
        ], $order->items->first()->modifiers_snapshot);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => 8,
        ]);
    }

    public function test_restaurant_invalid_modifier_selection_does_not_add_an_item_to_the_cart(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('restaurant-invalid-menu-addon', 'restaurant');
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'modifiers' => [['name' => 'Extra cheese', 'price_delta' => '100.00']],
        ])->save());

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-invalid-addon-start'),
                $handler->handle($conversation, '1', 'wamid-invalid-addon-product'),
                $handler->handle($conversation, '1', 'wamid-invalid-addon-quantity'),
                $handler->handle($conversation, '9', 'wamid-invalid-addon-choice'),
            ];
        });

        $this->assertStringContainsString('valid option numbers', strtolower($replies[3]));
        TenantContext::runForTenant($tenant->id, function (): void {
            $this->assertDatabaseCount('commerce_order_session_items', 0);
            $this->assertDatabaseHas('commerce_order_sessions', ['state' => 'awaiting_modifiers']);
        });
    }

    public function test_restaurant_order_is_not_placed_when_catalog_price_changes_after_cart_confirmation(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('restaurant-price-changed-in-cart', 'restaurant');
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'modifiers' => [['name' => 'Extra cheese', 'price_delta' => '100.00']],
        ])->save());

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $handler = app(CommerceConversationHandler::class);
            $handler->handle($conversation, 'order', 'wamid-price-change-start');
            $handler->handle($conversation, '1', 'wamid-price-change-product');
            $handler->handle($conversation, '1', 'wamid-price-change-quantity');
            $handler->handle($conversation, '1', 'wamid-price-change-modifier');
            $handler->handle($conversation, 'DONE', 'wamid-price-change-done');
            $handler->handle($conversation, 'PICKUP', 'wamid-price-change-pickup');
        });

        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill(['price_amount' => '1200.00'])->save());

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'YES', 'wamid-price-change-confirm'));

        $this->assertStringContainsString('changed after it was added', strtolower($reply));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => 10,
        ]);
    }

    public function test_restaurant_customer_can_place_pickup_order_without_a_delivery_address(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-pickup-order', 'restaurant');

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'I want to order', 'wamid-restaurant-pickup-start'),
                $handler->handle($conversation, '1', 'wamid-restaurant-pickup-item'),
                $handler->handle($conversation, '2', 'wamid-restaurant-pickup-qty'),
                $handler->handle($conversation, 'DONE', 'wamid-restaurant-pickup-done'),
                $handler->handle($conversation, 'PICKUP', 'wamid-restaurant-pickup-mode'),
                $handler->handle($conversation, 'YES', 'wamid-restaurant-pickup-confirm'),
            ];
        });

        $this->assertStringContainsString('Available menu items:', $replies[0]);
        $this->assertStringContainsString('pickup or delivery', strtolower($replies[3]));
        $this->assertStringContainsString('Fulfilment: Pickup', $replies[4]);
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->firstOrFail());
        $this->assertSame('pickup', $order->fulfillment_type);
        $this->assertNull($order->shipping_address);
    }


    public function test_restaurant_order_includes_configured_prep_estimate_and_snapshots_it(): void
    {
        $testNow = CarbonImmutable::parse('2026-12-05 12:00:00', 'Asia/Karachi');
        CarbonImmutable::setTestNow($testNow);

        try {
            [$tenant, $conversation, $product] = $this->retailConversation('restaurant-preparation-estimate', 'restaurant');
            TenantContext::runForTenant($tenant->id, fn () => $product->forceFill(['preparation_minutes' => 25])->save());

            $handler = app(CommerceConversationHandler::class);
            $start = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, 'I want to order', 'wamid-restaurant-prep-start'));
            $item = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, '1', 'wamid-restaurant-prep-item'));
            $quantity = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, '2', 'wamid-restaurant-prep-quantity'));
            $done = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, 'DONE', 'wamid-restaurant-prep-done'));
            $pickup = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, 'PICKUP', 'wamid-restaurant-prep-pickup'));
            $reply = TenantContext::runForTenant($tenant->id, fn () => $handler->handle($conversation, 'YES', 'wamid-restaurant-prep-confirm'));

            $this->assertStringContainsString('about 25 minutes', $reply);
            $this->assertStringContainsString('estimate, not a guarantee', $reply);
            $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->with('items')->firstOrFail());
            $this->assertSame(25, $order->items->first()->preparation_minutes_snapshot);
            $this->assertTrue($order->estimated_ready_at->equalTo($order->placed_at->addMinutes(25)));
            $savedReadyAt = $order->estimated_ready_at;
            TenantContext::runForTenant($tenant->id, fn () => $product->forceFill(['preparation_minutes' => 60])->save());
            $updatedOrder = TenantContext::runForTenant($tenant->id, fn () => Order::query()->with('items')->firstOrFail());
            $this->assertTrue($savedReadyAt->equalTo($updatedOrder->estimated_ready_at));
            $this->assertSame(25, $updatedOrder->items->first()->preparation_minutes_snapshot);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_restaurant_customer_can_place_delivery_order_with_an_address(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-delivery-order', 'restaurant');

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'I want to order', 'wamid-restaurant-delivery-start'),
                $handler->handle($conversation, '1', 'wamid-restaurant-delivery-item'),
                $handler->handle($conversation, '1', 'wamid-restaurant-delivery-qty'),
                $handler->handle($conversation, 'DONE', 'wamid-restaurant-delivery-done'),
                $handler->handle($conversation, 'DELIVERY', 'wamid-restaurant-delivery-mode'),
                $handler->handle($conversation, 'House 10, Street 2, Karachi', 'wamid-restaurant-delivery-address'),
                $handler->handle($conversation, 'YES', 'wamid-restaurant-delivery-confirm'),
            ];
        });

        $this->assertStringContainsString('delivery address', strtolower($replies[4]));
        $this->assertStringContainsString('Delivery fee: to be confirmed by the business', $replies[5]);
        $this->assertStringContainsString('Fulfilment: Delivery', $replies[5]);
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->firstOrFail());
        $this->assertSame('delivery', $order->fulfillment_type);
        $this->assertTrue($order->delivery_fee_pending);
        $this->assertSame('0.00', $order->shipping_amount);
        $this->assertSame('House 10, Street 2, Karachi', $order->shipping_address);
    }

    public function test_restaurant_customer_can_cancel_an_open_cart_after_ordering_hours_end(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-cancel-after-close', 'restaurant');

        TenantContext::runForTenant($tenant->id, function () use ($conversation, $tenant): void {
            $handler = app(CommerceConversationHandler::class);
            $handler->handle($conversation, 'I want to order', 'wamid-restaurant-late-start');
            $handler->handle($conversation, '1', 'wamid-restaurant-late-item');
            $handler->handle($conversation, '1', 'wamid-restaurant-late-qty');
            $handler->handle($conversation, 'DONE', 'wamid-restaurant-late-done');
            $handler->handle($conversation, 'PICKUP', 'wamid-restaurant-late-pickup');

            $weekday = now($tenant->timezone)->dayOfWeekIso - 1;
            BusinessHour::query()->where('weekday', $weekday)->update(['is_closed' => true, 'opens_at' => null, 'closes_at' => null]);

            $reply = $handler->handle($conversation, 'NO', 'wamid-restaurant-late-cancel');
            $this->assertStringContainsString('order was not placed', strtolower($reply));
            $this->assertDatabaseHas('commerce_order_sessions', [
                'tenant_id' => $tenant->id,
                'conversation_id' => $conversation->id,
                'state' => 'cancelled',
            ]);
        });
    }

    public function test_restaurant_ordering_is_blocked_when_closed_or_on_a_holiday(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-closed-order', 'restaurant');
        $today = now($tenant->timezone)->toDateString();
        $weekday = now($tenant->timezone)->dayOfWeekIso - 1;

        TenantContext::runForTenant($tenant->id, function () use ($today, $weekday): void {
            BusinessHour::query()->where('weekday', $weekday)->update(['is_closed' => true, 'opens_at' => null, 'closes_at' => null]);
            BusinessHoliday::query()->create(['date' => $today, 'name' => 'Public Holiday', 'is_closed' => true]);
            BusinessHoliday::query()->create(['date' => $today, 'name' => 'Restaurant Staff Day', 'is_closed' => true]);
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'I want to order', 'wamid-restaurant-closed-order'));

        $this->assertStringContainsString('closed today', strtolower($reply));
        $this->assertStringContainsString('Public Holiday', $reply);
        $this->assertStringContainsString('Restaurant Staff Day', $reply);
        $this->assertDatabaseCount('commerce_order_sessions', 0);
    }

    public function test_order_food_phrase_starts_the_restaurant_menu_flow(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-order-food-phrase', 'restaurant');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)->handle(
            $conversation,
            'Order food',
            'wamid-restaurant-order-food-phrase',
        ));

        $this->assertStringContainsString('Available menu items:', $reply);
        $this->assertDatabaseHas('commerce_order_sessions', [
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'state' => 'awaiting_product',
        ]);
    }

    public function test_roman_urdu_food_order_intent_starts_the_restaurant_menu_flow(): void
    {
        [$tenant, $conversation] = $this->retailConversation('restaurant-roman-urdu-order', 'restaurant');

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)->handle(
            $conversation,
            'Mujhe khana mangwana hai',
            'wamid-restaurant-roman-urdu-order',
        ));

        $this->assertStringContainsString('Available menu items:', $reply);
        $this->assertDatabaseHas('commerce_order_sessions', [
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'state' => 'awaiting_product',
        ]);
    }

    public function test_restaurant_annual_recurring_holiday_blocks_orders_in_a_later_year(): void
    {
        $testNow = CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Karachi');
        CarbonImmutable::setTestNow($testNow);

        try {
            [$tenant, $conversation] = $this->retailConversation('restaurant-annual-holiday', 'restaurant');
            TenantContext::runForTenant($tenant->id, fn () => BusinessHoliday::query()->create([
                'date' => '2025-12-25',
                'name' => 'Christmas Day',
                'recurs_annually' => true,
                'is_closed' => true,
            ]));

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'I want to order', 'wamid-restaurant-annual-holiday'));

            $this->assertStringContainsString('closed today', strtolower($reply));
            $this->assertStringContainsString('Christmas Day', $reply);
            $this->assertDatabaseCount('commerce_order_sessions', 0);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_restaurant_ordering_is_blocked_outside_configured_opening_hours(): void
    {
        $testNow = CarbonImmutable::parse('2026-12-05 20:00:00', 'Asia/Karachi');
        CarbonImmutable::setTestNow($testNow);

        try {
            [$tenant, $conversation] = $this->retailConversation('restaurant-outside-hours', 'restaurant');
            $weekday = $testNow->dayOfWeekIso - 1;

            TenantContext::runForTenant($tenant->id, fn () => BusinessHour::query()->where('weekday', $weekday)->update([
                'opens_at' => '09:00',
                'closes_at' => '17:00',
            ]));

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'I want to order', 'wamid-restaurant-outside-hours'));

            $this->assertStringContainsString('currently closed for orders', strtolower($reply));
            $this->assertStringContainsString('09:00–17:00', $reply);
            $this->assertDatabaseCount('commerce_order_sessions', 0);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }


    public function test_restaurant_ordering_respects_split_shift_gaps_and_reopens_for_second_interval(): void
    {
        $testNow = CarbonImmutable::parse('2026-12-05 12:30:00', 'Asia/Karachi');
        CarbonImmutable::setTestNow($testNow);

        try {
            [$tenant, $conversation] = $this->retailConversation('restaurant-split-ordering-hours', 'restaurant');
            $weekday = $testNow->dayOfWeekIso - 1;
            TenantContext::runForTenant($tenant->id, function () use ($weekday): void {
                BusinessHour::query()->where('weekday', $weekday)->update(['opens_at' => '09:00', 'closes_at' => '12:00']);
                BusinessHour::query()->create(['weekday' => $weekday, 'interval_index' => 1, 'is_closed' => false, 'opens_at' => '13:00', 'closes_at' => '17:00']);
            });

            $closedReply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'I want to order', 'wamid-restaurant-split-gap'));
            $this->assertStringContainsString('currently closed for orders', strtolower($closedReply));
            $this->assertDatabaseCount('commerce_order_sessions', 0);

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 13:30:00', 'Asia/Karachi'));
            $openReply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'I want to order', 'wamid-restaurant-split-open'));
            $this->assertStringContainsString('Available menu items:', $openReply);
            $this->assertDatabaseHas('commerce_order_sessions', ['tenant_id' => $tenant->id, 'conversation_id' => $conversation->id, 'state' => 'awaiting_product']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_restaurant_ordering_accepts_previous_day_overnight_window_after_midnight(): void
    {
        $testNow = CarbonImmutable::parse('2026-12-06 01:00:00', 'Asia/Karachi');
        CarbonImmutable::setTestNow($testNow);

        try {
            [$tenant, $conversation] = $this->retailConversation('restaurant-overnight-ordering-hours', 'restaurant');
            $weekday = $testNow->dayOfWeekIso - 1;
            $previousWeekday = ($weekday + 6) % 7;
            TenantContext::runForTenant($tenant->id, function () use ($weekday, $previousWeekday): void {
                BusinessHour::query()->where('weekday', $weekday)->update(['is_closed' => true, 'opens_at' => null, 'closes_at' => null]);
                BusinessHour::query()->where('weekday', $previousWeekday)->update(['opens_at' => '22:00', 'closes_at' => '02:00']);
            });

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'I want to order', 'wamid-restaurant-overnight-order'));
            $this->assertStringContainsString('Available menu items:', $reply);
            $this->assertDatabaseHas('commerce_order_sessions', ['tenant_id' => $tenant->id, 'conversation_id' => $conversation->id, 'state' => 'awaiting_product']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_restaurant_special_holiday_hours_override_the_regular_weekly_closure(): void
    {
        $testNow = CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Karachi');
        CarbonImmutable::setTestNow($testNow);

        try {
            [$tenant, $conversation] = $this->retailConversation('restaurant-special-holiday-hours', 'restaurant');
            $weekday = $testNow->dayOfWeekIso - 1;

            TenantContext::runForTenant($tenant->id, function () use ($tenant, $weekday): void {
                BusinessHour::query()->where('weekday', $weekday)->update([
                    'is_closed' => true,
                    'opens_at' => null,
                    'closes_at' => null,
                ]);
                BusinessHoliday::query()->create([
                    'date' => '2026-12-25',
                    'name' => 'Christmas Special Hours',
                    'is_closed' => false,
                    'opens_at' => '10:00',
                    'closes_at' => '14:00',
                ]);
            });

            $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
                ->handle($conversation, 'I want to order', 'wamid-restaurant-special-hours'));

            $this->assertStringContainsString('Available menu items:', $reply);
            $this->assertDatabaseHas('commerce_order_sessions', [
                'tenant_id' => $tenant->id,
                'conversation_id' => $conversation->id,
                'state' => 'awaiting_product',
            ]);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_whatsapp_cancellation_hands_over_when_original_variant_is_missing_without_changing_stock(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-cancel-missing-variant');
        [$order, $item] = TenantContext::runForTenant($tenant->id, function () use ($conversation, $product): array {
            $product->forceFill([
                'track_inventory' => false,
                'stock_quantity' => null,
                'variants' => [[
                    'id' => '77777777-7777-4777-8777-777777777777',
                    'name' => 'Current option',
                    'active' => true,
                    'track_inventory' => true,
                    'stock_quantity' => 4,
                ]],
            ])->save();
            $order = Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-MISSING-VARIANT',
                'status' => 'pending',
                'subtotal_amount' => '1000.00',
                'total_amount' => '1000.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            $item = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'variant_snapshot' => ['id' => '88888888-8888-4888-8888-888888888888', 'track_inventory' => true],
                'quantity' => 1,
                'unit_price' => '1000.00',
                'line_total' => '1000.00',
                'inventory_deducted' => true,
            ]);
            CommerceOrderSession::query()->create([
                'conversation_id' => $conversation->id,
                'state' => 'completed',
                'order_id' => $order->id,
                'expires_at' => now()->addMinutes(30),
            ]);

            return [$order, $item];
        });

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'cancel order', 'wamid-cancel-missing-variant'),
                $handler->handle($conversation, 'cancel order', 'wamid-cancel-missing-variant'),
            ];
        });
        $reply = $replies[0];

        $this->assertSame($replies[0], $replies[1], 'Duplicate inbound delivery must reuse the original cancellation response.');
        $this->assertSame(1, TenantContext::runForTenant($tenant->id, fn () => ConversationNote::query()->where('conversation_id', $conversation->id)->count()));
        $this->assertStringContainsString('has not been cancelled', strtolower($reply));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending', 'stock_released_at' => null]);
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'inventory_deducted' => true]);
        $this->assertSame(4, (int) TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->variants[0]['stock_quantity']));
        $this->assertDatabaseMissing('inventory_movements', ['order_id' => $order->id]);
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'automation_state' => 'WAITING_FOR_STAFF']);
    }

    public function test_whatsapp_cancellation_hands_over_when_original_product_is_missing(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-cancel-missing-product');
        $order = TenantContext::runForTenant($tenant->id, function () use ($conversation, $product): Order {
            $product->forceFill(['stock_quantity' => 9])->save();
            $order = Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-MISSING-PRODUCT',
                'status' => 'pending',
                'subtotal_amount' => '1000.00',
                'total_amount' => '1000.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            $item = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => '1000.00',
                'line_total' => '1000.00',
                'inventory_deducted' => true,
            ]);
            $item->forceFill(['product_id' => null])->save();

            return $order;
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'cancel order', 'wamid-cancel-missing-product'));

        $this->assertStringContainsString('has not been cancelled', strtolower($reply));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending', 'stock_released_at' => null]);
        $this->assertSame(9, (int) TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->stock_quantity));
        $this->assertDatabaseMissing('inventory_movements', ['order_id' => $order->id]);
    }

    public function test_whatsapp_cancellation_refuses_to_overflow_inventory_stock(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-cancel-stock-overflow');
        $order = TenantContext::runForTenant($tenant->id, function () use ($conversation, $product): Order {
            $product->forceFill(['stock_quantity' => 100000000])->save();
            $order = Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-STOCK-OVERFLOW',
                'status' => 'pending',
                'subtotal_amount' => '1000.00',
                'total_amount' => '1000.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => '1000.00',
                'line_total' => '1000.00',
                'inventory_deducted' => true,
            ]);

            return $order;
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'cancel order', 'wamid-cancel-stock-overflow'));

        $this->assertStringContainsString('has not been cancelled', strtolower($reply));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending', 'stock_released_at' => null]);
        $this->assertSame(100000000, (int) TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->stock_quantity));
        $this->assertDatabaseMissing('inventory_movements', ['order_id' => $order->id]);
    }

    public function test_whatsapp_cancellation_accumulates_stock_for_multiple_order_lines_of_same_product(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-cancel-multiple-lines');
        $order = TenantContext::runForTenant($tenant->id, function () use ($conversation, $product): Order {
            $product->forceFill(['stock_quantity' => 7])->save();
            $order = Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-MULTI-LINE-RESTORE',
                'status' => 'pending',
                'subtotal_amount' => '3000.00',
                'total_amount' => '3000.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            foreach ([1, 2] as $quantity) {
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => $quantity,
                    'unit_price' => '1000.00',
                    'line_total' => number_format(1000 * $quantity, 2, '.', ''),
                    'inventory_deducted' => true,
                ]);
            }

            return $order;
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'cancel order', 'wamid-cancel-multiple-lines'));

        $this->assertStringContainsString('has been cancelled', strtolower($reply));
        $this->assertSame(10, (int) TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->stock_quantity));
        $movements = DB::table('inventory_movements')->where('order_id', $order->id)->get(['stock_before', 'stock_after'])
            ->map(fn ($movement): array => [(int) $movement->stock_before, (int) $movement->stock_after])
            ->sort()
            ->values()
            ->all();
        $this->assertSame([[7, 8], [8, 10]], $movements);
    }

    public function test_retail_variant_inventory_is_deducted_and_restored_on_order_cancellation(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('commerce-variant-stock');

        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'track_inventory' => false,
            'stock_quantity' => null,
            'variants' => [
                ['id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Small', 'price_amount' => '900.00', 'active' => true, 'track_inventory' => true, 'stock_quantity' => 2, 'low_stock_threshold' => 1],
                ['id' => '22222222-2222-4222-8222-222222222222', 'name' => 'Large', 'price_amount' => '1200.00', 'active' => true, 'track_inventory' => true, 'stock_quantity' => 0, 'low_stock_threshold' => 1],
            ],
        ])->save());

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-variant-stock-start'),
                $handler->handle($conversation, '1', 'wamid-variant-stock-product'),
                $handler->handle($conversation, '1', 'wamid-variant-stock-option'),
                $handler->handle($conversation, '2', 'wamid-variant-stock-quantity'),
                $handler->handle($conversation, 'DONE', 'wamid-variant-stock-done'),
                $handler->handle($conversation, 'House 12, Karachi', 'wamid-variant-stock-address'),
                $handler->handle($conversation, 'YES', 'wamid-variant-stock-confirm'),
            ];
        });

        $this->assertStringContainsString('Small', $replies[1]);
        $this->assertStringNotContainsString('Large', $replies[1]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[6]));

        $orderItem = TenantContext::runForTenant($tenant->id, fn () => OrderItem::query()->firstOrFail());
        $this->assertTrue($orderItem->inventory_deducted);
        $this->assertTrue((bool) $orderItem->variant_snapshot['track_inventory']);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => null,
        ]);
        $afterOrder = TenantContext::runForTenant($tenant->id, fn () => Product::query()->findOrFail($product->id));
        $this->assertSame(0, (int) $afterOrder->variants[0]['stock_quantity']);

        $cancelReply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'cancel my order', 'wamid-variant-stock-cancel'));
        $this->assertStringContainsString('has been cancelled', strtolower($cancelReply));

        $afterCancel = TenantContext::runForTenant($tenant->id, fn () => Product::query()->findOrFail($product->id));
        $this->assertSame(2, (int) $afterCancel->variants[0]['stock_quantity']);
        $this->assertDatabaseHas('order_items', [
            'id' => $orderItem->id,
            'inventory_deducted' => true,
        ]);
    }

    public function test_restaurant_customer_can_select_required_and_optional_grouped_modifiers(): void
    {
        [$tenant, $conversation, $product] = $this->retailConversation('restaurant-grouped-modifiers', 'restaurant');
        TenantContext::runForTenant($tenant->id, fn () => $product->forceFill([
            'modifiers' => [
                [
                    'name' => 'Size',
                    'required' => true,
                    'min_select' => 1,
                    'max_select' => 1,
                    'options' => [
                        ['name' => 'Regular', 'price_delta' => '0.00'],
                        ['name' => 'Large', 'price_delta' => '200.00'],
                    ],
                ],
                [
                    'name' => 'Extras',
                    'required' => false,
                    'min_select' => 0,
                    'max_select' => 2,
                    'options' => [
                        ['name' => 'Cheese', 'price_delta' => '100.00'],
                        ['name' => 'Sauce', 'price_delta' => '50.00'],
                    ],
                ],
            ],
        ])->save());

        $replies = TenantContext::runForTenant($tenant->id, function () use ($conversation): array {
            $handler = app(CommerceConversationHandler::class);

            return [
                $handler->handle($conversation, 'order', 'wamid-grouped-modifiers-start'),
                $handler->handle($conversation, '1', 'wamid-grouped-modifiers-product'),
                $handler->handle($conversation, '1', 'wamid-grouped-modifiers-quantity'),
                $handler->handle($conversation, 'NONE', 'wamid-grouped-modifiers-none'),
                $handler->handle($conversation, '1.2,2.1,2.2', 'wamid-grouped-modifiers-selection'),
                $handler->handle($conversation, 'DONE', 'wamid-grouped-modifiers-done'),
                $handler->handle($conversation, 'PICKUP', 'wamid-grouped-modifiers-pickup'),
                $handler->handle($conversation, 'YES', 'wamid-grouped-modifiers-confirm'),
            ];
        });

        $this->assertStringContainsString('1. Size (choose 1-1)', $replies[2]);
        $this->assertStringContainsString('2.1 Cheese', $replies[2]);
        $this->assertStringContainsString('choose between 1 and 1', strtolower($replies[3]));
        $this->assertStringContainsString('Size: Large, Extras: Cheese, Extras: Sauce', $replies[6]);
        $this->assertStringContainsString('1350.00 PKR', $replies[6]);
        $this->assertStringContainsString('order has been placed', strtolower($replies[7]));

        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->with('items')->firstOrFail());
        $this->assertSame('1350.00', $order->subtotal_amount);
        $this->assertSame([
            ['name' => 'Large', 'group_name' => 'Size', 'price_delta' => '200.00'],
            ['name' => 'Cheese', 'group_name' => 'Extras', 'price_delta' => '100.00'],
            ['name' => 'Sauce', 'group_name' => 'Extras', 'price_delta' => '50.00'],
        ], $order->items->first()->modifiers_snapshot);
    }

    private function retailConversation(string $slug, string $businessType = 'retail'): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Retail Shop',
            'slug' => $slug,
            'business_type' => $businessType,
            'timezone' => 'Asia/Karachi',
        ]);

        return TenantContext::runForTenant($tenant->id, function () use ($tenant): array {
            if ($tenant->business_type === 'restaurant') {
                foreach (range(0, 6) as $weekday) {
                    BusinessHour::query()->create([
                        'weekday' => $weekday,
                        'is_closed' => false,
                        'opens_at' => '00:00',
                        'closes_at' => '23:59',
                    ]);
                }
            }

            $customer = Customer::query()->create([
                'whatsapp_wa_id' => '923001234567',
                'display_name' => 'Test Customer',
            ]);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $product = Product::query()->create([
                'sku' => 'SKU-TEST',
                'name' => 'Test Product',
                'price_amount' => '1000.00',
                'currency' => 'PKR',
                'track_inventory' => true,
                'stock_quantity' => 10,
                'active' => true,
            ]);
            return [$tenant, $conversation, $product];
        });
    }

    public function test_roman_urdu_order_change_phrasing_is_handed_to_staff_without_mutating_order(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-roman-urdu-order-change');
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'customer_id' => $conversation->customer_id,
            'order_number' => 'JWA-ROMAN-CHANGE-001',
            'status' => 'confirmed',
            'subtotal_amount' => '2000.00',
            'total_amount' => '2000.00',
            'currency' => 'PKR',
            'placed_at' => now(),
        ]));

        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)->handle(
            $conversation,
            'Mere order mein aik aur item shamil kar dein',
            'wamid-roman-order-change',
        ));

        $this->assertStringContainsString('forwarded your order change request', strtolower($reply));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'confirmed', 'total_amount' => '2000.00']);
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'automation_state' => 'WAITING_FOR_STAFF']);
    }

    public function test_roman_urdu_return_and_wrong_item_phrasing_is_handed_to_staff_without_refund(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-roman-urdu-return');
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'customer_id' => $conversation->customer_id,
            'order_number' => 'JWA-ROMAN-RETURN-001',
            'status' => 'fulfilled',
            'subtotal_amount' => '2000.00',
            'total_amount' => '2000.00',
            'currency' => 'PKR',
            'placed_at' => now(),
        ]));

        $notifications = Mockery::mock(ConversationNotificationService::class);
        $notifications->shouldReceive('handover')->once()->with($conversation->id);
        $this->app->instance(ConversationNotificationService::class, $notifications);

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)->handle(
            $conversation,
            'Mujhe ghalat samaan mila hai, item wapas karna hai',
            'wamid-roman-order-return',
        ));

        $this->assertStringContainsString('sent your return or refund request', strtolower($reply));
        $this->assertStringContainsString('No refund has been processed automatically', $reply);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'fulfilled', 'total_amount' => '2000.00']);
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'automation_state' => 'WAITING_FOR_STAFF']);
    }


    public function test_latest_order_lookup_uses_created_at_when_placed_at_is_null_on_all_database_engines(): void
    {
        [$tenant, $conversation] = $this->retailConversation('commerce-latest-order-null-placement');

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-OLDER-PLACED',
                'status' => 'fulfilled',
                'subtotal_amount' => '100.00',
                'total_amount' => '100.00',
                'currency' => 'PKR',
                'placed_at' => now()->subDay(),
            ]);
            Order::query()->create([
                'customer_id' => $conversation->customer_id,
                'order_number' => 'JWA-NEWER-LEGACY',
                'status' => 'pending',
                'subtotal_amount' => '200.00',
                'total_amount' => '200.00',
                'currency' => 'PKR',
                'placed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $reply = TenantContext::runForTenant($tenant->id, fn () => app(CommerceConversationHandler::class)
            ->handle($conversation, 'order status', 'wamid-latest-order-null-placement'));

        $this->assertStringContainsString('JWA-NEWER-LEGACY', $reply);
        $this->assertStringContainsString('awaiting business confirmation', $reply);
        $this->assertStringNotContainsString('JWA-OLDER-PLACED', $reply);
    }

}
