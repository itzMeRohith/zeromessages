<?php

use App\Jobs\SendCampaignMessage;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\WhatsAppCloudApi;
use App\Services\WhatsApp\WebhookHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

it('creates a direct message campaign without a template', function () {
    $tenant = Tenant::create([
        'name' => 'Acme',
        'email' => 'billing@example.com',
        'status' => 'active',
    ]);

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'role' => 'client',
    ]);

    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id,
        'waba_id' => '123456789',
        'app_id' => 'app-id',
        'app_secret' => 'app-secret',
        'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567',
        'display_name' => 'Sales',
        'status' => 'active',
        'quality_rating' => 'GREEN',
    ]);

    $this->actingAs($user)
        ->post(route('client.campaigns.store'), [
            'name' => 'Session follow up',
            'whatsapp_account_id' => $account->id,
            'message_type' => 'direct',
            'direct_message_body' => 'Thanks for chatting with us today.',
            'recipients' => [
                ['phone_number' => '+15557654321'],
            ],
        ])
        ->assertRedirect();

    $campaign = Campaign::query()->firstOrFail();

    expect($campaign)
        ->message_type->toBe('direct')
        ->message_template_id->toBeNull()
        ->direct_message_body->toBe('Thanks for chatting with us today.')
        ->total_recipients->toBe(1);

    $this->assertDatabaseHas('campaign_recipients', [
        'campaign_id' => $campaign->id,
        'phone_number' => '+15557654321',
    ]);
});

it('requires a body for direct message campaigns', function () {
    $tenant = Tenant::create([
        'name' => 'Acme',
        'email' => 'billing@example.com',
        'status' => 'active',
    ]);

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'role' => 'client',
    ]);

    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id,
        'waba_id' => '123456789',
        'app_id' => 'app-id',
        'app_secret' => 'app-secret',
        'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567',
        'display_name' => 'Sales',
        'status' => 'active',
        'quality_rating' => 'GREEN',
    ]);

    $this->actingAs($user)
        ->from(route('client.campaigns.create'))
        ->post(route('client.campaigns.store'), [
            'name' => 'Empty direct message',
            'whatsapp_account_id' => $account->id,
            'message_type' => 'direct',
            'direct_message_body' => '',
            'recipients' => [
                ['phone_number' => '+15557654321'],
            ],
        ])
        ->assertRedirect(route('client.campaigns.create'))
        ->assertSessionHasErrors('direct_message_body');
});

it('sends direct campaigns as text messages', function () {
    $tenant = Tenant::create([
        'name' => 'Acme',
        'email' => 'billing@example.com',
        'status' => 'active',
    ]);

    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id,
        'waba_id' => '123456789',
        'app_id' => 'app-id',
        'app_secret' => 'app-secret',
        'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567',
        'display_name' => 'Sales',
        'status' => 'active',
        'quality_rating' => 'GREEN',
    ]);

    $campaign = Campaign::create([
        'tenant_id' => $tenant->id,
        'whatsapp_account_id' => $account->id,
        'message_type' => 'direct',
        'direct_message_body' => 'Thanks for chatting with us today.',
        'name' => 'Session follow up',
        'status' => 'processing',
        'total_recipients' => 1,
    ]);

    $recipient = CampaignRecipient::create([
        'campaign_id' => $campaign->id,
        'phone_number' => '+15557654321',
    ]);

    $whatsAppApi = $this->mock(WhatsAppCloudApi::class, function (MockInterface $mock): void {
        $mock->shouldReceive('sendTextMessage')
            ->once()
            ->with('phone-number-id', '+15557654321', 'Thanks for chatting with us today.')
            ->andReturn(new Response(new PsrResponse(200, [], '{"messages":[{"id":"wamid.123"}]}')));

        $mock->shouldNotReceive('sendTemplateMessage');
    });

    app(SendCampaignMessage::class, [
        'campaign' => $campaign,
        'recipient' => $recipient->refresh(),
    ])->handle($whatsAppApi);

    expect($recipient->refresh())
        ->status->toBe('sent')
        ->whatsapp_message_id->toBe('wamid.123');

    expect($campaign->refresh())
        ->status->toBe('completed')
        ->completed_at->not->toBeNull();
});

