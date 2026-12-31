<?php

use App\Jobs\ProcessCampaign;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['name' => 'Main workspace', 'email' => 'main@example.test', 'status' => 'active']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'client']);
    $this->account = WhatsappAccount::factory()->create([
        'tenant_id' => $this->tenant->id,
        'waba_id' => 'waba-1',
        'phone_number_id' => 'sender-1',
        'phone_number' => '+15551230000',
        'display_name' => 'Main number',
        'status' => 'active',
        'access_token' => 'test-token',
    ]);
    $this->template = MessageTemplate::factory()->create([
        'tenant_id' => $this->tenant->id,
        'whatsapp_account_id' => $this->account->id,
        'name' => 'order_update',
        'language' => 'en_US',
        'category' => 'utility',
        'status' => 'approved',
        'components' => [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}}'],
            ['type' => 'BODY', 'text' => 'Your status is {{1}}.'],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'PHONE_NUMBER', 'text' => 'Call us', 'phone_number' => '+15551230000'],
                ['type' => 'URL', 'text' => 'Track order', 'url' => 'https://example.test/track/{{1}}'],
                ['type' => 'URL', 'text' => 'View invoice', 'url' => 'https://example.test/invoices/{{1}}'],
            ]],
        ],
    ]);
    $this->contact = $this->tenant->contacts()->create(['name' => 'Alex', 'phone' => '+15551230001']);
    $this->actingAs($this->user);
});

it('shows only tenant contacts and approved templates from active tenant numbers', function (): void {
    $outside = Tenant::factory()->create(['name' => 'Other workspace', 'email' => 'other@example.test', 'status' => 'active']);
    $outside->contacts()->create(['name' => 'Other contact', 'phone' => '+15551230009']);
    $pending = $this->template->replicate(['meta_template_id']);
    $pending->fill(['name' => 'pending_template', 'status' => 'pending'])->save();

    $this->withoutVite()->get(route('client.send-template.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('client/campaigns/send-template')
            ->has('contacts', 1)
            ->where('contacts.0.id', $this->contact->id)
            ->has('templates', 1)
            ->where('templates.0.id', $this->template->id)
            ->where('templates.0.sender', 'Main number')
            ->has('templates.0.fields', 4)
            ->where('templates.0.fields.0.key', 'header_1')
            ->where('templates.0.fields.1.key', 'body_1')
            ->where('templates.0.fields.2.key', 'button_1_1')
            ->where('templates.0.fields.3.key', 'button_2_1')
        );

    $this->account->update(['status' => 'disconnected']);
    $this->get(route('client.send-template.create'))->assertInertia(fn (Assert $page) => $page
        ->component('client/campaigns/send-template')
        ->has('templates', 0)
    );
});

it('sends the filled template once to each selected number using the campaign queue', function (): void {
    $second = $this->tenant->contacts()->create(['name' => 'Jamie', 'phone' => '+15551230002']);
    $duplicate = $this->tenant->contacts()->create(['name' => 'Alex again', 'phone' => '+1 (555) 123-0001']);
    $this->tenant->contacts()->create(['name' => 'Unselected', 'phone' => '+15551230003']);
    Http::preventStrayRequests();
    Http::fake(['*/sender-1/messages' => Http::response(['messages' => [['id' => 'wamid.template']]])]);

    $response = $this->post(route('client.send-template.store'), [
        'contact_ids' => [$this->contact->id, $second->id, $duplicate->id],
        'template_id' => $this->template->id,
        'variables' => ['header_1' => '123', 'body_1' => 'Ready', 'button_1_1' => 'track-123', 'button_2_1' => 'invoice-123'],
    ])->assertSessionHasNoErrors();

    $campaign = $this->tenant->campaigns()->sole();
    $response->assertRedirect(route('client.campaigns.show', $campaign));
    expect($campaign->status)->toBe('completed')
        ->and($campaign->total_recipients)->toBe(2)
        ->and($campaign->sent_count)->toBe(2)
        ->and($campaign->recipients()->orderBy('phone_number')->pluck('phone_number')->all())
        ->toBe([$this->contact->phone, $second->phone]);

    $expectedComponents = [
        ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => '123']]],
        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ready']]],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '1', 'parameters' => [['type' => 'text', 'text' => 'track-123']]],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '2', 'parameters' => [['type' => 'text', 'text' => 'invoice-123']]],
    ];

    Http::assertSentCount(2);

    foreach ([$this->contact->phone, $second->phone] as $phone) {
        Http::assertSent(fn (Request $request): bool => $request['to'] === $phone
            && $request['type'] === 'template'
            && $request['template']['name'] === 'order_update'
            && $request['template']['language']['code'] === 'en_US'
            && $request['template']['components'] === $expectedComponents);
    }
});

