<?php

use App\Jobs\SendCampaignMessage;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\MessageTemplate;
use App\Models\SystemNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChat;
use App\Services\WhatsApp\WebhookHandler;
use App\Services\WhatsApp\WhatsAppCloudApi;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenant = Tenant::create([
        'name' => 'Acme Corporation',
        'email' => 'acme@example.com',
        'status' => 'active',
    ]);

    $this->user = User::create([
        'name' => 'Owner',
        'email' => 'owner@example.com',
        'password' => bcrypt('password'),
        'role' => 'client',
        'tenant_id' => $this->tenant->id,
    ]);

    $this->account = WhatsappAccount::create([
        'tenant_id' => $this->tenant->id,
        'waba_id' => 'waba-123',
        'phone_number_id' => 'phone-123',
        'phone_number' => '+15550100',
        'display_name' => 'Main Support',
        'status' => 'active',
        'quality_rating' => 'GREEN',
    ]);

    $this->chat = WhatsappChat::create([
        'tenant_id' => $this->tenant->id,
        'whatsapp_account_id' => $this->account->id,
        'customer_phone' => '+15559999',
        'customer_name' => 'John Doe',
        'last_message_at' => now(),
    ]);
});

test('a saved contact opens the active conversation with the most recent inbound message', function (): void {
    $this->freezeSecond();
    $contact = $this->tenant->contacts()->create(['name' => 'Saved customer', 'phone' => $this->chat->customer_phone]);
    $anotherAccount = $this->account->replicate();
    $anotherAccount->phone_number_id = 'phone-456';
    $anotherAccount->phone_number = '+15550200';
    $anotherAccount->save();
    $chat = $anotherAccount->chats()->create([
        'tenant_id' => $this->tenant->id,
        'customer_phone' => $contact->phone,
        'last_message_at' => now()->subHours(5),
    ]);
    foreach ([30, 5] as $hoursAgo) {
        $chat->messages()->create([
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello',
            'status' => 'delivered',
            'sent_at' => now()->subHours($hoursAgo),
        ]);
    }

    $url = route('client.inbox.index', ['whatsapp_account_id' => $anotherAccount->id, 'chat_id' => $chat->id]);
    $this->actingAs($this->user)->post(route('client.inbox.open-contact', $contact))->assertRedirect($url);
    $this->withoutVite()->get($url)->assertInertia(fn ($page) => $page
        ->component('client/inbox/index')
        ->where('selectedChatId', $chat->id)
        ->where('selectedAccountId', $anotherAccount->id)
        ->where('chats.0.customer_name', $contact->name)
        ->where('chats.0.is_session_open', true)
        ->where('chats.0.session_remaining', 19 * 3600)
    );
    $this->getJson(route('client.inbox.messages', $chat))->assertHeader('X-Session-Remaining', (string) (19 * 3600));
});

test('opening a new contact twice creates a single chat without sending a message', function (): void {
    $contact = $this->tenant->contacts()->create(['name' => 'New customer', 'phone' => '+15551111']);
    $this->actingAs($this->user)->post(route('client.inbox.open-contact', $contact))->assertRedirect();
    $chat = $this->tenant->whatsappChats()->where('customer_phone', $contact->phone)->sole();
    $this->post(route('client.inbox.open-contact', $contact))->assertRedirect(route('client.inbox.index', [
        'whatsapp_account_id' => $this->account->id,
        'chat_id' => $chat->id,
    ]));
    $this->assertDatabaseCount('whatsapp_messages', 0);
    $this->postJson(route('client.inbox.send', $chat), ['type' => 'text', 'body' => 'Hello'])->assertForbidden();
});

test('opening a contact requires tenant ownership and an active account', function (): void {
    $contact = $this->tenant->contacts()->create(['name' => 'Saved customer', 'phone' => '+15551111']);
    $otherUser = User::factory()->create(['role' => 'client', 'tenant_id' => Tenant::create([
        'name' => 'Other company', 'email' => 'other@example.com', 'status' => 'active',
    ])->id]);
    $this->actingAs($otherUser)->post(route('client.inbox.open-contact', $contact))->assertForbidden();
    $this->account->update(['status' => 'disconnected']);
    $this->actingAs($this->user)->post(route('client.inbox.open-contact', $contact))->assertSessionHasErrors('contact');
    $this->assertDatabaseCount('whatsapp_chats', 1);
});

