<?php

use App\Models\ApiKey;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    Http::preventStrayRequests();
    $this->tenant = Tenant::factory()->create(['name' => 'Synthetic Company', 'email' => 'synthetic@example.test', 'status' => 'active']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'client']);
    $this->credentials = ['phone_number_id' => '111', 'waba_id' => '222', 'app_id' => '333', 'access_token' => 'synthetic-token', 'app_secret' => 'synthetic-secret'];
    config(['whatsapp.embedded_signup_enabled' => false]);
});

function fakeManualMeta(array $overrides = []): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(array_merge([
        '*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '333', 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging']]]),
        '*/222/phone_numbers*' => Http::response(['data' => [['id' => '111']]]),
        '*/222/message_templates*' => Http::response(['data' => []]),
        '*/222/subscribed_apps' => Http::response(['success' => true]),
        '*/222?*' => Http::response(['id' => '222']),
        '*/111?*' => Http::response(['id' => '111', 'display_phone_number' => '+15550001111', 'verified_name' => 'Synthetic Company']),
    ], $overrides));
}

test('manual setup validates credentials encrypts them and subscribes without changing callback', function () {
    fakeManualMeta();
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/request-code', $this->credentials)->assertSessionHasNoErrors()->assertRedirect();
    $account = $this->tenant->whatsappAccounts()->sole();
    expect($account->status)->toBe('active')->and($account->webhook_subscription_status)->toBe('subscribed')
        ->and($account->access_token)->toBe('synthetic-token')->and($account->toArray())->not->toHaveKeys(['access_token', 'app_secret']);
    $raw = DB::table('whatsapp_accounts')->find($account->id);
    expect($raw->access_token)->not->toBe('synthetic-token')->and(Crypt::decryptString($raw->app_secret))->toBe('synthetic-secret');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/222/subscribed_apps') && $request->method() === 'POST' && ! isset($request['override_callback_uri']));
    $this->get('/dashboard/whatsapp-accounts')->assertInertia(fn (Assert $page) => $page
        ->where('whatsapp_embedded_signup_enabled', false)->where('accounts.0.has_access_token', true)
        ->missing('accounts.0.access_token')->missing('accounts.0.app_secret')
        ->where('webhook_verify_token', $this->tenant->webhook_token));
});

test('invalid token permissions app or WABA membership cannot activate accounts', function (string $failure) {
    $overrides = match ($failure) {
        'token' => ['*/debug_token*' => Http::response(['data' => ['is_valid' => false]])],
        'permissions' => ['*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '333', 'scopes' => []]])],
        'app' => ['*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '999', 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging']]])],
        'waba' => ['*/222/phone_numbers*' => Http::response(['data' => [['id' => '999']]])],
        'denied' => ['*/222?*' => Http::response(['error' => ['message' => 'secret']], 403)],
    };
    fakeManualMeta($overrides);
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/request-code', $this->credentials)->assertSessionHasErrors('phone_number_id');
    expect(WhatsappAccount::count())->toBe(0);
})->with(['token', 'permissions', 'app', 'waba', 'denied']);

test('subscription failure leaves a separate retryable status', function () {
    fakeManualMeta(['*/222/subscribed_apps' => Http::response(['success' => false])]);
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/request-code', $this->credentials)->assertSessionHasNoErrors();
    $account = $this->tenant->whatsappAccounts()->sole();
    expect($account->status)->toBe('active')->and($account->webhook_subscription_status)->toBe('failed');
    fakeManualMeta();
    $this->post('/dashboard/whatsapp-accounts/'.$account->id.'/subscribe')->assertSessionHasNoErrors();
    expect($account->fresh()->webhook_subscription_status)->toBe('subscribed');
});

test('disabled embedded signup rejects requests before Meta calls', function () {
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/embedded-signup', ['code' => 'synthetic'])->assertNotFound();
    Http::assertNothingSent();
});

test('other tenants cannot claim numbers WABAs replace credentials or retry subscription', function () {
    $other = WhatsappAccount::factory()->create(['tenant_id' => Tenant::factory()->create(['name' => 'Other', 'email' => 'other@example.test'])->id, 'phone_number_id' => '111', 'waba_id' => '222']);
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/request-code', $this->credentials)->assertSessionHasErrors('phone_number_id');
    $this->credentials['phone_number_id'] = '555';
    $this->post('/dashboard/whatsapp-accounts/request-code', $this->credentials)->assertSessionHasErrors('phone_number_id');
    $this->put('/dashboard/whatsapp-accounts/'.$other->id, $this->credentials)->assertForbidden();
    $this->post('/dashboard/whatsapp-accounts/'.$other->id.'/subscribe')->assertForbidden();
    Http::assertNothingSent();
});

