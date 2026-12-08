<?php

namespace Tests\\Unit;

use App\\Models\\GoogleCalendarConnection;
use App\\Models\\Tenant;
use App\\Models\\WebhookEvent;
use App\\Models\\WhatsAppConnection;
use PHPUnit\\Framework\\TestCase;

class IntegrationSecretsSerializationTest extends TestCase
{
    public function test_whatsapp_and_google_tokens_are_hidden_from_model_serialization(): void
    {
        $whatsapp = new WhatsAppConnection;
        $whatsapp->forceFill(['access_token' => 'whatsapp-secret-token']);

        $calendar = new GoogleCalendarConnection;
        $calendar->forceFill([
            'access_token' => 'google-access-token',
            'refresh_token' => 'google-refresh-token',
        ]);

        $this->assertArrayNotHasKey('access_token', $whatsapp->toArray());
        $this->assertArrayNotHasKey('access_token', $calendar->toArray());
        $this->assertArrayNotHasKey('refresh_token', $calendar->toArray());
    }

    public function test_tenant_settings_and_webhook_payloads_are_hidden_from_model_serialization(): void
    {
        $tenant = new Tenant;
        $tenant->forceFill([
            'name' => 'Example',
            'settings' => [
                'groq_api_key_encrypted' => 'ciphertext',
                'smtp' => ['password_encrypted' => 'ciphertext'],
            ],
        ]);

        $event = new WebhookEvent;
        $event->forceFill(['payload' => ['contacts' => [['profile' => ['name' => 'Private Contact']]]]]);

        $this->assertArrayNotHasKey('settings', $tenant->toArray());
        $this->assertArrayNotHasKey('payload', $event->toArray());
    }
}
