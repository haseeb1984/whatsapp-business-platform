<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppMediaController extends Controller
{
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'video/mp4', 'video/3gpp', 'audio/aac', 'audio/amr', 'audio/mpeg', 'audio/ogg', 'audio/3gpp',
        'application/pdf', 'text/plain',
        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    public function show(Request $request, string $conversationId, string $messageId): Response
    {
        $conversation = Conversation::query()->findOrFail($conversationId);
        $message = Message::query()
            ->where('conversation_id', $conversation->id)
            ->whereKey($messageId)
            ->where('direction', 'inbound')
            ->firstOrFail();

        $metadata = $message->metadata;
        $type = $message->message_type;
        $media = is_array($metadata[$type] ?? null) ? $metadata[$type] : [];
        $mediaId = $media['id'] ?? null;
        $originPhoneNumberId = $metadata['_origin_phone_number_id'] ?? null;

        abort_unless(is_string($mediaId) && $mediaId !== ''
            && is_string($originPhoneNumberId) && $originPhoneNumberId !== '', 404);

        $connection = WhatsAppConnection::query()
            ->where('phone_number_id', $originPhoneNumberId)
            ->where('status', 'active')
            ->firstOrFail();

        $version = config('services.meta.graph_api_version');
        abort_unless(is_string($version) && preg_match('/^v\d+\.\d+$/', $version) === 1, 503);

        $metadataResponse = Http::withToken($connection->access_token)
            ->acceptJson()->timeout(10)->withoutRedirecting()
            ->get("https://graph.facebook.com/{$version}/".rawurlencode($mediaId));

        abort_unless($metadataResponse->successful(), 502);
        $mediaUrl = $metadataResponse->json('url');
        abort_unless(is_string($mediaUrl), 502);
        $reportedSize = $metadataResponse->json('file_size');
        abort_if(is_numeric($reportedSize) && (int) $reportedSize > 25 * 1024 * 1024, 413);

        $parts = parse_url($mediaUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowedHost = $host === 'lookaside.fbsbx.com'
            || str_ends_with($host, '.fbcdn.net')
            || str_ends_with($host, '.fbsbx.com');
        abort_unless(($parts['scheme'] ?? null) === 'https' && $allowedHost, 502);

        $download = Http::withToken($connection->access_token)
            ->timeout(25)->withoutRedirecting()->get($mediaUrl);
        abort_unless($download->successful(), 502);
        abort_if(strlen($download->body()) > 25 * 1024 * 1024, 413);

        $mime = strtolower(trim(explode(';', $download->header('Content-Type', 'application/octet-stream'))[0]));
        abort_unless(in_array($mime, self::ALLOWED_MIME_TYPES, true), 415);

        return response($download->body(), 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($download->body()),
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
