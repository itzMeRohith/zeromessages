<?php

use App\Models\ApiKey;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\WhatsApp\TemplateSynchronizer;
use App\Services\WhatsApp\WhatsAppCloudApi;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    Http::preventStrayRequests();
    $this->tenant = Tenant::factory()->create(['name' => 'Sync tenant', 'email' => 'sync@example.test', 'status' => 'active']);
    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'client']);
    $this->account = WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id,
        'waba_id' => '222', 'phone_number_id' => '111', 'status' => 'active', 'phone_number' => '+15550001111',
        'app_id' => '333', 'app_secret' => 'secret-value', 'access_token' => 'secret-token']);
});

function syncDefinition(array $overrides = []): array
{
    return array_replace(['id' => '701', 'name' => 'zaap_order_placed', 'language' => 'en', 'status' => 'APPROVED',
        'category' => 'UTILITY', 'parameter_format' => 'NAMED', 'components' => [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order'],
            ['type' => 'BODY', 'text' => 'Hi {{customer}}, order {{order}}'],
            ['type' => 'FOOTER', 'text' => 'Thank you'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'url' => 'https://example.test/{{tracking}}']]],
        ]], $overrides);
}

function fakeTemplateSync(array $templates, array $overrides = []): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(array_merge([
        '*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '333', 'scopes' => ['whatsapp_business_management']]]),
        '*/222/phone_numbers*' => Http::response(['data' => [['id' => '111']]]),
        '*/222?*' => Http::response(['id' => '222']),
        '*/222/message_templates*' => Http::response(['data' => $templates]),
    ], $overrides));
}

test('imports updates and repeats without duplicates while preserving complete definitions and languages', function () {
    fakeTemplateSync([syncDefinition(), syncDefinition(['id' => '702', 'language' => 'en_US'])]);
    $sync = app(TemplateSynchronizer::class);
    expect($sync->sync($this->tenant))->toMatchArray(['retrieved' => 2, 'imported' => 2, 'updated' => 0, 'success' => true]);
    expect($sync->sync($this->tenant))->toMatchArray(['imported' => 0, 'unchanged' => 2]);
    $local = $this->tenant->messageTemplates()->where('language', 'en')->sole();
    expect($local->components)->toBe(syncDefinition()['components']);
    expect($local->getTemplateComponents(['customer' => 'Ada', 'order' => '42', 'tracking' => 'track42']))
        ->toMatchArray([['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ada', 'parameter_name' => 'customer'], ['type' => 'text', 'text' => '42', 'parameter_name' => 'order']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => 'track42']]]]);
    fakeTemplateSync([syncDefinition(['status' => 'PAUSED'])]);
    expect($sync->sync($this->tenant))->toMatchArray(['updated' => 1]);
    expect($local->fresh()->status)->toBe('paused')->and(MessageTemplate::count())->toBe(2);
});

test('preserves authentication and positional dynamic button configurations', function (bool $otp) {
    $definition = syncDefinition(['name' => $otp ? 'zaap_login_otp' : 'zaap_order_status_update', 'category' => $otp ? 'AUTHENTICATION' : 'UTILITY', 'parameter_format' => 'POSITIONAL',
        'components' => [['type' => 'BODY', 'text' => '{{1}}'], ['type' => 'BUTTONS', 'buttons' => [$otp ? ['type' => 'OTP', 'otp_type' => 'COPY_CODE'] : ['type' => 'URL', 'url' => 'https://example.test/{{1}}']]]]]);
    fakeTemplateSync([$definition]);
    expect(app(TemplateSynchronizer::class)->sync($this->tenant)['imported'])->toBe(1);
    $template = $this->tenant->messageTemplates()->sole();
    expect($template->components)->toBe($definition['components']);
    $components = $template->getTemplateComponents($otp ? ['123456'] : ['42', 'tracking42']);
    expect($components[0]['parameters'][0]['text'])->toBe($otp ? '123456' : '42')
        ->and($components[1]['parameters'][0]['text'])->toBe($otp ? '123456' : 'tracking42');
})->with([true, false]);

test('rejects invalid tokens missing permissions wrong WABA and wrong phone membership', function (string $failure) {
    $override = match ($failure) {
        'token' => ['*/debug_token*' => Http::response(['data' => ['is_valid' => false]])],
        'permission' => ['*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '333', 'scopes' => []]])],
        'waba' => ['*/222?*' => Http::response(['id' => '999'])],
        'phone' => ['*/222/phone_numbers*' => Http::response(['data' => [['id' => '999']]])],
    };
    fakeTemplateSync([syncDefinition()], $override);
    $result = app(TemplateSynchronizer::class)->sync($this->tenant);
    expect($result['success'])->toBeFalse()->and($result['failed_accounts'])->toHaveCount(1)->and(MessageTemplate::count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'message_templates'));
})->with(['token', 'permission', 'waba', 'phone']);

