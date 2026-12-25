<?php

use App\Jobs\ProcessCampaign;
use App\Jobs\SendCampaignMessage;
use App\Models\ApiKey;
use App\Models\Campaign;
use App\Models\MarketingConsent;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\WebhookHandler;
use App\Services\WhatsApp\WhatsAppCloudApi;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['queue.default' => 'database']);
    $this->tenant = Tenant::factory()->create(['name' => 'CRM Tenant', 'email' => 'crm@example.test', 'status' => 'active']);
    $this->account = WhatsappAccount::factory()->create([
        'tenant_id' => $this->tenant->id, 'waba_id' => '1050486684752867',
        'phone_number_id' => '985357101336442', 'phone_number' => '+919876543211',
        'status' => 'active', 'app_id' => '333', 'app_secret' => 'fake-secret', 'access_token' => null,
    ]);
    $this->template = MessageTemplate::create([
        'tenant_id' => $this->tenant->id, 'whatsapp_account_id' => $this->account->id,
        'name' => 'remote_marketing_template', 'language' => 'en', 'category' => 'MARKETING',
        'status' => 'approved', 'components' => [['type' => 'BODY', 'text' => 'Actual approved marketing text']],
    ]);
    ApiKey::create(['tenant_id' => $this->tenant->id, 'name' => 'CRM', 'key' => hash('sha256', 'test-crm-key')]);
    $this->withToken('test-crm-key');
    $this->consent = MarketingConsent::create([
        'tenant_id' => $this->tenant->id, 'phone' => '+919876543210', 'reference' => (string) Str::uuid(),
        'collected_at' => now()->subDay(), 'source' => 'Registration', 'evidence_reference' => 'form-record-42', 'verified_by' => 'crm-admin-7',
    ]);
    $this->key = (string) Str::uuid();
    $this->payload = [
        'name' => 'CRM campaign', 'waba_id' => $this->account->waba_id, 'template_id' => $this->template->id,
        'variables' => [], 'recipients' => [['phone' => $this->consent->phone, 'consent_reference' => $this->consent->reference]],
    ];
});

it('authenticates integration requests and excludes account credentials', function (): void {
    $this->withToken('invalid')->getJson('/api/v1/crm/accounts')->assertUnauthorized();
    $response = $this->withToken('test-crm-key')->getJson('/api/v1/crm/accounts')->assertSuccessful();
    expect($response->json('0.waba_id'))->toBe($this->account->waba_id);
    expect($response->getContent())->not->toContain('access_token', 'app_secret');
});

it('returns actual approved templates with all components scoped to the API tenant and WABA', function (): void {
    $url = '/api/v1/crm/templates/'.$this->template->id.'?waba_id='.$this->account->waba_id;
    $this->getJson($url)->assertSuccessful()->assertJsonPath('components.0.text', 'Actual approved marketing text');
    $this->template->update(['status' => 'rejected']);
    $this->getJson($url)->assertNotFound();
    $this->getJson('/api/v1/crm/templates?waba_id=other')->assertExactJson([]);
});

it('creates one queued campaign and persists one transactional database job across retries', function (): void {
    $first = $this->withHeader('Idempotency-Key', $this->key)->postJson('/api/v1/crm/campaigns', $this->payload)->assertAccepted();
    $this->postJson('/api/v1/crm/campaigns', $this->payload)->assertAccepted()->assertJsonPath('id', $first->json('id'));
    expect(Campaign::count())->toBe(1)->and(DB::table('jobs')->count())->toBe(1);
    $campaign = Campaign::findOrFail($first->json('id'));
    (new ProcessCampaign($campaign))->failed(new RuntimeException('dispatch exhausted'));
    expect($campaign->fresh()->status)->toBe('failed')->and($campaign->recipients()->firstOrFail()->status)->toBe('failed');
    $this->payload['name'] = 'Changed request';
    $this->postJson('/api/v1/crm/campaigns', $this->payload)->assertConflict();
    Http::assertNothingSent();
});

it('rolls back campaign reservation when the queue cannot accept the job and permits a safe retry', function (): void {
    Schema::rename('jobs', 'unavailable_jobs');
    $this->withHeader('Idempotency-Key', $this->key)->postJson('/api/v1/crm/campaigns', $this->payload)->assertServerError();
    expect(Campaign::count())->toBe(0)->and(DB::table('crm_campaign_submissions')->count())->toBe(0);
    Schema::rename('unavailable_jobs', 'jobs');
    $this->postJson('/api/v1/crm/campaigns', $this->payload)->assertAccepted();
    expect(Campaign::count())->toBe(1)->and(DB::table('jobs')->count())->toBe(1);
});

it('rejects invalid phones duplicates missing consent and account mismatches', function (): void {
    $this->withHeader('Idempotency-Key', $this->key);
    $payload = $this->payload;
    $payload['recipients'][] = $payload['recipients'][0];
    $this->postJson('/api/v1/crm/campaigns', $payload)->assertUnprocessable();
    $payload['recipients'] = [['phone' => 'bad', 'consent_reference' => (string) Str::uuid()]];
    $this->postJson('/api/v1/crm/campaigns', $payload)->assertUnprocessable();
    $payload = $this->payload;
    $payload['recipients'][0]['consent_reference'] = (string) Str::uuid();
    $this->postJson('/api/v1/crm/campaigns', $payload)->assertUnprocessable();
    $payload = $this->payload;
    $payload['waba_id'] = 'foreign-account';
    $this->postJson('/api/v1/crm/campaigns', $payload)->assertUnprocessable();
    expect(Campaign::count())->toBe(0);
});

