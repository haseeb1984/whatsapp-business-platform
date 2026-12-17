<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Customer;
use App\Models\Message;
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
                fputcsv($out, ['record_type', 'record_id', 'customer_id', 'conversation_id', 'created_at', 'direction', 'message_type', 'body', 'delivery_status', 'customer_name', 'whatsapp_wa_id']);
                Customer::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($customers) use ($out): void {
                    foreach ($customers as $customer) {
                        fputcsv($out, ['customer', $customer->id, $customer->id, '', $customer->created_at?->toIso8601String(), '', '', '', '', $customer->display_name, $customer->whatsapp_wa_id]);
                    }
                });
                Conversation::query()->with('customer')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($conversations) use ($out): void {
                    foreach ($conversations as $conversation) {
                        fputcsv($out, ['conversation', $conversation->id, $conversation->customer_id, $conversation->id, $conversation->created_at?->toIso8601String(), '', '', '', $conversation->status, $conversation->customer?->display_name, $conversation->customer?->whatsapp_wa_id]);
                    }
                });
                Message::query()->with(['conversation.customer'])->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($messages) use ($out): void {
                    foreach ($messages as $message) {
                        fputcsv($out, ['message', $message->id, $message->conversation?->customer?->id, $message->conversation_id, $message->created_at?->toIso8601String(), $message->direction, $message->message_type, $message->body, $message->delivery_status, $message->conversation?->customer?->display_name, $message->conversation?->customer?->whatsapp_wa_id]);
                    }
                });
                ConversationNote::query()->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($notes) use ($out): void {
                    foreach ($notes as $note) {
                        fputcsv($out, ['conversation_note', $note->id, '', $note->conversation_id, $note->created_at?->toIso8601String(), '', '', $note->body, '', '', '']);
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
            Conversation::query()->with('customer:id,display_name,whatsapp_wa_id')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(500, function ($conversations) use ($stream, &$first): void {
                foreach ($conversations as $conversation) {
                    if (! $first) fwrite($stream, ',');
                    fwrite($stream, json_encode([
                        'id' => $conversation->id,
                        'customer_id' => $conversation->customer_id,
                        'customer' => ($conversation->customer ? ['id' => $conversation->customer->id, 'display_name' => $conversation->customer->display_name, 'whatsapp_wa_id' => $conversation->customer->whatsapp_wa_id] : null),
                        'status' => $conversation->status,
                        'automation_state' => $conversation->automation_state,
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
                    fwrite($stream, json_encode(['id' => $message->id, 'conversation_id' => $message->conversation_id, 'direction' => $message->direction, 'message_type' => $message->message_type, 'body' => $message->body, 'provider_message_id' => $message->provider_message_id, 'delivery_status' => $message->delivery_status, 'metadata' => $message->metadata, 'sent_at' => $message->sent_at?->toIso8601String(), 'created_at' => $message->created_at?->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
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
            fwrite($stream, "]}");
            fclose($stream);
            });
        }, $filename, ['Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json']);
    }
}
