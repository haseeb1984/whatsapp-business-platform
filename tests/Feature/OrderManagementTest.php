<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_admin_can_review_tenant_orders_and_update_fulfilment_status(): void
    {
        [$user, $tenant] = $this->workspace('orders-admin@example.test');
        $order = TenantContext::runForTenant($tenant->id, function () {
            $order = Order::query()->create([
                'order_number' => 'ORD-2026-0001', 'status' => 'pending',
                'subtotal_amount' => '4500.00', 'shipping_amount' => '250.00',
                'total_amount' => '4750.00', 'currency' => 'PKR',
                'customer_name' => 'Retail Customer', 'customer_phone' => '+923001234567',
                'shipping_address' => 'Karachi', 'placed_at' => now(),
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => null, 'product_name' => 'Black Sneakers',
                'sku' => 'SKU-100', 'quantity' => 1, 'unit_price' => '4500.00', 'line_total' => '4500.00',
            ]);
            return $order;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/orders')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Business/Orders/Index')
            ->has('orders', 1)
            ->where('orders.0.order_number', 'ORD-2026-0001')
            ->where('orders.0.items.0.product_name', 'Black Sneakers'));

        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'fulfilled'])->assertSessionHasErrors('status');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'confirmed'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'processing'])->assertRedirect();
        $this->patch('/business/orders/'.$order->id.'/status', ['status' => 'fulfilled'])->assertRedirect();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'tenant_id' => $tenant->id, 'status' => 'fulfilled']);
        $this->assertNotNull(TenantContext::runForTenant($tenant->id, fn () => $order->fresh()->fulfilled_at));
    }

    public function test_order_records_are_isolated_and_staff_cannot_manage_orders(): void
    {
        [$userA, $tenantA] = $this->workspace('orders-a@example.test');
        [, $tenantB] = $this->workspace('orders-b@example.test');
        $foreign = TenantContext::runForTenant($tenantB->id, fn () => Order::query()->create([
            'order_number' => 'ORD-B-0001', 'status' => 'pending', 'total_amount' => '100.00', 'currency' => 'PKR',
        ]));
        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->get('/business/orders')->assertOk()->assertInertia(fn ($page) => $page->has('orders', 0));
        $this->patch('/business/orders/'.$foreign->id.'/status', ['status' => 'cancelled'])->assertNotFound();
        $this->assertDatabaseHas('orders', ['id' => $foreign->id, 'tenant_id' => $tenantB->id, 'status' => 'pending']);

        [$staff, $staffTenant] = $this->workspace('orders-staff@example.test', 'staff');
        $this->actingAs($staff)->withSession(['current_tenant_id' => $staffTenant->id])
            ->get('/business/orders')->assertForbidden();
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create(['name' => 'Order User', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create(['name' => 'Order Workspace', 'slug' => str_replace(['@', '.'], '-', $email)]);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        return [$user, $tenant];
    }
}