it('stores an image and sends it to every direct campaign recipient', function () {
    Storage::fake('local');
    $tenant = Tenant::create(['name' => 'Acme', 'email' => 'billing@example.com', 'status' => 'active']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'client']);
    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id,
        'waba_id' => '123456789',
        'app_id' => 'app-id',
        'app_secret' => 'app-secret',
        'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567',
        'display_name' => 'Sales',
        'status' => 'active',
        'quality_rating' => 'GREEN',
    ]);

    $this->actingAs($user)->post(route('client.campaigns.store'), [
        'name' => 'Photo campaign',
        'whatsapp_account_id' => $account->id,
        'message_type' => 'direct',
        'direct_message_body' => 'See our new collection',
        'direct_image' => UploadedFile::fake()->image('collection.jpg'),
        'recipients' => [
            ['phone_number' => '+15557654321'],
            ['phone_number' => '+15557654322'],
        ],
    ])->assertRedirect();

    $campaign = Campaign::query()->sole();
    expect($campaign->total_recipients)->toBe(2);
    Storage::disk('local')->assertExists($campaign->direct_image_path);

    $api = $this->mock(WhatsAppCloudApi::class, function (MockInterface $mock): void {
        $mock->shouldReceive('uploadMedia')->twice()->andReturn('media-id');
        $mock->shouldReceive('sendMediaMessage')->twice()
            ->withArgs(fn ($phoneId, $to, $type, $mediaId, $filename, $caption): bool =>
                $phoneId === 'phone-number-id' && in_array($to, ['+15557654321', '+15557654322'], true)
                && $type === 'image' && $mediaId === 'media-id' && $caption === 'See our new collection')
            ->andReturn(new Response(new PsrResponse(200, [], '{"messages":[{"id":"wamid.123"}]}')));
        $mock->shouldNotReceive('sendTextMessage');
    });

    $campaign->update(['status' => 'processing']);
    foreach ($campaign->recipients as $recipient) {
        app(SendCampaignMessage::class, ['campaign' => $campaign, 'recipient' => $recipient])->handle($api);
    }

    expect($campaign->refresh()->sent_count)->toBe(2);
});

it('attaches an uploaded image to every recipient of an image header template campaign', function () {
    Storage::fake('local');
    $tenant = Tenant::create(['name' => 'Acme', 'email' => 'billing@example.com', 'status' => 'active']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'client']);
    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id, 'waba_id' => 'waba-1', 'app_id' => 'app-id',
        'app_secret' => 'app-secret', 'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567', 'display_name' => 'Sales',
        'status' => 'active', 'quality_rating' => 'GREEN',
    ]);
    $template = MessageTemplate::create([
        'tenant_id' => $tenant->id,
        'whatsapp_account_id' => $account->id,
        'name' => 'collection', 'language' => 'en_US', 'category' => 'marketing',
        'status' => 'approved',
        'components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'New collection']],
    ]);

    $this->actingAs($user)->post(route('client.campaigns.store'), [
        'name' => 'Image header campaign',
        'whatsapp_account_id' => $account->id,
        'message_type' => 'template',
        'message_template_id' => $template->id,
        'template_header_image' => UploadedFile::fake()->image('collection.png'),
        'recipients' => [['phone_number' => '+15557654321'], ['phone_number' => '+15557654322']],
    ])->assertSessionHasNoErrors();

    $campaign = Campaign::query()->sole();
    Storage::disk('local')->assertExists($campaign->direct_image_path);
    expect($campaign->total_recipients)->toBe(2);

    $api = $this->mock(WhatsAppCloudApi::class, function (MockInterface $mock) use ($account, $template): void {
        $mock->shouldReceive('uploadMedia')->twice()->andReturn('media-id');
        $mock->shouldReceive('sendTemplateMessage')->twice()
            ->withArgs(fn ($phoneId, $to, $name, $language, $components): bool =>
                $phoneId === $account->phone_number_id
                && in_array($to, ['+15557654321', '+15557654322'], true)
                && $name === $template->name
                && $language === $template->language
                && $components === [['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['id' => 'media-id']]]]])
            ->andReturn(new Response(new PsrResponse(200, [], '{"messages":[{"id":"wamid.123"}]}')));
    });

    $campaign->update(['status' => 'processing']);
    foreach ($campaign->recipients as $recipient) {
        app(SendCampaignMessage::class, ['campaign' => $campaign, 'recipient' => $recipient])->handle($api);
    }

    expect($campaign->refresh()->sent_count)->toBe(2);
});

it('rejects a campaign image when the selected template has no image header', function () {
    $tenant = Tenant::create(['name' => 'Acme', 'email' => 'billing@example.com', 'status' => 'active']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'client']);
    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id, 'waba_id' => 'waba-1', 'app_id' => 'app-id',
        'app_secret' => 'app-secret', 'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567', 'display_name' => 'Sales',
        'status' => 'active', 'quality_rating' => 'GREEN',
    ]);
    $template = MessageTemplate::create([
        'tenant_id' => $tenant->id,
        'whatsapp_account_id' => $account->id,
        'name' => 'plain', 'language' => 'en_US', 'category' => 'marketing',
        'status' => 'approved',
        'components' => [['type' => 'BODY', 'text' => 'Hello']],
    ]);

    $this->actingAs($user)->post(route('client.campaigns.store'), [
        'name' => 'Invalid image campaign',
        'whatsapp_account_id' => $account->id,
        'message_type' => 'template',
        'message_template_id' => $template->id,
        'template_header_image' => UploadedFile::fake()->image('collection.png'),
        'recipients' => [['phone_number' => '+15557654321']],
    ])->assertSessionHasErrors('template_header_image');

    $this->assertDatabaseCount('campaigns', 0);
});

