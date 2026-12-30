<?php

use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Http\UploadedFile;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create([
        'name' => 'Acme',
        'email' => 'billing@example.test',
        'status' => 'active',
    ]);
    $user = User::factory()->for($this->tenant)->create(['role' => 'client']);
    $account = WhatsappAccount::factory()->for($this->tenant)->create([
        'phone_number_id' => 'test-phone-id',
        'phone_number' => '+15551234567',
        'status' => 'active',
    ]);
    $template = MessageTemplate::factory()->for($this->tenant)->for($account)->create([
        'name' => 'holiday_greeting',
        'language' => 'en',
        'category' => 'MARKETING',
        'status' => 'approved',
        'components' => [['type' => 'BODY', 'text' => 'Happy New Year!']],
    ]);

    $this->actingAs($user);
    $this->campaign = [
        'name' => 'Holiday campaign',
        'whatsapp_account_id' => $account->id,
        'message_type' => 'template',
        'message_template_id' => $template->id,
    ];
});

it('rejects an overlength Indian recipient from a campaign CSV', function (): void {
    $file = UploadedFile::fake()->createWithContent('recipients.csv', "Phone\n9160000000000\n");
    $recipients = $this->post(route('client.campaigns.upload-recipients'), ['file' => $file])
        ->assertSuccessful()
        ->json('recipients');

    $this->from(route('client.campaigns.create'))
        ->post(route('client.campaigns.store'), $this->campaign + ['recipients' => $recipients])
        ->assertRedirect(route('client.campaigns.create'))
        ->assertSessionHasErrors(['recipients' => 'Recipient +9160000000000 must have exactly 10 digits after +91.']);

    $this->assertDatabaseEmpty('campaigns');
});

it('rejects an invalid Indian recipient from a contact group', function (): void {
    $group = $this->tenant->contactGroups()->create(['name' => 'Customers']);
    $contact = $this->tenant->contacts()->create(['name' => 'Test contact', 'phone' => '+91600000000']);
    $group->contacts()->attach($contact);

    $this->from(route('client.campaigns.create'))
        ->post(route('client.campaigns.store'), $this->campaign + ['contact_group_id' => $group->id])
        ->assertRedirect(route('client.campaigns.create'))
        ->assertSessionHasErrors('recipients');

    $this->assertDatabaseEmpty('campaigns');
});

it('creates a campaign with correctly sized Indian and other international recipients', function (): void {
    $this->post(route('client.campaigns.store'), $this->campaign + [
        'recipients' => [
            ['phone_number' => '+916000000000'],
            ['phone_number' => '+15557654321'],
        ],
    ])->assertSessionHasNoErrors();

    $campaign = $this->tenant->campaigns()->sole();

    expect($campaign->recipients()->orderBy('id')->pluck('phone_number')->all())
        ->toBe(['+916000000000', '+15557654321']);
});
