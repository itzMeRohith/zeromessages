<?php

use App\Models\Tenant;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('community dashboard pages render for a workspace user', function (string $path) {
    $workspace = Tenant::create([
        'name' => 'Smoke Test Workspace',
        'email' => 'smoke@example.com',
        'status' => 'active',
    ]);

    $user = User::factory()->create([
        'role' => 'client',
        'tenant_id' => $workspace->id,
    ]);

    $this->actingAs($user)
        ->get($path)
        ->assertOk();
})->with([
    'dashboard' => '/dashboard',
    'whatsapp accounts' => '/dashboard/whatsapp-accounts',
    'inbox' => '/dashboard/inbox',
    'templates' => '/dashboard/templates',
    'campaigns' => '/dashboard/campaigns',
    'contacts' => '/dashboard/contacts',
    'automations' => '/dashboard/automations',
    'developer' => '/dashboard/developer',
]);

test('mobile entry pages use the client dashboard and preserve browser zoom', function (string $name, string $component): void {
    $workspace = Tenant::factory()->create([
        'name' => 'Mobile Smoke Workspace',
        'email' => 'mobile-smoke@example.com',
        'status' => 'active',
    ]);
    $user = User::factory()->create(['role' => 'client', 'tenant_id' => $workspace->id]);

    $this->actingAs($user)
        ->get(route($name))
        ->assertOk()
        ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1">', false)
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with([
    ['client.inbox.index', 'client/inbox/index'],
    ['client.campaigns.create', 'client/campaigns/create'],
    ['client.automations.create', 'client/automations/create'],
]);

test('community provisions a workspace for legacy users without one', function () {
    $user = User::factory()->create([
        'role' => 'legacy',
        'tenant_id' => null,
    ]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk();

    $user->refresh();

    expect($user->role)->toBe('client')
        ->and($user->tenant_id)->not->toBeNull()
        ->and($user->tenant)->not->toBeNull()
        ->and($user->tenant->name)->toBe("{$user->name} Workspace");
});
