<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ApplyDataRetention extends Command
{
    protected $signature = 'data-retention:apply {--tenant=}';

    protected $description = 'Apply each tenant workspace data-retention policy in bounded batches';

    public function handle(): int
    {
        $tenantId = $this->option('tenant');
        $totals = ['messages' => 0, 'webhooks' => 0, 'audit' => 0];

        $applyForTenant = function (Tenant $tenant) use (&$totals): void {
            $policy = array_merge([
                'messages_days' => 365,
                'webhook_payload_days' => 30,
                'audit_days' => 2555,
            ], is_array($tenant->settings['retention_policy'] ?? null) ? $tenant->settings['retention_policy'] : []);

            $messageCutoff = now()->subDays(max(30, min(2555, (int) $policy['messages_days'])));
            $webhookCutoff = now()->subDays(max(7, min(90, (int) $policy['webhook_payload_days'])));
            $auditCutoff = now()->subDays(max(365, min(3650, (int) $policy['audit_days'])));

            $activeHolds = fn (string $recordType) => DB::table('data_retention_holds')
                ->select('record_id')
                ->where('tenant_id', $tenant->id)
                ->where('record_type', $recordType)
                ->whereNull('released_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));

            $hasCustomerRelatedHold = function (string $customerId) use ($tenant): bool {
                $conversationIds = DB::table('conversations')->select('id')
                    ->where('tenant_id', $tenant->id)->where('customer_id', $customerId);
                $messageIds = DB::table('messages')->select('id')
                    ->where('tenant_id', $tenant->id)->whereIn('conversation_id', clone $conversationIds);
                $orderIds = DB::table('orders')->select('id')
                    ->where('tenant_id', $tenant->id)->where('customer_id', $customerId);
                $appointmentIds = DB::table('appointments')->select('id')
                    ->where('tenant_id', $tenant->id)->where('customer_id', $customerId);
                $reservationIds = DB::table('restaurant_reservations')->select('id')
                    ->where('tenant_id', $tenant->id)->where('customer_id', $customerId);
                $leadIds = DB::table('professional_service_leads')->select('id')
                    ->where('tenant_id', $tenant->id)->where('customer_id', $customerId);
                $proposalIds = DB::table('professional_service_proposals')->select('id')
                    ->where('tenant_id', $tenant->id)->whereIn('lead_id', clone $leadIds);

                return DB::table('data_retention_holds')
                    ->where('tenant_id', $tenant->id)
                    ->whereNull('released_at')
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->where(function ($query) use ($customerId, $conversationIds, $messageIds, $orderIds, $appointmentIds, $reservationIds, $leadIds, $proposalIds): void {
                        $query->where(fn ($q) => $q->where('record_type', 'customer')->where('record_id', $customerId))
                            ->orWhere(fn ($q) => $q->where('record_type', 'conversation')->whereIn('record_id', clone $conversationIds))
                            ->orWhere(fn ($q) => $q->where('record_type', 'message')->whereIn('record_id', clone $messageIds))
                            ->orWhere(fn ($q) => $q->where('record_type', 'order')->whereIn('record_id', clone $orderIds))
                            ->orWhere(fn ($q) => $q->where('record_type', 'appointment')->whereIn('record_id', clone $appointmentIds))
                            ->orWhere(fn ($q) => $q->where('record_type', 'restaurant_reservation')->whereIn('record_id', clone $reservationIds))
                            ->orWhere(fn ($q) => $q->where('record_type', 'professional_service_lead')->whereIn('record_id', clone $leadIds))
                            ->orWhere(fn ($q) => $q->where('record_type', 'professional_service_proposal')->whereIn('record_id', clone $proposalIds));
                    })
                    ->exists();
            };

            DB::table('conversations')
                ->where('tenant_id', $tenant->id)
                ->whereNotIn('id', $activeHolds('conversation'))
                ->whereNotIn('customer_id', $activeHolds('customer'))
                ->whereNotNull('last_message_at')
                ->where('last_message_at', '<', $messageCutoff)
                ->select('id')
                ->orderBy('id')
                ->chunk(500, function ($conversations) use (&$totals, $tenant, $activeHolds, $messageCutoff): void {
                    $ids = $conversations->pluck('id')->all();
                    if ($ids === []) {
                        return;
                    }

                    DB::transaction(function () use (&$totals, $tenant, $activeHolds, $messageCutoff, $ids): void {
                        // Match legal-hold placement's customer-first row-lock order so a hold cannot race message redaction.
                        $customerIds = DB::table('conversations')
                            ->where('tenant_id', $tenant->id)
                            ->whereIn('id', $ids)
                            ->whereNotNull('customer_id')
                            ->orderBy('customer_id')
                            ->pluck('customer_id')
                            ->unique()
                            ->values();

                        foreach ($customerIds as $customerId) {
                            DB::table('customers')
                                ->where('tenant_id', $tenant->id)
                                ->where('id', $customerId)
                                ->lockForUpdate()
                                ->first();
                        }

                        $eligibleConversationIds = DB::table('conversations')
                            ->where('tenant_id', $tenant->id)
                            ->whereIn('id', $ids)
                            ->whereNotNull('last_message_at')
                            ->where('last_message_at', '<', $messageCutoff)
                            ->whereNotIn('id', $activeHolds('conversation'))
                            ->whereNotIn('customer_id', $activeHolds('customer'))
                            ->pluck('id')
                            ->all();

                        if ($eligibleConversationIds === []) {
                            return;
                        }

                        $totals['messages'] += DB::table('messages')
                            ->where('tenant_id', $tenant->id)
                            ->whereIn('conversation_id', $eligibleConversationIds)
                            ->whereNotIn('id', $activeHolds('message'))
                            ->where(function ($query): void {
                                $query->whereNotNull('body')->orWhereNotNull('metadata');
                            })
                            ->update(['body' => null, 'metadata' => null]);
                    });
                });

            \App\Models\WebhookEvent::query()
                ->where('tenant_id', $tenant->id)
                ->where('received_at', '<', $webhookCutoff)
                ->whereIn('status', ['processed', 'failed'])
                ->whereNotNull('payload')
                ->orderBy('id')
                ->chunkById(300, function ($events) use (&$totals, $tenant, $webhookCutoff, $hasCustomerRelatedHold): void {
                    foreach ($events as $event) {
                        $payload = $event->payload;
                        $recipient = match ($event->event_type) {
                            'message.received' => is_array($payload) ? ($payload['from'] ?? null) : null,
                            'message.status' => is_array($payload) ? ($payload['recipient_id'] ?? null) : null,
                            default => null,
                        };

                        $customerId = is_string($recipient)
                            ? DB::table('customers')
                                ->where('tenant_id', $tenant->id)
                                ->where('whatsapp_wa_id', $recipient)
                                ->value('id')
                            : null;

                        DB::transaction(function () use (&$totals, $tenant, $event, $customerId, $webhookCutoff, $hasCustomerRelatedHold): void {
                            if ($customerId !== null) {
                                $customer = DB::table('customers')
                                    ->where('tenant_id', $tenant->id)
                                    ->where('id', $customerId)
                                    ->lockForUpdate()
                                    ->first();

                                if ($customer && ! str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                                    if ($hasCustomerRelatedHold((string) $customerId)) {
                                        return;
                                    }
                                }
                            }

                            $totals['webhooks'] += DB::table('webhook_events')
                                ->where('tenant_id', $tenant->id)
                                ->where('id', $event->id)
                                ->where('received_at', '<', $webhookCutoff)
                                ->whereIn('status', ['processed', 'failed'])
                                ->whereNotNull('payload')
                                ->update(['payload' => null, 'updated_at' => now()]);
                        });
                    }
                });

            DB::table('audit_events')
                ->where('tenant_id', $tenant->id)
                ->where('created_at', '<', $auditCutoff)
                ->orderBy('id')
                ->chunkById(500, function ($events) use (&$totals, $tenant, $activeHolds, $auditCutoff): void {
                    $ids = $events->pluck('id')->all();
                    if ($ids === []) {
                        return;
                    }

                    DB::transaction(function () use (&$totals, $tenant, $activeHolds, $ids, $auditCutoff): void {
                        // Legal-hold creation locks the audit row before inserting the hold.
                        // Lock and recheck in a fresh statement before deleting old audit data.
                        $lockedIds = DB::table('audit_events')
                            ->where('tenant_id', $tenant->id)
                            ->whereIn('id', $ids)
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->pluck('id')
                            ->all();

                        if ($lockedIds === []) {
                            return;
                        }

                        $totals['audit'] += DB::table('audit_events')
                            ->where('tenant_id', $tenant->id)
                            ->whereIn('id', $lockedIds)
                            ->where('created_at', '<', $auditCutoff)
                            ->whereNotIn('id', $activeHolds('audit_event'))
                            ->delete();
                    });
                });
        };

        if (is_string($tenantId) && $tenantId !== '') {
            $tenant = Tenant::query()->findOrFail($tenantId);
            $applyForTenant($tenant);
        } else {
            Tenant::query()->orderBy('id')->chunkById(100, function ($tenants) use ($applyForTenant): void {
                foreach ($tenants as $tenant) {
                    $applyForTenant($tenant);
                }
            });
        }

        // Unmatched webhook events have no tenant policy or legal-hold owner. Apply
        // the platform's maximum supported webhook retention window (90 days) so
        // unresolved provider payloads cannot remain stored indefinitely.
        $unmatchedWebhookCutoff = now()->subDays(90);
        DB::table('webhook_events')
            ->whereNull('tenant_id')
            ->where('status', 'unmatched')
            ->where('received_at', '<', $unmatchedWebhookCutoff)
            ->whereNotNull('payload')
            ->orderBy('id')
            ->chunkById(300, function ($events) use (&$totals, $unmatchedWebhookCutoff): void {
                $ids = $events->pluck('id')->all();
                if ($ids === []) {
                    return;
                }

                DB::transaction(function () use (&$totals, $ids, $unmatchedWebhookCutoff): void {
                    $totals['webhooks'] += DB::table('webhook_events')
                        ->whereNull('tenant_id')
                        ->whereIn('id', $ids)
                        ->where('status', 'unmatched')
                        ->where('received_at', '<', $unmatchedWebhookCutoff)
                        ->whereNotNull('payload')
                        ->update(['payload' => null, 'updated_at' => now()]);
                });
            });

        $this->info(sprintf(
            'Retention applied: %d message records redacted, %d webhook payloads purged, %d audit events removed.',
            $totals['messages'],
            $totals['webhooks'],
            $totals['audit'],
        ));

        return self::SUCCESS;
    }
}