test('replacement credentials are validated and blank secrets preserve existing values', function () {
    fakeManualMeta();
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/request-code', $this->credentials);
    $account = $this->tenant->whatsappAccounts()->sole();
    $this->credentials['access_token'] = '';
    $this->credentials['app_secret'] = '';
    $this->put('/dashboard/whatsapp-accounts/'.$account->id, $this->credentials)->assertSessionHasNoErrors();
    expect($account->fresh()->access_token)->toBe('synthetic-token');
    fakeManualMeta(['*/debug_token*' => Http::response([], 401)]);
    $this->credentials['access_token'] = 'bad-replacement';
    $this->put('/dashboard/whatsapp-accounts/'.$account->id, $this->credentials)->assertSessionHasErrors('phone_number_id');
    expect($account->fresh()->access_token)->toBe('synthetic-token');
});

test('webhook handshake requires mode token and challenge', function () {
    $url = '/webhook/whatsapp/'.$this->tenant->webhook_token;
    $this->get($url.'?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=123')->assertForbidden();
    $this->get($url.'?hub.mode=subscribe&hub.verify_token='.$this->tenant->webhook_token.'&hub.challenge=123')->assertOk()->assertSee('123');
    $this->get($url.'?hub.mode=subscribe&hub.verify_token='.$this->tenant->webhook_token)->assertForbidden();
});

test('signed webhook validates all WABA and phone IDs against the URL tenant', function () {
    WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id, ...$this->credentials]);
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '222', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => '111']]]]]]];
    $url = '/webhook/whatsapp/'.$this->tenant->webhook_token;
    $send = function ($payload, $secret) use ($url) {
        $body = json_encode($payload);

        return $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
    };
    $send($payload, 'synthetic-secret')->assertOk();
    $send($payload, 'wrong')->assertForbidden();
    $send(['object' => 'whatsapp_business_account', 'entry' => [['id' => '222', 'changes' => 'malformed']]], 'synthetic-secret')->assertForbidden();
    $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '999';
    $send($payload, 'synthetic-secret')->assertForbidden();
    $payload['entry'][0]['id'] = '999';
    $send($payload, 'synthetic-secret')->assertForbidden();
});

test('legacy plaintext encryption migration is rerunnable and preserves credentials', function () {
    $account = WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id]);
    DB::table('whatsapp_accounts')->where('id', $account->id)->update(['access_token' => 'legacy-token', 'app_secret' => 'legacy-secret']);
    $migration = require database_path('migrations/2026_12_05_040544_encrypt_existing_whatsapp_credentials.php');
    $migration->up();
    $migration->up();
    expect($account->fresh()->access_token)->toBe('legacy-token')->and($account->fresh()->app_secret)->toBe('legacy-secret');
});

test('template API keeps named variables tracking URLs OTP buttons and exact message IDs', function (bool $authentication) {
    $account = WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id, ...$this->credentials, 'status' => 'active']);
    $template = MessageTemplate::factory()->create(['tenant_id' => $this->tenant->id, 'whatsapp_account_id' => $account->id,
        'name' => $authentication ? 'zaap_login_otp' : 'zaap_order_status_update', 'language' => 'en', 'status' => 'approved',
        'category' => $authentication ? 'AUTHENTICATION' : 'UTILITY', 'components' => [
            ['type' => 'BODY', 'text' => $authentication ? '{{1}} is your code' : 'Hi {{customer}}, order {{order}}'],
            ['type' => 'BUTTONS', 'buttons' => [$authentication ? ['type' => 'OTP', 'otp_type' => 'COPY_CODE'] : ['type' => 'URL', 'url' => 'https://example.test/track/{{tracking}}']]],
        ]]);
    ApiKey::create(['tenant_id' => $this->tenant->id, 'name' => 'Synthetic', 'key' => hash('sha256', 'synthetic-api-key')]);
    Http::fake(['*/111/messages' => Http::response(['messages' => [['id' => 'wamid.synthetic']]])]);
    $variables = $authentication ? ['654321'] : ['customer' => 'Customer', 'order' => '42', 'tracking' => 'track-42'];
    $this->withToken('synthetic-api-key')->postJson('/api/v1/messages/send-template', ['phone_number_id' => '111', 'to' => '15550002222', 'template_name' => $template->name, 'variables' => $variables])->assertOk()->assertJsonPath('message_id', 'wamid.synthetic');
    Http::assertSent(fn ($request) => $request['template']['components'][1]['parameters'][0]['text'] === ($authentication ? '654321' : 'track-42'));
    if ($authentication) {
        expect(DB::table('whatsapp_messages')->value('body'))->not->toContain('654321');
    }
    $template->update(['status' => 'pending']);
    $this->withToken('synthetic-api-key')->postJson('/api/v1/messages/send-template', ['phone_number_id' => '111', 'to' => '15550002222', 'template_name' => $template->name, 'variables' => $variables])->assertUnprocessable();
})->with([true, false]);

