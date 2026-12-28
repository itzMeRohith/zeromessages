<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\SendInboxMessageRequest;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\WhatsappChat;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\MessageMedia;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InboxController extends Controller
{
    public function openContact(Request $request, Contact $contact): RedirectResponse
    {
        $tenant = $request->user()->tenant;
        abort_unless($contact->tenant_id === $tenant->id, 403);

        $accountIds = $tenant->whatsappAccounts()->where('status', 'active')->orderBy('id')->pluck('id');
        if ($accountIds->isEmpty()) {
            return back()->withErrors(['contact' => __('Connect an active WhatsApp account before messaging a customer.')]);
        }

        $chat = $tenant->whatsappChats()
            ->where('customer_phone', $contact->phone)
            ->whereIn('whatsapp_account_id', $accountIds)
            ->withMax(['messages as last_inbound_at' => fn ($query) => $query->where('direction', 'inbound')], 'sent_at')
            ->orderByDesc('last_inbound_at')
            ->orderByDesc('last_message_at')
            ->first();

        $chat ??= $tenant->whatsappChats()->firstOrCreate([
            'whatsapp_account_id' => $accountIds->first(),
            'customer_phone' => $contact->phone,
        ], ['customer_name' => $contact->name]);

        return to_route('client.inbox.index', [
            'whatsapp_account_id' => $chat->whatsapp_account_id,
            'chat_id' => $chat->id,
        ]);
    }

    /**
     * Display the inbox.
     */
    public function index(Request $request): Response
    {
        $tenant = $request->user()->tenant;

        $accounts = $tenant->whatsappAccounts()
            ->where('status', 'active')
            ->get()
            ->map(fn ($acc) => [
                'id' => $acc->id,
                'phone_number' => $acc->phone_number,
                'display_name' => $acc->display_name,
            ]);

        $selectedAccountId = $request->integer('whatsapp_account_id');
        if (! $accounts->contains('id', $selectedAccountId)) {
            $selectedAccountId = $accounts->first()['id'] ?? 0;
        }

        $chats = [];
        if ($selectedAccountId) {
            $chats = WhatsappChat::where('tenant_id', $tenant->id)
                ->where('whatsapp_account_id', $selectedAccountId)
                ->orderBy('last_message_at', 'desc')
                ->get()
                ->map(function ($chat) use ($tenant) {
                    $contact = Contact::where('tenant_id', $tenant->id)
                        ->where('phone', $chat->customer_phone)
                        ->first();

                    $sessionRemaining = $this->sessionRemaining($this->lastInbound($chat));

                    return [
                        'id' => $chat->id,
                        'customer_phone' => $chat->customer_phone,
                        'customer_name' => $contact ? $contact->name : $chat->customer_name,
                        'last_message_at' => $chat->last_message_at?->toIso8601String(),
                        'session_remaining' => $sessionRemaining,
                        'is_session_open' => $sessionRemaining > 0,
                    ];
                });
        }

        $templates = $tenant->messageTemplates()
            ->where('whatsapp_account_id', $selectedAccountId)
            ->where('status', 'approved')
            ->get()
            ->map(fn ($template) => [
                'id' => $template->id,
                'name' => $template->name,
                'language' => $template->language,
                'category' => $template->category,
                'components' => $template->components,
            ]);

        return Inertia::render('client/inbox/index', [
            'accounts' => $accounts,
            'chats' => $chats,
            'selectedAccountId' => (int) $selectedAccountId,
            'selectedChatId' => $request->integer('chat_id') ?: null,
            'templates' => $templates,
        ]);
    }

    /**
     * Get messages for a specific chat.
     */
    public function messages(Request $request, WhatsappChat $chat): JsonResponse
    {
        if ($chat->tenant_id !== $request->user()->tenant_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $messages = $chat->messages()
            ->orderBy('created_at', 'asc')
            ->get();

        $lastInbound = $messages->where('direction', 'inbound')->sortByDesc('sent_at')->first();

        return response()->json($messages->map($this->messagePayload(...)))
            ->header('X-Session-Remaining', (string) ($this->sessionRemaining($lastInbound) ?? 0));
    }

    public function media(Request $request, WhatsappMessage $message, WhatsAppCloudApi $whatsAppApi): StreamedResponse
    {
        $chat = $message->chat;
        abort_unless($chat->tenant_id === $request->user()->tenant_id && $message->media_id, 404);

        $account = $chat->whatsappAccount;
        abort_unless($account->tenant_id === $chat->tenant_id && $account->isActive(), 404);

        try {
            $response = $whatsAppApi->withToken($account->access_token)
                ->downloadMedia($account->phone_number_id, $message->media_id);
        } catch (Exception) {
            abort(404, __('This attachment is unavailable.'));
        }
        abort_unless($response->successful(), 404, __('This attachment is unavailable.'));

        $mimeType = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));
        $download = static function () use ($response): void {
            $stream = $response->toPsrResponse()->getBody();
            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(8192);
                    if ($chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                $stream->close();
            }
        };
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        if (MessageMedia::canPreview($message->message_type, $mimeType)) {
            return response()->stream($download, 200, $headers + ['Content-Type' => $mimeType]);
        }

        return response()->streamDownload($download, $message->media_filename ?? 'attachment', $headers + [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    public function sendMessage(SendInboxMessageRequest $request, WhatsappChat $chat, WhatsAppCloudApi $whatsAppApi): JsonResponse
    {
        $validated = $request->validated();
        $type = $validated['type'];
        $account = $chat->whatsappAccount;
        if (! $account->isActive() || $account->tenant_id !== $chat->tenant_id) {
            return response()->json(['error' => __('The WhatsApp account is inactive.')], 403);
        }
        if ($account->access_token) {
            $whatsAppApi->withToken($account->access_token);
        }

        if ($type !== 'template' && ! $this->sessionRemaining($this->lastInbound($chat))) {
            return response()->json([
                'error' => $type === 'text'
                    ? __('The 24-hour free-text session window is closed. Please send a template message instead.')
                    : __('The 24-hour reply window is closed. Send an approved template to reach this customer.'),
            ], 403);
        }

        $body = $validated['body'] ?? null;
        $mediaId = null;
        $filename = null;
        $template = $type === 'template'
            ? MessageTemplate::where('tenant_id', $chat->tenant_id)
                ->where('whatsapp_account_id', $chat->whatsapp_account_id)
                ->where('status', 'approved')
                ->findOrFail($validated['template_id'])
            : null;

        try {
            if ($template !== null) {
                $variables = $validated['variables'] ?? [];
                $response = $whatsAppApi->sendTemplateMessage(
                    $account->phone_number_id,
                    $chat->customer_phone,
                    $template->name,
                    $template->language,
                    $variables === [] ? [] : $template->getTemplateComponents($variables),
                );
                $body = $template->formatBodyText($variables);
            } elseif ($type === 'media') {
                $file = $validated['attachment'];
                $type = MessageMedia::uploadType($file->getMimeType());
                $filename = MessageMedia::filename($file->getClientOriginalName());
                $mediaId = $whatsAppApi->uploadMedia($account->phone_number_id, $file, $filename);
                $response = $whatsAppApi->sendMediaMessage($account->phone_number_id, $chat->customer_phone, $type, $mediaId, $filename, $body);
            } else {
                $response = $whatsAppApi->sendTextMessage($account->phone_number_id, $chat->customer_phone, $body);
            }

            $messageId = $response->json('messages.0.id');
            if (! $response->successful() || ! is_string($messageId) || $messageId === '') {
                throw new \RuntimeException('Meta message ID missing.');
            }
        } catch (Exception) {
            Log::error('Inbox reply sending failed', [
                'chat_id' => $chat->id,
                'type' => $type,
            ]);

            return response()->json(['error' => __('WhatsApp could not send this message.')], 422);
        }

        $sentAt = now();
        $message = DB::transaction(function () use ($chat, $type, $body, $messageId, $mediaId, $filename, $sentAt): WhatsappMessage {
            $message = $chat->messages()->create([
                'direction' => 'outbound',
                'message_type' => $type,
                'body' => $body,
                'meta_message_id' => $messageId,
                'media_id' => $mediaId,
                'media_filename' => $filename,
                'status' => 'sent',
                'sent_at' => $sentAt,
            ]);
            $chat->update(['last_message_at' => $sentAt]);

            return $message;
        });

        return response()->json($this->messagePayload($message));
    }

    /** @return array<string, mixed> */
    private function messagePayload(WhatsappMessage $message): array
    {
        return $message->toArray() + ['has_media' => $message->media_id !== null];
    }

    private function lastInbound(WhatsappChat $chat): ?WhatsappMessage
    {
        return $chat->messages()
            ->where('direction', 'inbound')
            ->reorder('sent_at', 'desc')
            ->first();
    }

    private function sessionRemaining(?WhatsappMessage $lastInbound): ?int
    {
        if (! $lastInbound) {
            return null;
        }

        $sentAt = $lastInbound->sent_at ?? $lastInbound->created_at;

        return max(0, (int) ceil(now()->diffInSeconds($sentAt->copy()->addHours(24))));
    }
}
