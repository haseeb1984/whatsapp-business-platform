<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessVerticalAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_retail_workspace_only_exposes_commerce_not_appointment_routes(): void
    {
        [$user, $tenant] = $this->workspace('retail');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/products')->assertOk();
        $this->get('/business/orders')->assertOk();
        $this->get('/business/services')->assertNotFound();
        $this->get('/business/appointments')->assertNotFound();
        $this->get('/business/staff')->assertNotFound();
        $this->get('/business/calendar')->assertNotFound();
    }

    public function test_restaurant_workspace_exposes_menu_and_orders_but_not_staff_appointments(): void
    {
        [$user, $tenant] = $this->workspace('restaurant');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/products')->assertOk();
        $this->get('/business/orders')->assertOk();
        $this->get('/business/services')->assertNotFound();
        $this->get('/business/appointments')->assertNotFound();
        $this->get('/business/staff')->assertNotFound();
    }

    public function test_salon_workspace_exposes_appointments_but_not_commerce_routes(): void
    {
        [$user, $tenant] = $this->workspace('salon_beauty');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/services')->assertOk();
        $this->get('/business/appointments')->assertOk();
        $this->get('/business/staff')->assertOk();
        $this->get('/business/products')->assertNotFound();
        $this->get('/business/orders')->assertNotFound();
    }

    public function test_professional_services_workspace_exposes_appointments_not_commerce(): void
    {
        [$user, $tenant] = $this->workspace('professional_services');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/services')->assertOk();
        $this->get('/business/appointments')->assertOk();
        $this->get('/business/products')->assertNotFound();
        $this->get('/business/orders')->assertNotFound();
    }

    public function test_clinic_workspace_exposes_clinical_service_appointments_not_commerce(): void
    {
        [$user, $tenant] = $this->workspace('clinic');

        $this->actingAs($user)->withSession(['current_tenant_id' => $tenant->id]);
        $this->get('/business/services')->assertOk();
        $this->get('/business/appointments')->assertOk();
        $this->get('/business/products')->assertNotFound();
        $this->get('/business/orders')->assertNotFound();
    }

    private function workspace(string $businessType): array
    {
        $user = User::query()->create([
            'name' => 'Vertical Admin',
            'email' => $businessType.'-vertical@example.test',
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $tenant = Tenant::query()->create([
            'name' => ucfirst(str_replace('_', ' ', $businessType)).' Workspace',
            'slug' => $businessType.'-vertical-workspace',
            'business_type' => $businessType,
            'timezone' => 'Asia/Karachi',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);
        $this->activatePaidWorkspace($tenant);

        return [$user, $tenant];
    }
}