it('sends named fields, a media header link, and a coupon code in their own components', function (): void {
    $this->template->update(['components' => [
        ['type' => 'HEADER', 'format' => 'IMAGE'],
        ['type' => 'BODY', 'text' => 'Offer: {{offer_name}}. As a reminder: {{ offer_name }}.'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'COPY_CODE', 'text' => 'Copy offer']]],
    ]]);
    Http::preventStrayRequests();
    Http::fake(['*/sender-1/messages' => Http::response(['messages' => [['id' => 'wamid.offer']]])]);

    $variables = ['header_media' => 'https://example.test/offer.jpg', 'body_offer_name' => 'Spring deal', 'button_0_code' => 'SAVE10'];

    $this->post(route('client.send-template.store'), [
        'contact_ids' => [$this->contact->id],
        'template_id' => $this->template->id,
        'variables' => $variables,
    ])->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request): bool => $request['template']['components'] === [
        ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $variables['header_media']]]]],
        ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Spring deal', 'parameter_name' => 'offer_name']]],
        ['type' => 'button', 'sub_type' => 'copy_code', 'index' => '0', 'parameters' => [['type' => 'coupon_code', 'coupon_code' => 'SAVE10']]],
    ]);
});

it('uploads an image header and sends its media id to each selected contact', function (): void {
    $second = $this->tenant->contacts()->create(['name' => 'Jamie', 'phone' => '+15551230002']);
    $this->template->update(['components' => [
        ['type' => 'HEADER', 'format' => 'IMAGE'],
        ['type' => 'BODY', 'text' => 'Our new collection is here.'],
    ]]);
    Http::preventStrayRequests();
    Http::fake([
        '*/sender-1/media' => Http::response(['id' => 'media-123']),
        '*/sender-1/messages' => Http::response(['messages' => [['id' => 'wamid.image']]]),
    ]);

    $this->post(route('client.send-template.store'), [
        'contact_ids' => [$this->contact->id, $second->id],
        'template_id' => $this->template->id,
        'variables' => [],
        'header_image' => UploadedFile::fake()->image('collection.jpg'),
    ])->assertSessionHasNoErrors();

    $campaign = $this->tenant->campaigns()->sole();
    expect($campaign->sent_count)->toBe(2);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sender-1/media'));
    foreach ([$this->contact->phone, $second->phone] as $phone) {
        Http::assertSent(fn (Request $request): bool => $request['to'] === $phone
            && $request['template']['components'] === [[
                'type' => 'header',
                'parameters' => [['type' => 'image', 'image' => ['id' => 'media-123']]],
            ]]);
    }
});

it('rejects an image attachment for a template without an image header', function (): void {
    Queue::fake();

    $this->post(route('client.send-template.store'), [
        'contact_ids' => [$this->contact->id],
        'template_id' => $this->template->id,
        'variables' => ['header_1' => '123', 'body_1' => 'Ready', 'button_1_1' => 'track-123', 'button_2_1' => 'invoice-123'],
        'header_image' => UploadedFile::fake()->image('collection.jpg'),
    ])->assertSessionHasErrors('header_image');

    Queue::assertNothingPushed();
    $this->assertDatabaseCount('campaigns', 0);
});

it('rejects unowned contacts, missing fields, and unavailable templates before queueing', function (): void {
    Queue::fake();
    $outside = Tenant::factory()->create(['name' => 'Other workspace', 'email' => 'other@example.test', 'status' => 'active']);
    $foreign = $outside->contacts()->create(['name' => 'Outside', 'phone' => '+15551230008']);
    $base = ['template_id' => $this->template->id, 'variables' => []];

    $this->post(route('client.send-template.store'), $base + ['contact_ids' => [$this->contact->id, $foreign->id]])
        ->assertSessionHasErrors('contact_ids');
    $this->post(route('client.send-template.store'), $base + ['contact_ids' => [$this->contact->id]])
        ->assertSessionHasErrors(['variables.header_1', 'variables.body_1', 'variables.button_1_1', 'variables.button_2_1']);

    $this->template->update(['status' => 'pending']);
    $this->post(route('client.send-template.store'), $base + ['contact_ids' => [$this->contact->id]])
        ->assertSessionHasErrors('template_id');

    $this->template->update(['status' => 'approved', 'components' => [['type' => 'CAROUSEL']]]);
    $this->post(route('client.send-template.store'), $base + ['contact_ids' => [$this->contact->id]])
        ->assertSessionHasErrors('template_id');

    Queue::assertNothingPushed();
    $this->assertDatabaseCount('campaigns', 0);
});

it('stores a parameterless send with its database queue job ready for the worker', function (): void {
    config(['queue.default' => 'database']);
    $this->template->update(['components' => [['type' => 'BODY', 'text' => 'Your order is ready.']]]);

    $response = $this->post(route('client.send-template.store'), [
        'contact_ids' => [$this->contact->id],
        'template_id' => $this->template->id,
        'variables' => [],
    ])->assertSessionHasNoErrors();

    $campaign = $this->tenant->campaigns()->sole();
    $response->assertRedirect(route('client.campaigns.show', $campaign));
    expect($campaign->status)->toBe('processing')
        ->and($campaign->recipients()->sole()->hasPreparedTemplateComponents())->toBeTrue();
    $job = Queue::connection('database')->pop();
    expect($job->resolveName())->toBe(ProcessCampaign::class);
});