it('requires verified provenance and never clears suppression through consent registration', function (): void {
    $record = ['phone' => '+919876543212', 'collected_at' => now()->subDay()->toIso8601String(), 'source' => 'Form', 'evidence_reference' => 'form-42', 'verified_by' => 'crm-admin-1', 'evidence_verified' => true];
    $this->postJson('/api/v1/crm/consents', array_diff_key($record, ['evidence_reference' => true]))->assertUnprocessable();
    $this->postJson('/api/v1/crm/consents', $record)->assertSuccessful()->assertJsonPath('eligible', true);
    $this->postJson('/api/v1/crm/opt-outs', ['phone' => $record['phone']])->assertSuccessful();
    $this->postJson('/api/v1/crm/consents', $record)->assertConflict();
    $this->postJson('/api/v1/crm/consents/check', ['phones' => [$record['phone']]])->assertJsonPath('0.eligible', false);
});

it('isolates foreign campaign templates and consent records', function (): void {
    $id = $this->withHeader('Idempotency-Key', $this->key)->postJson('/api/v1/crm/campaigns', $this->payload)->json('id');
    $foreign = Tenant::factory()->create(['name' => 'Other tenant', 'email' => 'other@example.test', 'status' => 'active']);
    ApiKey::create(['tenant_id' => $foreign->id, 'name' => 'Other CRM', 'key' => hash('sha256', 'other-key')]);
    $this->withToken('other-key')->getJson('/api/v1/crm/campaigns/'.$id)->assertNotFound();
    $this->getJson('/api/v1/crm/campaigns/'.$id.'/recipients')->assertNotFound();
    $this->getJson('/api/v1/crm/templates/'.$this->template->id.'?waba_id='.$this->account->waba_id)->assertNotFound();
    $this->postJson('/api/v1/crm/consents/check', ['phones' => [$this->consent->phone]])->assertJsonPath('0.eligible', false);
});

it('reuses existing queue jobs and checks opt-outs immediately before delivery', function (): void {
    $id = $this->withHeader('Idempotency-Key', $this->key)->postJson('/api/v1/crm/campaigns', $this->payload)->json('id');
    $campaign = Campaign::findOrFail($id);
    Queue::fake();
    (new ProcessCampaign($campaign))->handle();
    Queue::assertPushed(SendCampaignMessage::class, 1);
    MarketingConsent::suppress($this->tenant->id, $this->consent->phone);
    $api = Mockery::mock(WhatsAppCloudApi::class);
    $api->shouldNotReceive('sendTemplateMessage');
    (new SendCampaignMessage($campaign->fresh(), $campaign->recipients()->firstOrFail()))->handle($api);
    expect($campaign->recipients()->firstOrFail()->status)->toBe('failed');
});

it('sends once through the existing engine and tracks delivery only from webhook events', function (): void {
    $id = $this->withHeader('Idempotency-Key', $this->key)->postJson('/api/v1/crm/campaigns', $this->payload)->json('id');
    $campaign = Campaign::findOrFail($id);
    $campaign->update(['status' => 'processing']);
    $recipient = $campaign->recipients()->firstOrFail();
    $api = Mockery::mock(WhatsAppCloudApi::class);
    $api->shouldReceive('sendTemplateMessage')->once()->with($this->account->phone_number_id, $recipient->phone_number, $this->template->name, 'en', [])
        ->andReturn(new Response(new PsrResponse(200, [], json_encode(['messages' => [['id' => 'wamid.mock']]]))));
    (new SendCampaignMessage($campaign, $recipient))->handle($api);
    (new SendCampaignMessage($campaign->fresh(), $recipient->fresh()))->handle($api);
    expect($recipient->fresh()->status)->toBe('sent')->and($recipient->fresh()->delivered_at)->toBeNull();
    $handler = app(WebhookHandler::class);
    foreach (['delivered', 'read', 'sent'] as $status) {
        $handler->handle(['entry' => [['changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => $this->account->phone_number_id], 'statuses' => [['id' => 'wamid.mock', 'status' => $status, 'timestamp' => (string) now()->timestamp]]]]]]]]);
    }
    $this->getJson('/api/v1/crm/campaigns/'.$id.'/recipients')->assertJsonPath('data.0.status', 'read')->assertJsonPath('data.0.whatsapp_message_id', 'wamid.mock');
});

it('marks ambiguous Meta failures and exhausted queue jobs without automatic resending', function (): void {
    $id = $this->withHeader('Idempotency-Key', $this->key)->postJson('/api/v1/crm/campaigns', $this->payload)->json('id');
    $campaign = Campaign::findOrFail($id);
    $campaign->update(['status' => 'processing']);
    $recipient = $campaign->recipients()->firstOrFail();
    $api = Mockery::mock(WhatsAppCloudApi::class);
    $api->shouldReceive('sendTemplateMessage')->once()->andThrow(new RuntimeException('fake timeout'));
    $job = new SendCampaignMessage($campaign, $recipient);
    $job->handle($api);
    $job->handle($api);
    expect($recipient->fresh()->status)->toBe('failed');
    $recipient->update(['status' => 'pending']);
    $job->failed(new RuntimeException('queue unavailable'));
    expect($recipient->fresh()->error_message)->toContain('manual reconciliation');
});

it('suppresses STOP replies received through the existing webhook handler', function (): void {
    app(WebhookHandler::class)->handle(['entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => $this->account->phone_number_id],
        'messages' => [['id' => 'inbound.stop', 'from' => '919876543210', 'type' => 'text', 'text' => ['body' => 'STOP']]],
    ]]]]]]);
    expect($this->consent->fresh()->eligible())->toBeFalse();
});