it('requeues a confirmed API rate limit without counting the recipient as failed', function () {
    $tenant = Tenant::create(['name' => 'Acme', 'email' => 'billing@example.com', 'status' => 'active']);
    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id, 'waba_id' => 'waba-1', 'app_id' => 'app-id',
        'app_secret' => 'app-secret', 'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567', 'display_name' => 'Sales',
        'status' => 'active', 'quality_rating' => 'GREEN',
    ]);
    $campaign = Campaign::create([
        'tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id,
        'name' => 'Paced send', 'message_type' => 'direct', 'direct_message_body' => 'Hello',
        'status' => 'processing', 'total_recipients' => 1,
    ]);
    $recipient = $campaign->recipients()->create(['phone_number' => '+15557654321']);
    $rejection = new RequestException(new Response(new PsrResponse(429, [], '{"error":{"code":130429,"message":"Rate limit hit"}}')));
    $api = $this->mock(WhatsAppCloudApi::class, function (MockInterface $mock) use ($rejection): void {
        $mock->shouldReceive('sendTextMessage')->once()->andThrow($rejection);
    });

    (new SendCampaignMessage($campaign, $recipient))->handle($api);

    expect($recipient->refresh()->status)->toBe('pending')
        ->and($recipient->rate_limit_retry_count)->toBe(1)
        ->and($campaign->refresh()->failed_count)->toBe(0);
});

it('requeues a webhook rate limit after Meta accepted the campaign message', function () {
    Queue::fake();
    $tenant = Tenant::create(['name' => 'Acme', 'email' => 'billing@example.com', 'status' => 'active']);
    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id, 'waba_id' => 'waba-1', 'app_id' => 'app-id',
        'app_secret' => 'app-secret', 'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567', 'display_name' => 'Sales',
        'status' => 'active', 'quality_rating' => 'GREEN',
    ]);
    $campaign = Campaign::create([
        'tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id,
        'name' => 'Webhook rate limit', 'message_type' => 'direct', 'direct_message_body' => 'Hello',
        'status' => 'completed', 'total_recipients' => 1, 'sent_count' => 1, 'completed_at' => now(),
    ]);
    $recipient = $campaign->recipients()->create([
        'phone_number' => '+15557654321', 'status' => 'sent',
        'whatsapp_message_id' => 'wamid.initial', 'sent_at' => now(),
    ]);
    $webhook = ['entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => 'phone-number-id'],
        'statuses' => [['id' => 'wamid.initial', 'status' => 'failed', 'errors' => [['code' => 130429]]]],
    ]]]]]];

    app(WebhookHandler::class)->handle($webhook);

    expect($recipient->refresh()->status)->toBe('pending')
        ->and($recipient->whatsapp_message_id)->toBeNull()
        ->and($recipient->rate_limit_retry_count)->toBe(1)
        ->and($campaign->refresh()->status)->toBe('processing')
        ->and($campaign->sent_count)->toBe(0)
        ->and($campaign->completed_at)->toBeNull();
    Queue::assertPushed(SendCampaignMessage::class, 1);

    app(WebhookHandler::class)->handle($webhook);
    Queue::assertPushed(SendCampaignMessage::class, 1);
});

it('lets a tenant retry only previously rate-limited failed recipients', function () {
    Queue::fake();
    $tenant = Tenant::create(['name' => 'Acme', 'email' => 'billing@example.com', 'status' => 'active']);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'client']);
    $account = WhatsappAccount::create([
        'tenant_id' => $tenant->id, 'waba_id' => 'waba-1', 'app_id' => 'app-id',
        'app_secret' => 'app-secret', 'phone_number_id' => 'phone-number-id',
        'phone_number' => '+15551234567', 'display_name' => 'Sales',
        'status' => 'active', 'quality_rating' => 'GREEN',
    ]);
    $campaign = Campaign::create([
        'tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id,
        'name' => 'Past failures', 'message_type' => 'direct', 'direct_message_body' => 'Hello',
        'status' => 'completed', 'total_recipients' => 3, 'sent_count' => 1,
        'failed_count' => 2, 'completed_at' => now(),
    ]);
    $rateLimited = $campaign->recipients()->create([
        'phone_number' => '+15557654321', 'status' => 'failed',
        'error_message' => '[{"code":130429,"title":"Rate limit hit"}]',
    ]);
    $otherFailure = $campaign->recipients()->create([
        'phone_number' => '+15557654322', 'status' => 'failed',
        'error_message' => '[{"code":131026,"title":"Undeliverable"}]',
    ]);
    $sent = $campaign->recipients()->create([
        'phone_number' => '+15557654323', 'status' => 'sent',
    ]);

    $this->actingAs($user)->post(route('client.campaigns.retry-rate-limited', $campaign))->assertRedirect();

    expect($rateLimited->refresh()->status)->toBe('pending')
        ->and($rateLimited->rate_limit_retry_count)->toBe(1)
        ->and($otherFailure->refresh()->status)->toBe('failed')
        ->and($sent->refresh()->status)->toBe('sent')
        ->and($campaign->refresh()->status)->toBe('processing')
        ->and($campaign->failed_count)->toBe(1);
    Queue::assertPushed(SendCampaignMessage::class, 1);
});
