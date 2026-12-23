<?php

namespace Tests\Feature;

use App\Models\BusinessHour;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantReservation;
use App\Models\RestaurantReservationSession;
use App\Models\RestaurantTable;
use App\Models\Tenant;
use App\Services\Restaurant\RestaurantReservationConversationHandler;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantReservationConversationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_whatsapp_reservation_intent_can_include_party_size_up_front(): void
    {
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        $tenant = Tenant::query()->create(['name' => 'Restaurant', 'slug' => 'restaurant-reservation-direct-party']);
        $tenant->forceFill(['business_type' => 'restaurant', 'timezone' => 'UTC'])->save();

        $conversation = TenantContext::runForTenant($tenant->id, function (): Conversation {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '15559876543', 'display_name' => 'Guest']);

            return Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
        });

        TenantContext::runForTenant($tenant->id, function () use ($conversation): void {
            $handler = app(RestaurantReservationConversationHandler::class);
            $reply = $handler->handle($conversation, 'book a table for 4', 'wamid-direct-party');
            $this->assertStringContainsString('What date', $reply);

            // Queue retry for the same inbound message must replay the original
            // response instead of treating "4" as a date in the next state.
            $retryReply = $handler->handle($conversation, 'book a table for 4', 'wamid-direct-party');
            $this->assertSame($reply, $retryReply);

            $session = RestaurantReservationSession::query()->firstOrFail();
            $this->assertSame(4, $session->party_size);
            $this->assertSame('awaiting_date', $session->state);
            $this->assertSame('wamid-direct-party', $session->last_inbound_message_id);
            $this->assertSame($reply, $session->last_reply);
            $this->assertNotSame($reply, $session->getRawOriginal('last_reply'));
        });
    }

    public function test_whatsapp_table_request_collects_guest_date_and_time_then_creates_pending_reservation(): void
    {
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        $tenant = Tenant::query()->create(['name' => 'Restaurant', 'slug' => 'restaurant-reservation-chat']);
        $tenant->forceFill(['business_type' => 'restaurant', 'timezone' => 'UTC'])->save();

        [$customer, $conversation] = TenantContext::runForTenant($tenant->id, function (): array {
            $customer = Customer::query()->create(['whatsapp_wa_id' => '15551234567', 'display_name' => 'Guest']);
            $conversation = Conversation::query()->create([
                'customer_id' => $customer->id,
                'status' => 'open',
                'automation_state' => 'AUTO_ACTIVE',
                'last_message_at' => now(),
            ]);
            RestaurantTable::query()->create(['name' => 'Table 1', 'capacity' => 4, 'active' => true]);
            BusinessHour::query()->create([
                'weekday' => 2,
                'is_closed' => false,
                'opens_at' => '10:00:00',
                'closes_at' => '23:00:00',
            ]);

            return [$customer, $conversation];
        });

        TenantContext::runForTenant($tenant->id, function () use ($tenant, $conversation, $customer): void {
            $handler = app(RestaurantReservationConversationHandler::class);

            $this->assertStringContainsString('How many guests', $handler->handle($conversation, 'book a table', 'wamid-res-start'));
            $this->assertStringContainsString('What date', $handler->handle($conversation, '4', 'wamid-res-guests'));
            $slotReply = $handler->handle($conversation, '2026-12-02', 'wamid-res-date');
            $this->assertStringContainsString('1. 2026-12-02 10:00', $slotReply);
            $this->assertDatabaseCount('restaurant_reservations', 0);

            $invalidSelection = $handler->handle($conversation, '9', 'wamid-res-invalid-slot');
            $this->assertStringContainsString('choose one', strtolower($invalidSelection));
            $this->assertDatabaseCount('restaurant_reservations', 0);

            $reply = $handler->handle($conversation, '1', 'wamid-res-slot-selection');

            $this->assertStringContainsString('not confirmed yet', strtolower($reply));
            $this->assertDatabaseHas('restaurant_reservations', [
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'party_size' => 4,
                'status' => 'pending_confirmation',
                'source' => 'whatsapp',
            ]);
            $reservation = RestaurantReservation::query()->firstOrFail();
            $this->assertSame('request_created', RestaurantReservationSession::query()->firstOrFail()->state);

            $duplicate = $handler->handle($conversation, '1', 'wamid-res-slot-selection');
            $this->assertStringContainsString('sent to the restaurant team', $duplicate);
            $this->assertDatabaseCount('restaurant_reservations', 1);
        });
    }
}
