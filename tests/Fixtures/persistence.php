<?php

/** Synthetic container fixture; never sends messages or contacts external APIs. */
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\ApiKey;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChat;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$mode = $argv[1] ?? 'verify';
if ($mode === 'create') {
    $tenant = Tenant::create(['name' => 'Synthetic persistence tenant', 'email' => 'persistence@example.test', 'status' => 'active']);
    User::create(['tenant_id' => $tenant->id, 'name' => 'Synthetic user', 'email' => 'user@example.test', 'password' => Hash::make('synthetic-password'), 'role' => 'client']);
    $account = WhatsappAccount::create(['tenant_id' => $tenant->id, 'waba_id' => '222', 'phone_number_id' => '111', 'phone_number' => '+15550001111',
        'app_id' => '333', 'access_token' => 'synthetic-token', 'app_secret' => 'synthetic-secret', 'status' => 'active']);
    $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Synthetic contact', 'phone' => '15550002222']);
    $group = ContactGroup::create(['tenant_id' => $tenant->id, 'name' => 'Synthetic group']);
    $group->contacts()->attach($contact);
    MessageTemplate::create(['tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id, 'meta_template_id' => '701', 'name' => 'synthetic_template',
        'language' => 'en', 'status' => 'approved', 'category' => 'UTILITY', 'parameter_format' => 'NAMED', 'components' => [['type' => 'BODY', 'text' => 'Hi {{customer}}']]]);
    $chat = WhatsappChat::create(['tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id, 'customer_phone' => '15550002222']);
    $chat->messages()->create(['direction' => 'inbound', 'message_type' => 'text', 'body' => 'Synthetic message history', 'meta_message_id' => 'synthetic-message-id', 'status' => 'received']);
    ApiKey::create(['tenant_id' => $tenant->id, 'name' => 'Synthetic integration', 'key' => hash('sha256', 'synthetic-api-key')]);
    DB::table('jobs')->insert(['queue' => 'persistence-fixture-only', 'payload' => '{"synthetic":true}', 'attempts' => 0, 'available_at' => time() + 864000, 'created_at' => time()]);
    file_put_contents(storage_path('app/public/synthetic-upload.txt'), 'persistent synthetic upload');
}
$tables = ['tenants', 'users', 'whatsapp_accounts', 'contacts', 'contact_groups', 'contact_group_memberships', 'message_templates', 'whatsapp_chats', 'whatsapp_messages', 'api_keys', 'jobs'];
$actual = [];
foreach ($tables as $table) {
    $actual[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
}
$account = WhatsappAccount::firstOrFail();
if ($account->access_token !== 'synthetic-token' || $account->app_secret !== 'synthetic-secret') {
    throw new RuntimeException('Encrypted synthetic credentials changed.');
}
$actual['upload'] = hash_file('sha256', storage_path('app/public/synthetic-upload.txt'));
$file = storage_path('app/private/persistence-expected.json');
if ($mode === 'create') {
    file_put_contents($file, json_encode($actual, JSON_THROW_ON_ERROR));
    chmod($file, 0600);
} elseif ($actual !== json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)) {
    throw new RuntimeException('Application records or persistent files changed during replacement.');
}
fwrite(STDOUT, "Synthetic database records, encrypted credentials and upload verified.\n");
