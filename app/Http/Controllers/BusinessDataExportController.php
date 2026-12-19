<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Order;
use App\Models\BillingInvoice;
use App\Models\Appointment;
use App\Models\RestaurantReservation;
use App\Models\ProfessionalServiceLead;
use App\Models\ProfessionalServiceProposal;
use App\Models\AuditEvent;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessDataExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $format = $request->validate(['format' => ['nullable', 'in:json,csv']])['format'] ?? 'json';
        $tenantId = app(TenantContext::class)->id();
        $filename = 'business-data-'.$tenantId.'-'.now()->format('Ymd-His').'.'.($format === 'csv' ? 'csv' : 'json');

        return response()->streamDownload(function () use ($format, $tenantId): void {
            TenantContext::runForTenant($tenantId, function () use ($format, $tenantId): void {
            if ($format === 'csv') {
                $out = fopen('php://output', 'w');
                $writeCsv = static function (array $row) use ($out): void {
                    $safeRow = array_map(static function ($value) {
                        if (! is_string($value)) {
                            return $value;
                        }

                        return preg_match('/^[\\x00-\\x20]*[=+@-]/u', $value) === 1 ? "'".$value : $value;
                    }, $row);

                    fputcsv($out, $safeRow);
                };
                $writeCsv(['record_type', 'record_id', 'customer_id', 'conversation_id', 'created_at', 'direction', 'message_type', 'body', 'delivery_status', 'customer_name', 'whatsapp_wa_id', 'record_data']);
                Customer::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($customers) use ($out, $writeCsv): void {
                    foreach ($customers as $customer) {
                        $writeCsv(['customer', $customer->id, $customer->id, '', $customer->created_at?->toIso8601String(), '', '', '', '', $customer->display_name, $customer->whatsapp_wa_id, '']);
                    }
                });
                Conversation::query()->with(['customer', 'bookingSession' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($conversations) use ($out, $writeCsv): void {
                    foreach ($conversations as $conversation) {
                        $writeCsv(['conversation', $conversation->id, $conversation->customer_id, $conversation->id, $conversation->created_at?->toIso8601String(), '', '', '', $conversation->status, $conversation->customer?->display_name, $conversation->customer?->whatsapp_wa_id, json_encode(['automation_state'=>$conversation->automation_state,'assigned_user_id'=>$conversation->assigned_user_id,'handover_requested_at'=>$conversation->handover_requested_at?->toIso8601String(),'handover_reason'=>$conversation->handover_reason,'last_message_at'=>$conversation->last_message_at?->toIso8601String(),'labels'=>$conversation->labels,'booking_session'=>($conversation->bookingSession ? ['state'=>$conversation->bookingSession->state,'service_id'=>$conversation->bookingSession->service_id,'staff_id'=>$conversation->bookingSession->staff_id,'local_date'=>$conversation->bookingSession->local_date?->toDateString(),'offered_services'=>$conversation->bookingSession->offered_services,'offered_staff'=>$conversation->bookingSession->offered_staff,'offered_slots'=>$conversation->bookingSession->offered_slots,'appointment_id'=>$conversation->bookingSession->appointment_id,'expires_at'=>$conversation->bookingSession->expires_at?->toIso8601String()] : null)], JSON_UNESCAPED_UNICODE)]);
                    }
                });
                Message::query()->with(['conversation.customer'])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($messages) use ($out, $writeCsv): void {
                    foreach ($messages as $message) {
                        $writeCsv(['message', $message->id, $message->conversation?->customer?->id, $message->conversation_id, $message->created_at?->toIso8601String(), $message->direction, $message->message_type, $message->body, $message->delivery_status, $message->conversation?->customer?->display_name, $message->conversation?->customer?->whatsapp_wa_id, json_encode(['reply_to_message_id'=>$message->reply_to_message_id,'reminder_id'=>$message->reminder_id,'provider_message_id'=>$message->provider_message_id,'metadata'=>$message->metadata,'sent_at'=>$message->sent_at?->toIso8601String()], JSON_UNESCAPED_UNICODE)]);
                    }
                });
                ConversationNote::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($notes) use ($out, $writeCsv): void {
                    foreach ($notes as $note) {
                        $writeCsv(['conversation_note', $note->id, '', $note->conversation_id, $note->created_at?->toIso8601String(), '', '', $note->body, '', '', '', '']);
                    }
                });
                Order::query()->with(['items', 'statusNotifications' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($orders) use ($out, $writeCsv): void {
                    foreach ($orders as $order) {
                        $writeCsv(['order', $order->id, $order->customer_id, '', $order->created_at?->toIso8601String(), '', '', json_encode(['order_number'=>$order->order_number,'subtotal_amount'=>$order->subtotal_amount,'shipping_amount'=>$order->shipping_amount,'total_amount'=>$order->total_amount,'currency'=>$order->currency,'customer_note'=>$order->customer_note,'shipping_address'=>$order->shipping_address,'fulfillment_type'=>$order->fulfillment_type,'delivery_zone_name'=>$order->delivery_zone_name,'delivery_fee_pending'=>$order->delivery_fee_pending,'placed_at'=>$order->placed_at?->toIso8601String(),'fulfilled_at'=>$order->fulfilled_at?->toIso8601String(),'estimated_ready_at'=>$order->estimated_ready_at?->toIso8601String(),'items'=>$order->items->map(fn ($item) => ['name'=>$item->product_name,'sku'=>$item->sku,'quantity'=>$item->quantity,'unit_price'=>$item->unit_price,'base_unit_price'=>$item->base_unit_price,'preparation_minutes_snapshot'=>$item->preparation_minutes_snapshot,'line_total'=>$item->line_total,'modifiers_snapshot'=>$item->modifiers_snapshot,'variant_snapshot'=>$item->variant_snapshot,'kitchen_status'=>$item->kitchen_status,'kitchen_started_at'=>$item->kitchen_started_at?->toIso8601String(),'kitchen_ready_at'=>$item->kitchen_ready_at?->toIso8601String()])->all(),'status_notifications'=>$order->statusNotifications->map(fn ($notification) => ['id'=>$notification->id,'event'=>$notification->event,'status'=>$notification->status,'failure_reason'=>$notification->failure_reason,'created_at'=>$notification->created_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE), $order->status, $order->customer_name, $order->customer_phone]);
                    }
                });
                BillingInvoice::query()->with('payments')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($invoices) use ($out, $writeCsv): void {
                    foreach ($invoices as $invoice) {
                        $writeCsv(['invoice', $invoice->id, '', '', $invoice->issued_at?->toDateString(), '', '', json_encode(['invoice_number'=>$invoice->invoice_number,'currency'=>$invoice->currency,'subtotal'=>$invoice->subtotal,'discount_total'=>$invoice->discount_total,'total'=>$invoice->total,'line_items'=>$invoice->line_items,'due_at'=>$invoice->due_at?->toDateString(),'paid_at'=>$invoice->paid_at?->toIso8601String(),'voided_at'=>$invoice->voided_at?->toIso8601String(),'payments'=>$invoice->payments->map(fn ($payment) => ['id'=>$payment->id,'amount'=>$payment->amount,'currency'=>$payment->currency,'status'=>$payment->status,'transaction_reference'=>$payment->transaction_reference,'customer_note'=>$payment->customer_note,'review_note'=>$payment->review_note,'reviewed_at'=>$payment->reviewed_at?->toIso8601String(),'submitted_at'=>$payment->created_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE), $invoice->status, '', '']);
                    }
                });
                Appointment::query()->with(['customer', 'events' => fn ($query) => $query->where('tenant_id', $tenantId), 'reminders' => fn ($query) => $query->where('tenant_id', $tenantId), 'reschedules' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($appointments) use ($out, $writeCsv): void {
                    foreach ($appointments as $appointment) {
                        $writeCsv(['appointment', $appointment->id, $appointment->customer_id, '', $appointment->created_at?->toIso8601String(), '', '', json_encode(['service_name'=>$appointment->service_name,'starts_at'=>$appointment->starts_at?->toIso8601String(),'ends_at'=>$appointment->ends_at?->toIso8601String(),'price_amount'=>$appointment->price_amount,'currency'=>$appointment->currency,'reserved_starts_at'=>$appointment->reserved_starts_at?->toIso8601String(),'reserved_ends_at'=>$appointment->reserved_ends_at?->toIso8601String(),'calendar_sync_status'=>$appointment->calendar_sync_status,'external_event_id'=>$appointment->external_event_id,'external_calendar_id'=>$appointment->external_calendar_id,'events'=>$appointment->events->map(fn ($event) => ['id'=>$event->id,'event_type'=>$event->event_type,'actor_type'=>$event->actor_type,'actor_id'=>$event->actor_id,'metadata'=>$event->metadata,'created_at'=>$event->created_at?->toIso8601String()])->all(),'reminders'=>$appointment->reminders->map(fn ($reminder) => ['id'=>$reminder->id,'channel'=>$reminder->channel,'reminder_type'=>$reminder->reminder_type,'scheduled_at'=>$reminder->scheduled_at?->toIso8601String(),'status'=>$reminder->status,'attempts'=>$reminder->attempts,'queued_at'=>$reminder->queued_at?->toIso8601String(),'sent_at'=>$reminder->sent_at?->toIso8601String(),'provider_message_id'=>$reminder->provider_message_id,'last_error'=>$reminder->last_error])->all(),'reschedules'=>$appointment->reschedules->map(fn ($reschedule) => ['id'=>$reschedule->id,'old_starts_at'=>$reschedule->old_starts_at?->toIso8601String(),'old_ends_at'=>$reschedule->old_ends_at?->toIso8601String(),'new_starts_at'=>$reschedule->new_starts_at?->toIso8601String(),'new_ends_at'=>$reschedule->new_ends_at?->toIso8601String(),'old_reserved_starts_at'=>$reschedule->old_reserved_starts_at?->toIso8601String(),'old_reserved_ends_at'=>$reschedule->old_reserved_ends_at?->toIso8601String(),'new_reserved_starts_at'=>$reschedule->new_reserved_starts_at?->toIso8601String(),'new_reserved_ends_at'=>$reschedule->new_reserved_ends_at?->toIso8601String(),'status'=>$reschedule->status,'idempotency_key'=>$reschedule->idempotency_key,'last_error'=>$reschedule->last_error,'created_at'=>$reschedule->created_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE), $appointment->status, $appointment->customer?->display_name, $appointment->customer?->whatsapp_wa_id]);
                    }
                });
                RestaurantReservation::query()->with(['notifications' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($reservations) use ($writeCsv): void {
                    foreach ($reservations as $reservation) {
                        $writeCsv(['restaurant_reservation', $reservation->id, $reservation->customer_id, '', $reservation->created_at?->toIso8601String(), '', '', json_encode(['restaurant_table_id'=>$reservation->restaurant_table_id,'party_size'=>$reservation->party_size,'idempotency_key'=>$reservation->idempotency_key,'hold_expires_at'=>$reservation->hold_expires_at?->toIso8601String(),'source'=>$reservation->source,'starts_at'=>$reservation->starts_at?->toIso8601String(),'ends_at'=>$reservation->ends_at?->toIso8601String(),'customer_note'=>$reservation->customer_note,'confirmed_at'=>$reservation->confirmed_at?->toIso8601String(),'cancelled_at'=>$reservation->cancelled_at?->toIso8601String(),'notifications'=>$reservation->notifications->map(fn ($notification) => ['id'=>$notification->id,'event'=>$notification->event,'status'=>$notification->status,'message_id'=>$notification->message_id,'failure_reason'=>$notification->failure_reason,'created_at'=>$notification->created_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE), $reservation->status, '', '']);
                    }
                });
                ProfessionalServiceLead::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($leads) use ($writeCsv): void {
                    foreach ($leads as $lead) {
                        $writeCsv(['professional_service_lead', $lead->id, $lead->customer_id, $lead->conversation_id, $lead->created_at?->toIso8601String(), '', '', json_encode(['title'=>$lead->title,'service_interest'=>$lead->service_interest,'scope_summary'=>$lead->scope_summary,'budget_currency'=>$lead->budget_currency,'budget_amount'=>$lead->budget_amount,'preferred_timeline'=>$lead->preferred_timeline,'assigned_user_id'=>$lead->assigned_user_id,'qualification_data'=>$lead->qualification_data,'qualified_at'=>$lead->qualified_at?->toIso8601String(),'converted_at'=>$lead->converted_at?->toIso8601String(),'closed_at'=>$lead->closed_at?->toIso8601String()], JSON_UNESCAPED_UNICODE), $lead->status, '', '']);
                    }
                });
                ProfessionalServiceProposal::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($proposals) use ($writeCsv): void {
                    foreach ($proposals as $proposal) {
                        $writeCsv(['professional_service_proposal', $proposal->id, '', '', $proposal->created_at?->toIso8601String(), '', '', json_encode(['lead_id'=>$proposal->lead_id,'revision'=>$proposal->revision,'created_by_user_id'=>$proposal->created_by_user_id,'approved_by_user_id'=>$proposal->approved_by_user_id,'title'=>$proposal->title,'scope_summary'=>$proposal->scope_summary,'line_items'=>$proposal->line_items,'subtotal_amount'=>$proposal->subtotal_amount,'tax_amount'=>$proposal->tax_amount,'total_amount'=>$proposal->total_amount,'currency'=>$proposal->currency,'valid_until'=>$proposal->valid_until?->toIso8601String(),'approved_at'=>$proposal->approved_at?->toIso8601String(),'sent_at'=>$proposal->sent_at?->toIso8601String(),'accepted_at'=>$proposal->accepted_at?->toIso8601String(),'declined_at'=>$proposal->declined_at?->toIso8601String(),'withdrawn_at'=>$proposal->withdrawn_at?->toIso8601String()], JSON_UNESCAPED_UNICODE), $proposal->status, '', '']);
                    }
                });
                AuditEvent::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($events) use ($writeCsv): void {
                    foreach ($events as $event) {
                        $writeCsv(['audit_event', $event->id, '', '', $event->created_at?->toIso8601String(), '', '', json_encode(['actor_user_id' => $event->actor_user_id, 'event' => $event->event, 'subject_type' => $event->subject_type, 'subject_id' => $event->subject_id, 'ip_address' => $event->ip_address, 'user_agent' => $event->user_agent, 'metadata' => $event->metadata], JSON_UNESCAPED_UNICODE), '', '', '', '']);
                    }
                });
                fclose($out);
                return;
            }

            $stream = fopen('php://output', 'w');
            fwrite($stream, "{\"exported_at\":".json_encode(now()->toIso8601String()).",\"customers\":[");
            $first = true;
            Customer::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($customers) use ($stream, &$first): void {
                foreach ($customers as $customer) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id' => $customer->id, 'display_name' => $customer->display_name, 'whatsapp_wa_id' => $customer->whatsapp_wa_id, 'profile_metadata' => $customer->profile_metadata, 'created_at' => $customer->created_at?->toIso8601String(), 'updated_at' => $customer->updated_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"conversations\":[");
            $first = true;
            Conversation::query()->with(['customer:id,display_name,whatsapp_wa_id', 'bookingSession' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($conversations) use ($stream, &$first): void {
                foreach ($conversations as $conversation) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode([
                        'id' => $conversation->id,
                        'customer_id' => $conversation->customer_id,
                        'customer' => ($conversation->customer ? ['id' => $conversation->customer->id, 'display_name' => $conversation->customer->display_name, 'whatsapp_wa_id' => $conversation->customer->whatsapp_wa_id] : null),
                        'status' => $conversation->status,
                        'automation_state' => $conversation->automation_state,
                        'assigned_user_id' => $conversation->assigned_user_id,
                        'handover_requested_at' => $conversation->handover_requested_at?->toIso8601String(),
                        'handover_reason' => $conversation->handover_reason,
                        'labels' => $conversation->labels,
                        'booking_session' => ($conversation->bookingSession ? ['state'=>$conversation->bookingSession->state,'service_id'=>$conversation->bookingSession->service_id,'staff_id'=>$conversation->bookingSession->staff_id,'local_date'=>$conversation->bookingSession->local_date?->toDateString(),'offered_services'=>$conversation->bookingSession->offered_services,'offered_staff'=>$conversation->bookingSession->offered_staff,'offered_slots'=>$conversation->bookingSession->offered_slots,'appointment_id'=>$conversation->bookingSession->appointment_id,'expires_at'=>$conversation->bookingSession->expires_at?->toIso8601String()] : null),
                        'last_message_at' => $conversation->last_message_at?->toIso8601String(),
                        'created_at' => $conversation->created_at?->toIso8601String(),
                    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"messages\":[");
            $first = true;
            Message::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($messages) use ($stream, &$first): void {
                foreach ($messages as $message) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id' => $message->id, 'conversation_id' => $message->conversation_id, 'reply_to_message_id' => $message->reply_to_message_id, 'reminder_id' => $message->reminder_id, 'direction' => $message->direction, 'message_type' => $message->message_type, 'body' => $message->body, 'provider_message_id' => $message->provider_message_id, 'delivery_status' => $message->delivery_status, 'metadata' => $message->metadata, 'sent_at' => $message->sent_at?->toIso8601String(), 'created_at' => $message->created_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"conversation_notes\":[");
            $first = true;
            ConversationNote::query()->where("tenant_id", $tenantId)->orderBy("id")->chunkById(500, function ($notes) use ($stream, &$first): void {
                foreach ($notes as $note) {
                    if (! $first) fwrite($stream, ",");
                    fwrite($stream, json_encode(['id' => $note->id, 'conversation_id' => $note->conversation_id, 'created_by_user_id' => $note->created_by_user_id, 'body' => $note->body, 'created_at' => $note->created_at?->toIso8601String(), 'updated_at' => $note->updated_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"orders\":[");
            $first = true;
            Order::query()->with(['items', 'statusNotifications' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($orders) use ($stream, &$first): void {
                foreach ($orders as $order) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id'=>$order->id,'customer_id'=>$order->customer_id,'order_number'=>$order->order_number,'status'=>$order->status,'subtotal_amount'=>$order->subtotal_amount,'shipping_amount'=>$order->shipping_amount,'total_amount'=>$order->total_amount,'currency'=>$order->currency,'customer_name'=>$order->customer_name,'customer_phone'=>$order->customer_phone,'shipping_address'=>$order->shipping_address,'customer_note'=>$order->customer_note,'fulfillment_type'=>$order->fulfillment_type,'delivery_zone_name'=>$order->delivery_zone_name,'delivery_fee_pending'=>$order->delivery_fee_pending,'placed_at'=>$order->placed_at?->toIso8601String(),'fulfilled_at'=>$order->fulfilled_at?->toIso8601String(),'estimated_ready_at'=>$order->estimated_ready_at?->toIso8601String(),'items'=>$order->items->map(fn ($item) => ['id'=>$item->id,'product_name'=>$item->product_name,'sku'=>$item->sku,'quantity'=>$item->quantity,'unit_price'=>$item->unit_price,'base_unit_price'=>$item->base_unit_price,'preparation_minutes_snapshot'=>$item->preparation_minutes_snapshot,'line_total'=>$item->line_total,'modifiers_snapshot'=>$item->modifiers_snapshot,'variant_snapshot'=>$item->variant_snapshot,'kitchen_status'=>$item->kitchen_status,'kitchen_started_at'=>$item->kitchen_started_at?->toIso8601String(),'kitchen_ready_at'=>$item->kitchen_ready_at?->toIso8601String()])->all(),'status_notifications'=>$order->statusNotifications->map(fn ($notification) => ['id'=>$notification->id,'event'=>$notification->event,'status'=>$notification->status,'failure_reason'=>$notification->failure_reason,'created_at'=>$notification->created_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"invoices\":[");
            $first = true;
            BillingInvoice::query()->with('payments')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($invoices) use ($stream, &$first): void {
                foreach ($invoices as $invoice) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id'=>$invoice->id,'invoice_number'=>$invoice->invoice_number,'status'=>$invoice->status,'currency'=>$invoice->currency,'subtotal'=>$invoice->subtotal,'discount_total'=>$invoice->discount_total,'total'=>$invoice->total,'line_items'=>$invoice->line_items,'issued_at'=>$invoice->issued_at?->toDateString(),'due_at'=>$invoice->due_at?->toDateString(),'paid_at'=>$invoice->paid_at?->toIso8601String(),'voided_at'=>$invoice->voided_at?->toIso8601String(),'payments'=>$invoice->payments->map(fn ($payment) => ['id'=>$payment->id,'amount'=>$payment->amount,'currency'=>$payment->currency,'transaction_reference'=>$payment->transaction_reference,'status'=>$payment->status,'customer_note'=>$payment->customer_note,'review_note'=>$payment->review_note,'reviewed_at'=>$payment->reviewed_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"appointments\":[");
            $first = true;
            Appointment::query()->with(['customer', 'events' => fn ($query) => $query->where('tenant_id', $tenantId), 'reminders' => fn ($query) => $query->where('tenant_id', $tenantId), 'reschedules' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($appointments) use ($stream, &$first): void {
                foreach ($appointments as $appointment) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id'=>$appointment->id,'customer_id'=>$appointment->customer_id,'customer'=>($appointment->customer ? ['id'=>$appointment->customer->id,'display_name'=>$appointment->customer->display_name,'whatsapp_wa_id'=>$appointment->customer->whatsapp_wa_id] : null),'service_name'=>$appointment->service_name,'price_amount'=>$appointment->price_amount,'currency'=>$appointment->currency,'duration_minutes'=>$appointment->duration_minutes,'starts_at'=>$appointment->starts_at?->toIso8601String(),'ends_at'=>$appointment->ends_at?->toIso8601String(),'reserved_starts_at'=>$appointment->reserved_starts_at?->toIso8601String(),'reserved_ends_at'=>$appointment->reserved_ends_at?->toIso8601String(),'status'=>$appointment->status,'source'=>$appointment->source,'calendar_sync_status'=>$appointment->calendar_sync_status,'external_event_id'=>$appointment->external_event_id,'external_calendar_id'=>$appointment->external_calendar_id,'created_at'=>$appointment->created_at?->toIso8601String(),'events'=>$appointment->events->map(fn ($event) => ['id'=>$event->id,'event_type'=>$event->event_type,'actor_type'=>$event->actor_type,'actor_id'=>$event->actor_id,'metadata'=>$event->metadata,'created_at'=>$event->created_at?->toIso8601String()])->all(),'reminders'=>$appointment->reminders->map(fn ($reminder) => ['id'=>$reminder->id,'channel'=>$reminder->channel,'reminder_type'=>$reminder->reminder_type,'scheduled_at'=>$reminder->scheduled_at?->toIso8601String(),'status'=>$reminder->status,'attempts'=>$reminder->attempts,'queued_at'=>$reminder->queued_at?->toIso8601String(),'sent_at'=>$reminder->sent_at?->toIso8601String(),'provider_message_id'=>$reminder->provider_message_id,'last_error'=>$reminder->last_error])->all(),'reschedules'=>$appointment->reschedules->map(fn ($reschedule) => ['id'=>$reschedule->id,'old_starts_at'=>$reschedule->old_starts_at?->toIso8601String(),'old_ends_at'=>$reschedule->old_ends_at?->toIso8601String(),'new_starts_at'=>$reschedule->new_starts_at?->toIso8601String(),'new_ends_at'=>$reschedule->new_ends_at?->toIso8601String(),'old_reserved_starts_at'=>$reschedule->old_reserved_starts_at?->toIso8601String(),'old_reserved_ends_at'=>$reschedule->old_reserved_ends_at?->toIso8601String(),'new_reserved_starts_at'=>$reschedule->new_reserved_starts_at?->toIso8601String(),'new_reserved_ends_at'=>$reschedule->new_reserved_ends_at?->toIso8601String(),'status'=>$reschedule->status,'idempotency_key'=>$reschedule->idempotency_key,'last_error'=>$reschedule->last_error,'created_at'=>$reschedule->created_at?->toIso8601String()])->all()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"restaurant_reservations\":[");
            $first = true;
            RestaurantReservation::query()->with(['notifications' => fn ($query) => $query->where('tenant_id', $tenantId)])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($reservations) use ($stream, &$first): void {
                foreach ($reservations as $reservation) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id'=>$reservation->id,'customer_id'=>$reservation->customer_id,'restaurant_table_id'=>$reservation->restaurant_table_id,'party_size'=>$reservation->party_size,'idempotency_key'=>$reservation->idempotency_key,'hold_expires_at'=>$reservation->hold_expires_at?->toIso8601String(),'starts_at'=>$reservation->starts_at?->toIso8601String(),'ends_at'=>$reservation->ends_at?->toIso8601String(),'status'=>$reservation->status,'source'=>$reservation->source,'customer_note'=>$reservation->customer_note,'confirmed_at'=>$reservation->confirmed_at?->toIso8601String(),'cancelled_at'=>$reservation->cancelled_at?->toIso8601String(),'notifications'=>$reservation->notifications->map(fn ($notification) => ['id'=>$notification->id,'event'=>$notification->event,'status'=>$notification->status,'message_id'=>$notification->message_id,'failure_reason'=>$notification->failure_reason,'created_at'=>$notification->created_at?->toIso8601String()])->all(),'created_at'=>$reservation->created_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"professional_service_leads\":[");
            $first = true;
            ProfessionalServiceLead::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($leads) use ($stream, &$first): void {
                foreach ($leads as $lead) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id'=>$lead->id,'customer_id'=>$lead->customer_id,'conversation_id'=>$lead->conversation_id,'assigned_user_id'=>$lead->assigned_user_id,'title'=>$lead->title,'service_interest'=>$lead->service_interest,'scope_summary'=>$lead->scope_summary,'budget_currency'=>$lead->budget_currency,'budget_amount'=>$lead->budget_amount,'preferred_timeline'=>$lead->preferred_timeline,'qualification_data'=>$lead->qualification_data,'qualified_at'=>$lead->qualified_at?->toIso8601String(),'converted_at'=>$lead->converted_at?->toIso8601String(),'closed_at'=>$lead->closed_at?->toIso8601String(),'status'=>$lead->status,'created_at'=>$lead->created_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"professional_service_proposals\":[");
            $first = true;
            ProfessionalServiceProposal::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(300, function ($proposals) use ($stream, &$first): void {
                foreach ($proposals as $proposal) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode(['id'=>$proposal->id,'lead_id'=>$proposal->lead_id,'revision'=>$proposal->revision,'created_by_user_id'=>$proposal->created_by_user_id,'approved_by_user_id'=>$proposal->approved_by_user_id,'title'=>$proposal->title,'scope_summary'=>$proposal->scope_summary,'line_items'=>$proposal->line_items,'subtotal_amount'=>$proposal->subtotal_amount,'tax_amount'=>$proposal->tax_amount,'total_amount'=>$proposal->total_amount,'currency'=>$proposal->currency,'valid_until'=>$proposal->valid_until?->toIso8601String(),'approved_at'=>$proposal->approved_at?->toIso8601String(),'sent_at'=>$proposal->sent_at?->toIso8601String(),'accepted_at'=>$proposal->accepted_at?->toIso8601String(),'declined_at'=>$proposal->declined_at?->toIso8601String(),'withdrawn_at'=>$proposal->withdrawn_at?->toIso8601String(),'status'=>$proposal->status,'created_at'=>$proposal->created_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "],\"audit_events\":[");
            $first = true;
            AuditEvent::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($events) use ($stream, &$first): void {
                foreach ($events as $event) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode([
                        'id' => $event->id,
                        'actor_user_id' => $event->actor_user_id,
                        'event' => $event->event,
                        'subject_type' => $event->subject_type,
                        'subject_id' => $event->subject_id,
                        'ip_address' => $event->ip_address,
                        'user_agent' => $event->user_agent,
                        'metadata' => $event->metadata,
                        'created_at' => $event->created_at?->toIso8601String(),
                    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    $first = false;
                }
            });
            fwrite($stream, "]}");
            fclose($stream);
            });
        }, $filename, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
