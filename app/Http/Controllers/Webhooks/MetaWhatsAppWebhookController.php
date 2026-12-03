<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMetaWebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

class MetaWhatsAppWebhookController extends Controller
{
    private const MAX_PAYLOAD_BYTES = 1_048_576;

    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $providedToken = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));
        $expectedToken = config('services.meta.webhook_verify_token');

        if (
            $mode !== 'subscribe'
            || ! is_string($expectedToken)
            || $expectedToken === ''
            || ! is_string($providedToken)
            || ! hash_equals($expectedToken, $providedToken)
            || ! is_string($challenge)
        ) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): Response
    {
        $rawBody = $request->getContent();
        if (strlen($rawBody) > self::MAX_PAYLOAD_BYTES) {
            return response('Payload too large', 413);
        }

        $appSecret = config('services.meta.app_secret');
        $signature = $request->header('X-Hub-Signature-256');

        if (! is_string($appSecret) || $appSecret === '' || ! is_string($signature)) {
            return response('Unauthorized', 401);
        }

        $expectedSignature = 'sha256='.hash_hmac('sha256', $rawBody, $appSecret);
        if (! hash_equals($expectedSignature, $signature)) {
            return response('Unauthorized', 401);
        }

        try {
            $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response('Invalid JSON', 400);
        }

        if (
            ! is_array($payload)
            || ($payload['object'] ?? null) !== 'whatsapp_business_account'
            || ! is_array($payload['entry'] ?? null)
        ) {
            return response('Invalid webhook payload', 400);
        }

        DB::transaction(function () use ($payload): void {
            foreach ($payload['entry'] as $entry) {
                if (! is_array($entry) || ! is_array($entry['changes'] ?? null)) {
                    continue;
                }

                foreach ($entry['changes'] as $change) {
                    if (! is_array($change) || ! is_array($change['value'] ?? null)) {
                        continue;
                    }

                    $value = $change['value'];
                    $phoneNumberId = data_get($value, 'metadata.phone_number_id');
                    $phoneNumberId = is_string($phoneNumberId) ? $phoneNumberId : null;
                    $wabaId = is_string($entry['id'] ?? null) ? $entry['id'] : null;
                    $field = is_string($change['field'] ?? null) ? $change['field'] : 'unknown';

                    $tenantQuery = DB::table('whatsapp_connections')
                        ->join('tenants', 'tenants.id', '=', 'whatsapp_connections.tenant_id')
                        ->where('tenants.status', 'active');

                    if ($phoneNumberId !== null) {
                        $tenantId = $tenantQuery
                            ->where('whatsapp_connections.status', 'active')
                            ->where('whatsapp_connections.phone_number_id', $phoneNumberId)
                            ->value('whatsapp_connections.tenant_id');
                    } elseif ($field === 'account_update' && $wabaId !== null) {
                        // Account-level events must still resolve after a previous event
                        // disabled the connection, so REINSTATE/reconnect notices remain auditable.
                        $tenantIds = $tenantQuery
                            ->where('whatsapp_connections.waba_id', $wabaId)
                            ->distinct()
                            ->pluck('whatsapp_connections.tenant_id');
                        // A WABA shared across workspaces is ambiguous; quarantine it
                        // rather than risking cross-tenant event delivery.
                        $tenantId = $tenantIds->count() === 1 ? $tenantIds->first() : null;
                    } else {
                        $tenantId = null;
                    }
                    $items = [];

                    $contactName = data_get($value, 'contacts.0.profile.name');
                    foreach (($value['messages'] ?? []) as $message) {
                        if (is_array($message)) {
                            if (is_string($contactName) && $contactName !== '') {
                                $message['_contact_name'] = $contactName;
                            }
                            $items[] = ['type' => 'message.received', 'payload' => $message];
                        }
                    }

                    foreach (($value['statuses'] ?? []) as $status) {
                        if (is_array($status)) {
                            $items[] = ['type' => 'message.status', 'payload' => $status];
                        }
                    }

                    if ($items === []) {
                        $items[] = ['type' => $field, 'payload' => $value];
                    }

                    foreach ($items as $item) {
                        $serialized = json_encode([
                            'phone_number_id' => $phoneNumberId,
                            'field' => $field,
                            'type' => $item['type'],
                            'payload' => $item['payload'],
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                        $eventId = (string) Str::uuid();
                        $eventKey = hash('sha256', $serialized);
                        DB::table('webhook_events')->insertOrIgnore([
                            'id' => $eventId,
                            'tenant_id' => $tenantId,
                            'provider' => 'meta_whatsapp',
                            'provider_event_key' => $eventKey,
                            'phone_number_id' => $phoneNumberId,
                            'waba_id' => $wabaId,
                            'event_type' => $item['type'],
                            'payload' => Crypt::encryptString(json_encode($item['payload'], JSON_THROW_ON_ERROR)),
                            'status' => $tenantId ? 'pending' : 'unmatched',
                            'attempts' => 0,
                            'received_at' => now(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        if ($tenantId) {
                            $storedEvent = DB::table('webhook_events')
                                ->where('provider', 'meta_whatsapp')
                                ->where('provider_event_key', $eventKey)
                                ->first(['id', 'status']);

                            if ($storedEvent && $storedEvent->status === 'pending') {
                                ProcessMetaWebhookEvent::dispatch($storedEvent->id)->afterCommit();
                            }
                        }
                    }
                }
            }
        });

        return response('EVENT_RECEIVED', 200)->header('Content-Type', 'text/plain');
    }
}
