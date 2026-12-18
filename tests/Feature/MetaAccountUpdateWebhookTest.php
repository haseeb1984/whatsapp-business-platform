<?php

namespace Tests\Feature;

use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\WhatsAppConnection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetaAccountUpdateWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_deleted_disables_only_connections_for_the_event_waba(): void
    {
        $tenant = $this->tenant('meta-account-deleted');
        $otherTenant = $this->tenant('meta-account-other-tenant');

        $connection = $this->connection($tenant, '111111111111111');
        $otherConnection = $this->connection($otherTenant, '222222222222222');
        $event = $this->event($tenant, '111111111111111', ['event' => 'ACCOUNT_DELETED']);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $connection->id,
            'tenant_id' => $tenant->id,
            'status' => 'disabled',
            'meta_account_event' => 'ACCOUNT_DELETED',
            'meta_account_attention' => true,
        ]);
        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $otherConnection->id,
            'tenant_id' => $otherTenant->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('webhook_events', ['id' => $event->id, 'status' => 'processed']);
    }

    public function test_meta_reinstatement_event_does_not_automatically_reactivate_a_disabled_connection(): void
    {
        $tenant = $this->tenant('meta-account-reinstated');
        $connection = $this->connection($tenant, '333333333333333', 'disabled');
        $event = $this->event($tenant, '333333333333333', [
            'event' => 'DISABLED_UPDATE',
            'ban_info' => ['waba_ban_state' => 'REINSTATE'],
        ]);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $connection->id,
            'status' => 'disabled',
            'meta_account_event' => 'DISABLED_UPDATE',
            'meta_account_attention' => true,
        ]);
    }

    public function test_account_reconnected_does_not_disable_an_active_connection(): void
    {
        $tenant = $this->tenant('meta-account-reconnected-active');
        $connection = $this->connection($tenant, '555555555555555');
        $event = $this->event($tenant, '555555555555555', ['event' => 'ACCOUNT_RECONNECTED']);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $connection->id,
            'status' => 'active',
            'meta_account_event' => 'ACCOUNT_RECONNECTED',
            'meta_account_attention' => false,
        ]);
    }

    public function test_account_reconnected_does_not_reactivate_a_disabled_connection_or_clear_its_attention(): void
    {
        $tenant = $this->tenant('meta-account-reconnected-disabled');
        $connection = $this->connection($tenant, '666666666666666', 'disabled');
        $event = $this->event($tenant, '666666666666666', ['event' => 'ACCOUNT_RECONNECTED']);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $connection->id,
            'status' => 'disabled',
            'meta_account_event' => 'ACCOUNT_RECONNECTED',
            'meta_account_attention' => true,
        ]);
    }

    public function test_partner_app_uninstalled_pauses_the_tenant_waba_connection(): void
    {
        $tenant = $this->tenant('meta-partner-uninstalled');
        $connection = $this->connection($tenant, '444444444444444');
        $event = $this->event($tenant, '444444444444444', [
            'event' => 'PARTNER_APP_UNINSTALLED',
            'waba_info' => ['waba_id' => '444444444444444'],
        ]);

        (new ProcessMetaWebhookEvent($event->id))->handle();

        $this->assertDatabaseHas('whatsapp_connections', [
            'id' => $connection->id,
            'status' => 'disabled',
            'meta_account_event' => 'PARTNER_APP_UNINSTALLED',
            'meta_account_attention' => true,
        ]);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create(['name' => 'Meta Test Workspace', 'slug' => $slug]);
    }

    private function connection(Tenant $tenant, string $wabaId, string $status = 'active'): WhatsAppConnection
    {
        return TenantContext::runForTenant($tenant->id, fn () => WhatsAppConnection::query()->create([
            'phone_number_id' => (string) random_int(100000000000000, 999999999999999),
            'waba_id' => $wabaId,
            'access_token' => 'meta-test-access-token-with-sufficient-length',
            'status' => $status,
        ]));
    }

    private function event(Tenant $tenant, string $wabaId, array $payload): WebhookEvent
    {
        $event = new WebhookEvent();
        $event->forceFill([
            'tenant_id' => $tenant->id,
            'provider' => 'meta_whatsapp',
            'provider_event_key' => hash('sha256', $wabaId.json_encode($payload)),
            'waba_id' => $wabaId,
            'event_type' => 'account_update',
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ])->save();

        return $event;
    }
}
