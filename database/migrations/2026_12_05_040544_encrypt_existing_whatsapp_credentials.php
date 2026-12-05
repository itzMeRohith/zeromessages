<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('whatsapp_accounts')->orderBy('id')->chunkById(100, function ($accounts): void {
            foreach ($accounts as $account) {
                $updates = [];
                foreach (['access_token', 'app_secret'] as $field) {
                    $value = $account->{$field};
                    if ($value === null) {
                        continue;
                    }
                    if ($value === '') {
                        $updates[$field] = null;

                        continue;
                    }
                    try {
                        Crypt::decryptString($value);
                    } catch (DecryptException) {
                        $payload = json_decode(base64_decode($value, true) ?: '', true);
                        if (is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac'])) {
                            throw new RuntimeException('An encrypted WhatsApp credential cannot be decrypted. Restore the correct APP_KEY or APP_PREVIOUS_KEYS before retrying.');
                        }
                        $updates[$field] = Crypt::encryptString($value);
                    }
                }
                if ($updates) {
                    DB::table('whatsapp_accounts')->where('id', $account->id)->update($updates);
                }
            }
        });
    }

    public function down(): void
    {
        // Credentials deliberately remain encrypted; deploy a forward fix rather than restoring plaintext.
    }
};