test('template synchronization paginates and preserves definitions without duplicates', function () {
    $account = WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id, ...$this->credentials, 'status' => 'active']);
    $templates = [
        ['id' => '701', 'name' => 'zaap_login_otp', 'language' => 'en', 'category' => 'AUTHENTICATION', 'status' => 'APPROVED', 'parameter_format' => 'POSITIONAL', 'components' => [['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]]]],
        ['id' => '702', 'name' => 'zaap_order_placed', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED', 'parameter_format' => 'NAMED', 'components' => [['type' => 'BODY', 'text' => 'Hello {{customer}}']]],
        ['id' => '703', 'name' => 'zaap_order_status_update', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED', 'parameter_format' => 'POSITIONAL', 'components' => [['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => 'https://example.test/track/{{1}}']]]]],
    ];
    Http::fake(function ($request) use ($templates) {
        if (str_contains($request->url(), 'debug_token')) {
            return Http::response(['data' => ['is_valid' => true, 'app_id' => '333', 'scopes' => ['whatsapp_business_management']]]);
        }
        if (str_contains($request->url(), '/222/phone_numbers')) {
            return Http::response(['data' => [['id' => '111']]]);
        }
        if (! str_contains($request->url(), 'message_templates')) {
            return Http::response(['id' => '222']);
        }

        return ($request['after'] ?? null) === 'page2'
            ? Http::response(['data' => array_slice($templates, 1)])
            : Http::response(['data' => [$templates[0]], 'paging' => ['next' => 'https://example.test/untrusted', 'cursors' => ['after' => 'page2']]]);
    });
    expect(app(WhatsAppCloudApi::class)->withToken('synthetic-token')->getTemplates('222'))->toHaveCount(3);
    $this->actingAs($this->user)->post(route('client.templates.sync'))->assertSessionHasNoErrors();
    $this->post(route('client.templates.sync'))->assertSessionHasNoErrors();
    expect($this->tenant->messageTemplates()->count())->toBe(3);
    foreach ($templates as $remote) {
        $local = $this->tenant->messageTemplates()->where('name', $remote['name'])->sole();
        expect($local->components)->toBe($remote['components'])->and($local->parameter_format)->toBe($remote['parameter_format'])
            ->and($local->status)->toBe('approved')->and($local->category)->toBe($remote['category']);
    }
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET' || str_contains($request->url(), 'example.test'));
});

test('enabled embedded signup requires configured app and configuration IDs', function () {
    config(['whatsapp.embedded_signup_enabled' => true, 'whatsapp.app_id' => '', 'whatsapp.config_id' => '']);
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/embedded-signup', ['code' => 'synthetic'])->assertNotFound();
    $this->get('/dashboard/whatsapp-accounts')->assertInertia(fn (Assert $page) => $page->where('whatsapp_embedded_signup_enabled', false));
    Http::assertNothingSent();
});

test('enabled embedded signup validates returned assets using the same secure connection flow', function () {
    config(['whatsapp.embedded_signup_enabled' => true, 'whatsapp.app_id' => '333', 'whatsapp.config_id' => '444', 'whatsapp.app_secret' => 'synthetic-secret']);
    fakeManualMeta(['*/oauth/access_token*' => Http::response(['access_token' => 'synthetic-token'])]);
    $this->actingAs($this->user)->post('/dashboard/whatsapp-accounts/embedded-signup', ['code' => 'synthetic-code', 'phone_number_id' => '111', 'waba_id' => '222'])->assertSessionHasNoErrors();
    expect($this->tenant->whatsappAccounts()->sole()->webhook_subscription_status)->toBe('subscribed');
});

test('legacy accounts use the configured app secret only for the matching app', function () {
    config(['whatsapp.app_id' => '333', 'whatsapp.app_secret' => 'synthetic-global-secret']);
    $account = WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id, 'phone_number_id' => '111', 'waba_id' => '222', 'app_id' => '333']);
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '222', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => '111']]]]]]]);
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'synthetic-global-secret')];
    $this->call('POST', '/webhook/whatsapp/'.$this->tenant->webhook_token, [], [], [], $headers, $body)->assertOk();
    $account->update(['app_id' => '999']);
    $this->call('POST', '/webhook/whatsapp/'.$this->tenant->webhook_token, [], [], [], $headers, $body)->assertForbidden();
});

test('deployment access logs exclude WhatsApp webhook token URLs', function () {
    $config = file_get_contents(base_path('caprover.apache.conf'));
    preg_match('/SetEnvIf Request_URI "([^"\n]+)" (\w+)/', $config, $rule);
    expect($rule)->toHaveCount(3);
    expect(preg_match('~'.$rule[1].'~', '/webhook/whatsapp/synthetic-tenant-token'))->toBe(1)
        ->and(preg_match('~'.$rule[1].'~', '/dashboard/whatsapp-accounts'))->toBe(0)
        ->and($config)->toContain('CustomLog /proc/self/fd/1 combined env=!'.$rule[2]);
});