test('the inbox closes the text composer exactly 24 hours after the last inbound message', function (): void {
    $this->freezeSecond();
    $this->chat->messages()->create([
        'direction' => 'inbound',
        'message_type' => 'text',
        'body' => 'Hello',
        'status' => 'delivered',
        'sent_at' => now()->subDay(),
    ]);
    $this->actingAs($this->user)->withoutVite()->get(route('client.inbox.index'))->assertInertia(fn ($page) => $page
        ->where('chats.0.is_session_open', false)
        ->where('chats.0.session_remaining', 0)
    );
    $this->postJson(route('client.inbox.send', $this->chat), ['type' => 'text', 'body' => 'Hello'])->assertForbidden();
});

test('inbox blocks text message if no inbound message exists (session closed)', function () {
    $response = $this->actingAs($this->user)
        ->postJson(route('client.inbox.send', $this->chat), [
            'type' => 'text',
            'body' => 'Hello there',
        ]);

    $response->assertStatus(403);
    $response->assertJsonPath('error', 'The 24-hour free-text session window is closed. Please send a template message instead.');
});

test('inbox allows text message if inbound message is within 24 hours (session open)', function () {
    // Create an inbound message sent 5 hours ago
    $this->chat->messages()->create([
        'direction' => 'inbound',
        'message_type' => 'text',
        'body' => 'Hi, I need help',
        'meta_message_id' => 'msg-inbound-1',
        'status' => 'delivered',
        'sent_at' => now()->subHours(5),
    ]);

    // Mock WhatsApp API response
    $whatsAppApi = $this->mock(WhatsAppCloudApi::class);
    $whatsAppApi->shouldReceive('sendTextMessage')
        ->once()
        ->with('phone-123', '+15559999', 'Hello there')
        ->andReturn(new Illuminate\Http\Client\Response(
            new Response(200, [], json_encode(['messages' => [['id' => 'wamid-outbound']]]))
        ));

    $response = $this->actingAs($this->user)
        ->postJson(route('client.inbox.send', $this->chat), [
            'type' => 'text',
            'body' => 'Hello there',
        ]);

    $response->assertOk();
    $this->assertDatabaseHas('whatsapp_messages', [
        'whatsapp_chat_id' => $this->chat->id,
        'direction' => 'outbound',
        'body' => 'Hello there',
        'meta_message_id' => 'wamid-outbound',
    ]);
});

test('the inbox uploads and sends an attachment under the business account', function (): void {
    $this->account->update(['access_token' => 'inbox-token']);
    $this->chat->messages()->create([
        'direction' => 'inbound',
        'body' => 'Could you send my invoice?',
        'sent_at' => now()->subHour(),
    ]);
    Http::preventStrayRequests();
    Http::fake([
        '*/phone-123/media' => Http::response(['id' => '987654']),
        '*/phone-123/messages' => Http::response(['messages' => [['id' => 'wamid-attachment']]]),
    ]);

    $this->actingAs($this->user)->post(route('client.inbox.send', $this->chat), [
        'type' => 'media',
        'body' => 'Here is your invoice.',
        'attachment' => UploadedFile::fake()->createWithContent('invoice.pdf', '%PDF-1.7 sample invoice'),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('message_type', 'document')
        ->assertJsonPath('has_media', true)
        ->assertJsonPath('media_filename', 'invoice.pdf')
        ->assertJsonMissingPath('media_id');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/media')
        && $request->hasHeader('Authorization', 'Bearer inbox-token')
        && $request->hasFile('file', null, 'invoice.pdf')
        && collect($request->data())->contains(
            fn (array $part): bool => $part['name'] === 'type' && $part['contents'] === 'application/pdf',
        ));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages')
        && $request['to'] === $this->chat->customer_phone
        && $request['type'] === 'document'
        && $request['document'] === [
            'id' => '987654',
            'filename' => 'invoice.pdf',
            'caption' => 'Here is your invoice.',
        ]);
    $this->assertDatabaseHas('whatsapp_messages', [
        'whatsapp_chat_id' => $this->chat->id,
        'direction' => 'outbound',
        'media_id' => '987654',
        'meta_message_id' => 'wamid-attachment',
    ]);
});

