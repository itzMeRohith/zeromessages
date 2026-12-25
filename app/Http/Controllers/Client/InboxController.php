<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\WhatsappChat;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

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

        return response()->json($messages)
            ->header('X-Session-Remaining', (string) ($this->sessionRemaining($lastInbound) ?? 0));
    }

    /**
     * Send a text or template message to a customer.
     */
    public function sendMessage(Request $request, WhatsappChat $chat, WhatsAppCloudApi $whatsAppApi): JsonResponse
    {
        $request->merge(['type' => $request->input('type') ?? 'text']);
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:text,template'],
            'body' => ['required_if:type,text', 'nullable', 'string'],
            'template_id' => ['required_if:type,template', 'nullable', 'integer'],
            'variables' => ['nullable', 'array'],
        ]);

        $type = $validated['type'];

        if ($chat->tenant_id !== $request->user()->tenant_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $account = $chat->whatsappAccount;
        if (! $account->isActive() || $account->tenant_id !== $chat->tenant_id) {
            return response()->json(['error' => __('The WhatsApp account is inactive.')], 403);
        }
        if ($account->access_token) {
            $whatsAppApi->withToken($account->access_token);
        }

        // Validate 24-hour window on server side for free-text messages
        if ($type === 'text' && ! $this->sessionRemaining($this->lastInbound($chat))) {
            return response()->json([
                'error' => __('The 24-hour free-text session window is closed. Please send a template message instead.'),
            ], 403);
        }

        try {
            if ($type === 'text') {
                $response = $whatsAppApi->sendTextMessage($account->phone_number_id, $chat->customer_phone, $validated['body']);
                $msgId = $response->json('messages.0.id');

                $message = $chat->messages()->create([
                    'direction' => 'outbound',
                    'message_type' => 'text',
                    'body' => $validated['body'],
                    'meta_message_id' => $msgId,
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);
            } else {
                $template = MessageTemplate::where('tenant_id', $request->user()->tenant_id)
                    ->where('whatsapp_account_id', $chat->whatsapp_account_id)
                    ->where('status', 'approved')
                    ->where('id', $validated['template_id'])
                    ->firstOrFail();

                $components = [];
                if (! empty($validated['variables'])) {
                    $components = $template->getTemplateComponents($validated['variables']);
                }

                $response = $whatsAppApi->sendTemplateMessage(
                    $account->phone_number_id,
                    $chat->customer_phone,
                    $template->name,
                    $template->language,
                    $components
                );
                $msgId = $response->json('messages.0.id');

                $approxBody = $template->formatBodyText($validated['variables'] ?? []);

                $message = $chat->messages()->create([
                    'direction' => 'outbound',
                    'message_type' => 'template',
                    'body' => $approxBody,
                    'meta_message_id' => $msgId,
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);
            }

            $chat->update(['last_message_at' => now()]);

            return response()->json($message);
        } catch (\Exception $e) {
            Log::error('Inbox reply sending failed', [
                'chat_id' => $chat->id,
                'customer_phone' => $chat->customer_phone,
                'error' => 'Meta message request failed',
            ]);

            return response()->json(['error' => 'Meta message request failed'], 422);
        }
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
