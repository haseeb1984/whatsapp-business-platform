<?php

namespace App\Jobs;

use App\Enums\MessageActor;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantReservation;
use App\Models\Message;
use App\Models\RestaurantReservationNotification;
use App\Services\Billing\FeatureEntitlement;
use App\Services\Billing\SubscriptionEntitlement;
use App\Services\Messaging\WhatsAppMessageService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendRestaurantReservationNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $notificationId,
    ) {
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(WhatsAppMessageService $messenger): void
    {
        TenantContext::runForTenant($this->tenantId, function () use ($messenger): void {
            $tenant = app(TenantContext::class)->tenant();
            $failureReason = ! app(SubscriptionEntitlement::class)->hasPaidAccess($tenant)
                ? 'paid_access_inactive'
                : (! app(FeatureEntitlement::class)->allows($tenant, 'restaurant_operations') ? 'feature_not_enabled' : null);

            if ($failureReason !== null) {
                $snapshot = RestaurantReservationNotification::query()->find($this->notificationId);
                if ($snapshot) {
                    $this->persistProcessingOutcome($snapshot->restaurant_reservation_id, [
                        'status' => 'needs_staff_action',
                        'failure_reason' => $failureReason,
                    ], ['pending']);
                }

                return;
            }

            $notification = DB::transaction(function (): ?RestaurantReservationNotification {
                // Match deletion's customer-first lock order. Read snapshots without
                // locks, then serialize on the customer before claiming the notification.
                $snapshot = RestaurantReservationNotification::query()->find($this->notificationId);
                if (! $snapshot || $snapshot->status !== 'pending') {
                    return null;
                }

                $reservationSnapshot = RestaurantReservation::query()->find($snapshot->restaurant_reservation_id);
                $customer = $reservationSnapshot
                    ? Customer::query()
                        ->where('tenant_id', $this->tenantId)
                        ->whereKey($reservationSnapshot->customer_id)
                        ->lockForUpdate()
                        ->first()
                    : null;

                $record = RestaurantReservationNotification::query()->lockForUpdate()->find($this->notificationId);
                if (! $record || $record->status !== 'pending') {
                    return null;
                }

                if (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                    $record->forceFill([
                        'status' => 'not_applicable',
                        'message_id' => null,
                        'failure_reason' => 'customer_deleted',
                    ])->save();

                    return null;
                }

                $reservation = RestaurantReservation::query()->lockForUpdate()->find($record->restaurant_reservation_id);
                if (! $reservation || $reservation->customer_id !== $customer->id) {
                    $record->forceFill([
                        'status' => 'not_applicable',
                        'message_id' => null,
                        'failure_reason' => 'customer_unavailable',
                    ])->save();

                    return null;
                }

                $record->forceFill(['status' => 'processing'])->save();

                return $record->load(['reservation.restaurantTable']);
            });

            if (! $notification) {
                return;
            }

            $reservation = $notification->reservation;
            if (! $reservation || ! in_array($reservation->status, ['confirmed', 'cancelled'], true)) {
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, ['status' => 'not_applicable', 'failure_reason' => 'reservation_state_changed']);
                return;
            }

            $conversation = Conversation::query()
                ->where('customer_id', $reservation->customer_id)
                ->where('status', 'open')
                ->orderByDesc('last_message_at')
                ->first();

            if (! $conversation) {
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, ['status' => 'needs_staff_action', 'failure_reason' => 'no_open_conversation']);
                return;
            }

            if ($conversation->automation_state !== 'AUTO_ACTIVE') {
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, ['status' => 'needs_staff_action', 'failure_reason' => 'conversation_handed_over']);
                return;
            }

            $lastInbound = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'inbound')
                ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                ->first();

            // Older inbound records may not have provider sent_at populated.
            // Use the persisted creation time as a safe fallback for the 24h window.
            $lastInboundAt = $lastInbound?->sent_at ?? $lastInbound?->created_at;

            if (! $lastInboundAt || $lastInboundAt->lt(CarbonImmutable::now()->subHours(24))) {
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, ['status' => 'template_required', 'failure_reason' => 'customer_service_window_closed']);
                return;
            }

            $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
            $when = $reservation->starts_at?->setTimezone($timezone)->format('D, d M Y H:i');
            $table = $reservation->restaurantTable?->name;
            $body = $notification->event === 'confirmed'
                ? 'Your restaurant table reservation is confirmed for '.$reservation->party_size.' guests on '.$when.($table ? ' at '.$table : '').'. We look forward to welcoming you.'
                : 'Your restaurant table reservation for '.$when.' has been cancelled. Please contact the restaurant if you need help.';

            try {
                $message = $messenger->sendText($conversation, $body, MessageActor::Automation, null, null, null, ['restaurant_notification_id' => $notification->id]);
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, ['status' => 'queued', 'message_id' => $message->id, 'failure_reason' => null]);
            } catch (ValidationException $exception) {
                $reason = str_contains(strtolower($exception->getMessage()), '24-hour') ? 'customer_service_window_closed' : 'whatsapp_send_not_available';
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, [
                    'status' => $reason === 'customer_service_window_closed' ? 'template_required' : 'needs_staff_action',
                    'failure_reason' => $reason,
                ]);
            } catch (Throwable $exception) {
                report($exception);
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, ['status' => 'needs_staff_action', 'failure_reason' => 'whatsapp_delivery_enqueue_failed']);
            }
        });
    }
    private function persistProcessingOutcome(string $reservationId, array $attributes, array $allowedStatuses = ['processing']): void
    {
        DB::transaction(function () use ($reservationId, $attributes, $allowedStatuses): void {
            // Recheck under the same customer-first lock order as deletion. A
            // deletion may commit after this job claims the notification.
            $reservation = RestaurantReservation::query()->find($reservationId);
            $customer = $reservation
                ? Customer::query()
                    ->where('tenant_id', $this->tenantId)
                    ->whereKey($reservation->customer_id)
                    ->lockForUpdate()
                    ->first()
                : null;
            $record = RestaurantReservationNotification::query()->lockForUpdate()->find($this->notificationId);
            if (! $record || ! in_array($record->status, $allowedStatuses, true)) {
                return;
            }

            if (! $reservation) {
                $record->forceFill([
                    'status' => 'not_applicable',
                    'message_id' => null,
                    'failure_reason' => 'customer_unavailable',
                ])->save();

                return;
            }

            if (! $customer || str_starts_with((string) $customer->whatsapp_wa_id, 'deleted-')) {
                $record->forceFill([
                    'status' => 'not_applicable',
                    'message_id' => null,
                    'failure_reason' => 'customer_deleted',
                ])->save();

                return;
            }

            $record->forceFill($attributes)->save();
        });
    }

    public function failed(Throwable $exception): void
    {
        TenantContext::runForTenant($this->tenantId, function (): void {
            $notification = RestaurantReservationNotification::query()->find($this->notificationId);
            if ($notification) {
                $this->persistProcessingOutcome($notification->restaurant_reservation_id, [
                    'status' => 'needs_staff_action',
                    'failure_reason' => 'notification_job_failed',
                ]);
            }
        });

        report($exception);
    }


}