test('the inbox blocks attachments outside the reply window or with an unsupported type', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $url = route('client.inbox.send', $this->chat);
    $headers = ['Accept' => 'application/json'];

    $this->actingAs($this->user)->post($url, [
        'type' => 'media',
        'attachment' => UploadedFile::fake()->create('photo.png', 10),
    ], $headers)->assertForbidden();

    $this->chat->messages()->create([
        'direction' => 'inbound',
        'body' => 'Hi',
        'sent_at' => now(),
    ]);
    $this->post($url, [
        'type' => 'media',
        'attachment' => UploadedFile::fake()->create('page.html', 10),
    ], $headers)->assertUnprocessable()->assertJsonValidationErrors('attachment');
    $this->post($url, [
        'type' => 'media',
        'attachment' => UploadedFile::fake()->create('photo.png', 5121),
    ], $headers)->assertUnprocessable()->assertJsonValidationErrors('attachment');
    Http::assertNothingSent();
});

test('the inbox reports a failed Meta send without adding a sent message', function (): void {
    $this->chat->messages()->create([
        'direction' => 'inbound',
        'body' => 'Hi',
        'sent_at' => now(),
    ]);
    Http::preventStrayRequests();
    Http::fake([
        '*/phone-123/media' => Http::response(['id' => '987654']),
        '*/phone-123/messages' => Http::response(['error' => ['message' => 'Request failed']], 400),
    ]);

    $this->actingAs($this->user)->post(route('client.inbox.send', $this->chat), [
        'type' => 'media',
        'attachment' => UploadedFile::fake()->create('photo.png', 10),
    ], ['Accept' => 'application/json'])->assertUnprocessable();

    expect($this->chat->messages()->where('direction', 'outbound')->exists())->toBeFalse();
});

test('approved templates can still be sent from the inbox before the customer replies', function (): void {
    $template = MessageTemplate::factory()->create([
        'tenant_id' => $this->tenant->id,
        'whatsapp_account_id' => $this->account->id,
        'name' => 'order_notification',
        'category' => 'UTILITY',
        'status' => 'approved',
        'components' => [['type' => 'BODY', 'text' => 'Your order is ready.']],
    ]);
    Http::preventStrayRequests();
    Http::fake(['*/phone-123/messages' => Http::response(['messages' => [['id' => 'wamid-template']]])]);

    $this->actingAs($this->user)->postJson(route('client.inbox.send', $this->chat), [
        'type' => 'template',
        'template_id' => $template->id,
    ])->assertOk()->assertJsonPath('body', 'Your order is ready.')->assertJsonPath('has_media', false);

    Http::assertSent(fn (Request $request): bool => $request['template']['name'] === 'order_notification');
});