test('API failures keep local templates and expose only sanitized Meta diagnostics', function () {
    fakeTemplateSync([syncDefinition()]);
    app(TemplateSynchronizer::class)->sync($this->tenant);
    fakeTemplateSync([], ['*/222/message_templates*' => Http::response(['error' => ['message' => 'Denied secret-token secret-value https://example.test/?access_token=private', 'code' => 190, 'fbtrace_id' => 'trace123']], 401)]);
    $result = app(TemplateSynchronizer::class)->sync($this->tenant);
    expect($result['success'])->toBeFalse()->and(MessageTemplate::count())->toBe(1)
        ->and($result['failed_accounts'][0])->toMatchArray(['code' => 190, 'fbtrace_id' => 'trace123']);
    expect(json_encode($result))->not->toContain('secret-token', 'secret-value', 'access_token=private');
});

test('partial account and template failures retain successful imports', function () {
    WhatsappAccount::factory()->create(['tenant_id' => $this->tenant->id, 'phone_number_id' => '999', 'waba_id' => '999', 'status' => 'active']);
    fakeTemplateSync([syncDefinition(), ['name' => 'broken']]);
    $result = app(TemplateSynchronizer::class)->sync($this->tenant);
    expect($result)->toMatchArray(['retrieved' => 2, 'imported' => 1, 'success' => false])
        ->and($result['failed_accounts'])->toHaveCount(1)->and($result['failed_templates'])->toHaveCount(1);
});

test('paginates all pages using cursors without following token-bearing URLs', function () {
    Http::fakeSequence()->push(['data' => [syncDefinition()], 'paging' => ['next' => 'https://untrusted.test/?access_token=secret', 'cursors' => ['after' => 'page2']]])
        ->push(['data' => [syncDefinition(['id' => '702', 'language' => 'en_US'])]]);
    expect(app(WhatsAppCloudApi::class)->withToken('secret-token')->getTemplates('222'))->toHaveCount(2);
    Http::assertSent(fn ($request) => ($request['after'] ?? null) === 'page2' && $request['limit'] === 100);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'untrusted'));
});

test('rejects cycling cursors and malformed data rather than silently accepting incomplete imports', function () {
    $page = fn ($cursor) => ['data' => [], 'paging' => ['next' => 'ignored', 'cursors' => ['after' => $cursor]]];
    Http::fakeSequence()->push($page('A'))->push($page('B'))->push($page('A'));
    expect(fn () => app(WhatsAppCloudApi::class)->getTemplates('222'))->toThrow(RuntimeException::class, 'pagination');
});

test('older API field support falls back only for unsupported parameter_format', function () {
    Http::fakeSequence()->push(['error' => ['code' => 100, 'message' => 'Unknown field parameter_format']], 400)
        ->push(['data' => [syncDefinition()]]);
    expect(app(WhatsAppCloudApi::class)->getTemplates('222'))->toHaveCount(1);
    Http::assertSent(fn ($request) => ! str_contains($request['fields'], 'parameter_format'));
});

test('manual sync and filters isolate tenants and return real results', function () {
    $other = Tenant::factory()->create(['name' => 'Other', 'email' => 'other-sync@example.test']);
    $otherAccount = WhatsappAccount::factory()->create(['tenant_id' => $other->id, 'phone_number_id' => '555', 'waba_id' => '555', 'status' => 'active']);
    fakeTemplateSync([syncDefinition()]);
    $this->actingAs($this->user)->post(route('client.templates.sync'))->assertRedirect(route('client.templates.index'));
    expect($other->messageTemplates()->count())->toBe(0)->and($this->tenant->messageTemplates()->count())->toBe(1);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/555'));
    $this->get(route('client.templates.index', ['category' => 'UTILITY', 'language' => 'en', 'status' => 'approved', 'name' => 'order', 'account' => $this->account->id]))
        ->assertInertia(fn (Assert $page) => $page->has('templates.data', 1)->has('accounts', 1)->where('templates.data.0.waba_id', '222'));
    $this->get(route('client.templates.index', ['account' => $otherAccount->id]))->assertInertia(fn (Assert $page) => $page->has('templates.data', 0));
});

test('inactive accounts and overlapping syncs cannot fetch templates', function () {
    $lock = Cache::lock('whatsapp-template-sync:'.$this->account->id, 60);
    $lock->get();
    expect(app(TemplateSynchronizer::class)->sync($this->tenant)['failed_accounts'])->toHaveCount(1);
    $lock->release();
    $this->account->update(['status' => 'inactive']);
    expect(app(TemplateSynchronizer::class)->sync($this->tenant)['success'])->toBeFalse();
    Http::assertNothingSent();
});

