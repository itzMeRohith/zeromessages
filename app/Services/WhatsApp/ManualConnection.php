<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappAccount;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class ManualConnection
{
    /** @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    public function validate(array $credentials): array
    {
        try {
            $client = Http::baseUrl(config('whatsapp.api_url').'/'.config('whatsapp.api_version'))
                ->connectTimeout(10)->timeout(30)->withToken($credentials['access_token']);
            $debug = (clone $client)->withToken($credentials['app_id'].'|'.$credentials['app_secret'])
                ->get('debug_token', ['input_token' => $credentials['access_token']]);
            $data = $debug->json('data', []);
            if (! $debug->successful() || ! ($data['is_valid'] ?? false)
                || (string) ($data['app_id'] ?? '') !== $credentials['app_id']
                || array_diff(['whatsapp_business_management', 'whatsapp_business_messaging'], $data['scopes'] ?? [])
                || (! empty($data['expires_at']) && $data['expires_at'] <= time())
                || (! empty($data['data_access_expires_at']) && $data['data_access_expires_at'] <= time())) {
                throw new \RuntimeException;
            }
            $waba = $client->get($credentials['waba_id'], ['fields' => 'id']);
            if (! $waba->successful() || (string) $waba->json('id') !== $credentials['waba_id']) {
                throw new \RuntimeException;
            }
            $after = null;
            $found = false;
            do {
                $numbers = $client->get($credentials['waba_id'].'/phone_numbers', array_filter(['after' => $after, 'limit' => 100]));
                if (! $numbers->successful()) {
                    throw new \RuntimeException;
                }
                foreach ($numbers->json('data', []) as $number) {
                    if ((string) ($number['id'] ?? '') === $credentials['phone_number_id']) {
                        $found = true;
                    }
                }
                $next = $numbers->json('paging.cursors.after');
                $after = $numbers->json('paging.next') && $next !== $after ? $next : null;
            } while (! $found && $after);
            if (! $found) {
                throw new \RuntimeException;
            }
            $phone = $client->get($credentials['phone_number_id'], ['fields' => 'id,display_phone_number,verified_name,quality_rating']);
            if (! $phone->successful() || (string) $phone->json('id') !== $credentials['phone_number_id']) {
                throw new \RuntimeException;
            }

            return $phone->json();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['phone_number_id' => 'Meta validation failed. Check the app credentials, token permissions, WABA access and phone number ownership.']);
        }
    }

    public function subscribe(WhatsappAccount $account): bool
    {
        try {
            $response = Http::baseUrl(config('whatsapp.api_url').'/'.config('whatsapp.api_version'))
                ->connectTimeout(10)->timeout(30)->withToken($account->access_token)
                ->post($account->waba_id.'/subscribed_apps');
            $success = $response->successful() && $response->json('success') === true;
        } catch (\Throwable) {
            $success = false;
        }
        $account->update(['webhook_subscription_status' => $success ? 'subscribed' : 'failed']);

        return $success;
    }
}