test('inbound media is saved in the chat and downloaded using tenant-scoped access', function (): void {
    $this->account->update(['access_token' => 'inbox-token']);
    (new WebhookHandler)->handle(['entry' => [['changes' => [[
        'field' => 'messages',
        'value' => [
            'metadata' => ['phone_number_id' => $this->account->phone_number_id],
            'messages' => [[
                'from' => '15559999',
                'id' => 'wamid-inbound-pdf',
                'type' => 'document',
                'timestamp' => (string) now()->timestamp,
                'document' => ['id' => '123456', 'filename' => 'receipt.pdf', 'caption' => 'My receipt'],
            ]],
        ],
    ]]]]]);
    $message = $this->chat->messages()->sole();
    $url = route('client.inbox.media', $message);

    Http::preventStrayRequests();
    Http::fake([
        '*/123456?phone_number_id=phone-123' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=123456']),
        'https://lookaside.fbsbx.com/*' => Http::response('%PDF-1.7 receipt', 200, ['Content-Type' => 'application/pdf']),
    ]);
    $otherUser = User::factory()->create([
        'role' => 'client',
        'tenant_id' => Tenant::factory()->state([
            'name' => 'Another company',
            'email' => 'other-company@example.com',
            'status' => 'active',
        ]),
    ]);
    $this->actingAs($otherUser)->get($url)->assertNotFound();
    Http::assertNothingSent();

    $this->actingAs($this->user)->getJson(route('client.inbox.messages', $this->chat))
        ->assertJsonPath('0.body', 'My receipt')
        ->assertJsonPath('0.has_media', true)
        ->assertJsonMissingPath('0.media_id');
    $download = $this->get($url)
        ->assertDownload('receipt.pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($download->streamedContent())->toBe('%PDF-1.7 receipt');
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://lookaside.fbsbx.com/')
        && $request->hasHeader('Authorization', 'Bearer inbox-token'));
});

test('the inbox never sends its Meta token to an untrusted media host', function (): void {
    $message = $this->chat->messages()->create([
        'direction' => 'inbound',
        'message_type' => 'image',
        'media_id' => '999999',
        'sent_at' => now(),
    ]);
    Http::preventStrayRequests();
    Http::fake([
        '*/999999?phone_number_id=phone-123' => Http::response(['url' => 'https://lookaside.fbsbx.com.example.com/media']),
    ]);

    $this->actingAs($this->user)->get(route('client.inbox.media', $message))->assertNotFound();
    Http::assertSentCount(1);
});

test('campaign completed with failures creates a system notification', function () {
    $campaign = Campaign::create([
        'tenant_id' => $this->tenant->id,
        'whatsapp_account_id' => $this->account->id,
        'name' => 'Holiday Promo',
        'message_type' => 'direct',
        'direct_message_body' => 'Happy holidays!',
        'status' => 'processing',
        'total_recipients' => 1,
        'sent_count' => 0,
        'failed_count' => 0,
    ]);

    $recipient = CampaignRecipient::create([
        'campaign_id' => $campaign->id,
        'phone_number' => '+15558888',
        'status' => 'pending',
    ]);

    $whatsAppApi = $this->mock(WhatsAppCloudApi::class);
    $whatsAppApi->shouldReceive('sendTextMessage')
        ->once()
        ->andThrow(new Exception('Network error'));

    // Run the job which will catch the error, update status to failed, and trigger completion check
    app(SendCampaignMessage::class, [
        'campaign' => $campaign,
        'recipient' => $recipient,
    ])->handle($whatsAppApi);

    $this->assertDatabaseHas('system_notifications', [
        'tenant_id' => $this->tenant->id,
        'title' => 'فشل جزئي أو كلي في إرسال الحملة',
        'type' => 'error',
    ]);

    expect(SystemNotification::count())->toBe(1);
    expect(SystemNotification::first()->message)->toContain('Holiday Promo');
});

test('meta phone number quality webhook update to yellow or red triggers alert notification', function () {
    $handler = new WebhookHandler;

    $payload = [
        'entry' => [
            [
                'id' => 'waba-123',
                'changes' => [
                    [
                        'field' => 'phone_number_quality_update',
                        'value' => [
                            'phone_number_id' => 'phone-123',
                            'event' => 'QUALITY_UPDATE',
                            'previous_quality_rating' => 'GREEN',
                            'new_quality_rating' => 'RED',
                        ],
                    ],
                ],
            ],
        ],
    ];

    $handler->handle($payload);

    $this->chat->whatsappAccount->refresh();
    expect($this->chat->whatsappAccount->quality_rating)->toBe('RED');

    $this->assertDatabaseHas('system_notifications', [
        'tenant_id' => $this->tenant->id,
        'title' => 'حرج: انخفاض جودة الرقم إلى الأحمر',
        'type' => 'error',
    ]);
});
