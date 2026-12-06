<?php

namespace App\Services\WhatsApp;

use App\Models\Tenant;
use App\Models\WhatsappAccount;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class TemplateSynchronizer
{
    public function __construct(private WhatsAppCloudApi $api) {}

    /** @return array<string, mixed> */
    public function sync(Tenant $tenant, ?int $accountId = null): array
    {
        $accounts = $tenant->whatsappAccounts()->where('status', 'active')
            ->when($accountId !== null, fn ($query) => $query->whereKey($accountId))->get();
        $result = ['retrieved' => 0, 'imported' => 0, 'updated' => 0, 'unchanged' => 0,
            'failed_accounts' => [], 'failed_templates' => [], 'synced_at' => now()->toIso8601String()];
        foreach ($accounts as $account) {
            $lock = Cache::lock('whatsapp-template-sync:'.$account->id, 7200);
            $locked = false;
            try {
                $locked = $lock->get();
                if (! $locked) {
                    throw new \RuntimeException('Synchronization is already running for this account.');
                }
                $this->verify($account);
                $remote = $this->api->getTemplates($account->waba_id);
                $result['retrieved'] += count($remote);
                foreach ($remote as $definition) {
                    try {
                        $outcome = DB::transaction(function () use ($account, $tenant, $definition): string {
                            $current = $tenant->whatsappAccounts()->whereKey($account->id)->lockForUpdate()->firstOrFail();
                            if (! $current->isActive() || $current->waba_id !== $account->waba_id || $current->phone_number_id !== $account->phone_number_id) {
                                throw new \RuntimeException('Account connection changed during synchronization.');
                            }
                            foreach (['id', 'name', 'language', 'category', 'status', 'components'] as $field) {
                                if (! isset($definition[$field]) || ($field === 'components' ? ! is_array($definition[$field]) : ! is_string($definition[$field]) || $definition[$field] === '')) {
                                    throw new \RuntimeException('Meta returned an incomplete template definition.');
                                }
                            }
                            $template = $tenant->messageTemplates()->firstOrNew([
                                'whatsapp_account_id' => $account->id, 'name' => $definition['name'], 'language' => $definition['language'],
                            ]);
                            $new = ! $template->exists;
                            $template->fill([
                                'meta_template_id' => $definition['id'], 'category' => $definition['category'],
                                'status' => strtolower($definition['status']), 'components' => $definition['components'],
                                'parameter_format' => $definition['parameter_format'] ?? $template->parameter_format ?? 'POSITIONAL',
                                'rejection_reason' => strtolower($definition['status']) === 'rejected' ? ($definition['rejected_reason'] ?? 'Rejected by Meta') : null,
                            ]);
                            if (! $new && ! $template->isDirty()) {
                                return 'unchanged';
                            }
                            $template->save();

                            return $new ? 'imported' : 'updated';
                        });
                        $result[$outcome]++;
                    } catch (Throwable $exception) {
                        $result['failed_templates'][] = ['account_id' => $account->id, 'template_name' => isset($definition['name']) && is_string($definition['name']) && preg_match('/^[a-z0-9_]{1,255}$/', $definition['name']) ? $definition['name'] : null, ...$this->error($exception, $account)];
                    }
                }
            } catch (Throwable $exception) {
                $result['failed_accounts'][] = ['account_id' => $account->id, 'waba_id' => $account->waba_id, ...$this->error($exception, $account)];
            } finally {
                if ($locked) {
                    $lock->release();
                }
            }
        }
        $result['synced_at'] = now()->toIso8601String();
        $result['success'] = $accounts->isNotEmpty() && ! $result['failed_accounts'] && ! $result['failed_templates'];
        $result['message'] = ($accounts->isEmpty() ? 'No active WhatsApp accounts. ' : '')
            .sprintf('Retrieved %d; imported %d; updated %d; unchanged %d; failed accounts %d; failed templates %d.',
                $result['retrieved'], $result['imported'], $result['updated'], $result['unchanged'], count($result['failed_accounts']), count($result['failed_templates']));

        return $result;
    }

    private function verify(WhatsappAccount $account): void
    {
        if (! $account->isActive() || ! ctype_digit((string) $account->waba_id) || ! $account->access_token || ! $account->app_id || ! $account->app_secret) {
            throw new \RuntimeException('Active account, numeric WABA ID and saved app credentials are required. Reconnect this account.');
        }
        $this->api->withToken($account->access_token);
        $debug = $this->api->inspectToken($account->app_id, $account->app_secret, $account->access_token);
        if (! ($debug['is_valid'] ?? false) || (string) ($debug['app_id'] ?? '') !== (string) $account->app_id
            || ! in_array('whatsapp_business_management', $debug['scopes'] ?? [], true)
            || (! empty($debug['expires_at']) && $debug['expires_at'] <= time())
            || (! empty($debug['data_access_expires_at']) && $debug['data_access_expires_at'] <= time())) {
            throw new \RuntimeException('Token is invalid, expired, belongs to another app, or lacks whatsapp_business_management permission.');
        }
        if ((string) ($this->api->getWaba($account->waba_id)['id'] ?? '') !== (string) $account->waba_id) {
            throw new \RuntimeException('Meta did not confirm the saved WABA ID.');
        }
        $numbers = $this->api->getPaginatedEdge($account->waba_id.'/phone_numbers', ['fields' => 'id']);
        if (! collect($numbers)->contains(fn ($number) => (string) ($number['id'] ?? '') === (string) $account->phone_number_id)) {
            throw new \RuntimeException('The saved phone number does not belong to the saved WABA. Reconnect the correct account.');
        }
    }

    /** @return array<string, mixed> */
    private function error(Throwable $exception, WhatsappAccount $account): array
    {
        $error = $exception instanceof RequestException ? $exception->response->json('error', []) : [];
        $message = $error['message'] ?? ($exception::class === \RuntimeException::class ? $exception->getMessage() : 'Synchronization failed. Check Meta access and retry.');
        foreach (array_filter([$account->access_token, $account->app_secret, config('whatsapp.app_secret')]) as $secret) {
            $message = str_replace([$secret, rawurlencode($secret)], '[REDACTED]', $message);
        }
        $message = preg_replace('/https?:\/\/\S+|(?:access_token|input_token|appsecret_proof|client_secret)\s*[=:]\s*\S+/i', '[REDACTED]', $message);

        return ['message' => mb_substr(strip_tags($message), 0, 500),
            'code' => isset($error['code']) && is_numeric($error['code']) ? (int) $error['code'] : null,
            'fbtrace_id' => isset($error['fbtrace_id']) && preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $error['fbtrace_id']) ? $error['fbtrace_id'] : null];
    }
}
