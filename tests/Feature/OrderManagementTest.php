<?php

namespace Tests\Feature;

use App\Jobs\SendOrderStatusNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusNotification;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\OrderActivityNotification;
use App\Services\Commerce\OrderStatusNotificationOutbox;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrderManagementTest extends TestCase
{
    use RefreshDatabase;


    public function test_order_dashboard_sorts_legacy_orders_by_created_at_when_placed_at_is_null(): void
    {
        [$user, $tenant] = $this->workspace('orders-legacy-sort@example.test');

        TenantContext::runForTenant($tenant->id, function (): void {
            Order::query()->create([
                'order_number' => 'ORD-OLDER-PLACED',
                'status' => 'pending',
                'subtotal_amount' => '100.00',
                'total_amount' => '100.00',
                'currency' => 'PKR',
                'placed_at' => now()->subDay(),
            ]);

            Order::query()->create([
                'order_number' => 'ORD-NEWER-LEGACY',
                'status' => 'pending',
                'subtotal_amount' => '200.00',
                'total_amount' => '200.00',
                'currency' => 'PKR',
                'placed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('orders.0.order_number', 'ORD-NEWER-LEGACY')
                ->where('orders.1.order_number', 'ORD-OLDER-PLACED'));
    }

    public function test_business_admin_can_review_tenant_orders_and_update_fulfilment_status(): void
    {
        [$user, $tenant] = $this->workspace('orders-admin@example.test');
        $order = TenantContext::runForTenant($tenant->id, function () {
            $order = Order::query()->create([
                'order_number' => 'ORD-2026-0001', 'status' => 'pending',
                'subtotal_amount' => '4500.00', 'shipping_amount' => '250.00',
                'total_amount' => '4750.00', 'currency' => 'PKR',
                'customer_name' => 'Retail Customer', 'customer_phone' => '+923001234567',
                'shipping_address' => 'Karachi', 'delivery_zone_name' => 'North Nazimabad', 'delivery_fee_pending' => false, 'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => null, 'product_name' => 'Black Sneakers',
                'sku' => 'SKU-100', 'quantity' => 1, 'unit_price' => '4500.00', 'line_total' => '4500.00',
            ]);
            OrderStatusNotification::query()->create([
                'order_id' => $order->id,
                'event' => 'confirmed',
                'status' => 'needs_staff_action',
                'failure_reason' => 'whatsapp_window_expired',
            ]);
            return $order;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/orders')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Business/Orders/Index')
            ->has('orders', 1)
            ->where('orders.0.order_number', 'ORD-2026-0001')
            ->where('orders.0.shipping_amount', '250.00')
            ->where('orders.0.delivery_zone_name', 'North Nazimabad')
            ->where('orders.0.delivery_fee_pending', false)
            ->where('orders.0.items.0.product_name', 'Black Sneakers')
            ->has('orders.0.notifications', 1)
            ->where('orders.0.notifications.0.event', 'confirmed')
            ->where('orders.0.notifications.0.status', 'needs_staff_action')
            ->where('orders.0.notifications.0.failure_reason', 'whatsapp_window_expired'));

        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'fulfilled'])->assertSessionHasErrors('status');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'processing'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'fulfilled'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'tenant_id' => $tenant->id, 'status' => 'fulfilled']);
        $this->assertNotNull(TenantContext::runForTenant($tenant->id, fn () => $order->fresh()->fulfilled_at));
    }


    public function test_business_admin_can_confirm_a_pending_manual_delivery_fee_and_update_order_total(): void
    {
        [$user, $tenant] = $this->workspace('orders-delivery-fee@example.test');
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'ORD-DELIVERY-FEE-001',
            'status' => 'pending',
            'subtotal_amount' => '1800.00',
            'shipping_amount' => '0.00',
            'total_amount' => '1800.00',
            'currency' => 'PKR',
            'fulfillment_type' => 'delivery',
            'delivery_fee_pending' => true,
        ]));

        Notification::fake();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertSessionHasErrors('status');
        $this->patch('/business/orders/'.$order->id.'/delivery-fee', ['shipping_amount' => '-10.00'])
            ->assertSessionHasErrors('shipping_amount');
        $this->patch('/business/orders/'.$order->id.'/delivery-fee', ['shipping_amount' => '180.00'])
            ->assertRedirect();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'tenant_id' => $tenant->id,
            'subtotal_amount' => '1800.00',
            'shipping_amount' => '180.00',
            'total_amount' => '1980.00',
            'delivery_fee_pending' => false,
        ]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
    }

    public function test_customer_is_notified_when_manual_delivery_fee_is_confirmed(): void
    {
        [$user, $tenant] = $this->workspace('orders-delivery-fee-customer@example.test');
        [$customer, $conversation, $order] = TenantContext::runForTenant($tenant->id, function () use ($tenant): array {
            $customer = \App\Models\Customer::query()->create([
                'whatsapp_wa_id' => '923001112233',
                'display_name' => 'Delivery Customer',
            ]);
            $conversation = \App\Models\Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-DELIVERY-FEE-CUSTOMER',
                'status' => 'pending',
                'subtotal_amount' => '1000.00',
                'total_amount' => '1000.00',
                'currency' => 'PKR',
                'fulfillment_type' => 'delivery',
                'delivery_fee_pending' => true,
            ]);

            return [$customer, $conversation, $order];
        });

        Notification::fake();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->patch('/business/orders/'.$order->id.'/delivery-fee', ['shipping_amount' => '180.00'])
            ->assertRedirect();
        $this->assertDatabaseHas('order_status_notifications', [
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'event' => 'delivery_fee_confirmed',
            'status' => 'pending',
        ]);
    }

    public function test_delivery_fee_cannot_be_confirmed_twice_or_for_pickup_orders(): void
    {
        [$user, $tenant] = $this->workspace('orders-delivery-fee-guard@example.test');
        $delivery = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'ORD-DELIVERY-FEE-002',
            'status' => 'pending',
            'subtotal_amount' => '1000.00',
            'total_amount' => '1000.00',
            'currency' => 'PKR',
            'fulfillment_type' => 'delivery',
            'delivery_fee_pending' => true,
        ]));
        $pickup = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'ORD-DELIVERY-FEE-003',
            'status' => 'pending',
            'subtotal_amount' => '1000.00',
            'total_amount' => '1000.00',
            'currency' => 'PKR',
            'fulfillment_type' => 'pickup',
            'delivery_fee_pending' => false,
        ]));
        $cancelled = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'ORD-DELIVERY-FEE-004',
            'status' => 'cancelled',
            'subtotal_amount' => '1000.00',
            'total_amount' => '1000.00',
            'currency' => 'PKR',
            'fulfillment_type' => 'delivery',
            'delivery_fee_pending' => true,
        ]));
        $toCancel = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'ORD-DELIVERY-FEE-005',
            'status' => 'pending',
            'subtotal_amount' => '1000.00',
            'total_amount' => '1000.00',
            'currency' => 'PKR',
            'fulfillment_type' => 'delivery',
            'delivery_fee_pending' => true,
        ]));

        Notification::fake();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$delivery->id.'/delivery-fee', ['shipping_amount' => '100.00'])->assertRedirect();
        $this->patch('/business/orders/'.$delivery->id.'/delivery-fee', ['shipping_amount' => '200.00'])->assertSessionHasErrors('shipping_amount');
        $this->patch('/business/orders/'.$pickup->id.'/delivery-fee', ['shipping_amount' => '100.00'])->assertSessionHasErrors('shipping_amount');
        $this->patch('/business/orders/'.$cancelled->id.'/delivery-fee', ['shipping_amount' => '100.00'])->assertSessionHasErrors('shipping_amount');
        $this->patch('/business/orders/'.$toCancel->id.'/status', ['status' => 'cancelled'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $toCancel->id, 'status' => 'cancelled', 'delivery_fee_pending' => false]);
        $this->assertDatabaseHas('orders', ['id' => $delivery->id, 'shipping_amount' => '100.00', 'total_amount' => '1100.00']);
        $this->assertDatabaseHas('orders', ['id' => $pickup->id, 'shipping_amount' => '0.00', 'total_amount' => '1000.00']);
    }

    public function test_internal_junction_workspace_can_manage_orders_through_the_ordinary_business_dashboard(): void
    {
        [$user, $tenant] = $this->workspace('junction-internal-orders@example.test');
        $tenant->forceFill([
            'is_internal' => true,
            'internal_key' => 'junction-systems',
            'name' => 'Junction Systems',
            'business_type' => 'retail',
        ])->save();

        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'JWA-INTERNAL-ORDER-001',
            'status' => 'pending',
            'subtotal_amount' => '2500.00',
            'total_amount' => '2500.00',
            'currency' => 'PKR',
            'customer_name' => 'Junction Test Customer',
            'placed_at' => now(),
        ]));

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/orders')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Orders/Index')
                ->has('orders', 1)
                ->where('orders.0.order_number', 'JWA-INTERNAL-ORDER-001'));

        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'tenant_id' => $tenant->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_restaurant_order_can_move_through_preparation_ready_and_fulfilled_states(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-order-lifecycle@example.test');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'REST-READY-001',
            'status' => 'pending',
            'total_amount' => '1800.00',
            'currency' => 'PKR',
            'fulfillment_type' => 'pickup',
        ]));

        Notification::fake();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'processing'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'ready'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'fulfilled'])->assertRedirect();
        $this->assertDatabaseCount('order_status_notifications', 4);
        foreach (['confirmed', 'processing', 'ready', 'fulfilled'] as $event) {
            $this->assertDatabaseHas('order_status_notifications', [
                'tenant_id' => $tenant->id,
                'order_id' => $order->id,
                'event' => $event,
                'status' => 'pending',
            ]);
        }

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'tenant_id' => $tenant->id,
            'status' => 'fulfilled',
            'fulfillment_type' => 'pickup',
        ]);
    }

    public function test_restaurant_kitchen_tracks_each_item_and_auto_advances_order_when_all_items_are_ready(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-kitchen-items@example.test');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        [$order, $items] = TenantContext::runForTenant($tenant->id, function (): array {
            $order = Order::query()->create([
                'order_number' => 'REST-KITCHEN-ITEMS-001',
                'status' => 'pending',
                'subtotal_amount' => '2200.00',
                'total_amount' => '2200.00',
                'currency' => 'PKR',
                'fulfillment_type' => 'pickup',
            ]);
            $items = collect(['Burger', 'Fries'])->map(fn (string $name) => OrderItem::query()->create([
                'order_id' => $order->id,
                'product_name' => $name,
                'quantity' => 1,
                'unit_price' => '1100.00',
                'line_total' => '1100.00',
                'preparation_minutes_snapshot' => 15,
            ]))->all();
            return [$order, $items];
        });

        Notification::fake();

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/items/'.$items[0]->id.'/kitchen-status', ['kitchen_status' => 'ready'])->assertSessionHasErrors('kitchen_status');
        $this->patch('/business/orders/'.$order->id.'/items/'.$items[0]->id.'/kitchen-status', ['kitchen_status' => 'preparing'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'processing']);
        $this->patch('/business/orders/'.$order->id.'/items/'.$items[0]->id.'/kitchen-status', ['kitchen_status' => 'ready'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'processing']);
        $this->patch('/business/orders/'.$order->id.'/items/'.$items[1]->id.'/kitchen-status', ['kitchen_status' => 'preparing'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/items/'.$items[1]->id.'/kitchen-status', ['kitchen_status' => 'ready'])->assertRedirect();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'ready']);
        $this->assertDatabaseCount('order_status_notifications', 3);
        $this->assertDatabaseHas('order_status_notifications', ['order_id' => $order->id, 'event' => 'confirmed']);
        $this->assertDatabaseHas('order_status_notifications', ['order_id' => $order->id, 'event' => 'processing']);
        $this->assertDatabaseHas('order_status_notifications', ['order_id' => $order->id, 'event' => 'ready']);
        $this->assertDatabaseHas('order_items', ['id' => $items[0]->id, 'kitchen_status' => 'ready']);
        $this->assertDatabaseHas('order_items', ['id' => $items[1]->id, 'kitchen_status' => 'ready']);
        $this->assertNotNull(TenantContext::runForTenant($tenant->id, fn () => $items[0]->fresh()->kitchen_started_at));
        $this->assertNotNull(TenantContext::runForTenant($tenant->id, fn () => $items[1]->fresh()->kitchen_ready_at));

        $this->get('/business/orders')->assertOk()->assertInertia(fn ($page) => $page
            ->where('orders.0.items.0.kitchen_status', 'ready')
            ->where('orders.0.items.1.kitchen_status', 'ready'));
    }


    public function test_retail_tenants_cannot_access_restaurant_kitchen_workflows(): void
    {
        [$user, $tenant] = $this->workspace('retail-kitchen-guard@example.test');
        $order = TenantContext::runForTenant($tenant->id, function (): Order {
            $order = Order::query()->create([
                'order_number' => 'RETAIL-NO-KITCHEN-001',
                'status' => 'confirmed',
                'total_amount' => '100.00',
                'currency' => 'PKR',
            ]);

            return $order->items()->create([
                'product_name' => 'Retail product',
                'quantity' => 1,
                'unit_price' => '100.00',
                'line_total' => '100.00',
                'kitchen_status' => 'queued',
            ])->order;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/kitchen')
            ->assertNotFound();

        $item = TenantContext::runForTenant($tenant->id, fn () => $order->items()->firstOrFail());
        $this->patch('/business/orders/'.$order->id.'/items/'.$item->id.'/kitchen-status', [
            'kitchen_status' => 'preparing',
        ])->assertNotFound();

        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'kitchen_status' => 'queued']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'confirmed']);
    }

    public function test_restaurant_kitchen_queue_shows_only_confirmed_and_processing_orders(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-kitchen-queue@example.test');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        TenantContext::runForTenant($tenant->id, function (): void {
            foreach (['pending', 'confirmed', 'processing', 'ready', 'fulfilled', 'cancelled'] as $index => $status) {
                Order::query()->create([
                    'order_number' => 'KITCHEN-QUEUE-'.strtoupper($status),
                    'status' => $status,
                    'total_amount' => '100.00',
                    'currency' => 'PKR',
                    'created_at' => now()->addSeconds($index),
                    'updated_at' => now()->addSeconds($index),
                ]);
            }
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->get('/business/kitchen')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Business/Orders/Index')
                ->where('isKitchenQueue', true)
                ->has('orders', 2)
                ->where('orders.0.status', 'processing')
                ->where('orders.1.status', 'confirmed'));
    }

    public function test_restaurant_order_cannot_be_marked_ready_while_any_kitchen_item_is_queued(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-kitchen-guard@example.test');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        [$order, $item] = TenantContext::runForTenant($tenant->id, function (): array {
            $order = Order::query()->create([
                'order_number' => 'REST-KITCHEN-GUARD-001', 'status' => 'confirmed',
                'total_amount' => '500.00', 'currency' => 'PKR',
            ]);
            $item = OrderItem::query()->create([
                'order_id' => $order->id, 'product_name' => 'Soup', 'quantity' => 1,
                'unit_price' => '500.00', 'line_total' => '500.00',
            ]);
            return [$order, $item];
        });

        Notification::fake();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'ready'])->assertSessionHasErrors('status');
        $this->patch('/business/orders/'.$order->id.'/items/'.$item->id.'/kitchen-status', ['kitchen_status' => 'preparing'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/items/'.$item->id.'/kitchen-status', ['kitchen_status' => 'ready'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'ready']);
    }

    public function test_business_team_is_notified_when_order_status_changes_but_not_for_noop_updates(): void
    {
        [$user, $tenant] = $this->workspace('orders-notify@example.test');
        $order = TenantContext::runForTenant($tenant->id, fn () => Order::query()->create([
            'order_number' => 'ORD-NOTIFY-0001',
            'status' => 'pending',
            'total_amount' => '1200.00',
            'currency' => 'PKR',
        ]));

        Notification::fake();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        Notification::assertSentTo($user, OrderActivityNotification::class, fn (OrderActivityNotification $notification): bool =>
            $notification->tenantId === $tenant->id
            && $notification->orderId === $order->id
            && $notification->event === 'updated'
            && $notification->status === 'confirmed'
        );

        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        Notification::assertSentToTimes($user, OrderActivityNotification::class, 1);
        $this->assertDatabaseCount('order_status_notifications', 1);
        $this->assertDatabaseHas('order_status_notifications', [
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'event' => 'confirmed',
            'status' => 'pending',
        ]);
    }


    public function test_database_rejects_order_notifications_linked_to_another_tenant_order(): void
    {
        [, $tenantA] = $this->workspace('orders-tenant-a@example.test');
        [, $tenantB] = $this->workspace('orders-tenant-b@example.test');

        $order = TenantContext::runForTenant($tenantA->id, fn () => Order::query()->create([
            'order_number' => 'ORD-TENANT-FK-001',
            'status' => 'confirmed',
            'total_amount' => '100.00',
            'currency' => 'PKR',
        ]));

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('order_status_notifications')->insert([
            'id' => (string) str()->uuid(),
            'tenant_id' => $tenantB->id,
            'order_id' => $order->id,
            'event' => 'confirmed',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }


    public function test_order_status_dispatcher_defers_pending_notifications_without_paid_access(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-paid-access-expired@example.test');
        [$order, $notification, $subscription] = TenantContext::runForTenant($tenant->id, function (): array {
            $order = Order::query()->create([
                'order_number' => 'ORD-OUTBOX-PAID-ACCESS-EXPIRED',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');

            return [
                $order,
                OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail(),
                \App\Models\TenantSubscription::query()->where('tenant_id', app(TenantContext::class)->id())->firstOrFail(),
            ];
        });
        $subscription->forceFill(['ends_at' => now()->subMinute()])->save();

        Queue::fake();
        $this->artisan('orders:dispatch-status-notifications')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'status' => 'pending',
        ]);
    }

    public function test_order_status_outbox_worker_claims_each_notification_only_once_and_persists_outcome(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-once@example.test');
        [$order, $notification] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = \App\Models\Customer::query()->create([
                'whatsapp_wa_id' => '923001112266',
                'display_name' => 'Outbox Once Customer',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-OUTBOX-ONCE',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');

            $record = OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail();

            return [$order, $record];
        });

        $notifier = \Mockery::mock(\App\Services\Commerce\OrderCustomerStatusNotificationService::class);
        $notifier->shouldReceive('notify')->once()->with(\Mockery::type(Order::class), \Mockery::type('string'), 'confirmed')
            ->andReturn('template_required');
        app()->instance(\App\Services\Commerce\OrderCustomerStatusNotificationService::class, $notifier);

        SendOrderStatusNotification::dispatchSync($tenant->id, $notification->id);
        SendOrderStatusNotification::dispatchSync($tenant->id, $notification->id);

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'status' => 'template_required',
            'failure_reason' => 'template_required',
        ]);
    }

    public function test_order_status_outbox_worker_marks_orders_without_customers_not_applicable(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-no-customer@example.test');
        [$order, $notification] = TenantContext::runForTenant($tenant->id, function (): array {
            $order = Order::query()->create([
                'order_number' => 'ORD-OUTBOX-NO-CUSTOMER',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);

            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');

            $record = OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail();

            return [$order, $record];
        });

        SendOrderStatusNotification::dispatchSync($tenant->id, $notification->id);

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'event' => 'confirmed',
            'status' => 'not_applicable',
        ]);
    }

    public function test_order_status_worker_skips_notifications_for_anonymized_customers(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-deleted-customer@example.test');
        [$customer, $notification] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = \App\Models\Customer::query()->create([
                'whatsapp_wa_id' => '923001112277',
                'display_name' => 'Customer Pending Deletion',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-OUTBOX-DELETED-CUSTOMER',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');
            $notification = OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail();

            $customer->forceFill([
                'whatsapp_wa_id' => 'deleted-'.$customer->id,
                'display_name' => 'Deleted customer',
            ])->save();

            return [$customer, $notification];
        });

        $notifier = \Mockery::mock(\App\Services\Commerce\OrderCustomerStatusNotificationService::class);
        $notifier->shouldNotReceive('notify');
        $notifier->shouldNotReceive('notifyDeliveryFeeConfirmed');
        app()->instance(\App\Services\Commerce\OrderCustomerStatusNotificationService::class, $notifier);

        SendOrderStatusNotification::dispatchSync($tenant->id, $notification->id);

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'status' => 'not_applicable',
            'failure_reason' => 'customer_deleted',
        ]);
    }

    public function test_order_status_worker_does_not_restore_queued_state_if_customer_is_deleted_after_claim(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-delete-race@example.test');
        [$customer, $notification] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = \App\Models\Customer::query()->create(['whatsapp_wa_id' => '923001112278']);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-OUTBOX-DELETE-RACE',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');
            return [$customer, OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail()];
        });

        $notifier = \Mockery::mock(\App\Services\Commerce\OrderCustomerStatusNotificationService::class);
        $notifier->shouldReceive('notify')->once()->andReturnUsing(function (Order $order) use ($customer): string {
            $customer->forceFill([
                'whatsapp_wa_id' => 'deleted-'.$customer->id,
                'display_name' => 'Deleted customer',
            ])->save();

            return 'queued';
        });
        app()->instance(\App\Services\Commerce\OrderCustomerStatusNotificationService::class, $notifier);

        SendOrderStatusNotification::dispatchSync($tenant->id, $notification->id);

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'status' => 'not_applicable',
            'failure_reason' => 'customer_deleted',
        ]);
    }

    public function test_order_records_are_isolated_and_staff_cannot_manage_orders(): void
    {
        [$userA, $tenantA] = $this->workspace('orders-a@example.test');
        [, $tenantB] = $this->workspace('orders-b@example.test');
        $foreign = TenantContext::runForTenant($tenantB->id, fn () => Order::query()->create([
            'order_number' => 'ORD-B-0001', 'status' => 'pending', 'total_amount' => '100.00', 'currency' => 'PKR', 'fulfillment_type' => 'delivery', 'delivery_fee_pending' => true,
        ]));
        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->get('/business/orders')->assertOk()->assertInertia(fn ($page) => $page->has('orders', 0));
        $this->patch('/business/orders/'.$foreign->id.'/status', ['status' => 'cancelled'])->assertNotFound();
        $this->patch('/business/orders/'.$foreign->id.'/delivery-fee', ['shipping_amount' => '100.00'])->assertNotFound();
        $this->assertDatabaseHas('orders', ['id' => $foreign->id, 'tenant_id' => $tenantB->id, 'status' => 'pending']);

        [$staff, $staffTenant] = $this->workspace('orders-staff@example.test', 'staff');
        $this->actingAs($staff)->withSession(['current_tenant_id' => $staffTenant->id])
            ->get('/business/orders')->assertForbidden();
        $this->patch('/business/orders/'.$foreign->id.'/delivery-fee', ['shipping_amount' => '100.00'])->assertNotFound();
    }

    public function test_cancelling_a_retail_order_restores_only_deducted_stock_once(): void
    {
        [$user, $tenant] = $this->workspace('orders-restock@example.test');
        [$order, $product] = TenantContext::runForTenant($tenant->id, function (): array {
            $product = Product::query()->create([
                'sku' => 'RESTOCK-1',
                'name' => 'Restock Product',
                'price_amount' => '500.00',
                'currency' => 'PKR',
                'track_inventory' => true,
                'stock_quantity' => 8,
                'active' => true,
            ]);
            $order = Order::query()->create([
                'order_number' => 'ORD-RESTOCK-1',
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
                'quantity' => 2,
                'unit_price' => '500.00',
                'line_total' => '1000.00',
                'inventory_deducted' => true,
            ]);
            return [$order, $product];
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])->assertRedirect();

        $this->assertSame(10, TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->stock_quantity));
        $this->assertNotNull(TenantContext::runForTenant($tenant->id, fn () => $order->fresh()->stock_released_at));
    }

    public function test_cancellation_refuses_to_overflow_the_stock_limit(): void
    {
        [$user, $tenant] = $this->workspace('orders-stock-overflow@example.test');
        [$order, $product] = TenantContext::runForTenant($tenant->id, function (): array {
            $product = Product::query()->create([
                'sku' => 'STOCK-OVERFLOW-1',
                'name' => 'Maximum Stock Product',
                'price_amount' => '10.00',
                'currency' => 'PKR',
                'track_inventory' => true,
                'stock_quantity' => 100000000,
                'active' => true,
            ]);
            $order = Order::query()->create([
                'order_number' => 'ORD-STOCK-OVERFLOW-1',
                'status' => 'pending',
                'subtotal_amount' => '10.00',
                'total_amount' => '10.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_price' => '10.00',
                'line_total' => '10.00',
                'inventory_deducted' => true,
            ]);

            return [$order, $product];
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])
            ->assertSessionHasErrors('status');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'pending',
            'stock_released_at' => null,
        ]);
        $this->assertSame(100000000, (int) TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->stock_quantity));
        $this->assertDatabaseMissing('inventory_movements', ['order_id' => $order->id]);
    }

    public function test_cancellation_does_not_mark_stock_released_when_the_original_variant_is_missing(): void
    {
        [$user, $tenant] = $this->workspace('orders-missing-variant-restock@example.test');
        [$order, $product] = TenantContext::runForTenant($tenant->id, function (): array {
            $product = Product::query()->create([
                'sku' => 'MISSING-VARIANT-RESTOCK',
                'name' => 'Variant Removed After Sale',
                'price_amount' => '500.00',
                'currency' => 'PKR',
                'track_inventory' => false,
                'stock_quantity' => null,
                'variants' => [[
                    'id' => '77777777-7777-4777-8777-777777777777',
                    'name' => 'Current variant',
                    'track_inventory' => true,
                    'stock_quantity' => 4,
                ]],
                'active' => true,
            ]);
            $order = Order::query()->create([
                'order_number' => 'ORD-MISSING-VARIANT-1',
                'status' => 'pending',
                'subtotal_amount' => '600.00',
                'total_amount' => '600.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'variant_snapshot' => [
                    'id' => '88888888-8888-4888-8888-888888888888',
                    'name' => 'Original variant',
                    'track_inventory' => true,
                ],
                'quantity' => 1,
                'unit_price' => '600.00',
                'line_total' => '600.00',
                'inventory_deducted' => true,
            ]);

            return [$order, $product];
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])
            ->assertSessionHasErrors('status');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'pending',
            'stock_released_at' => null,
        ]);
        $freshProduct = TenantContext::runForTenant($tenant->id, fn () => $product->fresh());
        $this->assertSame(4, (int) $freshProduct->variants[0]['stock_quantity']);
        $this->assertDatabaseMissing('inventory_movements', ['order_id' => $order->id]);
    }

    public function test_business_admin_cancellation_restores_variant_stock_without_changing_parent_stock(): void
    {
        [$user, $tenant] = $this->workspace('orders-variant-restock@example.test');
        [$order, $product] = TenantContext::runForTenant($tenant->id, function (): array {
            $variantId = '33333333-3333-4333-8333-333333333333';
            $product = Product::query()->create([
                'sku' => 'VARIANT-RESTOCK-1',
                'name' => 'Variant Restock Product',
                'price_amount' => '500.00',
                'currency' => 'PKR',
                'track_inventory' => false,
                'stock_quantity' => null,
                'variants' => [[
                    'id' => $variantId,
                    'name' => 'Large',
                    'price_amount' => '600.00',
                    'active' => true,
                    'track_inventory' => true,
                    'stock_quantity' => 3,
                    'low_stock_threshold' => 1,
                ]],
                'active' => true,
            ]);
            $order = Order::query()->create([
                'order_number' => 'ORD-VARIANT-RESTOCK-1',
                'status' => 'pending',
                'subtotal_amount' => '1200.00',
                'total_amount' => '1200.00',
                'currency' => 'PKR',
                'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'variant_snapshot' => ['id' => $variantId, 'name' => 'Large', 'track_inventory' => true],
                'quantity' => 2,
                'unit_price' => '600.00',
                'line_total' => '1200.00',
                'inventory_deducted' => true,
            ]);

            return [$order, $product];
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])->assertRedirect();

        $restored = TenantContext::runForTenant($tenant->id, fn () => $product->fresh());
        $this->assertSame(5, (int) $restored->variants[0]['stock_quantity']);
        $this->assertNull($restored->stock_quantity);
    }


    public function test_cancelling_a_restaurant_order_marks_every_kitchen_item_cancelled(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-kitchen-cancel@example.test');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        [$order, $items] = TenantContext::runForTenant($tenant->id, function (): array {
            $order = Order::query()->create([
                'order_number' => 'REST-KITCHEN-CANCEL-001',
                'status' => 'processing',
                'total_amount' => '900.00',
                'currency' => 'PKR',
            ]);
            $items = collect(['Soup', 'Bread'])->map(fn (string $name, int $index) => OrderItem::query()->create([
                'order_id' => $order->id,
                'product_name' => $name,
                'quantity' => 1,
                'unit_price' => '450.00',
                'line_total' => '450.00',
                'kitchen_status' => $index === 0 ? 'preparing' : 'queued',
            ]))->all();

            return [$order, $items];
        });

        Notification::fake();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->patch('/business/orders/'.$order->id.'/status', ['status' => 'cancelled'])
            ->assertRedirect();

        foreach ($items as $item) {
            $this->assertDatabaseHas('order_items', [
                'id' => $item->id,
                'tenant_id' => $tenant->id,
                'kitchen_status' => 'cancelled',
            ]);
        }
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'cancelled']);
    }

    public function test_order_status_notification_maps_closed_24_hour_window_to_template_required(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-window@example.test');
        [$order] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = \App\Models\Customer::query()->create([
                'whatsapp_wa_id' => '923001112244',
                'display_name' => 'Window Customer',
            ]);
            $conversation = \App\Models\Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-OUTBOX-WINDOW',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);

            return [$order];
        });

        $sender = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $sender->shouldReceive('sendText')->once()->andThrow(\Illuminate\Validation\ValidationException::withMessages([
            'message' => 'The 24-hour customer service window is closed. An approved WhatsApp template is required.',
        ]));
        app()->instance(\App\Services\Messaging\WhatsAppMessageService::class, $sender);

        $outcome = TenantContext::runForTenant($tenant->id, fn () =>
            app(\App\Services\Commerce\OrderCustomerStatusNotificationService::class)->notify($order, 'confirmed')
        );

        $this->assertSame('template_required', $outcome);
    }

    public function test_order_status_notification_maps_other_validation_failures_to_staff_action(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-validation@example.test');
        [$order] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = \App\Models\Customer::query()->create([
                'whatsapp_wa_id' => '923001112255',
                'display_name' => 'Validation Customer',
            ]);
            \App\Models\Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-OUTBOX-VALIDATION',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);

            return [$order];
        });

        $sender = \Mockery::mock(\App\Services\Messaging\WhatsAppMessageService::class);
        $sender->shouldReceive('sendText')->once()->andThrow(\Illuminate\Validation\ValidationException::withMessages([
            'connection' => 'No verified active WhatsApp connection is configured for this business.',
        ]));
        app()->instance(\App\Services\Messaging\WhatsAppMessageService::class, $sender);

        $outcome = TenantContext::runForTenant($tenant->id, fn () =>
            app(\App\Services\Commerce\OrderCustomerStatusNotificationService::class)->notify($order, 'confirmed')
        );

        $this->assertSame('needs_staff_action', $outcome);
    }

    public function test_failed_order_notification_job_marks_the_record_for_staff_review_without_retry(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-failed@example.test');
        $notification = TenantContext::runForTenant($tenant->id, function () {
            $order = Order::query()->create([
                'order_number' => 'ORD-OUTBOX-FAILED',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');
            $record = OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail();
            $record->forceFill(['status' => 'processing'])->save();

            return $record;
        });

        $job = new SendOrderStatusNotification($tenant->id, $notification->id);
        $job->failed(new \RuntimeException('Simulated worker failure'));

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'tenant_id' => $tenant->id,
            'status' => 'needs_staff_action',
            'failure_reason' => 'notification_job_failed',
        ]);
    }

    public function test_failed_order_notification_callback_cannot_restore_staff_state_after_customer_deletion(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-failed-deleted@example.test');
        $notification = TenantContext::runForTenant($tenant->id, function () {
            $customer = \App\Models\Customer::query()->create(['whatsapp_wa_id' => '923001112279']);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-OUTBOX-FAILED-DELETED',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');
            $record = OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail();
            $record->forceFill(['status' => 'processing'])->save();
            $customer->forceFill(['whatsapp_wa_id' => 'deleted-'.$customer->id, 'display_name' => 'Deleted customer'])->save();

            return $record;
        });

        (new SendOrderStatusNotification($tenant->id, $notification->id))
            ->failed(new \RuntimeException('Simulated worker failure'));

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'status' => 'not_applicable',
            'failure_reason' => 'customer_deleted',
        ]);
    }

    public function test_stale_order_notification_reconciliation_blocks_automatic_resend(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-stale@example.test');
        $notification = TenantContext::runForTenant($tenant->id, function () {
            $order = Order::query()->create([
                'order_number' => 'ORD-OUTBOX-STALE',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');
            $record = OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail();
            $record->forceFill(['status' => 'processing'])->save();
            DB::table('order_status_notifications')
                ->where('id', $record->id)
                ->update(['updated_at' => now()->subMinutes(11)]);

            return $record;
        });

        $this->artisan('orders:reconcile-stale-status-notifications', ['--tenant' => $tenant->id])
            ->expectsOutput('Marked 1 stale order notification(s) for staff review; none were resent.')
            ->assertSuccessful();

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'tenant_id' => $tenant->id,
            'status' => 'needs_staff_action',
            'failure_reason' => 'worker_terminated_delivery_state_unknown; automatic_resend_blocked',
        ]);
    }

    public function test_inventory_return_is_partial_audited_and_cannot_exceed_original_quantity(): void
    {
        [$user, $tenant] = $this->workspace('orders-inventory-return@example.test');
        [$product, $order, $item] = TenantContext::runForTenant($tenant->id, function () {
            $product = Product::query()->create([
                'name' => 'Returnable stock', 'price_amount' => '100.00', 'currency' => 'PKR',
                'track_inventory' => true, 'stock_quantity' => 5, 'low_stock_threshold' => 0, 'active' => true,
            ]);
            $order = Order::query()->create([
                'order_number' => 'ORD-RETURN-001', 'status' => 'fulfilled',
                'subtotal_amount' => '500.00', 'total_amount' => '500.00', 'currency' => 'PKR',
            ]);
            $item = OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
                'quantity' => 5, 'unit_price' => '100.00', 'line_total' => '500.00', 'inventory_deducted' => true,
            ]);
            return [$product, $order, $item];
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $url = '/business/orders/'.$order->id.'/items/'.$item->id.'/returns';
        $this->post($url, ['quantity' => 2, 'reason' => 'Customer returned two unused units'])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 7]);
        $this->assertDatabaseHas('inventory_movements', [
            'tenant_id' => $tenant->id, 'product_id' => $product->id, 'order_id' => $order->id,
            'order_item_id' => $item->id, 'movement_type' => 'customer_return',
            'quantity_delta' => 2, 'stock_before' => 5, 'stock_after' => 7,
        ]);

        $this->post($url, ['quantity' => 4, 'reason' => 'Attempt to return more than remaining'])->assertSessionHasErrors('quantity');
        $this->post($url, ['quantity' => 3, 'reason' => 'Remaining units returned'])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
        $this->post($url, ['quantity' => 1, 'reason' => 'Duplicate return attempt'])->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('inventory_movements', 2);
    }


    public function test_staff_can_change_preparation_order_quantities_with_atomic_stock_and_total_updates(): void
    {
        [$user, $tenant] = $this->workspace('orders-post-placement-edit@example.test');
        [$product, $order, $item] = TenantContext::runForTenant($tenant->id, function () {
            $product = Product::query()->create([
                'name' => 'Editable stock item', 'price_amount' => '100.00', 'currency' => 'PKR',
                'track_inventory' => true, 'stock_quantity' => 8, 'low_stock_threshold' => 0, 'active' => true,
            ]);
            $order = Order::query()->create([
                'order_number' => 'ORD-EDIT-001', 'status' => 'pending',
                'subtotal_amount' => '200.00', 'shipping_amount' => '50.00',
                'total_amount' => '250.00', 'currency' => 'PKR',
            ]);
            $item = OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
                'quantity' => 2, 'unit_price' => '100.00', 'base_unit_price' => '100.00',
                'line_total' => '200.00', 'inventory_deducted' => true,
            ]);
            return [$product, $order, $item];
        });

        Notification::fake();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $url = '/business/orders/'.$order->id.'/items';

        $this->patch($url, [
            'items' => [['id' => $item->id, 'quantity' => 4]],
            'reason' => 'Customer requested two additional units',
        ])->assertRedirect();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 6]);
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'quantity' => 4, 'line_total' => '400.00']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'subtotal_amount' => '400.00', 'total_amount' => '450.00']);
        $this->assertDatabaseHas('inventory_movements', [
            'tenant_id' => $tenant->id, 'order_item_id' => $item->id,
            'movement_type' => 'order_change_adjustment', 'quantity_delta' => -2,
            'stock_before' => 8, 'stock_after' => 6,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'tenant_id' => $tenant->id, 'event' => 'order.items_updated', 'subject_id' => $order->id,
        ]);

        $this->patch($url, [
            'items' => [['id' => $item->id, 'quantity' => 1]],
            'reason' => 'Customer reduced the requested quantity',
        ])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 9]);
        $this->assertDatabaseHas('inventory_movements', [
            'tenant_id' => $tenant->id, 'order_item_id' => $item->id,
            'movement_type' => 'order_change_adjustment', 'quantity_delta' => 3,
            'stock_before' => 6, 'stock_after' => 9,
        ]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'subtotal_amount' => '100.00', 'total_amount' => '150.00']);

        TenantContext::runForTenant($tenant->id, fn () => $order->fresh()->forceFill(['status' => 'processing'])->save());
        $this->patch($url, [
            'items' => [['id' => $item->id, 'quantity' => 2]],
            'reason' => 'Attempt to edit after preparation started',
        ])->assertSessionHasErrors('items');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 9]);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_order_status_worker_flags_notification_when_commerce_entitlement_is_disabled(): void
    {
        [, $tenant] = $this->workspace('orders-outbox-commerce-disabled@example.test');
        [$notification, $subscription] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = \App\Models\Customer::query()->create([
                'whatsapp_wa_id' => '923001112288',
                'display_name' => 'Commerce Disabled Customer',
            ]);
            $order = Order::query()->create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-COMMERCE-DISABLED',
                'status' => 'confirmed',
                'total_amount' => '500.00',
                'currency' => 'PKR',
            ]);
            app(OrderStatusNotificationOutbox::class)->record($order, 'confirmed');

            return [
                OrderStatusNotification::query()->where('order_id', $order->id)->firstOrFail(),
                \App\Models\TenantSubscription::query()->where('tenant_id', app(TenantContext::class)->id())->firstOrFail(),
            ];
        });

        $subscription->forceFill([
            'plan_snapshot' => array_merge($subscription->plan_snapshot ?? [], [
                'feature_entitlements' => ['commerce' => false],
                'feature_entitlements_enforced' => true,
            ]),
        ])->save();

        $notifier = \Mockery::mock(\App\Services\Commerce\OrderCustomerStatusNotificationService::class);
        $notifier->shouldNotReceive('notify');
        $notifier->shouldNotReceive('notifyDeliveryFeeConfirmed');
        app()->instance(\App\Services\Commerce\OrderCustomerStatusNotificationService::class, $notifier);

        SendOrderStatusNotification::dispatchSync($tenant->id, $notification->id);

        $this->assertDatabaseHas('order_status_notifications', [
            'id' => $notification->id,
            'tenant_id' => $tenant->id,
            'status' => 'needs_staff_action',
            'failure_reason' => 'feature_not_enabled',
        ]);
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create(['name' => 'Order User', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create(['name' => 'Order Workspace', 'slug' => str_replace(['@', '.'], '-', $email), 'business_type' => 'retail']);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        return [$user, $tenant];
    }
}
