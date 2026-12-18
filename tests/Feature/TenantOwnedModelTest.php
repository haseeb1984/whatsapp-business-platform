<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\Concerns\BelongsToTenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class TenantOwnedModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenant_owned_test_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $table->unique(['tenant_id', 'id']);
            $table->string('value');
            $table->timestamps();
        });
    }

    private function setTenant(Tenant $tenant): void
    {
        app()->instance(TenantContext::class, new TenantContext($tenant, 'business_admin'));
    }

    public function test_it_scopes_reads_and_mutations_to_the_current_tenant(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $tenantB = Tenant::query()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);

        $this->setTenant($tenantA);
        $recordA = TenantOwnedTestRecord::query()->create(['value' => 'A']);
        $this->setTenant($tenantB);
        $recordB = TenantOwnedTestRecord::query()->create(['value' => 'B']);

        $this->setTenant($tenantA);
        $this->assertSame(1, TenantOwnedTestRecord::query()->count());
        $this->assertSame('A', TenantOwnedTestRecord::query()->firstOrFail()->value);
        $this->assertSame(0, TenantOwnedTestRecord::query()->whereKey($recordB->id)->update(['value' => 'tampered']));
        $this->assertSame(0, TenantOwnedTestRecord::query()->whereKey($recordB->id)->delete());

        $this->expectException(LogicException::class);
        TenantOwnedTestRecord::query()->whereKey($recordA->id)->update(['tenant_id' => $tenantB->id]);
    }

    public function test_loaded_model_cannot_be_deleted_under_another_tenant_context(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $tenantB = Tenant::query()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);

        $this->setTenant($tenantA);
        $recordA = TenantOwnedTestRecord::query()->create(['value' => 'A']);

        $this->setTenant($tenantB);
        try {
            $recordA->delete();
            $this->fail('A loaded model from another tenant must not be deletable.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('outside the active tenant context', $exception->getMessage());
        }

        $this->setTenant($tenantA);
        $this->assertDatabaseHas('tenant_owned_test_records', ['id' => $recordA->id, 'tenant_id' => $tenantA->id]);
    }

    public function test_bulk_mutations_remain_tenant_bound_even_if_global_scopes_are_removed(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $tenantB = Tenant::query()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);

        $this->setTenant($tenantA);
        $recordA = TenantOwnedTestRecord::query()->create(['value' => 'A']);
        $this->setTenant($tenantB);
        $recordB = TenantOwnedTestRecord::query()->create(['value' => 'B']);

        $this->setTenant($tenantA);

        $unscopedBuilder = (new TenantOwnedTestRecord)->newQueryWithoutScopes();
        $this->assertSame(1, $unscopedBuilder->count());

        try {
            TenantOwnedTestRecord::withoutGlobalScopes()->whereKey($recordB->id)->update(['value' => 'tampered']);
            $this->fail('Tenant-owned queries must not remove the tenant scope.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('tenant ownership scope cannot be removed', $exception->getMessage());
        }

        try {
            TenantOwnedTestRecord::withoutGlobalScope('tenant')->whereKey($recordB->id)->delete();
            $this->fail('Tenant-owned queries must not remove the tenant scope by name.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('tenant ownership scope cannot be removed', $exception->getMessage());
        }

        $this->assertSame('B', DB::table('tenant_owned_test_records')->where('id', $recordB->id)->value('value'));
        $this->assertSame('A', TenantOwnedTestRecord::query()->findOrFail($recordA->id)->value);
    }

    public function test_truncate_is_blocked_for_tenant_owned_models(): void
    {
        $tenant = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $this->setTenant($tenant);

        $this->expectException(LogicException::class);
        TenantOwnedTestRecord::query()->truncate();
    }

    public function test_it_assigns_the_context_tenant_and_rejects_tenant_id_tampering(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $tenantB = Tenant::query()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);
        $this->setTenant($tenantA);

        $record = TenantOwnedTestRecord::query()->create(['value' => 'safe']);
        $this->assertSame($tenantA->id, $record->tenant_id);

        $this->expectException(LogicException::class);
        TenantOwnedTestRecord::query()->create(['tenant_id' => $tenantB->id, 'value' => 'unsafe']);
    }


    public function test_background_work_gets_an_explicit_context_and_restores_the_previous_context(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $tenantB = Tenant::query()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);
        $this->setTenant($tenantA);

        $result = TenantContext::runForTenant($tenantB->id, function (): string {
            $this->assertSame('system', app(TenantContext::class)->role());
            return app(TenantContext::class)->id();
        });

        $this->assertSame($tenantB->id, $result);
        $this->assertSame($tenantA->id, app(TenantContext::class)->id());
    }

    public function test_background_work_rejects_inactive_tenants(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Paused Business',
            'slug' => 'paused-business',
            'status' => 'suspended',
        ]);

        $this->expectException(LogicException::class);
        TenantContext::runForTenant($tenant->id, fn () => 'should not run');
    }

    public function test_every_business_owned_model_uses_the_tenant_scope_contract(): void
    {
        $tenantOwnedModels = [
            \App\Models\Appointment::class,
            \App\Models\CommerceOrderSession::class,
            \App\Models\CommerceOrderSessionItem::class,
            \App\Models\Order::class,
            \App\Models\OrderItem::class,
            \App\Models\OrderStatusNotification::class,
            \App\Models\Product::class,
            \App\Models\RestaurantReservation::class,
            \App\Models\RestaurantReservationNotification::class,
            \App\Models\RestaurantReservationSession::class,
            \App\Models\RestaurantTable::class,

            \App\Models\AppointmentEvent::class,
            \App\Models\AppointmentReminder::class,
            \App\Models\AppointmentReschedule::class,
            \App\Models\BookingPolicy::class,
            \App\Models\BusinessHoliday::class,
            \App\Models\BusinessHour::class,
            \App\Models\BusinessProfile::class,
            \App\Models\Conversation::class,
            \App\Models\ConversationBookingSession::class,
            \App\Models\ConversationNote::class,
            \App\Models\Customer::class,
            \App\Models\CustomerDeletionRequest::class,
            \App\Models\DataRetentionHold::class,
            \App\Models\Faq::class,
            \App\Models\GoogleCalendarConnection::class,
            \App\Models\InventoryMovement::class,
            \App\Models\Message::class,
            \App\Models\ProfessionalServiceLead::class,
            \App\Models\ProfessionalServiceProposal::class,
            \App\Models\Service::class,
            \App\Models\Staff::class,
            \App\Models\StaffAvailabilityException::class,
            \App\Models\StaffService::class,
            \App\Models\StaffWorkingHour::class,
            \App\Models\WhatsAppConnection::class,
            \App\Models\WhatsAppTemplate::class,
        ];

        foreach ($tenantOwnedModels as $model) {
            $this->assertContains(
                BelongsToTenant::class,
                class_uses($model),
                $model.' must use the fail-closed tenant ownership contract.',
            );
        }
    }

    public function test_tenant_owned_bulk_inserts_bind_rows_to_the_active_tenant(): void
    {
        $tenantA = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $tenantB = Tenant::query()->create(['name' => 'Tenant B', 'slug' => 'tenant-b']);
        $this->setTenant($tenantA);

        TenantOwnedTestRecord::query()->insert([
            ['id' => (string) str()->uuid(), 'value' => 'first'],
            ['id' => (string) str()->uuid(), 'value' => 'second'],
        ]);

        $this->assertSame(2, TenantOwnedTestRecord::query()->count());
        $this->assertSame(
            2,
            DB::table('tenant_owned_test_records')->where('tenant_id', $tenantA->id)->count(),
        );

        try {
            TenantOwnedTestRecord::query()->insert([
                'id' => (string) str()->uuid(),
                'tenant_id' => $tenantB->id,
                'value' => 'spoofed',
            ]);
            $this->fail('A bulk insert must not spoof another tenant ID.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('another tenant', $exception->getMessage());
        }
    }

    public function test_tenant_owned_upserts_require_tenant_in_unique_key(): void
    {
        $tenant = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $this->setTenant($tenant);

        try {
            TenantOwnedTestRecord::query()->upsert([
                ['id' => (string) str()->uuid(), 'value' => 'unsafe'],
            ], ['id'], ['value']);
            $this->fail('Upsert without tenant_id in its unique key should be blocked.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('include tenant_id', $exception->getMessage());
        }

        $id = (string) str()->uuid();
        TenantOwnedTestRecord::query()->upsert([
            ['id' => $id, 'value' => 'safe'],
        ], ['tenant_id', 'id'], ['value']);

        $this->assertSame('safe', TenantOwnedTestRecord::query()->findOrFail($id)->value);
    }

    public function test_tenant_owned_update_or_insert_is_blocked(): void
    {
        $tenant = Tenant::query()->create(['name' => 'Tenant A', 'slug' => 'tenant-a']);
        $this->setTenant($tenant);

        $this->expectException(LogicException::class);
        TenantOwnedTestRecord::query()->updateOrInsert(
            ['value' => 'unsafe'],
            ['tenant_id' => $tenant->id],
        );
    }

    public function test_tenant_owned_queries_fail_closed_without_context(): void
    {
        app()->forgetInstance(TenantContext::class);

        $this->expectException(LogicException::class);
        TenantOwnedTestRecord::query()->count();
    }
}

class TenantOwnedTestRecord extends Model
{
    use HasUuids;
    use \App\Models\Concerns\BelongsToTenant;

    protected $table = 'tenant_owned_test_records';
    protected $fillable = ['tenant_id', 'value'];
}
