<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\RestaurantReservation;
use App\Models\RestaurantTable;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_restaurant_admin_can_create_update_and_remove_tables(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-tables-admin@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/restaurant-tables', [
            'name' => 'Patio A',
            'capacity' => 6,
            'active' => true,
        ])->assertRedirect();

        $table = TenantContext::runForTenant($tenant->id, fn () => RestaurantTable::query()->firstOrFail());
        $this->assertSame('Patio A', $table->name);
        $this->assertSame(6, $table->capacity);
        $this->assertTrue($table->active);

        $this->put('/business/restaurant-tables/'.$table->id, [
            'name' => 'Patio A - Large',
            'capacity' => 8,
            'active' => false,
        ])->assertRedirect();

        $this->assertDatabaseHas('restaurant_tables', [
            'id' => $table->id,
            'tenant_id' => $tenant->id,
            'name' => 'Patio A - Large',
            'capacity' => 8,
            'active' => 0,
        ]);

        $this->delete('/business/restaurant-tables/'.$table->id)->assertRedirect();
        $this->assertDatabaseMissing('restaurant_tables', ['id' => $table->id]);
    }

    public function test_restaurant_table_capacity_and_name_are_validated(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-tables-validation@example.test');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->post('/business/restaurant-tables', [
            'name' => 'Table 1',
            'capacity' => 0,
            'active' => true,
        ])->assertSessionHasErrors('capacity');

        $this->post('/business/restaurant-tables', [
            'name' => 'Table 1',
            'capacity' => 4,
            'active' => true,
        ])->assertRedirect();

        $this->post('/business/restaurant-tables', [
            'name' => 'Table 1',
            'capacity' => 2,
            'active' => true,
        ])->assertSessionHasErrors('name');

        $this->assertDatabaseCount('restaurant_tables', 1);
    }


    public function test_table_capacity_and_activation_cannot_invalidate_active_reservations(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-tables-active-booking@example.test');
        $table = TenantContext::runForTenant($tenant->id, function (): RestaurantTable {
            $table = RestaurantTable::query()->create(['name' => 'Large Table', 'capacity' => 6, 'active' => true]);
            $customer = Customer::query()->create(['whatsapp_wa_id' => '15550001111', 'display_name' => 'Guest']);
            RestaurantReservation::query()->create([
                'customer_id' => $customer->id,
                'restaurant_table_id' => $table->id,
                'party_size' => 4,
                'starts_at' => now()->addDay(),
                'ends_at' => now()->addDay()->addMinutes(90),
                'hold_expires_at' => now()->addMinutes(10),
                'status' => 'pending_confirmation',
                'source' => 'whatsapp',
                'idempotency_key' => 'active-table-reservation',
            ]);

            return $table;
        });

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->put('/business/restaurant-tables/'.$table->id, [
            'name' => 'Large Table',
            'capacity' => 3,
            'active' => true,
        ])->assertSessionHasErrors('capacity');

        $this->put('/business/restaurant-tables/'.$table->id, [
            'name' => 'Large Table',
            'capacity' => 6,
            'active' => false,
        ])->assertSessionHasErrors('active');

        $this->delete('/business/restaurant-tables/'.$table->id)
            ->assertSessionHasErrors('table');

        $this->assertDatabaseHas('restaurant_tables', [
            'id' => $table->id,
            'capacity' => 6,
            'active' => 1,
        ]);
        $this->assertDatabaseHas('restaurant_reservations', [
            'restaurant_table_id' => $table->id,
            'status' => 'pending_confirmation',
        ]);
    }

    public function test_restaurant_tables_are_isolated_between_tenants(): void
    {
        [, $tenantA] = $this->workspace('restaurant-tables-a@example.test');
        [, $tenantB] = $this->workspace('restaurant-tables-b@example.test');

        TenantContext::runForTenant($tenantA->id, function (): void {
            RestaurantTable::query()->create(['name' => 'Table 1', 'capacity' => 4, 'active' => true]);
        });
        TenantContext::runForTenant($tenantB->id, function (): void {
            $this->assertSame(0, RestaurantTable::query()->count());
            RestaurantTable::query()->create(['name' => 'Table 1', 'capacity' => 2, 'active' => true]);
            $this->assertSame(2, RestaurantTable::query()->firstOrFail()->capacity);
        });
    }

    public function test_staff_cannot_manage_restaurant_tables(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-tables-staff@example.test', 'staff');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->get('/business/restaurant-tables')->assertForbidden();
        $this->post('/business/restaurant-tables', [
            'name' => 'Table 1',
            'capacity' => 4,
            'active' => true,
        ])->assertForbidden();
    }

    public function test_non_restaurant_business_cannot_access_restaurant_tables(): void
    {
        [$user, $tenant] = $this->workspace('restaurant-tables-retail@example.test', 'business_admin', 'retail');
        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);

        $this->get('/business/restaurant-tables')->assertNotFound();
    }

    private function workspace(string $email, string $role = 'business_admin', string $businessType = 'restaurant'): array
    {
        $user = User::query()->create([
            'name' => 'Restaurant User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $tenant = Tenant::query()->create([
            'name' => 'Restaurant Workspace',
            'slug' => str_replace(['@', '.'], '-', $email),
        ]);
        $tenant->forceFill(['business_type' => $businessType])->save();
        $tenant->users()->attach($user->id, ['role' => $role, 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        return [$user, $tenant];
    }
}