test('scheduled command reports failures with a nonzero exit code', function () {
    fakeTemplateSync([syncDefinition()]);
    $this->artisan('whatsapp:sync-templates', ['--tenant' => $this->tenant->id])->assertSuccessful();
    fakeTemplateSync([], ['*/222/message_templates*' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid token']], 401)]);
    $this->artisan('whatsapp:sync-templates', ['--tenant' => $this->tenant->id])->assertFailed();
});

test('manual synchronization flashes accurate counts and failures without a success toast', function () {
    fakeTemplateSync([syncDefinition()]);
    $this->actingAs($this->user)->post(route('client.templates.sync'))->assertRedirect();
    $this->get(route('client.templates.index'))->assertInertia(fn (Assert $page) => $page
        ->hasFlash('template_sync.imported', 1)->hasFlash('template_sync.updated', 0)->hasFlash('toast.type', 'success'));
    fakeTemplateSync([], ['*/222/message_templates*' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid token', 'fbtrace_id' => 'trace456']], 401)]);
    $this->post(route('client.templates.sync'))->assertRedirect();
    $this->get(route('client.templates.index'))->assertInertia(fn (Assert $page) => $page
        ->hasFlash('template_sync.success', false)->hasFlash('template_sync.failed_accounts.0.code', 190)->hasFlash('toast.type', 'error'));
});

test('connection automatically imports approved Meta templates', function () {
    fakeTemplateSync([syncDefinition()], [
        '*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => '333', 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging']]]),
        '*/111?*' => Http::response(['id' => '111', 'display_phone_number' => '+15550001111']),
        '*/222/subscribed_apps' => Http::response(['success' => true]),
    ]);
    $this->actingAs($this->user)->put('/dashboard/whatsapp-accounts/'.$this->account->id, [
        'phone_number_id' => '111', 'waba_id' => '222', 'app_id' => '333',
        'access_token' => 'secret-token', 'app_secret' => 'secret-value',
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect($this->tenant->messageTemplates()->sole()->name)->toBe('zaap_order_placed');
});

test('later page failures do not write an incomplete account snapshot', function () {
    fakeTemplateSync([], ['*/222/message_templates*' => Http::sequence()
        ->push(['data' => [syncDefinition()], 'paging' => ['next' => 'ignored', 'cursors' => ['after' => 'page2']]])
        ->push(['error' => ['code' => 2, 'message' => 'Temporary failure']], 500)]);
    $result = app(TemplateSynchronizer::class)->sync($this->tenant);
    expect($result['success'])->toBeFalse()->and($result['failed_accounts'])->toHaveCount(1)->and(MessageTemplate::count())->toBe(0);
});

test('database enforces account name and language uniqueness', function () {
    fakeTemplateSync([syncDefinition()]);
    app(TemplateSynchronizer::class)->sync($this->tenant);
    $attributes = $this->tenant->messageTemplates()->sole()->getAttributes();
    unset($attributes['id']);
    expect(fn () => DB::table('message_templates')->insert($attributes))
        ->toThrow(QueryException::class);
});

test('all ZAAP templates imported from Meta remain available through the exact language REST API', function () {
    $definitions = [
        syncDefinition(['name' => 'zaap_login_otp', 'category' => 'AUTHENTICATION', 'parameter_format' => 'POSITIONAL', 'components' => [
            ['type' => 'BODY', 'text' => '{{1}} is your code'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE']]],
        ]]),
        syncDefinition(['id' => '702']),
        syncDefinition(['id' => '703', 'name' => 'zaap_order_status_update']),
    ];
    fakeTemplateSync($definitions);
    expect(app(TemplateSynchronizer::class)->sync($this->tenant)['imported'])->toBe(3);
    ApiKey::create(['tenant_id' => $this->tenant->id, 'name' => 'FoodZAAP', 'key' => hash('sha256', 'foodzaap-test-key')]);
    Http::fake(['*/111/messages' => Http::sequence()->push(['messages' => [['id' => 'wamid.foodzaap1']]])->push(['messages' => [['id' => 'wamid.foodzaap2']]])->push(['messages' => [['id' => 'wamid.foodzaap3']]])]);
    foreach ($definitions as $definition) {
        $payload = ['phone_number_id' => '111', 'to' => '15550002222', 'template_name' => $definition['name'], 'language' => 'en',
            'variables' => $definition['category'] === 'AUTHENTICATION' ? ['123456'] : ['customer' => 'Ada', 'order' => '42', 'tracking' => 'track42']];
        $this->withToken('foodzaap-test-key')->postJson('/api/v1/messages/send-template', $payload)->assertOk();
        $payload['language'] = 'en_US';
        $this->withToken('foodzaap-test-key')->postJson('/api/v1/messages/send-template', $payload)->assertNotFound();
    }
});
