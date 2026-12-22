<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Models\Product;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductTest extends TestCase
{
    use RefreshDatabase;


    public function test_restaurant_admin_can_configure_product_preparation_minutes(): void
    {
        [$user, $tenant] = $this->workspace('products-preparation-time@example.test');
        $tenant->forceFill(['business_type' => 'restaurant'])->save();
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/products')->assertOk();

        $payload = $this->attributes('Grilled Chicken') + ['preparation_minutes' => 25];
        $this->post('/business/products', $payload)->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertSame(25, $product->preparation_minutes);

        $this->put('/business/products/'.$product->id, [...$payload, 'preparation_minutes' => 1441])
            ->assertSessionHasErrors('preparation_minutes');
    }

    public function test_non_restaurant_product_cannot_store_restaurant_preparation_time(): void
    {
        [$user, $tenant] = $this->workspace('products-no-preparation-time@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->post('/business/products', $this->attributes('Retail Item') + ['preparation_minutes' => 30])->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertNull($product->preparation_minutes);
    }

    public function test_business_admin_can_create_update_and_remove_a_product(): void
    {
        [$user, $tenant] = $this->workspace('products-admin@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $payload = [
            'sku' => 'SKU-100',
            'name' => 'Black Sneakers',
            'category' => 'Footwear',
            'description' => 'Everyday shoes',
            'price_amount' => '4500.00',
            'currency' => 'PKR',
            'track_inventory' => true,
            'stock_quantity' => 12,
            'low_stock_threshold' => 3,
            'active' => true,
        ];

        $this->post('/business/products', $payload)->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertSame(12, $product->stock_quantity);
        $this->assertTrue($product->track_inventory);

        $this->put('/business/products/'.$product->id, [...$payload, 'name' => 'Black Running Sneakers', 'stock_quantity' => 8])
            ->assertSessionHasErrors('stock_quantity');
        $this->put('/business/products/'.$product->id, [...$payload, 'name' => 'Black Running Sneakers', 'stock_quantity' => 12])->assertRedirect();
        $this->post('/business/products/'.$product->id.'/inventory-adjustments', [
            'quantity_delta' => -4, 'reason' => 'Physical stock count correction',
        ])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id, 'name' => 'Black Running Sneakers', 'stock_quantity' => 8]);
        $this->assertDatabaseHas('inventory_movements', [
            'tenant_id' => $tenant->id, 'product_id' => $product->id, 'movement_type' => 'adjustment',
            'quantity_delta' => -4, 'stock_before' => 12, 'stock_after' => 8,
            'reason' => 'Physical stock count correction',
        ]);

        $this->delete('/business/products/'.$product->id)->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id, 'active' => false]);
    }

    public function test_business_admin_can_manage_priced_product_modifiers_with_validation(): void
    {
        [$user, $tenant] = $this->workspace('products-modifiers@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = $this->attributes('Build Your Own Bowl') + [
            'allergen_notes' => 'Contains dairy; shared kitchen handles nuts.',
            'modifiers' => [
                ['name' => 'Extra avocado', 'price_delta' => '120.00'],
                ['name' => 'Extra protein', 'price_delta' => '250.00'],
            ],
        ];
        $this->post('/business/products', $payload)->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertSame('Contains dairy; shared kitchen handles nuts.', $product->allergen_notes);
        $this->assertSame('Extra avocado', $product->modifiers[0]['name']);
        $this->assertSame('250.00', $product->modifiers[1]['price_delta']);

        $this->put('/business/products/'.$product->id, [...$payload, 'modifiers' => [
            ['name' => 'Invalid negative extra', 'price_delta' => '-10.00'],
        ]])->assertSessionHasErrors('modifiers.0.price_delta');

        $this->put('/business/products/'.$product->id, [...$payload, 'modifiers' => [
            ['name' => 'Extra avocado', 'price_delta' => '150.00'],
        ]])->assertRedirect();
        $this->assertSame('150.00', TenantContext::runForTenant($tenant->id, fn () => $product->fresh()->modifiers[0]['price_delta']));
    }

    public function test_business_admin_can_manage_product_variants_with_unique_names_and_prices(): void
    {
        [$user, $tenant] = $this->workspace('products-variants@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = $this->attributes('Everyday T-Shirt') + [
            'variants' => [
                ['name' => 'Small', 'price_amount' => '900.00', 'active' => true],
                ['name' => 'Large', 'price_amount' => '1100.00', 'active' => true],
            ],
        ];
        $this->post('/business/products', $payload)->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertCount(2, $product->variants);
        $this->assertNotEmpty($product->variants[0]['id']);
        $variantId = $product->variants[0]['id'];

        $this->put('/business/products/'.$product->id, [...$payload, 'variants' => [
            ['id' => $variantId, 'name' => 'Small', 'price_amount' => '950.00', 'active' => true],
        ]])->assertRedirect();
        $updated = TenantContext::runForTenant($tenant->id, fn () => $product->fresh());
        $this->assertCount(1, $updated->variants);
        $this->assertSame('950.00', $updated->variants[0]['price_amount']);

        $this->put('/business/products/'.$product->id, [...$payload, 'variants' => [
            ['name' => 'Large', 'price_amount' => '1100.00', 'active' => true],
            ['name' => 'large', 'price_amount' => '1200.00', 'active' => true],
        ]])->assertSessionHasErrors('variants.1.name');
    }

    public function test_business_admin_can_configure_independent_variant_stock(): void
    {
        [$user, $tenant] = $this->workspace('products-variant-stock@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = $this->attributes('Stocked T-Shirt') + [
            'variants' => [
                ['name' => 'Small', 'price_amount' => '900.00', 'active' => true, 'track_inventory' => true, 'stock_quantity' => 8, 'low_stock_threshold' => 2],
                ['name' => 'Large', 'price_amount' => '1100.00', 'active' => true, 'track_inventory' => false],
            ],
        ];
        $this->post('/business/products', $payload)->assertRedirect();

        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertTrue($product->variants[0]['track_inventory']);
        $this->assertSame(8, $product->variants[0]['stock_quantity']);
        $this->assertFalse($product->variants[1]['track_inventory']);
        $this->assertNull($product->variants[1]['stock_quantity']);

        $this->put('/business/products/'.$product->id, [...$payload, 'variants' => [
            ['id' => $product->variants[0]['id'], 'name' => 'Small', 'price_amount' => '950.00', 'active' => true, 'track_inventory' => true, 'stock_quantity' => 8, 'low_stock_threshold' => 1],
            ['id' => $product->variants[1]['id'], 'name' => 'Large', 'price_amount' => '1100.00', 'active' => true, 'track_inventory' => false],
        ]])->assertRedirect();
        $this->post('/business/products/'.$product->id.'/inventory-adjustments', [
            'variant_id' => $product->variants[0]['id'], 'quantity_delta' => -2, 'reason' => 'Damaged small-size units',
        ])->assertRedirect();

        $updated = TenantContext::runForTenant($tenant->id, fn () => $product->fresh());
        $this->assertSame(6, $updated->variants[0]['stock_quantity']);
        $this->assertSame(1, $updated->variants[0]['low_stock_threshold']);
        $this->assertDatabaseHas('inventory_movements', [
            'tenant_id' => $tenant->id, 'product_id' => $product->id, 'variant_id' => $product->variants[0]['id'],
            'movement_type' => 'adjustment', 'quantity_delta' => -2, 'stock_before' => 8, 'stock_after' => 6,
        ]);
    }

    public function test_business_admin_can_save_grouped_required_and_optional_modifiers(): void
    {
        [$user, $tenant] = $this->workspace('products-grouped-modifiers@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = $this->attributes('Build Your Meal') + [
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
        ];

        $this->post('/business/products', $payload)->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $this->assertSame('Size', $product->modifiers[0]['name']);
        $this->assertTrue($product->modifiers[0]['required']);
        $this->assertSame(1, $product->modifiers[0]['max_select']);
        $this->assertSame('200.00', $product->modifiers[0]['options'][1]['price_delta']);

        $this->put('/business/products/'.$product->id, [...$payload, 'modifiers' => [[
            'name' => 'Size',
            'required' => true,
            'min_select' => 2,
            'max_select' => 1,
            'options' => [
                ['name' => 'Regular', 'price_delta' => '0.00'],
                ['name' => 'Large', 'price_delta' => '200.00'],
            ],
        ]]])->assertSessionHasErrors('modifiers.0.max_select');

        $this->put('/business/products/'.$product->id, [...$payload, 'modifiers' => [[
            'name' => 'Size',
            'required' => true,
            'min_select' => 0,
            'max_select' => 1,
            'options' => [
                ['name' => 'Regular', 'price_delta' => '0.00'],
                ['name' => 'Large', 'price_delta' => '200.00'],
            ],
        ]]])->assertSessionHasErrors('modifiers.0.max_select');
    }

    public function test_product_update_rejects_duplicate_variant_identifiers(): void
    {
        [$user, $tenant] = $this->workspace('products-duplicate-variant-ids@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $payload = $this->attributes('Variant Identifier Test') + [
            'variants' => [
                ['name' => 'Small', 'price_amount' => '900.00', 'active' => true],
                ['name' => 'Large', 'price_amount' => '1100.00', 'active' => true],
            ],
        ];
        $this->post('/business/products', $payload)->assertRedirect();
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->firstOrFail());
        $variantId = $product->variants[0]['id'];

        $this->put('/business/products/'.$product->id, [...$payload, 'variants' => [
            ['id' => $variantId, 'name' => 'Small', 'price_amount' => '900.00', 'active' => true],
            ['id' => $variantId, 'name' => 'Large', 'price_amount' => '1100.00', 'active' => true],
        ]])->assertSessionHasErrors('variants.1.id');

        $unchanged = TenantContext::runForTenant($tenant->id, fn () => $product->fresh());
        $this->assertCount(2, $unchanged->variants);
        $this->assertSame('Small', $unchanged->variants[0]['name']);
        $this->assertSame('Large', $unchanged->variants[1]['name']);
    }

    public function test_products_are_isolated_between_tenants_and_foreign_products_are_not_mutable(): void
    {
        [$userA, $tenantA] = $this->workspace('products-a@example.test');
        [, $tenantB] = $this->workspace('products-b@example.test');
        $foreign = TenantContext::runForTenant($tenantB->id, fn () => Product::query()->create($this->attributes('Private Tenant B Product')));

        $this->assertSame(0, TenantContext::runForTenant($tenantA->id, fn () => Product::query()->count()));
        $this->actingAs($userA)->withSession(['current_tenant_id' => $tenantA->id]);
        $this->put('/business/products/'.$foreign->id, [...$this->attributes('Tampered'), 'price_amount' => '1'])->assertNotFound();
        $this->delete('/business/products/'.$foreign->id)->assertNotFound();
        $this->assertDatabaseHas('products', ['id' => $foreign->id, 'name' => 'Private Tenant B Product']);
    }

    public function test_staff_cannot_manage_products_and_inventory_is_validated(): void
    {
        [$user] = $this->workspace('products-staff@example.test', 'staff');
        $this->actingAs($user)->get('/business/products')->assertForbidden();
        $this->post('/business/products', $this->attributes('Invalid stock') + ['track_inventory' => true, 'stock_quantity' => -1])
            ->assertForbidden();
    }



    public function test_product_edit_cannot_overwrite_stock_changed_after_the_form_was_loaded(): void
    {
        [$user, $tenant] = $this->workspace('products-stale-stock-edit@example.test');
        $payload = array_merge($this->attributes('Concurrent Stock Product'), [
            'track_inventory' => true,
            'stock_quantity' => 10,
        ]);
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->create($payload));
        $staleProduct = TenantContext::runForTenant($tenant->id, fn () => Product::query()->findOrFail($product->id));

        // Simulate checkout deducting stock after the admin opened the edit form.
        TenantContext::runForTenant($tenant->id, function () use ($product): void {
            Product::query()->whereKey($product->id)->update(['stock_quantity' => 7]);
        });

        $request = Request::create('/business/products/'.$product->id, 'PUT', $payload);
        $request->setUserResolver(fn () => $user);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(ProductController::class)->update($request, $staleProduct));
            $this->fail('A stale product form must not restore inventory deducted after the form was loaded.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock_quantity', $exception->errors());
        }

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'tenant_id' => $tenant->id,
            'stock_quantity' => 7,
        ]);
    }

    public function test_product_edit_cannot_overwrite_variant_stock_changed_after_the_form_was_loaded(): void
    {
        [$user, $tenant] = $this->workspace('products-stale-variant-stock-edit@example.test');
        $payload = $this->attributes('Concurrent Variant Product') + [
            'variants' => [[
                'id' => '11111111-1111-4111-8111-111111111111',
                'name' => 'Small',
                'price_amount' => '100.00',
                'active' => true,
                'track_inventory' => true,
                'stock_quantity' => 10,
                'low_stock_threshold' => 1,
            ]],
        ];
        $product = TenantContext::runForTenant($tenant->id, fn () => Product::query()->create($payload));
        $variantId = $product->variants[0]['id'];
        $staleProduct = TenantContext::runForTenant($tenant->id, fn () => Product::query()->findOrFail($product->id));

        // Simulate checkout deducting variant stock after the admin opened the edit form.
        TenantContext::runForTenant($tenant->id, function () use ($product, $variantId): void {
            $fresh = Product::query()->findOrFail($product->id);
            $variants = $fresh->variants;
            $variants[0]['stock_quantity'] = 7;
            $fresh->forceFill(['variants' => $variants])->save();
        });

        $request = Request::create('/business/products/'.$product->id, 'PUT', [
            ...$payload,
            'variants' => [[
                'id' => $variantId,
                'name' => 'Small',
                'price_amount' => '100.00',
                'active' => true,
                'track_inventory' => true,
                'stock_quantity' => 10,
                'low_stock_threshold' => 1,
            ]],
        ]);
        $request->setUserResolver(fn () => $user);

        try {
            TenantContext::runForTenant($tenant->id, fn () => app(ProductController::class)->update($request, $staleProduct));
            $this->fail('A stale product form must not restore inventory deducted from a variant.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('variants.0.stock_quantity', $exception->errors());
        }

        $this->assertSame(7, TenantContext::runForTenant($tenant->id, fn () => Product::query()->findOrFail($product->id)->variants[0]['stock_quantity']));
    }

    public function test_product_referenced_by_order_history_is_archived_instead_of_deleted(): void
    {
        [$user, $tenant] = $this->workspace('products-history@example.test');
        $product = TenantContext::runForTenant($tenant->id, function () {
            $product = Product::query()->create($this->attributes('Historical Product'));
            $order = Order::query()->create([
                'order_number' => 'ORD-HISTORY-001', 'status' => 'pending',
                'total_amount' => '100.00', 'currency' => 'PKR',
            ]);
            OrderItem::query()->create([
                'order_id' => $order->id, 'product_id' => $product->id,
                'product_name' => $product->name, 'quantity' => 1,
                'unit_price' => '100.00', 'line_total' => '100.00',
            ]);
            return $product;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id])
            ->delete('/business/products/'.$product->id)->assertRedirect();

        $this->assertDatabaseHas('products', [
            'id' => $product->id, 'tenant_id' => $tenant->id, 'active' => false,
        ]);
    }

    private function attributes(string $name): array
    {
        return ['sku' => null, 'name' => $name, 'category' => null, 'description' => null,
            'price_amount' => '100.00', 'currency' => 'PKR', 'track_inventory' => false,
            'stock_quantity' => null, 'low_stock_threshold' => 0, 'active' => true];
    }

    private function workspace(string $email, string $role = 'business_admin'): array
    {
        $user = User::query()->create(['name' => 'Product User', 'email' => $email, 'password' => 'StrongPassword123']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create(['name' => 'Product Workspace', 'slug' => str_replace(['@', '.'], '-', $email), 'business_type' => 'retail']);
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);
        return [$user, $tenant];
    }
}
