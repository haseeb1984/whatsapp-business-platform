<?php

namespace App\\Services\\ProfessionalServices;

use App\\Models\\Conversation;
use App\\Models\\ProfessionalServiceLead;
use Illuminate\\Support\\Facades\\DB;

class LeadQualificationService
{
    public function captureQuoteRequest(Conversation $conversation, string $message, string $inboundMessageId): ProfessionalServiceLead
    {
        return DB::transaction(function () use ($conversation, $message, $inboundMessageId): ProfessionalServiceLead {
            $lockedConversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $lead = ProfessionalServiceLead::query()
                ->where('conversation_id', $lockedConversation->id)
                ->whereIn('status', ['new', 'qualified', 'proposal_pending'])
                ->lockForUpdate()
                ->latest('created_at')
                ->first();

            $qualification = $lead?->qualification_data ?? [];
            $messageIds = array_values(array_unique(array_filter(
                is_array($qualification['inbound_message_ids'] ?? null) ? $qualification['inbound_message_ids'] : [],
                'is_string',
            )));

            if (in_array($inboundMessageId, $messageIds, true)) {
                return $lead;
            }

            $messageIds[] = $inboundMessageId;
            $qualification['source'] = 'whatsapp_quote_request';
            $qualification['inbound_message_ids'] = array_slice($messageIds, -100);
            $qualification['last_qualified_at'] = now()->toIso8601String();

            $cleanMessage = trim($message);
            if ($lead) {
                $existingScope = trim((string) $lead->scope_summary);
                $scope = $existingScope === '' ? $cleanMessage : $existingScope."\n\n".$cleanMessage;
                $lead->forceFill([
                    'title' => $lead->title ?: mb_substr($cleanMessage, 0, 180),
                    'service_interest' => $lead->service_interest ?: 'Project quotation',
                    'scope_summary' => mb_substr($scope, 0, 10000),
                    'qualification_data' => $qualification,
                ])->save();

                return $lead->refresh();
            }

            return ProfessionalServiceLead::query()->create([
                'customer_id' => $lockedConversation->customer_id,
                'conversation_id' => $lockedConversation->id,
                'title' => mb_substr($cleanMessage, 0, 180),
                'service_interest' => 'Project quotation',
                'scope_summary' => mb_substr($cleanMessage, 0, 10000),
                'qualification_data' => $qualification,
                'status' => 'new',
            ]);
        });
    }
}
